<?php
/**
 * End-to-end backup engine tests against a real WordPress + MariaDB.
 *
 * Jobs run through the real JobRunner with a tiny time budget so every phase
 * is forced through many yield/resume cycles. Backups are then proven usable
 * by independent means: the SQL dump is replayed into a second database and
 * compared table by table, and every archived file is hashed against its source.
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WP_REST_Request;
use WPNextGenMigration\Archive\PartReader;
use WPNextGenMigration\Archive\TarReader;
use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\Manifest;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Security\ValidationException;

final class BackupEngineTest extends IntegrationTestCase {

	private const BUDGET = 0.05;

	/** @var array<string, string> archive name => absolute source path */
	private static array $fixture_files = array();

	public static function setUpBeforeClass(): void {
		global $wpdb;
		// Tables with awkward shapes and values: no primary key, composite key, blobs.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}fixture_nopk, {$wpdb->prefix}fixture_composite, {$wpdb->prefix}fixture_many" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}fixture_nopk ( label varchar(50) NULL, data longblob NULL, txt longtext NULL ) DEFAULT CHARSET=utf8mb4" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}fixture_composite ( a varchar(20) NOT NULL, b int NOT NULL, v text, PRIMARY KEY (a, b) ) DEFAULT CHARSET=utf8mb4" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}fixture_many ( id bigint unsigned NOT NULL AUTO_INCREMENT, v varchar(64) NOT NULL, PRIMARY KEY (id) ) DEFAULT CHARSET=utf8mb4" );

		$all_bytes = '';
		for ( $i = 0; $i < 256; $i++ ) {
			$all_bytes .= chr( $i );
		}
		$wpdb->insert( "{$wpdb->prefix}fixture_nopk", array( 'label' => 'bytes', 'data' => $all_bytes, 'txt' => "quote ' dq \" bs \\ nl \n cr \r nul \0 ctrlz \x1a emoji 😀" ) );
		$wpdb->insert( "{$wpdb->prefix}fixture_nopk", array( 'label' => 'big', 'data' => random_bytes( 300000 ), 'txt' => str_repeat( "line\n", 400000 ) ) );
		$wpdb->query( "INSERT INTO {$wpdb->prefix}fixture_nopk (label, data, txt) VALUES (NULL, NULL, NULL), ('', '', '')" );
		$wpdb->insert( "{$wpdb->prefix}fixture_composite", array( 'a' => 'x', 'b' => 1, 'v' => serialize( array( 'url' => 'http://localhost/a', 'n' => 1 ) ) ) );
		$wpdb->insert( "{$wpdb->prefix}fixture_composite", array( 'a' => 'x', 'b' => 2, 'v' => '' ) );
		$wpdb->insert( "{$wpdb->prefix}fixture_composite", array( 'a' => 'y', 'b' => 1, 'v' => null ) );
		for ( $chunk = 0; $chunk < 6; $chunk++ ) {
			$values = array();
			for ( $i = 0; $i < 2000; $i++ ) {
				$values[] = "('" . md5( $chunk . ':' . $i ) . "')";
			}
			$wpdb->query( "INSERT INTO {$wpdb->prefix}fixture_many (v) VALUES " . implode( ',', $values ) );
		}
		update_option( 'wpngm_should_not_be_exported', 'secret-value' );

		// Files with awkward names and sizes.
		$up    = wp_get_upload_dir()['basedir'];
		$files = array(
			'uploads/2024/11/large.bin'                                      => random_bytes( 3 * 1048576 + 17 ),
			'uploads/2024/11/empty.txt'                                      => '',
			'uploads/ünïcödé/фото.txt'                                       => 'unicode name',
			'uploads/' . str_repeat( 'a-very-long-folder-name/', 6 ) . 'deep.txt' => 'deep',
		);
		foreach ( $files as $name => $content ) {
			$abs = $up . substr( $name, strlen( 'uploads' ) );
			wp_mkdir_p( dirname( $abs ) );
			file_put_contents( $abs, $content );
			self::$fixture_files[ $name ] = $abs;
		}
		wp_mkdir_p( $up . '/skip-me' );
		file_put_contents( $up . '/skip-me/x.txt', 'excluded per backup' );
		wp_mkdir_p( WP_CONTENT_DIR . '/cache' );
		file_put_contents( WP_CONTENT_DIR . '/cache/page.html', 'excluded by default' );
		file_put_contents( WP_CONTENT_DIR . '/custom-file.txt', 'other wp-content file' );
		self::$fixture_files['wp-content/custom-file.txt'] = WP_CONTENT_DIR . '/custom-file.txt';
	}

	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( 'backups' ) ); // phpcs:ignore
		BackupHandler::delete_tree( Paths::dir( 'backups' ) );
		BackupHandler::delete_tree( Paths::dir( 'tmp' ) );
		Paths::ensure();
		$this->c->get( 'settings' )->update( array( 'loopback_enabled' => false ) );
		wp_set_current_user( $this->admin_id() );
	}

	// --- helpers -----------------------------------------------------------

	private function run_job( int $job_id, int $max_runs = 20000 ): Job {
		$runner = $this->c->get( 'runner' );
		for ( $i = 0; $i < $max_runs; $i++ ) {
			$job = $this->c->get( 'jobs' )->find( $job_id );
			if ( $job->is_terminal() ) {
				return $job;
			}
			$runner->run( self::BUDGET );
		}
		self::fail( 'Job did not finish.' );
	}

	/** @return array{0: array<string, mixed>, 1: Job} */
	private function backup( array $request ): array {
		$res = $this->c->get( 'backup_service' )->request( $request, $this->admin_id() );
		$job = $this->run_job( $res['job_id'] );
		return array( (array) $this->c->get( 'backups' )->find( (int) $res['backup']['id'] ), $job );
	}

	private function manifest( array $row ): array {
		return Manifest::read( BackupHandler::backup_dir( $row['uuid'] ), $this->c->get( 'signer' ) );
	}

	/** Decode a whole part through PartReader into $sink. */
	private function decode( array $row, string $role, callable $sink ): void {
		$m = $this->manifest( $row );
		foreach ( $m['parts'] as $name => $p ) {
			if ( $p['role'] !== $role ) {
				continue;
			}
			$d = array(
				'file'      => BackupHandler::backup_dir( $row['uuid'] ) . '/' . $name,
				'segments'  => $p['segments'],
				'encrypted' => $p['encrypted'],
			);
			foreach ( array_keys( $p['segments'] ) as $i ) {
				PartReader::decode_segment( $d, $i, $this->c->get( 'keyring' ), $sink, Manifest::part_aad( $row['uuid'], $name ) );
			}
			return;
		}
		self::fail( "No $role part." );
	}

	/** @return array<string, array{size: int, sha256: string}> */
	private function archived_files( array $row ): array {
		$out            = array();
		$reader         = new TarReader();
		$reader->on_end = static function ( array $e ) use ( &$out ): void {
			$out[ $e['name'] ] = array( 'size' => $e['size'], 'sha256' => $e['sha256'] );
		};
		$this->decode( $row, 'files', array( $reader, 'feed' ) );
		self::assertTrue( $reader->finished(), 'Tar stream must end with the end-of-archive marker.' );
		return $out;
	}

	private function restore_db(): \mysqli {
		$db = new \mysqli( '127.0.0.1', DB_USER, DB_PASSWORD, 'wpngm_restore_check', (int) ( explode( ':', DB_HOST )[1] ?? 3306 ) );
		$db->set_charset( 'utf8mb4' );
		$res = $db->query( 'SHOW TABLES' );
		while ( $r = $res->fetch_row() ) {
			$db->query( 'DROP TABLE `' . $r[0] . '`' );
		}
		return $db;
	}

	// --- tests -------------------------------------------------------------

	public function test_full_encrypted_backup_is_verified_and_round_trips(): void {
		global $wpdb;
		list( $row, $job ) = $this->backup( array( 'type' => 'full', 'encrypt' => true, 'label' => 'it full', 'exclusions' => array( 'uploads/skip-me/' ) ) );

		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		self::assertSame( BackupRepository::COMPLETED, $row['status'] );
		self::assertTrue( $row['verified'] );
		self::assertTrue( $row['encrypted'] );
		self::assertStringStartsWith( 'Backup completed and verified', $job->message );
		self::assertGreaterThan( 4, count( $job->checkpoint['parts']['database']['segments'] ), 'The tiny budget must force many resume cycles.' );

		$m = $this->manifest( $row );
		self::assertSame( Manifest::FORMAT_VERSION, $row['format_version'] );
		foreach ( $m['parts'] as $name => $p ) {
			self::assertStringEndsWith( '.enc', $name );
			self::assertSame( hash_file( 'sha256', BackupHandler::backup_dir( $row['uuid'] ) . '/' . $name ), $p['sha256'] );
			self::assertGreaterThan( 1, count( $p['segments'] ), "$name should span several requests" );
		}
		// Encrypted parts must not contain recognisable plaintext.
		$db_part = file_get_contents( BackupHandler::backup_dir( $row['uuid'] ) . '/database.sql.gz.enc' );
		self::assertStringNotContainsString( 'CREATE TABLE', (string) $db_part );

		// ---- files: every archived file matches its source; exclusions honoured.
		$files = $this->archived_files( $row );
		foreach ( self::$fixture_files as $name => $abs ) {
			self::assertArrayHasKey( $name, $files, $name );
			self::assertSame( hash_file( 'sha256', $abs ), $files[ $name ]['sha256'], $name );
		}
		self::assertArrayHasKey( 'themes/twentytwentyfive/style.css', $files );
		foreach ( array_keys( $files ) as $name ) {
			self::assertStringNotContainsString( 'skip-me', $name );
			self::assertStringNotContainsString( 'wpngm-storage', $name );
			self::assertStringNotContainsString( 'wpngm-keys', $name );
			self::assertStringNotContainsString( 'wp-config.php', $name );
			self::assertFalse( str_starts_with( $name, 'wp-content/cache/' ), $name );
			self::assertFalse( str_starts_with( $name, 'wp-content/plugins/' ), 'plugins must not be duplicated under wp-content/: ' . $name );
		}
		self::assertSame( $row['file_count'], count( $files ) );
		// The plugin itself is junctioned into plugins/: recorded as skipped, not followed.
		$skipped = array_column( $row['warnings']['skipped'] ?? array(), 'path' );
		self::assertContains( 'plugins/wp-nextgen-migration', $skipped );

		// ---- database: replay the dump into a second database and compare.
		$db     = $this->restore_db();
		$buffer = '';
		$errors = array();
		$this->decode(
			$row,
			'database',
			static function ( string $chunk ) use ( &$buffer, $db, &$errors ): void {
				$buffer .= $chunk;
				while ( false !== ( $nl = strpos( $buffer, "\n" ) ) ) {
					$line   = substr( $buffer, 0, $nl );
					$buffer = substr( $buffer, $nl + 1 );
					if ( '' !== $line && ! str_starts_with( $line, '--' ) && ! $db->query( $line ) ) {
						$errors[] = $db->error . ' :: ' . substr( $line, 0, 120 );
					}
				}
			}
		);
		self::assertSame( '', $buffer );
		self::assertSame( array(), $errors );

		foreach ( $m['database']['tables'] as $table ) {
			if ( $table === $wpdb->options ) {
				continue; // Compared separately (plugin options are intentionally excluded).
			}
			$src = $wpdb->get_row( "CHECKSUM TABLE `$table`", ARRAY_N );
			$dst = $db->query( "CHECKSUM TABLE `$table`" )->fetch_row();
			self::assertSame( (string) $src[1], (string) $dst[1], "Checksum of $table" );
		}
		self::assertSame( 12000, (int) $db->query( "SELECT COUNT(*) FROM `{$wpdb->prefix}fixture_many`" )->fetch_row()[0] );
		self::assertNull( $db->query( "SELECT 1 FROM `{$wpdb->options}` WHERE option_name LIKE 'wpngm\\_%'" )->fetch_row() );
		self::assertSame( 'http://localhost', $db->query( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = 'siteurl'" )->fetch_row()[0] );
		self::assertNotContains( Schema::table( 'jobs' ), $m['database']['tables'] );
		$db->close();

		self::assertNull( $this->c->get( 'locks' )->holder( BackupHandler::LOCK ), 'Lock released after completion.' );
		self::assertDirectoryDoesNotExist( Paths::dir( 'tmp' ) . '/backup-' . $row['uuid'] );
	}

	public function test_unencrypted_database_only_backup(): void {
		list( $row, $job ) = $this->backup( array( 'type' => 'database', 'encrypt' => false ) );
		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		self::assertTrue( $row['verified'] );
		self::assertSame( array( 'database' ), $row['components'] );
		$m = $this->manifest( $row );
		self::assertSame( array( 'database.sql.gz' ), array_keys( $m['parts'] ) );
		self::assertNull( $m['files'] );
		// Plain parts are ordinary multi-member gzip.
		$sql = gzdecode( (string) file_get_contents( BackupHandler::backup_dir( $row['uuid'] ) . '/database.sql.gz' ) );
		self::assertStringStartsWith( '-- WPMAI-SQL 1', (string) $sql );
	}

	public function test_crash_debris_is_rolled_back_without_nonce_reuse(): void {
		$res    = $this->c->get( 'backup_service' )->request( array( 'type' => 'custom', 'components' => array( 'uploads' ), 'encrypt' => true ), $this->admin_id() );
		$runner = $this->c->get( 'runner' );
		$job    = null;
		for ( $i = 0; $i < 500; $i++ ) {
			$runner->run( self::BUDGET );
			$job = $this->c->get( 'jobs' )->find( $res['job_id'] );
			if ( 'files' === ( $job->checkpoint['phase'] ?? '' ) && ( $job->checkpoint['files']['count'] ?? 0 ) > 0 ) {
				break;
			}
		}
		self::assertSame( 'files', $job->checkpoint['phase'] );
		// A worker died after writing encrypted records it never checkpointed.
		$part = $job->checkpoint['parts']['files'];
		file_put_contents( $part['file'], random_bytes( 50000 ), FILE_APPEND );
		$before = (int) $part['enc']['counter'];

		$job = $this->run_job( $res['job_id'] );
		$row = (array) $this->c->get( 'backups' )->find( (int) $res['backup']['id'] );
		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		self::assertTrue( $row['verified'] );

		$segments = $this->manifest( $row )['parts']['files.tar.gz.enc']['segments'];
		$next     = null;
		foreach ( $segments as $s ) {
			if ( $s[1] >= $before ) {
				$next = $s[1];
				break;
			}
		}
		self::assertNotNull( $next );
		self::assertGreaterThan( $before + 50000 / 21, $next, 'Counters used by the lost attempt must never be reused.' );
		self::assertArrayHasKey( 'uploads/2024/11/large.bin', $this->archived_files( $row ) );
	}

	public function test_reverification_detects_tampering_and_keeps_the_files(): void {
		list( $row ) = $this->backup( array( 'type' => 'custom', 'components' => array( 'uploads' ), 'encrypt' => false ) );
		self::assertTrue( $row['verified'] );
		$service = $this->c->get( 'backup_service' );

		// Clean re-verification passes.
		$job = $this->run_job( $service->request_verify( $row['uuid'], $this->admin_id() ) );
		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );

		// Flip one byte in the middle of the file archive.
		$path = BackupHandler::backup_dir( $row['uuid'] ) . '/files.tar.gz';
		$fh   = fopen( $path, 'r+b' );
		fseek( $fh, (int) ( filesize( $path ) / 2 ) );
		$b = fread( $fh, 1 );
		fseek( $fh, -1, SEEK_CUR );
		fwrite( $fh, chr( ord( $b ) ^ 0x55 ) );
		fclose( $fh );

		$job   = $this->run_job( $service->request_verify( $row['uuid'], $this->admin_id() ) );
		$fresh = (array) $this->c->get( 'backups' )->find( (int) $row['id'] );
		self::assertSame( Job::FAILED, $job->status );
		self::assertStringContainsString( 'Checksum mismatch', (string) $job->error );
		self::assertFalse( $fresh['verified'] );
		self::assertSame( BackupRepository::COMPLETED, $fresh['status'] );
		self::assertFileExists( $path, 'A failed verification must never delete the backup.' );
		self::assertNull( $this->c->get( 'locks' )->holder( BackupHandler::LOCK ) );
	}

	public function test_manifest_tampering_breaks_the_signature(): void {
		list( $row ) = $this->backup( array( 'type' => 'database', 'encrypt' => false ) );
		$file = BackupHandler::backup_dir( $row['uuid'] ) . '/' . Manifest::FILE;
		file_put_contents( $file, str_replace( '"label": ""', '"label": "forged"', (string) file_get_contents( $file ) ) );

		$job = $this->run_job( $this->c->get( 'backup_service' )->request_verify( $row['uuid'], $this->admin_id() ) );
		self::assertSame( Job::FAILED, $job->status );
		self::assertStringContainsString( 'signature is invalid', (string) $job->error );
	}

	public function test_cancel_removes_partial_output_and_releases_the_lock(): void {
		$res    = $this->c->get( 'backup_service' )->request( array( 'type' => 'full', 'encrypt' => true ), $this->admin_id() );
		$runner = $this->c->get( 'runner' );
		for ( $i = 0; $i < 5; $i++ ) {
			$runner->run( self::BUDGET );
		}
		$row = (array) $this->c->get( 'backups' )->find( (int) $res['backup']['id'] );
		self::assertDirectoryExists( BackupHandler::backup_dir( $row['uuid'] ) );

		self::assertTrue( $this->c->get( 'jobs' )->request_cancel( $res['job_id'] ) );
		$job = $this->run_job( $res['job_id'] );
		$row = (array) $this->c->get( 'backups' )->find( (int) $res['backup']['id'] );

		self::assertSame( Job::CANCELLED, $job->status );
		self::assertSame( BackupRepository::CANCELLED, $row['status'] );
		self::assertFalse( $row['verified'] );
		self::assertDirectoryDoesNotExist( BackupHandler::backup_dir( $row['uuid'] ) );
		self::assertNull( $this->c->get( 'locks' )->holder( BackupHandler::LOCK ) );
	}

	public function test_delete_safety_rules(): void {
		$service      = $this->c->get( 'backup_service' );
		list( $only ) = $this->backup( array( 'type' => 'database', 'encrypt' => false ) );

		$service->set_protected( $only['uuid'], true );
		try {
			$service->delete( $only['uuid'], true );
			self::fail( 'Protected backup was deleted.' );
		} catch ( BackupException $e ) {
			self::assertSame( 403, $e->status() );
		}
		$service->set_protected( $only['uuid'], false );

		try {
			$service->delete( $only['uuid'] );
			self::fail( 'The only verified backup was deleted without confirmation.' );
		} catch ( BackupException $e ) {
			self::assertSame( 'last_verified', $e->reason );
		}

		list( $second ) = $this->backup( array( 'type' => 'database', 'encrypt' => false ) );
		$service->delete( $only['uuid'] ); // Another verified backup exists now.
		self::assertNull( $this->c->get( 'backups' )->find_by_uuid( $only['uuid'] ) );
		self::assertDirectoryDoesNotExist( BackupHandler::backup_dir( $only['uuid'] ) );

		$service->delete( $second['uuid'], true );
		self::assertSame( 0, $this->c->get( 'backups' )->count_verified() );
	}

	public function test_request_validation(): void {
		$service = $this->c->get( 'backup_service' );
		try {
			$service->request( array( 'type' => 'custom', 'components' => array( 'config' ), 'encrypt' => false ), 1 );
			self::fail( 'wp-config.php accepted in an unencrypted backup.' );
		} catch ( ValidationException $e ) {
			self::assertArrayHasKey( 'components', $e->errors() );
		}
		foreach ( array( array( 'type' => 'everything' ), array( 'components' => array( '../etc' ) ), array( 'unknown' => 1 ), array( 'type' => 'custom', 'components' => array() ) ) as $bad ) {
			try {
				$service->request( $bad, 1 );
				self::fail( 'Accepted invalid request ' . wp_json_encode( $bad ) );
			} catch ( ValidationException $e ) {
				self::assertNotEmpty( $e->errors() );
			}
		}
		self::assertSame( 0, (int) $this->c->get( 'backups' )->list()['total'] );
	}

	public function test_encrypted_config_backup_includes_wp_config_only_encrypted(): void {
		list( $row, $job ) = $this->backup( array( 'type' => 'custom', 'components' => array( 'config' ), 'encrypt' => true ) );
		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		$files = $this->archived_files( $row );
		self::assertSame( array( 'config/wp-config.php' ), array_keys( $files ) );
		self::assertSame( hash_file( 'sha256', ABSPATH . 'wp-config.php' ), $files['config/wp-config.php']['sha256'] );
		self::assertStringNotContainsString( DB_PASSWORD, (string) file_get_contents( BackupHandler::backup_dir( $row['uuid'] ) . '/files.tar.gz.enc' ) );
	}

	public function test_rest_endpoints_enforce_permissions_and_state(): void {
		wp_set_current_user( $this->user_with_role( 'editor' ) );
		$res = rest_do_request( new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/backups' ) );
		self::assertSame( 403, $res->get_status() );
		wp_set_current_user( 0 );
		self::assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/backups' ) )->get_status() );

		wp_set_current_user( $this->admin_id() );
		$req = new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/backups' );
		$req->set_header( 'Content-Type', 'application/json' );
		$req->set_body( (string) wp_json_encode( array( 'type' => 'custom', 'components' => array( 'config' ), 'encrypt' => false ) ) );
		$res = rest_do_request( $req );
		self::assertSame( 400, $res->get_status() );
		self::assertStringContainsString( 'encrypted', $res->get_data()['message'] );

		$req->set_body( (string) wp_json_encode( array( 'type' => 'database', 'encrypt' => false, 'label' => '<b>x</b>' ) ) );
		$res = rest_do_request( $req );
		self::assertSame( 202, $res->get_status() );
		$data = $res->get_data();
		self::assertSame( 'x', $data['backup']['label'], 'Labels are sanitized.' );
		self::assertArrayNotHasKey( 'archive_path', $data['backup'], 'Server paths are not exposed.' );

		self::assertSame( 409, rest_do_request( $req )->get_status(), 'Only one backup at a time.' );
		$this->run_job( $data['job_id'] );

		$uuid = $data['backup']['uuid'];
		$get  = rest_do_request( new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/backups/' . $uuid ) );
		self::assertSame( 200, $get->get_status() );
		self::assertTrue( $get->get_data()['verified'] );
		self::assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/backups/00000000-0000-4000-8000-000000000000' ) )->get_status() );
		self::assertSame( 1, (int) rest_do_request( new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/backups' ) )->get_headers()['X-WP-Total'] );

		// Editors granted only the backup capability cannot delete recovery points.
		$editor = get_user_by( 'id', $this->user_with_role( 'editor' ) );
		$editor->add_cap( 'wpngm_backup' );
		wp_set_current_user( $editor->ID );
		self::assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/backups' ) )->get_status() );
		self::assertSame( 403, rest_do_request( new WP_REST_Request( 'DELETE', '/wp-nextgen-migration/v1/backups/' . $uuid ) )->get_status() );
		$editor->remove_cap( 'wpngm_backup' );

		wp_set_current_user( $this->admin_id() );
		$del = rest_do_request( new WP_REST_Request( 'DELETE', '/wp-nextgen-migration/v1/backups/' . $uuid ) );
		self::assertSame( 409, $del->get_status() );
		self::assertSame( 'wpngm_backup_last_verified', $del->get_data()['code'] );
		$del = new WP_REST_Request( 'DELETE', '/wp-nextgen-migration/v1/backups/' . $uuid );
		$del->set_query_params( array( 'confirm_last' => '1' ) );
		self::assertSame( 200, rest_do_request( $del )->get_status() );
	}

	public function test_backups_page_renders_history_with_escaping(): void {
		$this->backup( array( 'type' => 'database', 'encrypt' => false, 'label' => 'Tom & "Jerry"' ) );
		$_GET['page'] = 'wp-nextgen-migration-backups';
		set_current_screen( 'toplevel_page_wp-nextgen-migration' );
		ob_start();
		( new \WPNextGenMigration\Admin\Admin( $this->c ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['page'] );
		self::assertStringContainsString( 'Tom &amp; &quot;Jerry&quot;', $html );
		self::assertStringContainsString( 'Verified', $html );
		self::assertStringContainsString( 'data-wpngm-action="create-backup"', $html );
		self::assertStringContainsString( 'action=wpngm_download_backup', $html );
		self::assertStringNotContainsString( 'Notice:', $html );
		self::assertStringNotContainsString( 'Warning:', $html );
	}
}
