<?php
/**
 * Storage adapters against real network servers: a SigV4-verifying S3 mock,
 * a WebDAV mock (both on PHP's built-in server) and a tiny FTP server.
 * Every transfer is checked byte for byte (SHA-256), and resumes are
 * exercised by round-tripping the adapter state through JSON between steps,
 * as the job checkpoint does.
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Storage\FtpAdapter;
use WPNextGenMigration\Storage\Http;
use WPNextGenMigration\Storage\RemoteException;
use WPNextGenMigration\Storage\S3Adapter;
use WPNextGenMigration\Storage\StorageAdapter;
use WPNextGenMigration\Storage\WebDavAdapter;

final class StorageServersTest extends TestCase {

	/** @var list<resource> */
	private static array $procs = array();
	private static string $tmp;
	private static int $s3_port;
	private static int $dav_port;
	private static int $ftp_port;
	private static string $big;
	private static string $small;

	public static function setUpBeforeClass(): void {
		if ( ! function_exists( 'curl_init' ) ) {
			self::markTestSkipped( 'curl is required.' );
		}
		self::$tmp = sys_get_temp_dir() . '/wpngm-srv-' . bin2hex( random_bytes( 4 ) );
		foreach ( array( 's3', 'dav', 'ftp', 'local' ) as $d ) {
			mkdir( self::$tmp . '/' . $d, 0777, true );
		}
		$servers         = dirname( __DIR__ ) . '/Servers';
		self::$s3_port   = self::free_port();
		self::$dav_port  = self::free_port();
		self::$ftp_port  = self::free_port();
		self::spawn( array( PHP_BINARY, '-S', '127.0.0.1:' . self::$s3_port, $servers . '/s3-mock.php' ), array( 'WPNGM_S3_DATA' => self::$tmp . '/s3', 'WPNGM_S3_FAIL' => self::$tmp . '/s3-fail' ) );
		self::spawn( array( PHP_BINARY, '-S', '127.0.0.1:' . self::$dav_port, $servers . '/webdav-mock.php' ), array( 'WPNGM_DAV_DATA' => self::$tmp . '/dav' ) );
		self::spawn( array( PHP_BINARY, $servers . '/ftp-server.php', (string) self::$ftp_port, self::$tmp . '/ftp' ), array() );
		foreach ( array( self::$s3_port, self::$dav_port, self::$ftp_port ) as $p ) {
			self::wait_port( $p );
		}

		// 12 MiB + 777 bytes of non-repeating data: three 5 MiB chunks, last one short.
		self::$big = self::$tmp . '/local/big.bin';
		$fh        = fopen( self::$big, 'wb' );
		for ( $i = 0; $i < 12 * 32; $i++ ) {
			fwrite( $fh, hash( 'sha512', 'block' . $i, true ) . random_bytes( 32768 - 64 ) );
		}
		fwrite( $fh, random_bytes( 777 ) );
		fclose( $fh );
		self::$small = self::$tmp . '/local/small.bin';
		file_put_contents( self::$small, random_bytes( 3000 ) );
	}

	public static function tearDownAfterClass(): void {
		foreach ( self::$procs as $p ) {
			$st = proc_get_status( $p );
			if ( $st['running'] ) {
				// Windows: kill the process tree (php -S may spawn a worker).
				if ( '\\' === DIRECTORY_SEPARATOR ) {
					exec( 'taskkill /F /T /PID ' . (int) $st['pid'] . ' 2>NUL' );
				} else {
					proc_terminate( $p );
				}
			}
			proc_close( $p );
		}
		self::rm( self::$tmp );
		Http::$transport = null;
	}

	private static function free_port(): int {
		$s = stream_socket_server( 'tcp://127.0.0.1:0' );
		$p = (int) substr( (string) strrchr( (string) stream_socket_get_name( $s, false ), ':' ), 1 );
		fclose( $s );
		return $p;
	}

	/** @param list<string> $cmd @param array<string, string> $env */
	private static function spawn( array $cmd, array $env ): void {
		$null          = '\\' === DIRECTORY_SEPARATOR ? 'NUL' : '/dev/null';
		$p             = proc_open( $cmd, array( 0 => array( 'file', $null, 'r' ), 1 => array( 'file', $null, 'w' ), 2 => array( 'file', $null, 'w' ) ), $pipes, null, $env + getenv() );
		self::$procs[] = $p;
	}

	private static function wait_port( int $port ): void {
		for ( $i = 0; $i < 100; $i++ ) {
			$s = @stream_socket_client( 'tcp://127.0.0.1:' . $port, $e, $m, 0.2 );
			if ( $s ) {
				fclose( $s );
				return;
			}
			usleep( 100000 );
		}
		throw new \RuntimeException( 'Test server did not start on port ' . $port );
	}

	private static function rm( string $p ): void {
		if ( is_dir( $p ) ) {
			foreach ( array_diff( (array) scandir( $p ), array( '.', '..' ) ) as $f ) {
				self::rm( $p . '/' . $f );
			}
			@rmdir( $p );
		} elseif ( file_exists( $p ) ) {
			@unlink( $p );
		}
	}

	private function s3( array $cfg = array(), string $secret = 'mock-secret-key/With+Chars' ): S3Adapter {
		return new S3Adapter( $cfg + array( 'provider' => 'custom', 'endpoint' => 'http://127.0.0.1:' . self::$s3_port, 'bucket' => 'wpngm-test', 'region' => 'us-east-1', 'chunk_mb' => 5, 'root' => 'wpngm-backups' ), array( 'access_key' => 'AKIDTESTMOCK', 'secret_key' => $secret ) );
	}

	private function dav(): WebDavAdapter {
		return new WebDavAdapter( array( 'url' => 'http://127.0.0.1:' . self::$dav_port . '/dav', 'chunk_mb' => 5, 'root' => 'backups/wpngm' ), array( 'user' => 'dav', 'password' => 'dav-pass' ) );
	}

	private function ftp(): FtpAdapter {
		return new FtpAdapter( array( 'host' => '127.0.0.1', 'port' => self::$ftp_port, 'tls' => false, 'chunk_mb' => 5, 'root' => 'wpngm-backups' ), array( 'user' => 'ftp', 'password' => 'ftp-pass' ) );
	}

	/** Upload with the state round-tripped through JSON between steps. */
	private static function upload( StorageAdapter $a, string $local, string $remote ): int {
		$s     = json_decode( (string) json_encode( $a->upload_start( $local, $remote ) ), true );
		$steps = 0;
		while ( empty( $s['done'] ) ) {
			$s = json_decode( (string) json_encode( $a->upload_step( $s ) ), true );
			if ( ++$steps > 100 ) {
				throw new \RuntimeException( 'Upload does not progress.' );
			}
		}
		return $steps;
	}

	private static function download( StorageAdapter $a, string $remote, string $local ): void {
		$s = json_decode( (string) json_encode( $a->download_start( $remote, $local ) ), true );
		for ( $i = 0; empty( $s['done'] ); $i++ ) {
			$s = json_decode( (string) json_encode( $a->download_step( $s ) ), true );
			if ( $i > 100 ) {
				throw new \RuntimeException( 'Download does not progress.' );
			}
		}
	}

	private function roundtrip( StorageAdapter $a, string $tag ): void {
		$prefix = 'site-a/0b6e9b52-1c33-4c5a-9b8e-' . str_pad( $tag, 12, '0' );
		$steps  = self::upload( $a, self::$big, $prefix . '/files.tar.gz.enc' );
		self::upload( $a, self::$small, $prefix . '/manifest.json' );
		self::upload( $a, self::$small, 'site-b/other/notes with space.json' );

		$this->assertSame( filesize( self::$big ), $a->size( $prefix . '/files.tar.gz.enc' ), $tag . ': remote size' );
		$this->assertNull( $a->size( $prefix . '/missing.bin' ), $tag . ': missing file' );

		$list = $a->list( '' );
		usort( $list, static fn( $x, $y ) => strcmp( $x['path'], $y['path'] ) );
		$this->assertSame(
			array(
				array( 'path' => $prefix . '/files.tar.gz.enc', 'size' => filesize( self::$big ) ),
				array( 'path' => $prefix . '/manifest.json', 'size' => 3000 ),
				array( 'path' => 'site-b/other/notes with space.json', 'size' => 3000 ),
			),
			$list,
			$tag . ': listing (no .part leftovers)'
		);
		$sub = $a->list( $prefix );
		$this->assertCount( 2, $sub, $tag . ': prefix listing' );

		$out = self::$tmp . '/local/' . $tag . '-down.bin';
		self::download( $a, $prefix . '/files.tar.gz.enc', $out );
		$this->assertSame( hash_file( 'sha256', self::$big ), hash_file( 'sha256', $out ), $tag . ': downloaded bytes' );

		$a->delete( $prefix . '/files.tar.gz.enc' );
		$a->delete( $prefix . '/files.tar.gz.enc' ); // Idempotent.
		$this->assertNull( $a->size( $prefix . '/files.tar.gz.enc' ) );
		$a->test();
		// 12 MiB in 5 MiB chunks = 3 steps (S3 multipart, FTP STOR+APPE+APPE); WebDAV uploads whole files.
		$this->assertSame( 'dav' === $tag ? 1 : 3, $steps, $tag . ': upload steps' );
	}

	public function test_s3_roundtrip_multipart_paging(): void {
		$a = $this->s3();
		$this->roundtrip( $a, 's3' );
	}

	public function test_webdav_roundtrip(): void {
		$this->roundtrip( $this->dav(), 'dav' );
	}

	public function test_ftp_roundtrip_with_append_resume(): void {
		$this->roundtrip( $this->ftp(), 'ftp' );
	}

	public function test_s3_rejects_wrong_secret_as_permanent_error(): void {
		try {
			$this->s3( array(), 'wrong' )->test();
			$this->fail( 'Expected a signature error.' );
		} catch ( RemoteException $e ) {
			$this->assertStringContainsString( 'HTTP 403', $e->getMessage() );
			$this->assertStringContainsString( 'signature', strtolower( $e->getMessage() ) );
			$this->assertFalse( $e->transient, 'Bad credentials must not be retried forever.' );
			$this->assertStringNotContainsString( 'wrong', $e->getMessage(), 'No secret in errors.' );
		}
	}

	public function test_s3_part_failure_is_transient_and_resumes_from_state(): void {
		$a = $this->s3();
		$s = $a->upload_start( self::$big, 'resume/one.bin' );
		$s = $a->upload_step( $s ); // Part 1 stored.
		file_put_contents( self::$tmp . '/s3-fail', '1' );
		try {
			$a->upload_step( $s );
			$this->fail( 'Expected injected failure.' );
		} catch ( RemoteException $e ) {
			$this->assertTrue( $e->transient );
		}
		$s = json_decode( (string) json_encode( $s ), true ); // From the checkpoint.
		while ( empty( $s['done'] ) ) {
			$s = $a->upload_step( $s );
		}
		$out = self::$tmp . '/local/resume-down.bin';
		self::download( $a, 'resume/one.bin', $out );
		$this->assertSame( hash_file( 'sha256', self::$big ), hash_file( 'sha256', $out ) );
		$a->delete( 'resume/one.bin' );
	}

	public function test_s3_object_lock_blocks_deletion(): void {
		$a = $this->s3( array( 'lock_mode' => 'COMPLIANCE', 'lock_days' => 30 ) );
		$this->assertTrue( $a->capabilities()['immutable'] );
		self::upload( $a, self::$small, 'locked/small.bin' );
		self::upload( $a, self::$big, 'locked/big.bin' ); // Multipart + Content-MD5 per part.
		foreach ( array( 'locked/small.bin', 'locked/big.bin' ) as $k ) {
			try {
				$a->delete( $k );
				$this->fail( 'A locked object was deleted.' );
			} catch ( RemoteException $e ) {
				$this->assertStringContainsString( 'HTTP 403', $e->getMessage() );
			}
			$this->assertNotNull( $a->size( $k ) );
		}
	}

	public function test_s3_virtual_host_style_is_used_for_aws_preset(): void {
		$seen            = array();
		Http::$transport = static function ( array $req ) use ( &$seen ): array {
			$seen[] = $req['url'];
			return array( 'status' => 404, 'headers' => array(), 'body' => '' );
		};
		try {
			( new S3Adapter( array( 'provider' => 'aws', 'region' => 'eu-west-1', 'bucket' => 'my-bucket' ), array( 'access_key' => 'a', 'secret_key' => 'b' ) ) )->size( 'x/y z.bin' );
			( new S3Adapter( array( 'provider' => 'aws', 'region' => 'eu-west-1', 'bucket' => 'my.dotted.bucket' ), array( 'access_key' => 'a', 'secret_key' => 'b' ) ) )->size( 'x' );
			( new S3Adapter( array( 'provider' => 'r2', 'account' => 'abc123', 'bucket' => 'bkt' ), array( 'access_key' => 'a', 'secret_key' => 'b' ) ) )->size( 'x' );
		} finally {
			Http::$transport = null;
		}
		$this->assertSame( 'https://my-bucket.s3.eu-west-1.amazonaws.com/wpngm-backups/x/y%20z.bin', $seen[0] );
		$this->assertSame( 'https://s3.eu-west-1.amazonaws.com/my.dotted.bucket/wpngm-backups/x', $seen[1], 'Dotted buckets use path style (TLS host match).' );
		$this->assertSame( 'https://abc123.r2.cloudflarestorage.com/bkt/wpngm-backups/x', $seen[2] );
	}

	public function test_webdav_refuses_plain_http_to_remote_hosts(): void {
		$this->expectException( RemoteException::class );
		$this->expectExceptionMessage( 'https' );
		( new WebDavAdapter( array( 'url' => 'http://dav.example.com/dav' ), array() ) )->size( 'x' );
	}

	public function test_ftp_wrong_password_fails_cleanly(): void {
		$this->expectException( RemoteException::class );
		$this->expectExceptionMessage( 'login failed' );
		( new FtpAdapter( array( 'host' => '127.0.0.1', 'port' => self::$ftp_port, 'tls' => false ), array( 'user' => 'ftp', 'password' => 'nope' ) ) )->size( 'x' );
	}

	public function test_paths_cannot_escape_the_root(): void {
		foreach ( array( '../x', 'a/../../x', "a\0b", "a\nb", '' ) as $bad ) {
			try {
				$this->s3()->size( $bad );
				$this->fail( 'Accepted ' . json_encode( $bad ) );
			} catch ( RemoteException $e ) {
				$this->assertStringContainsString( 'Invalid remote path', $e->getMessage() );
			}
		}
	}
}
