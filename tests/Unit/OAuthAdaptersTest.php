<?php
/**
 * OAuth providers (Dropbox, Google Drive, OneDrive) against in-memory fakes
 * of their HTTP APIs, through Http::$transport. The fakes enforce the parts
 * of each protocol the adapters depend on: bearer tokens, upload-session
 * offsets/ranges, ranged downloads, pagination and not-found shapes.
 *
 * Not a substitute for a live account test (see PHASE-6-REPORT), but every
 * request the adapters send is checked against the documented protocol.
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Storage\DropboxAdapter;
use WPNextGenMigration\Storage\GoogleDriveAdapter;
use WPNextGenMigration\Storage\Http;
use WPNextGenMigration\Storage\OAuth;
use WPNextGenMigration\Storage\OAuthAdapter;
use WPNextGenMigration\Storage\OneDriveAdapter;
use WPNextGenMigration\Storage\RemoteException;

final class OAuthAdaptersTest extends TestCase {

	private static string $big;
	private static string $small;
	private static string $dir;

	/** @var array<string, string> path => bytes */
	private array $files = array();
	/** @var array<string, mixed> */
	private array $sessions = array();
	private string $token = 'access-1';
	/** @var list<string> */
	private array $log = array();
	private int $seq = 0;
	/** Accept only this many bytes of the next upload chunk (simulated partial commit). */
	private ?int $short_commit = null;

	public static function setUpBeforeClass(): void {
		self::$dir = sys_get_temp_dir() . '/wpngm-oauth-' . bin2hex( random_bytes( 4 ) );
		mkdir( self::$dir );
		self::$big = self::$dir . '/big.bin';
		$fh        = fopen( self::$big, 'wb' );
		for ( $i = 0; $i < 13; $i++ ) {
			fwrite( $fh, random_bytes( 1048576 ) );
		}
		fwrite( $fh, random_bytes( 4321 ) );
		fclose( $fh );
		self::$small = self::$dir . '/small.bin';
		file_put_contents( self::$small, random_bytes( 2048 ) );
	}

	public static function tearDownAfterClass(): void {
		array_map( 'unlink', (array) glob( self::$dir . '/*' ) );
		rmdir( self::$dir );
	}

	protected function tearDown(): void {
		Http::$transport = null;
	}

	private static function body( array $req ): string {
		if ( isset( $req['file'] ) ) {
			$fh = fopen( $req['file'], 'rb' );
			fseek( $fh, (int) $req['offset'] );
			$b = (string) ( $req['length'] > 0 ? fread( $fh, (int) $req['length'] ) : '' );
			fclose( $fh );
			return $b;
		}
		return (string) ( $req['body'] ?? '' );
	}

	private static function res( int $status, $body = '', array $headers = array() ): array {
		return array( 'status' => $status, 'headers' => $headers, 'body' => is_array( $body ) ? (string) json_encode( $body ) : $body );
	}

	private static function range( string $data, array $req ): array {
		if ( preg_match( '/^bytes=(\d+)-(\d+)$/', (string) ( $req['headers']['Range'] ?? '' ), $m ) ) {
			return self::res( 206, substr( $data, (int) $m[1], (int) $m[2] - (int) $m[1] + 1 ) );
		}
		return self::res( 200, $data );
	}

	/** Token endpoint shared by the fakes; refresh rotates the refresh token. */
	private function token_endpoint( array $req ): ?array {
		if ( ! preg_match( '#/(oauth2/token|oauth2/v2\.0/token|token)$#', (string) parse_url( $req['url'], PHP_URL_PATH ) ) ) {
			return null;
		}
		parse_str( (string) $req['body'], $f );
		$this->log[] = 'token:' . $f['grant_type'];
		if ( 'cid' !== ( $f['client_id'] ?? '' ) || 'csecret' !== ( $f['client_secret'] ?? '' ) ) {
			return self::res( 401, array( 'error' => 'invalid_client', 'error_description' => 'Bad client.' ) );
		}
		if ( 'refresh_token' === $f['grant_type'] && 'refresh-1' !== $f['refresh_token'] && 'refresh-2' !== $f['refresh_token'] ) {
			return self::res( 400, array( 'error' => 'invalid_grant' ) );
		}
		$this->token = 'access-' . ( count( $this->log ) + 1 );
		return self::res( 200, array( 'access_token' => $this->token, 'expires_in' => 3600, 'refresh_token' => 'refresh-2' ) );
	}

	private function authed( array $req ): bool {
		return ( $req['headers']['Authorization'] ?? '' ) === 'Bearer ' . $this->token;
	}

	// ---- Dropbox -----------------------------------------------------------

	private function dropbox_fake(): callable {
		return function ( array $req ): array {
			if ( $t = $this->token_endpoint( $req ) ) {
				return $t;
			}
			if ( ! $this->authed( $req ) ) {
				return self::res( 401, array( 'error_summary' => 'expired_access_token/' ) );
			}
			$ep  = (string) preg_replace( '#^https://(api|content)\.dropboxapi\.com/2/#', '', $req['url'] );
			$arg = json_decode( (string) ( $req['headers']['Dropbox-API-Arg'] ?? $req['body'] ?? '{}' ), true ) ?: array();
			$nf  = self::res( 409, array( 'error_summary' => 'path/not_found/..', 'error' => array( '.tag' => 'path' ) ) );
			switch ( $ep ) {
				case 'files/upload':
					$this->files[ $arg['path'] ] = self::body( $req );
					return self::res( 200, array( 'size' => strlen( $this->files[ $arg['path'] ] ) ) );
				case 'files/upload_session/start':
					$id                    = 'sess' . count( $this->sessions );
					$this->sessions[ $id ] = self::body( $req );
					return self::res( 200, array( 'session_id' => $id ) );
				case 'files/upload_session/append_v2':
				case 'files/upload_session/finish':
					$c   = $arg['cursor'];
					$cur = strlen( $this->sessions[ $c['session_id'] ] );
					if ( (int) $c['offset'] !== $cur ) {
						return self::res( 409, array( 'error_summary' => 'incorrect_offset/', 'error' => array( '.tag' => 'incorrect_offset', 'correct_offset' => $cur ) ) );
					}
					$this->sessions[ $c['session_id'] ] .= self::body( $req );
					if ( 'files/upload_session/finish' === $ep ) {
						$this->files[ $arg['commit']['path'] ] = $this->sessions[ $c['session_id'] ];
					}
					return self::res( 200, 'files/upload_session/finish' === $ep ? array( 'size' => 1 ) : 'null' );
				case 'files/download':
					return isset( $this->files[ $arg['path'] ] ) ? self::range( $this->files[ $arg['path'] ], $req ) : $nf;
				case 'files/get_metadata':
					return isset( $this->files[ $arg['path'] ] ) ? self::res( 200, array( '.tag' => 'file', 'size' => strlen( $this->files[ $arg['path'] ] ) ) ) : $nf;
				case 'files/delete_v2':
					if ( ! isset( $this->files[ $arg['path'] ] ) ) {
						return self::res( 409, array( 'error_summary' => 'path_lookup/not_found/' ) );
					}
					unset( $this->files[ $arg['path'] ] );
					return self::res( 200, array( 'metadata' => array() ) );
				case 'files/list_folder':
				case 'files/list_folder/continue':
					$pre  = 'files/list_folder' === $ep ? $arg['path'] : json_decode( base64_decode( $arg['cursor'] ), true )['p'];
					$from = 'files/list_folder' === $ep ? 0 : json_decode( base64_decode( $arg['cursor'] ), true )['o'];
					$all  = array_values( array_filter( array_keys( $this->files ), static fn( $p ) => str_starts_with( $p, $pre . '/' ) ) );
					if ( ! $all && 'files/list_folder' === $ep ) {
						return $nf;
					}
					$page    = array_slice( $all, $from, 2 );
					$entries = array( array( '.tag' => 'folder', 'path_display' => $pre . '/x' ) );
					foreach ( $page as $p ) {
						$entries[] = array( '.tag' => 'file', 'path_display' => $p, 'size' => strlen( $this->files[ $p ] ) );
					}
					return self::res( 200, array( 'entries' => $entries, 'has_more' => $from + 2 < count( $all ), 'cursor' => base64_encode( (string) json_encode( array( 'p' => $pre, 'o' => $from + 2 ) ) ) ) );
				case 'users/get_space_usage':
					return self::res( 200, array( 'used' => 123, 'allocation' => array( '.tag' => 'individual', 'allocated' => 1000 ) ) );
			}
			return self::res( 400, 'unknown endpoint ' . $ep );
		};
	}

	// ---- Google Drive ------------------------------------------------------

	/** @var array<string, array{name: string, parent: string, folder: bool, data: string}> */
	private array $drive = array();

	private function gdrive_fake(): callable {
		return function ( array $req ): array {
			if ( $t = $this->token_endpoint( $req ) ) {
				return $t;
			}
			$url  = $req['url'];
			$path = (string) parse_url( $url, PHP_URL_PATH );
			parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
			if ( str_starts_with( $url, 'https://upload.fake/session/' ) ) {
				// Resumable session URLs carry their own authorization.
				$id  = substr( $path, strlen( '/session/' ) );
				$s   = &$this->sessions[ $id ];
				$len = strlen( $s['data'] );
				if ( ! preg_match( '#^bytes (\d+)-(\d+)/(\d+)$#', (string) ( $req['headers']['Content-Range'] ?? '' ), $m ) || (int) $m[1] !== $len ) {
					return self::res( 400, 'bad range' );
				}
				$chunk = self::body( $req );
				if ( null !== $this->short_commit ) {
					$chunk              = substr( $chunk, 0, $this->short_commit );
					$this->short_commit = null;
				}
				$s['data'] .= $chunk;
				if ( strlen( $s['data'] ) === (int) $m[3] ) {
					$fid                 = 'f' . ( ++$this->seq );
					$this->drive[ $fid ] = array( 'name' => $s['name'], 'parent' => $s['parent'], 'folder' => false, 'data' => $s['data'] );
					return self::res( 200, array( 'id' => $fid ) );
				}
				return self::res( 308, '', array( 'range' => 'bytes=0-' . ( strlen( $s['data'] ) - 1 ) ) );
			}
			if ( ! $this->authed( $req ) ) {
				return self::res( 401, array( 'error' => array( 'message' => 'Invalid Credentials' ) ) );
			}
			if ( '/upload/drive/v3/files' === $path && 'resumable' === ( $q['uploadType'] ?? '' ) ) {
				$meta                 = json_decode( (string) $req['body'], true );
				$id                   = 's' . count( $this->sessions );
				$this->sessions[ $id ] = array( 'name' => $meta['name'], 'parent' => $meta['parents'][0], 'data' => '' );
				return self::res( 200, '', array( 'location' => 'https://upload.fake/session/' . $id ) );
			}
			if ( '/drive/v3/files' === $path && 'GET' === $req['method'] ) {
				preg_match( "/'((?:[^'\\\\]|\\\\.)*)' in parents/", $q['q'], $pm );
				$parent = stripcslashes( $pm[1] );
				$name   = preg_match( "/name = '((?:[^'\\\\]|\\\\.)*)'/", $q['q'], $nm ) ? stripcslashes( $nm[1] ) : null;
				$folder = str_contains( $q['q'], "mimeType = 'application/vnd.google-apps.folder'" ) ? true : ( str_contains( $q['q'], 'mimeType !=' ) ? false : null );
				$hits   = array();
				foreach ( $this->drive as $id => $f ) {
					if ( $f['parent'] === $parent && ( null === $name || $f['name'] === $name ) && ( null === $folder || $f['folder'] === $folder ) ) {
						$hits[] = array( 'id' => $id, 'name' => $f['name'], 'mimeType' => $f['folder'] ? 'application/vnd.google-apps.folder' : 'application/octet-stream' ) + ( $f['folder'] ? array() : array( 'size' => (string) strlen( $f['data'] ) ) );
					}
				}
				$start = (int) ( $q['pageToken'] ?? 0 );
				$page  = array_slice( $hits, $start, 2 );
				return self::res( 200, array( 'files' => $page ) + ( $start + 2 < count( $hits ) ? array( 'nextPageToken' => (string) ( $start + 2 ) ) : array() ) );
			}
			if ( '/drive/v3/files' === $path && 'POST' === $req['method'] ) {
				$meta                = json_decode( (string) $req['body'], true );
				$id                  = 'd' . ( ++$this->seq );
				$this->drive[ $id ]  = array( 'name' => $meta['name'], 'parent' => $meta['parents'][0], 'folder' => true, 'data' => '' );
				return self::res( 200, array( 'id' => $id ) );
			}
			if ( preg_match( '#^/drive/v3/files/([^/]+)$#', $path, $m ) ) {
				$id = rawurldecode( $m[1] );
				if ( ! isset( $this->drive[ $id ] ) ) {
					return self::res( 404, array( 'error' => array( 'message' => 'File not found' ) ) );
				}
				if ( 'DELETE' === $req['method'] ) {
					unset( $this->drive[ $id ] );
					return self::res( 204 );
				}
				return self::range( $this->drive[ $id ]['data'], $req );
			}
			if ( '/drive/v3/about' === $path ) {
				return self::res( 200, array( 'storageQuota' => array( 'usage' => '55', 'limit' => '1000' ) ) );
			}
			return self::res( 400, 'unknown ' . $req['method'] . ' ' . $url );
		};
	}

	// ---- OneDrive ----------------------------------------------------------

	private function onedrive_fake(): callable {
		return function ( array $req ): array {
			if ( $t = $this->token_endpoint( $req ) ) {
				return $t;
			}
			$url = $req['url'];
			if ( str_starts_with( $url, 'https://up.fake/' ) ) {
				$id = substr( $url, strlen( 'https://up.fake/' ) );
				if ( ! isset( $this->sessions[ $id ] ) ) {
					return self::res( 404 );
				}
				if ( 'DELETE' === $req['method'] ) {
					unset( $this->sessions[ $id ] );
					return self::res( 204 );
				}
				if ( isset( $req['headers']['Authorization'] ) ) {
					return self::res( 401, array( 'error' => array( 'message' => 'Upload URLs must not carry the token.' ) ) );
				}
				$s = &$this->sessions[ $id ];
				preg_match( '#^bytes (\d+)-(\d+)/(\d+)$#', (string) $req['headers']['Content-Range'], $m );
				if ( (int) $m[1] !== strlen( $s['data'] ) ) {
					return self::res( 416, array( 'error' => array( 'message' => 'The uploaded fragment overlaps.' ) ) );
				}
				$s['data'] .= self::body( $req );
				if ( strlen( $s['data'] ) === (int) $m[3] ) {
					$this->files[ $s['path'] ] = $s['data'];
					unset( $this->sessions[ $id ] );
					return self::res( 201, array( 'id' => 'x' ) );
				}
				return self::res( 202, array( 'nextExpectedRanges' => array( strlen( $s['data'] ) . '-' ) ) );
			}
			if ( str_starts_with( $url, 'https://dl.fake/' ) ) {
				return self::range( $this->files[ rawurldecode( substr( $url, 16 ) ) ], $req );
			}
			if ( ! $this->authed( $req ) ) {
				return self::res( 401, array( 'error' => array( 'message' => 'InvalidAuthenticationToken' ) ) );
			}
			if ( str_ends_with( $url, '/me/drive?$select=quota' ) ) {
				return self::res( 200, array( 'quota' => array( 'used' => 9, 'total' => 99 ) ) );
			}
			if ( ! preg_match( '#^https://graph\.microsoft\.com/v1\.0/me/drive/special/approot:/(.*?):(/[^?]*)?(\?.*)?$#', $url, $m ) ) {
				return self::res( 400, 'unknown ' . $url );
			}
			$p      = implode( '/', array_map( 'rawurldecode', explode( '/', $m[1] ) ) );
			$suffix = $m[2] ?? '';
			if ( '/createUploadSession' === $suffix ) {
				$id                    = 'u' . count( $this->sessions ) . bin2hex( random_bytes( 2 ) );
				$this->sessions[ $id ] = array( 'path' => $p, 'data' => '' );
				return self::res( 200, array( 'uploadUrl' => 'https://up.fake/' . $id ) );
			}
			if ( '/children' === $suffix ) {
				$kids = array();
				foreach ( array_keys( $this->files ) as $f ) {
					if ( str_starts_with( $f, $p . '/' ) ) {
						$rest = substr( $f, strlen( $p ) + 1 );
						$name = strtok( $rest, '/' );
						$kids[ $name ] = str_contains( $rest, '/' ) ? array( 'name' => $name, 'folder' => array( 'childCount' => 1 ) ) : array( 'name' => $name, 'size' => strlen( $this->files[ $f ] ) );
					}
				}
				if ( ! $kids ) {
					return self::res( 404, array( 'error' => array( 'code' => 'itemNotFound' ) ) );
				}
				$kids = array_values( $kids );
				$skip = preg_match( '/skip=(\d+)/', $m[3] ?? '', $sk ) ? (int) $sk[1] : 0;
				$out  = array( 'value' => array_slice( $kids, $skip, 2 ) );
				if ( $skip + 2 < count( $kids ) ) {
					$out['@odata.nextLink'] = 'https://graph.microsoft.com/v1.0/me/drive/special/approot:/' . $m[1] . ':/children?skip=' . ( $skip + 2 );
				}
				return self::res( 200, $out );
			}
			if ( ! isset( $this->files[ $p ] ) ) {
				return self::res( 404, array( 'error' => array( 'code' => 'itemNotFound' ) ) );
			}
			if ( 'DELETE' === $req['method'] ) {
				unset( $this->files[ $p ] );
				return self::res( 204 );
			}
			return self::res( 200, array( 'size' => strlen( $this->files[ $p ] ), '@microsoft.graph.downloadUrl' => 'https://dl.fake/' . rawurlencode( $p ) ) );
		};
	}

	// ---- shared contract -----------------------------------------------------

	private function adapter( string $class ): OAuthAdapter {
		/** @var OAuthAdapter $a */
		$a = new $class( array( 'client_id' => 'cid', 'chunk_mb' => 5, 'root' => 'wpngm-backups' ), array( 'client_secret' => 'csecret', 'refresh_token' => 'refresh-1', 'access_token' => 'stale', 'expires_at' => '0' ) );
		return $a;
	}

	private function contract( OAuthAdapter $a ): void {
		$saved      = array();
		$a->persist = static function ( array $s ) use ( &$saved ): void {
			$saved = $s;
		};
		$prefix = 'site-a/0b6e9b52-1c33-4c5a-9b8e-000000000001';
		foreach ( array( 'files.tar.gz.enc' => self::$big, 'manifest.json' => self::$small ) as $name => $src ) {
			$s = json_decode( (string) json_encode( $a->upload_start( $src, $prefix . '/' . $name ) ), true );
			for ( $i = 0; empty( $s['done'] ) && $i < 50; $i++ ) {
				$s = json_decode( (string) json_encode( $a->upload_step( $s ) ), true );
			}
			$this->assertTrue( $s['done'] );
		}
		$this->assertSame( 'refresh-2', $saved['refresh_token'] ?? null, 'Refreshed and rotated tokens are persisted.' );
		$this->assertNotSame( 'stale', $saved['access_token'] );

		$this->assertSame( filesize( self::$big ), $a->size( $prefix . '/files.tar.gz.enc' ) );
		$this->assertNull( $a->size( $prefix . '/nope.bin' ) );
		$list = $a->list( '' );
		usort( $list, static fn( $x, $y ) => strcmp( $x['path'], $y['path'] ) );
		$this->assertSame(
			array(
				array( 'path' => $prefix . '/files.tar.gz.enc', 'size' => filesize( self::$big ) ),
				array( 'path' => $prefix . '/manifest.json', 'size' => 2048 ),
			),
			$list
		);
		$this->assertCount( 2, $a->list( $prefix ) );

		$out = self::$dir . '/down.bin';
		$s   = $a->download_start( $prefix . '/files.tar.gz.enc', $out );
		for ( $i = 0; empty( $s['done'] ) && $i < 50; $i++ ) {
			$s = json_decode( (string) json_encode( $a->download_step( $s ) ), true );
		}
		$this->assertSame( hash_file( 'sha256', self::$big ), hash_file( 'sha256', $out ) );

		$a->delete( $prefix . '/files.tar.gz.enc' );
		$a->delete( $prefix . '/files.tar.gz.enc' );
		$this->assertNull( $a->size( $prefix . '/files.tar.gz.enc' ) );
		$a->test();
		$u = $a->usage();
		$this->assertIsInt( $u['used'] );

		// A token revoked mid-run: one refresh, then the call succeeds.
		$this->token = 'rotated-elsewhere';
		$this->assertSame( 2048, $a->size( $prefix . '/manifest.json' ) );
	}

	public function test_dropbox(): void {
		Http::$transport = $this->dropbox_fake();
		$this->contract( $this->adapter( DropboxAdapter::class ) );
	}

	public function test_dropbox_resumes_at_server_offset(): void {
		Http::$transport = $this->dropbox_fake();
		$a               = $this->adapter( DropboxAdapter::class );
		$s               = $a->upload_start( self::$big, 'r/x.bin' );
		$s               = $a->upload_step( $s ); // start: 5 MiB.
		$stale           = $s;
		$s               = $a->upload_step( $s ); // append: 10 MiB at the server.
		// Crash before the checkpoint was saved: we resume from the older state.
		$s = $a->upload_step( $stale );
		$this->assertSame( 10485760, $s['offset'], 'Dropbox reported the correct offset.' );
		while ( empty( $s['done'] ) ) {
			$s = $a->upload_step( $s );
		}
		$this->assertSame( hash_file( 'sha256', self::$big ), hash( 'sha256', $this->files['/wpngm-backups/r/x.bin'] ) );
	}

	public function test_google_drive(): void {
		Http::$transport = $this->gdrive_fake();
		$this->contract( $this->adapter( GoogleDriveAdapter::class ) );
		$folders = array_filter( $this->drive, static fn( $f ) => $f['folder'] );
		$this->assertCount( 3, $folders, 'wpngm-backups/site-a/<uuid> created once each (no duplicates).' );
	}

	public function test_google_drive_resumes_after_partial_commit(): void {
		Http::$transport    = $this->gdrive_fake();
		$a                  = $this->adapter( GoogleDriveAdapter::class );
		$s                  = $a->upload_start( self::$big, 'r/y.bin' );
		$this->short_commit = 1000000; // The server keeps only part of the first chunk.
		$s                  = $a->upload_step( $s );
		$this->assertSame( 1000000, $s['offset'] );
		while ( empty( $s['done'] ) ) {
			$s = $a->upload_step( $s );
		}
		$this->assertSame( filesize( self::$big ), $a->size( 'r/y.bin' ) );
	}

	public function test_google_drive_replaces_an_existing_file(): void {
		Http::$transport = $this->gdrive_fake();
		$a               = $this->adapter( GoogleDriveAdapter::class );
		foreach ( array( self::$small, self::$small ) as $src ) {
			$s = $a->upload_start( $src, 'dup/m.json' );
			while ( empty( $s['done'] ) ) {
				$s = $a->upload_step( $s );
			}
		}
		$this->assertCount( 1, array_filter( $this->drive, static fn( $f ) => 'm.json' === $f['name'] ) );
	}

	public function test_onedrive(): void {
		Http::$transport = $this->onedrive_fake();
		$this->contract( $this->adapter( OneDriveAdapter::class ) );
	}

	public function test_not_connected_is_a_clear_error(): void {
		$a = new DropboxAdapter( array( 'client_id' => 'cid' ), array( 'client_secret' => 'x' ) );
		$this->expectException( RemoteException::class );
		$this->expectExceptionMessage( 'Not connected yet' );
		$a->size( 'x' );
	}

	public function test_revoked_refresh_token_fails_permanently(): void {
		Http::$transport = $this->dropbox_fake();
		$a               = new DropboxAdapter( array( 'client_id' => 'cid' ), array( 'client_secret' => 'csecret', 'refresh_token' => 'revoked' ) );
		try {
			$a->size( 'x' );
			$this->fail( 'Expected failure.' );
		} catch ( RemoteException $e ) {
			$this->assertFalse( $e->transient );
			$this->assertStringContainsString( 'invalid_grant', $e->getMessage() );
			$this->assertStringNotContainsString( 'revoked', $e->getMessage(), 'Tokens never appear in errors.' );
		}
	}

	public function test_authorize_url_uses_pkce_s256_and_least_privilege_scopes(): void {
		foreach ( array( 'gdrive', 'dropbox', 'onedrive' ) as $p ) {
			$r = OAuth::authorize_url( $p, 'cid', 'https://site.test/wp-admin/admin-post.php?action=wpngm_oauth' );
			parse_str( (string) parse_url( $r['url'], PHP_URL_QUERY ), $q );
			$this->assertSame( 'S256', $q['code_challenge_method'] );
			$this->assertSame( rtrim( strtr( base64_encode( hash( 'sha256', $r['verifier'], true ) ), '+/', '-_' ), '=' ), $q['code_challenge'] );
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $r['state'] );
			$this->assertSame( $r['state'], $q['state'] );
			$this->assertGreaterThanOrEqual( 43, strlen( $r['verifier'] ) );
			$this->assertStringStartsWith( 'https://', $r['url'] );
		}
		parse_str( (string) parse_url( OAuth::authorize_url( 'gdrive', 'c', 'r' )['url'], PHP_URL_QUERY ), $g );
		$this->assertSame( 'https://www.googleapis.com/auth/drive.file', $g['scope'], 'Only files the plugin created.' );
		parse_str( (string) parse_url( OAuth::authorize_url( 'onedrive', 'c', 'r' )['url'], PHP_URL_QUERY ), $o );
		$this->assertStringContainsString( 'Files.ReadWrite.AppFolder', $o['scope'] );
		$this->assertStringNotContainsString( 'Files.ReadWrite.All', $o['scope'] );
	}

	public function test_code_exchange_sends_verifier(): void {
		$sent            = null;
		Http::$transport = static function ( array $req ) use ( &$sent ): array {
			parse_str( (string) $req['body'], $sent );
			return self::res( 200, array( 'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 100 ) );
		};
		$t = OAuth::token( 'dropbox', 'cid', 'sec', array( 'grant_type' => 'authorization_code', 'code' => 'C', 'redirect_uri' => 'R', 'code_verifier' => 'V' ) );
		$this->assertSame( 'V', $sent['code_verifier'] );
		$this->assertSame( 'authorization_code', $sent['grant_type'] );
		$this->assertSame( 'r', $t['refresh_token'] );
		$this->assertLessThanOrEqual( time() + 100, $t['expires_at'] );
	}
}
