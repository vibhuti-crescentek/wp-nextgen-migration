<?php
/**
 * Small FTP / explicit-FTPS client on PHP streams (no ext-ftp needed).
 *
 * Security: passive mode only, and the data connection always goes to the
 * control host (the IP in the PASV reply is ignored, preventing FTP bounce /
 * SSRF). FTPS verifies certificates unless the administrator disables it
 * for a self-signed server.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class FtpClient {

	/** @var resource */
	private $ctl;

	public function __construct( private string $host, int $port, private bool $tls, private bool $verify = true, private int $timeout = 30 ) {
		if ( ! preg_match( '/^[A-Za-z0-9.\-]+$|^\[[0-9a-fA-F:]+\]$/', $host ) ) {
			throw new RemoteException( 'Invalid FTP host.' );
		}
		$ctl = @stream_socket_client( 'tcp://' . $host . ':' . $port, $errno, $err, $timeout, STREAM_CLIENT_CONNECT, $this->context() ); // phpcs:ignore
		if ( ! $ctl ) {
			throw new RemoteException( sprintf( 'Cannot connect to %s:%d (%s).', $host, $port, $err ), 0, true );
		}
		stream_set_timeout( $ctl, $timeout );
		$this->ctl = $ctl;
		$this->expect( 220 );
		if ( $tls ) {
			$this->cmd( 'AUTH TLS', 234 );
			if ( ! @stream_socket_enable_crypto( $this->ctl, true, STREAM_CRYPTO_METHOD_TLS_CLIENT ) ) { // phpcs:ignore
				throw new RemoteException( 'TLS negotiation failed (certificate not trusted?).' );
			}
			$this->cmd( 'PBSZ 0', 200 );
			$this->cmd( 'PROT P', 200 );
		}
	}

	/** @return resource */
	private function context() {
		return stream_context_create(
			array(
				'ssl' => array(
					'verify_peer'       => $this->verify,
					'verify_peer_name'  => $this->verify,
					'allow_self_signed' => ! $this->verify,
					'peer_name'         => $this->host,
					'cafile'            => defined( 'ABSPATH' ) && defined( 'WPINC' ) && is_file( ABSPATH . WPINC . '/certificates/ca-bundle.crt' ) ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : null,
				),
			)
		);
	}

	public function login( string $user, string $pass ): void {
		$r = $this->cmd( 'USER ' . $user );
		if ( 331 === $r[0] ) {
			$r = $this->cmd( 'PASS ' . $pass );
		}
		if ( 230 !== $r[0] ) {
			throw new RemoteException( 'FTP login failed: check the user name and password.' );
		}
		$this->cmd( 'TYPE I', 200 );
	}

	/** @return array{0: int, 1: string} */
	private function read(): array {
		$text = '';
		while ( true ) {
			$line = fgets( $this->ctl, 8192 );
			if ( false === $line ) {
				throw new RemoteException( 'The FTP server closed the connection.', 0, true );
			}
			$text .= $line;
			if ( preg_match( '/^(\d{3}) /', $line, $m ) ) {
				return array( (int) $m[1], trim( $text ) );
			}
		}
	}

	private function expect( int $code ): array {
		$r = $this->read();
		if ( $r[0] !== $code ) {
			throw new RemoteException( 'FTP error: ' . substr( $r[1], 0, 200 ) );
		}
		return $r;
	}

	/** @return array{0: int, 1: string} */
	public function cmd( string $command, ?int $expect = null ): array {
		if ( preg_match( '/[\r\n]/', $command ) ) {
			throw new RemoteException( 'Invalid FTP command.' );
		}
		fwrite( $this->ctl, $command . "\r\n" ); // phpcs:ignore
		$r = $this->read();
		if ( null !== $expect && $r[0] !== $expect ) {
			throw new RemoteException( 'FTP error on ' . strtok( $command, ' ' ) . ': ' . substr( $r[1], 0, 200 ) );
		}
		return $r;
	}

	/**
	 * Open a passive data connection (always to the control host).
	 *
	 * @return resource
	 */
	public function data() {
		$r = $this->cmd( 'PASV', 227 );
		if ( ! preg_match( '/(\d+),(\d+),(\d+),(\d+),(\d+),(\d+)/', $r[1], $m ) ) {
			throw new RemoteException( 'Unexpected PASV reply.' );
		}
		$port = (int) $m[5] * 256 + (int) $m[6];
		$d    = @stream_socket_client( 'tcp://' . $this->host . ':' . $port, $errno, $err, $this->timeout, STREAM_CLIENT_CONNECT, $this->context() ); // phpcs:ignore
		if ( ! $d ) {
			throw new RemoteException( 'Cannot open the FTP data connection (firewall?).', 0, true );
		}
		stream_set_timeout( $d, $this->timeout );
		return $d;
	}

	/** @param resource $d */
	public function secure_data( $d ): void {
		if ( $this->tls && ! @stream_socket_enable_crypto( $d, true, STREAM_CRYPTO_METHOD_TLS_CLIENT ) ) { // phpcs:ignore
			throw new RemoteException( 'TLS on the FTP data connection failed (the server may require TLS session reuse, which PHP cannot provide).' );
		}
	}

	/** Read the reply that ends a data transfer (226/250). */
	public function finish(): void {
		$r = $this->read();
		if ( ! in_array( $r[0], array( 226, 250 ), true ) ) {
			throw new RemoteException( 'FTP transfer failed: ' . substr( $r[1], 0, 200 ), 0, true );
		}
	}

	public function size( string $path ): ?int {
		$r = $this->cmd( 'SIZE ' . $path );
		return 213 === $r[0] && preg_match( '/^213 (\d+)/', $r[1], $m ) ? (int) $m[1] : null;
	}

	public function mkdirs( string $dir ): void {
		$cur = '';
		foreach ( array_filter( explode( '/', $dir ), static fn( string $p ): bool => '' !== $p ) as $seg ) {
			$cur .= '/' . $seg;
			$this->cmd( 'MKD ' . $cur ); // 550 when it already exists: fine.
		}
	}

	/** @return list<array{name: string, type: string, size: int}> */
	public function mlsd( string $dir ): array {
		$d = $this->data();
		$r = $this->cmd( 'MLSD ' . $dir );
		if ( ! in_array( $r[0], array( 125, 150 ), true ) ) {
			fclose( $d ); // phpcs:ignore
			return array(); // Missing directory.
		}
		$this->secure_data( $d );
		$raw = (string) stream_get_contents( $d );
		fclose( $d ); // phpcs:ignore
		$this->read();
		$out = array();
		foreach ( preg_split( '/\r?\n/', $raw ) ?: array() as $line ) {
			if ( ! preg_match( '/^(.*?) (.+)$/', $line, $m ) ) {
				continue;
			}
			$facts = array();
			foreach ( explode( ';', strtolower( $m[1] ) ) as $f ) {
				if ( str_contains( $f, '=' ) ) {
					list( $k, $v )   = explode( '=', $f, 2 );
					$facts[ $k ]     = $v;
				}
			}
			if ( in_array( $facts['type'] ?? '', array( 'cdir', 'pdir' ), true ) ) {
				continue;
			}
			$out[] = array( 'name' => $m[2], 'type' => (string) ( $facts['type'] ?? '' ), 'size' => (int) ( $facts['size'] ?? 0 ) );
		}
		return $out;
	}

	public function close(): void {
		if ( is_resource( $this->ctl ) ) {
			@fwrite( $this->ctl, "QUIT\r\n" ); // phpcs:ignore
			fclose( $this->ctl ); // phpcs:ignore
		}
	}
}
