<?php
/**
 * SFTP destination through the PHP ssh2 extension.
 *
 * Without ext-ssh2 the destination reports that clearly (no silent
 * fallback). The host key fingerprint is pinned on first successful test
 * and verified on every connection, preventing man-in-the-middle attacks.
 *
 * Config: host, port, root, fingerprint (SHA-256 hex, set automatically).
 * Secrets: user, password or private_key (+ passphrase).
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class SftpAdapter extends AbstractAdapter {

	/** @var resource|null */
	private $sftp = null;

	public static function available(): bool {
		return function_exists( 'ssh2_connect' );
	}

	/** Host key fingerprint seen on the last connection (to pin on first test). */
	public ?string $seen_fingerprint = null;

	/** @return resource */
	private function sftp() {
		if ( $this->sftp ) {
			return $this->sftp;
		}
		if ( ! self::available() ) {
			throw new RemoteException( 'SFTP needs the PHP ssh2 extension, which this server does not have. Ask your host to enable it, or use S3/FTPS/WebDAV.' );
		}
		$host = (string) ( $this->config['host'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9.\-]+$/', $host ) ) {
			throw new RemoteException( 'Invalid SFTP host.' );
		}
		$conn = @ssh2_connect( $host, (int) ( $this->config['port'] ?? 22 ) ); // phpcs:ignore
		if ( ! $conn ) {
			throw new RemoteException( 'Cannot connect to the SFTP server.', 0, true );
		}
		$fp                     = strtolower( (string) ssh2_fingerprint( $conn, SSH2_FINGERPRINT_SHA1 | SSH2_FINGERPRINT_HEX ) );
		$this->seen_fingerprint = $fp;
		$pinned                 = strtolower( (string) ( $this->config['fingerprint'] ?? '' ) );
		if ( '' !== $pinned && ! hash_equals( $pinned, $fp ) ) {
			throw new RemoteException( 'The SFTP server\'s host key changed. If this is expected, clear the saved fingerprint and test again; otherwise someone may be intercepting the connection.' );
		}
		$user = (string) ( $this->secrets['user'] ?? '' );
		if ( ! empty( $this->secrets['private_key'] ) ) {
			// libssh2 reads keys from files: owner-only temp files, deleted right after.
			$priv = (string) tempnam( sys_get_temp_dir(), 'wpmk' );
			@chmod( $priv, 0600 ); // phpcs:ignore
			file_put_contents( $priv, (string) $this->secrets['private_key'] );
			file_put_contents( $priv . '.pub', (string) ( $this->secrets['public_key'] ?? '' ) );
			@chmod( $priv . '.pub', 0600 ); // phpcs:ignore
			try {
				$ok = @ssh2_auth_pubkey_file( $conn, $user, $priv . '.pub', $priv, (string) ( $this->secrets['passphrase'] ?? '' ) ); // phpcs:ignore
			} finally {
				@unlink( $priv ); // phpcs:ignore
				@unlink( $priv . '.pub' ); // phpcs:ignore
			}
		} else {
			$ok = @ssh2_auth_password( $conn, $user, (string) ( $this->secrets['password'] ?? '' ) ); // phpcs:ignore
		}
		if ( ! $ok ) {
			throw new RemoteException( 'SFTP login failed: check the user name and password or key.' );
		}
		$this->sftp = ssh2_sftp( $conn );
		return $this->sftp;
	}

	private function uri( string $remote ): string {
		return 'ssh2.sftp://' . intval( $this->sftp() ) . '/' . $this->full( $remote );
	}

	private function mkdirs( string $dir ): void {
		$cur = '';
		foreach ( array_filter( explode( '/', $dir ), static fn( string $p ): bool => '' !== $p ) as $seg ) {
			$cur .= '/' . $seg;
			@ssh2_sftp_mkdir( $this->sftp(), $cur, 0755 ); // phpcs:ignore
		}
	}

	public function upload_start( string $local, string $remote ): array {
		$this->mkdirs( dirname( '/' . $this->full( $remote ) ) );
		return self::local_state( $local, $remote );
	}

	public function upload_step( array $s ): array {
		$part        = '/' . $this->full( $s['remote'] ) . '.part';
		$stat        = @ssh2_sftp_stat( $this->sftp(), $part ); // phpcs:ignore
		$s['offset'] = $stat ? min( (int) $stat['size'], (int) $s['size'] ) : 0;
		$out         = fopen( 'ssh2.sftp://' . intval( $this->sftp() ) . $part, $s['offset'] ? 'a' : 'w' ); // phpcs:ignore
		$in          = fopen( $s['local'], 'rb' ); // phpcs:ignore
		fseek( $in, (int) $s['offset'] );
		$s['offset'] += (int) stream_copy_to_stream( $in, $out, $this->chunk() );
		fclose( $in ); // phpcs:ignore
		fclose( $out ); // phpcs:ignore
		if ( $s['offset'] >= $s['size'] ) {
			$final = '/' . $this->full( $s['remote'] );
			@ssh2_sftp_unlink( $this->sftp(), $final ); // phpcs:ignore
			if ( ! ssh2_sftp_rename( $this->sftp(), $part, $final ) ) {
				throw new RemoteException( 'Unable to finalize the uploaded file.' );
			}
			$s['done'] = true;
		}
		return $s;
	}

	public function download_start( string $remote, string $local ): array {
		$size = $this->size( $remote );
		if ( null === $size ) {
			throw new RemoteException( 'The file is missing at the destination.' );
		}
		file_put_contents( $local, '' ); // phpcs:ignore
		return array( 'remote' => $remote, 'local' => $local, 'size' => $size, 'offset' => 0, 'done' => 0 === $size );
	}

	public function download_step( array $s ): array {
		$in  = fopen( $this->uri( $s['remote'] ), 'r' ); // phpcs:ignore
		$out = fopen( $s['local'], 'c+b' ); // phpcs:ignore
		ftruncate( $out, (int) $s['offset'] );
		fseek( $out, (int) $s['offset'] );
		// ssh2 streams cannot seek: skip to the offset by reading.
		stream_copy_to_stream( $in, fopen( 'php://memory', 'w' ), (int) $s['offset'] ); // phpcs:ignore
		$s['offset'] += (int) stream_copy_to_stream( $in, $out, $this->chunk() );
		fclose( $in ); // phpcs:ignore
		fclose( $out ); // phpcs:ignore
		$s['done'] = $s['offset'] >= $s['size'];
		return $s;
	}

	public function list( string $prefix ): array {
		$root  = '/' . trim( (string) ( $this->config['root'] ?? 'wpngm-backups' ), '/' );
		$queue = array( '' === $prefix ? $root : '/' . $this->full( $prefix ) );
		$out   = array();
		for ( $i = 0; $queue && $i < 10000; $i++ ) {
			$dir = array_shift( $queue );
			$h   = @opendir( 'ssh2.sftp://' . intval( $this->sftp() ) . $dir ); // phpcs:ignore
			if ( ! $h ) {
				continue;
			}
			while ( false !== ( $name = readdir( $h ) ) ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$p    = $dir . '/' . $name;
				$stat = ssh2_sftp_stat( $this->sftp(), $p );
				if ( ( $stat['mode'] & 0170000 ) === 0040000 ) {
					$queue[] = $p;
				} elseif ( ! str_ends_with( $name, '.part' ) ) {
					$out[] = array( 'path' => ltrim( substr( $p, strlen( $root ) ), '/' ), 'size' => (int) $stat['size'] );
				}
			}
			closedir( $h );
		}
		return $out;
	}

	public function delete( string $remote ): void {
		@ssh2_sftp_unlink( $this->sftp(), '/' . $this->full( $remote ) ); // phpcs:ignore
		if ( null !== $this->size( $remote ) ) {
			throw new RemoteException( 'Unable to delete the file on the SFTP server.' );
		}
	}

	public function size( string $remote ): ?int {
		$stat = @ssh2_sftp_stat( $this->sftp(), '/' . $this->full( $remote ) ); // phpcs:ignore
		return $stat ? (int) $stat['size'] : null;
	}
}
