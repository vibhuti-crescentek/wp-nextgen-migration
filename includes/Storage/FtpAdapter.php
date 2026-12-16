<?php
/**
 * FTP and explicit FTPS destination. Uploads go to "<file>.part" (resumed
 * with APPE after checking the remote size) and are renamed when complete,
 * so a half-uploaded file is never mistaken for a backup.
 *
 * Config: host, port, tls (bool), verify_tls (bool), root.
 * Secrets: user, password.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class FtpAdapter extends AbstractAdapter {

	private function client(): FtpClient {
		$tls = ! empty( $this->config['tls'] );
		$c   = new FtpClient( (string) ( $this->config['host'] ?? '' ), (int) ( $this->config['port'] ?? 21 ), $tls, ! array_key_exists( 'verify_tls', $this->config ) || ! empty( $this->config['verify_tls'] ) );
		$c->login( (string) ( $this->secrets['user'] ?? 'anonymous' ), (string) ( $this->secrets['password'] ?? '' ) );
		return $c;
	}

	private function path( string $remote ): string {
		return '/' . $this->full( $remote );
	}

	public function upload_start( string $local, string $remote ): array {
		$c = $this->client();
		try {
			$c->mkdirs( dirname( $this->path( $remote ) ) );
			$c->cmd( 'DELE ' . $this->path( $remote ) . '.part' ); // Fresh start.
		} finally {
			$c->close();
		}
		return self::local_state( $local, $remote );
	}

	public function upload_step( array $s ): array {
		$c = $this->client();
		try {
			$part = $this->path( $s['remote'] ) . '.part';
			// The server's size is the truth: resume exactly where it stopped.
			$s['offset'] = (int) ( $c->size( $part ) ?? 0 );
			if ( $s['offset'] > $s['size'] ) {
				$c->cmd( 'DELE ' . $part );
				$s['offset'] = 0;
			}
			if ( $s['offset'] < $s['size'] ) {
				$len = (int) min( $this->chunk(), $s['size'] - $s['offset'] );
				$d   = $c->data();
				$r   = $c->cmd( ( 0 === $s['offset'] ? 'STOR ' : 'APPE ' ) . $part );
				if ( ! in_array( $r[0], array( 125, 150 ), true ) ) {
					fclose( $d ); // phpcs:ignore
					throw new RemoteException( 'The FTP server refused the upload: ' . substr( $r[1], 0, 150 ) );
				}
				$c->secure_data( $d );
				$in = fopen( $s['local'], 'rb' ); // phpcs:ignore
				fseek( $in, (int) $s['offset'] );
				$sent = (int) stream_copy_to_stream( $in, $d, $len );
				fclose( $in ); // phpcs:ignore
				fclose( $d ); // phpcs:ignore
				$c->finish(); // The transfer reply (226) must be read before the next command.
				if ( $sent !== $len ) {
					throw new RemoteException( 'The FTP upload was interrupted.', 0, true );
				}
				$s['offset'] += $sent;
			}
			if ( $s['offset'] >= $s['size'] ) {
				if ( $c->size( $part ) !== $s['size'] ) {
					throw new RemoteException( 'The uploaded file has the wrong size on the FTP server.', 0, true );
				}
				$c->cmd( 'RNFR ' . $part, 350 );
				$c->cmd( 'RNTO ' . $this->path( $s['remote'] ), 250 );
				$s['done'] = true;
			}
		} finally {
			$c->close();
		}
		return $s;
	}

	public function upload_abort( array $s ): void {
		try {
			$c = $this->client();
			$c->cmd( 'DELE ' . $this->path( (string) $s['remote'] ) . '.part' );
			$c->close();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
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
		$c = $this->client();
		try {
			$c->cmd( 'REST ' . (int) $s['offset'], 350 );
			$d = $c->data();
			$r = $c->cmd( 'RETR ' . $this->path( $s['remote'] ) );
			if ( ! in_array( $r[0], array( 125, 150 ), true ) ) {
				fclose( $d ); // phpcs:ignore
				throw new RemoteException( 'The FTP server refused the download.' );
			}
			$c->secure_data( $d );
			$out = fopen( $s['local'], 'c+b' ); // phpcs:ignore
			ftruncate( $out, (int) $s['offset'] );
			fseek( $out, (int) $s['offset'] );
			$got = (int) stream_copy_to_stream( $d, $out, (int) min( $this->chunk(), $s['size'] - $s['offset'] ) );
			fclose( $out ); // phpcs:ignore
			fclose( $d ); // phpcs:ignore (closing mid-transfer: the server answers 426/226)
			$s['offset'] += $got;
			$s['done']    = $s['offset'] >= $s['size'];
			if ( 0 === $got && ! $s['done'] ) {
				throw new RemoteException( 'The FTP download stalled.', 0, true );
			}
		} finally {
			$c->close();
		}
		return $s;
	}

	public function list( string $prefix ): array {
		$c    = $this->client();
		$root = '/' . trim( (string) ( $this->config['root'] ?? 'wpngm-backups' ), '/' );
		$out  = array();
		try {
			$queue = array( '' === $prefix ? $root : $this->path( $prefix ) );
			for ( $i = 0; $queue && $i < 10000; $i++ ) {
				$dir = array_shift( $queue );
				foreach ( $c->mlsd( $dir ) as $e ) {
					$p = rtrim( $dir, '/' ) . '/' . $e['name'];
					if ( 'dir' === $e['type'] ) {
						$queue[] = $p;
					} elseif ( 'file' === $e['type'] && ! str_ends_with( $e['name'], '.part' ) ) {
						$out[] = array( 'path' => ltrim( substr( $p, strlen( $root ) ), '/' ), 'size' => $e['size'] );
					}
				}
			}
		} finally {
			$c->close();
		}
		usort( $out, static fn( $a, $b ) => strcmp( $a['path'], $b['path'] ) );
		return $out;
	}

	public function delete( string $remote ): void {
		$c = $this->client();
		try {
			$r = $c->cmd( 'DELE ' . $this->path( $remote ) );
			if ( 250 !== $r[0] && null !== $c->size( $this->path( $remote ) ) ) {
				throw new RemoteException( 'The FTP server refused to delete the file.' );
			}
		} finally {
			$c->close();
		}
	}

	public function size( string $remote ): ?int {
		$c = $this->client();
		try {
			return $c->size( $this->path( $remote ) );
		} finally {
			$c->close();
		}
	}
}
