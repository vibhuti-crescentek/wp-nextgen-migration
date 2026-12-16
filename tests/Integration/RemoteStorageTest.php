<?php
/**
 * Remote storage end to end inside WordPress: destinations and secrets,
 * upload jobs, auto-sync, remote listing, deletion guards (in-flight upload,
 * immutability lock), remote retention, cloud restore (download → unlock →
 * full verification → byte-identical backup), failure alerts, health, OAuth
 * state binding and REST permissions.
 *
 * Uses the "Folder on this server" destination (a real adapter on a temp
 * directory) and an S3 mock server for one cloud round trip.
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Import\ImportRepository;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Security\ValidationException;
use WPNextGenMigration\Storage\DestinationRepository;
use WPNextGenMigration\Storage\Http;
use WPNextGenMigration\Storage\LocalAdapter;
use WPNextGenMigration\Storage\RemoteException;
use WPNextGenMigration\Storage\StorageService;

final class RemoteStorageTest extends IntegrationTestCase {

	private const BUDGET = 0.05;
	private string $remote_dir;

	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		foreach ( array( 'backups', 'destinations', 'backup_copies', 'imports' ) as $t ) {
			$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( $t ) ); // phpcs:ignore
		}
		BackupHandler::delete_tree( Paths::dir( 'backups' ) );
		Paths::ensure();
		$this->c->get( 'settings' )->update( array( 'loopback_enabled' => false ) );
		wp_set_current_user( $this->admin_id() );
		$this->remote_dir = str_replace( '\\', '/', sys_get_temp_dir() ) . '/wpngm-remote-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->remote_dir );
		StorageService::$fake = array();
		Http::$transport      = null;
	}

	protected function tearDown(): void {
		BackupHandler::delete_tree( $this->remote_dir );
		StorageService::$fake = array();
		Http::$transport      = null;
		foreach ( $this->c->get( 'vault' )->names() as $n ) {
			if ( str_starts_with( $n, 'dest.' ) ) {
				$this->c->get( 'vault' )->delete( $n );
			}
		}
	}

	private function run_job( int $job_id ): Job {
		$runner = $this->c->get( 'runner' );
		for ( $i = 0; $i < 20000; $i++ ) {
			$job = $this->c->get( 'jobs' )->find( $job_id );
			if ( $job->is_terminal() ) {
				return $job;
			}
			$runner->run( self::BUDGET );
		}
		self::fail( 'Job did not finish.' );
	}

	private function backup(): array {
		$res = $this->c->get( 'backup_service' )->request( array( 'type' => 'database', 'encrypt' => true ), $this->admin_id() );
		$job = $this->run_job( $res['job_id'] );
		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		return (array) $this->c->get( 'backups' )->find( (int) $res['backup']['id'] );
	}

	private function local_dest( array $extra = array() ): array {
		return $this->c->get( 'storage' )->save( null, $extra + array( 'type' => 'local', 'name' => 'Backup disk', 'auto_sync' => false, 'config' => array( 'path' => $this->remote_dir, 'chunk_mb' => 5 ) ) );
	}

	private function copy_job( array $copy ): Job {
		return $this->run_job( (int) $copy['job_id'] );
	}

	/** @return array<string, string> name => sha256 */
	private static function hashes( string $dir ): array {
		$out = array();
		foreach ( (array) glob( $dir . '/*' ) as $f ) {
			if ( ! preg_match( \WPNextGenMigration\Import\ImportHandler::PART_RE, basename( (string) $f ) ) ) {
				continue; // Web-server protection files are not part of the package.
			}
			$out[ basename( (string) $f ) ] = (string) hash_file( 'sha256', (string) $f );
		}
		ksort( $out );
		return $out;
	}

	public function test_schema_v5_tables_exist(): void {
		\WPNextGenMigration\Database\Migrator::assert_tables_exist();
		$this->assertSame( 5, \WPNextGenMigration\Database\Migrator::current() );
	}

	public function test_destination_validation_and_secret_handling(): void {
		$s = $this->c->get( 'storage' );
		try {
			$s->save( null, array( 'type' => 's3', 'name' => '', 'config' => array( 'bucket' => '', 'lock_mode' => 'COMPLIANCE' ) ) );
			$this->fail( 'Expected validation errors.' );
		} catch ( ValidationException $e ) {
			$this->assertEqualsCanonicalizing( array( 'name', 'config.bucket', 'config.lock_days', 'secrets.access_key', 'secrets.secret_key' ), array_keys( $e->errors() ) );
		}
		try {
			$s->save( null, array( 'type' => 'local', 'name' => 'x', 'config' => array( 'path' => '/tmp', 'root' => '../escape' ) ) );
			$this->fail( 'Expected a root validation error.' );
		} catch ( ValidationException $e ) {
			$this->assertArrayHasKey( 'config.root', $e->errors() );
		}
		try {
			$s->save( null, array( 'type' => 'nope', 'name' => 'x' ) );
			$this->fail();
		} catch ( ValidationException $e ) {
			$this->assertArrayHasKey( 'type', $e->errors() );
		}

		$d = $s->save( null, array( 'type' => 's3', 'name' => 'S3', 'config' => array( 'provider' => 'aws', 'bucket' => 'my-bucket', 'region' => 'eu-west-1' ), 'secrets' => array( 'access_key' => 'AKIAEXAMPLE', 'secret_key' => 'super-secret-value-123' ) ) );
		$this->assertSame( array( 'access_key' => true, 'secret_key' => true ), $d['secrets_set'] );
		$this->assertStringNotContainsString( 'super-secret-value-123', (string) wp_json_encode( $d ) );
		$this->assertStringNotContainsString( 'super-secret-value-123', (string) wp_json_encode( get_site_option( 'wpngm_credentials' ) ), 'Vault stores ciphertext only.' );
		global $wpdb;
		$this->assertStringNotContainsString( 'super-secret-value-123', (string) $wpdb->get_var( 'SELECT config FROM ' . Schema::table( 'destinations' ) ) ); // phpcs:ignore

		// Blank secrets on update keep the stored values.
		$d2 = $s->save( (int) $d['id'], array( 'name' => 'S3 renamed', 'config' => array( 'bucket' => 'my-bucket' ), 'secrets' => array( 'secret_key' => '' ) ) );
		$this->assertSame( 'S3 renamed', $d2['name'] );
		$this->assertSame( 's3', $d2['type'], 'Type cannot change.' );
		$this->assertTrue( $d2['secrets_set']['secret_key'] );

		$s->delete( (int) $d['id'] );
		$this->assertFalse( $this->c->get( 'vault' )->has( 'dest.' . $d['id'] ), 'Secrets are removed with the destination.' );
	}

	public function test_local_destination_cannot_be_inside_plugin_storage(): void {
		$d = $this->c->get( 'storage' )->save( null, array( 'type' => 'local', 'name' => 'bad', 'config' => array( 'path' => Paths::dir( 'backups' ) ) ) );
		$r = $this->c->get( 'storage' )->test( (int) $d['id'] );
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( 'outside', $r['message'] );
		$this->assertSame( 'error', $r['destination']['last_status'] );
	}

	public function test_upload_list_cloud_restore_round_trip(): void {
		$s      = $this->c->get( 'storage' );
		$d      = $this->local_dest();
		$test   = $s->test( (int) $d['id'] );
		$this->assertTrue( $test['ok'], $test['message'] );
		$this->assertNotNull( $test['destination']['usage_total'] );

		$b      = $this->backup();
		$before = self::hashes( BackupHandler::backup_dir( $b['uuid'] ) );
		$copy   = $s->queue_upload( $b['uuid'], (int) $d['id'], $this->admin_id() );
		$this->assertSame( DestinationRepository::COPY_QUEUED, $copy['status'] );

		// A running upload blocks deleting the local backup.
		try {
			$this->c->get( 'backup_service' )->delete( $b['uuid'], true );
			$this->fail( 'Deleted a backup with an upload in flight.' );
		} catch ( BackupException $e ) {
			$this->assertSame( 409, $e->status() );
		}
		try {
			$s->queue_upload( $b['uuid'], (int) $d['id'], $this->admin_id() );
			$this->fail( 'Queued a duplicate upload.' );
		} catch ( BackupException $e ) {
			$this->assertSame( 409, $e->status() );
		}

		$job = $this->copy_job( $copy );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		$copy = $this->c->get( 'destinations' )->copy( $b['uuid'], (int) $d['id'] );
		$this->assertSame( DestinationRepository::COPY_UPLOADED, $copy['status'] );
		$this->assertSame( array_sum( array_map( static fn( $n ) => filesize( BackupHandler::backup_dir( $b['uuid'] ) . '/' . $n ), array_keys( $before ) ) ), $copy['bytes'] );

		$remote = $this->remote_dir . '/wpngm-backups/' . StorageService::site_slug() . '/' . $b['uuid'];
		$this->assertSame( $before, self::hashes( $remote ), 'Remote copy is byte-identical.' );

		$list = $s->remote_backups( (int) $d['id'] );
		$this->assertCount( 1, $list );
		$this->assertTrue( $list[0]['complete'] );
		$this->assertTrue( $list[0]['local'] );
		$this->assertTrue( $list[0]['own'] );

		// Health: the newest verified backup is off-site.
		$h = $this->c->get( 'health' )->evaluate();
		$this->assertTrue( $h['offsite']['newest_offsite'] );

		// Disaster: the local copy is gone.
		$this->c->get( 'backup_service' )->delete( $b['uuid'], true );
		$this->assertNull( $this->c->get( 'backups' )->find_by_uuid( $b['uuid'] ) );
		$this->assertNotNull( $this->c->get( 'destinations' )->copy( $b['uuid'], (int) $d['id'] ), 'Remote copy record survives local deletion.' );

		$import = $s->queue_download( (int) $d['id'], StorageService::site_slug(), $b['uuid'], $this->admin_id() );
		$job    = $this->run_job( (int) $import['job_id'] );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		$import = $this->c->get( 'imports' )->find_by_uuid( $import['uuid'] );
		$this->assertSame( ImportRepository::LOCKED, $import['status'] );
		$this->assertSame( $b['uuid'], $import['backup_uuid'] );

		$unlocked = $this->c->get( 'import_service' )->unlock( $import['uuid'], '', $this->admin_id() );
		$job      = $this->run_job( (int) $unlocked['job_id'] );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		$back = $this->c->get( 'backups' )->find_by_uuid( $b['uuid'] );
		$this->assertNotNull( $back );
		$this->assertTrue( $back['verified'] );
		$this->assertSame( $before, self::hashes( BackupHandler::backup_dir( $b['uuid'] ) ), 'Restored from the cloud byte for byte.' );

		// Already local: a second download is refused.
		$this->expectException( BackupException::class );
		$s->queue_download( (int) $d['id'], StorageService::site_slug(), $b['uuid'], $this->admin_id() );
	}

	public function test_tampered_remote_copy_is_rejected_at_unlock_or_verify(): void {
		$s    = $this->c->get( 'storage' );
		$d    = $this->local_dest();
		$b    = $this->backup();
		$copy = $s->queue_upload( $b['uuid'], (int) $d['id'], $this->admin_id() );
		$this->copy_job( $copy );
		$this->c->get( 'backup_service' )->delete( $b['uuid'], true );

		$part = $this->remote_dir . '/wpngm-backups/' . StorageService::site_slug() . '/' . $b['uuid'] . '/database.sql.gz.enc';
		$raw  = (string) file_get_contents( $part );
		$raw[ intdiv( strlen( $raw ), 2 ) ] = chr( ord( $raw[ intdiv( strlen( $raw ), 2 ) ] ) ^ 1 );
		file_put_contents( $part, $raw );

		$import = $s->queue_download( (int) $d['id'], StorageService::site_slug(), $b['uuid'], $this->admin_id() );
		$this->run_job( (int) $import['job_id'] );
		$unlocked = $this->c->get( 'import_service' )->unlock( $import['uuid'], '', $this->admin_id() );
		$job      = $this->run_job( (int) $unlocked['job_id'] );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'verification', (string) $job->error );
		$this->assertNull( $this->c->get( 'backups' )->find_by_uuid( $b['uuid'] ), 'A tampered copy never becomes a backup.' );
	}

	public function test_unexpected_remote_file_aborts_download(): void {
		$s    = $this->c->get( 'storage' );
		$d    = $this->local_dest();
		$b    = $this->backup();
		$this->copy_job( $s->queue_upload( $b['uuid'], (int) $d['id'], $this->admin_id() ) );
		$this->c->get( 'backup_service' )->delete( $b['uuid'], true );
		file_put_contents( $this->remote_dir . '/wpngm-backups/' . StorageService::site_slug() . '/' . $b['uuid'] . '/evil.php', '<?php echo 1;' );

		$import = $s->queue_download( (int) $d['id'], StorageService::site_slug(), $b['uuid'], $this->admin_id() );
		$job    = $this->run_job( (int) $import['job_id'] );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertStringContainsString( 'unexpected file', (string) $job->error );
		$this->assertDirectoryDoesNotExist( \WPNextGenMigration\Import\ImportService::work_dir( $import['uuid'] ) );
	}

	public function test_auto_sync_retention_and_locks(): void {
		$s  = $this->c->get( 'storage' );
		$d  = $this->local_dest( array( 'auto_sync' => true, 'keep_remote' => 1 ) );
		$b1 = $this->backup();
		$c1 = $this->c->get( 'destinations' )->copy( $b1['uuid'], (int) $d['id'] );
		$this->assertNotNull( $c1, 'Auto-sync queued a copy when the backup completed.' );
		$this->copy_job( $c1 );

		// Pretend copy 1 is immutable for a day: retention and manual delete must keep it.
		$this->c->get( 'destinations' )->update_copy( (int) $c1['id'], array( 'locked_until' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), 'uploaded_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
		$b2 = $this->backup();
		$this->copy_job( $this->c->get( 'destinations' )->copy( $b2['uuid'], (int) $d['id'] ) );
		$this->assertCount( 2, $s->remote_backups( (int) $d['id'] ), 'The locked copy survived retention.' );
		try {
			$s->delete_remote( (int) $d['id'], StorageService::site_slug(), $b1['uuid'] );
			$this->fail( 'Deleted a locked copy.' );
		} catch ( BackupException $e ) {
			$this->assertSame( 423, $e->status() );
		}

		// Lock expired: the next upload's retention removes it (keep newest 1).
		$this->c->get( 'destinations' )->update_copy( (int) $c1['id'], array( 'locked_until' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
		$b3 = $this->backup();
		$this->copy_job( $this->c->get( 'destinations' )->copy( $b3['uuid'], (int) $d['id'] ) );
		$left = array_column( $s->remote_backups( (int) $d['id'] ), 'uuid' );
		$this->assertSame( array( $b3['uuid'] ), $left );
		$this->assertFileDoesNotExist( $this->remote_dir . '/wpngm-backups/' . StorageService::site_slug() . '/' . $b1['uuid'] . '/manifest.json' );
	}

	public function test_permanent_failure_marks_copy_failed_and_alerts(): void {
		$d = $this->local_dest();
		$b = $this->backup();
		StorageService::$fake['local'] = new FlakyAdapter( new LocalAdapter( array( 'path' => $this->remote_dir ) ), 'start', new RemoteException( 'Quota exceeded (HTTP 403). The credentials do not allow this operation.', 403, false ), 99 );
		$alerts = array();
		add_action(
			'wpngm_upload_failed',
			static function ( array $copy, string $error ) use ( &$alerts ): void {
				$alerts[] = $error;
			},
			10,
			2
		);
		$copy = $this->c->get( 'storage' )->queue_upload( $b['uuid'], (int) $d['id'], $this->admin_id() );
		$job  = $this->copy_job( $copy );
		$this->assertSame( Job::FAILED, $job->status );
		$this->assertSame( 1, $job->attempts, 'Permanent errors are not retried.' );
		$copy = $this->c->get( 'destinations' )->copy( $b['uuid'], (int) $d['id'] );
		$this->assertSame( DestinationRepository::COPY_FAILED, $copy['status'] );
		$this->assertStringContainsString( 'Quota exceeded', (string) $copy['error'] );
		$this->assertCount( 1, $alerts );
		// No longer in flight: the local backup can be deleted again.
		$this->c->get( 'backup_service' )->delete( $b['uuid'], true );
	}

	public function test_transient_failure_retries_and_resumes(): void {
		$d      = $this->local_dest();
		$b      = $this->backup();
		StorageService::$fake['local'] = new FlakyAdapter( new LocalAdapter( array( 'path' => $this->remote_dir, 'chunk_mb' => 5 ) ), 'step', new RemoteException( 'Service unavailable (HTTP 503).', 503, true ), 1 );
		$copy = $this->c->get( 'storage' )->queue_upload( $b['uuid'], (int) $d['id'], $this->admin_id() );
		$job  = $this->c->get( 'jobs' )->find( (int) $copy['job_id'] );
		$this->c->get( 'runner' )->run( 5 );
		$job = $this->c->get( 'jobs' )->find( $job->id );
		$this->assertSame( Job::QUEUED, $job->status, 'Transient failure is re-queued.' );
		$this->assertSame( 1, $job->attempts );
		// Skip the backoff wait.
		$job->available_at = time() - 1;
		$this->c->get( 'jobs' )->save( $job );
		$job = $this->run_job( $job->id );
		$this->assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		$this->assertSame( DestinationRepository::COPY_UPLOADED, $this->c->get( 'destinations' )->copy( $b['uuid'], (int) $d['id'] )['status'] );
	}

	public function test_health_reports_offsite_state(): void {
		$this->backup();
		$h = $this->c->get( 'health' )->evaluate();
		$this->assertSame( 0, $h['offsite']['destinations'] );
		$this->assertContains( 'info', array_column( $h['issues'], 'level' ) );
		$this->assertSame( 'pass', $h['status'], 'The 3-2-1 hint alone does not fail health.' );

		$this->local_dest();
		$h = $this->c->get( 'health' )->evaluate();
		$this->assertFalse( $h['offsite']['newest_offsite'] );
		$this->assertSame( 'warn', $h['status'] );
	}

	public function test_oauth_state_is_bound_to_the_user_and_single_use(): void {
		$s = $this->c->get( 'storage' );
		$d = $s->save( null, array( 'type' => 'dropbox', 'name' => 'DB', 'config' => array( 'client_id' => 'cid' ), 'secrets' => array( 'client_secret' => 'csecret' ) ) );
		$this->assertFalse( $d['connected'] );
		$url = $s->oauth_start( (int) $d['id'], $this->admin_id() );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$this->assertSame( StorageService::oauth_redirect_uri(), $q['redirect_uri'] );

		$sent            = array();
		Http::$transport = static function ( array $req ) use ( &$sent ): array {
			parse_str( (string) $req['body'], $sent );
			return array( 'status' => 200, 'headers' => array(), 'body' => (string) wp_json_encode( array( 'access_token' => 'AT', 'refresh_token' => 'RT', 'expires_in' => 3600 ) ) );
		};
		try {
			$s->oauth_complete( $q['state'], 'CODE', $this->user_with_role( 'editor' ) );
			$this->fail( 'Another user completed the flow.' );
		} catch ( BackupException $e ) {
			$this->assertSame( 400, $e->status() );
		}
		$this->assertSame( array(), $sent, 'No token request for a rejected state.' );

		// The state was consumed by the failed attempt: a new flow is needed.
		try {
			$s->oauth_complete( $q['state'], 'CODE', $this->admin_id() );
			$this->fail( 'State reused.' );
		} catch ( BackupException $e ) {
			$this->assertSame( 400, $e->status() );
		}
		parse_str( (string) wp_parse_url( $s->oauth_start( (int) $d['id'], $this->admin_id() ), PHP_URL_QUERY ), $q2 );
		$s->oauth_complete( $q2['state'], 'CODE', $this->admin_id() );
		$this->assertSame( 'CODE', $sent['code'] );
		$this->assertNotEmpty( $sent['code_verifier'] );
		$pub = $s->all()[0];
		$this->assertTrue( $pub['connected'] );
		$this->assertStringNotContainsString( 'RT', (string) wp_json_encode( $pub['config'] ) );

		// Changing the app (client_id) drops the tokens.
		$this->assertFalse( $s->save( (int) $d['id'], array( 'name' => 'DB', 'config' => array( 'client_id' => 'other' ) ) )['connected'] );
	}

	public function test_rest_permissions_and_no_secret_leaks(): void {
		$server = rest_get_server();
		$req    = static function ( string $m, string $p, array $body = array() ): \WP_REST_Response {
			$r = new \WP_REST_Request( $m, '/wp-nextgen-migration/v1' . $p );
			if ( $body ) {
				$r->set_header( 'Content-Type', 'application/json' );
				$r->set_body( (string) wp_json_encode( $body ) );
			}
			return rest_get_server()->dispatch( $r );
		};
		unset( $server );
		$body = array( 'type' => 'webdav', 'name' => 'Nextcloud', 'config' => array( 'url' => 'https://cloud.example.com/remote.php/dav/files/me' ), 'secrets' => array( 'user' => 'me', 'password' => 'p@ss-SECRET-77' ) );

		wp_set_current_user( $this->user_with_role( 'editor' ) );
		$this->assertSame( 403, $req( 'POST', '/storage', $body )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $req( 'GET', '/storage' )->get_status() );

		wp_set_current_user( $this->admin_id() );
		$res = $req( 'POST', '/storage', $body );
		$this->assertSame( 201, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$id   = (int) $res->get_data()['id'];
		$list = $req( 'GET', '/storage' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertStringNotContainsString( 'p@ss-SECRET-77', (string) wp_json_encode( $list->get_data() ) );
		$this->assertArrayHasKey( 'webdav', $list->get_data()['types'] );

		$bad = $req( 'POST', '/storage', array( 'type' => 'webdav', 'name' => 'x', 'config' => array( 'url' => 'ftp://nope' ) ) );
		$this->assertSame( 400, $bad->get_status() );

		$this->assertSame( 404, $req( 'POST', '/storage/999999/test' )->get_status() );
		$this->assertSame( 400, $req( 'POST', '/backups/00000000-0000-4000-8000-000000000000/copies', array() )->get_status() );
		$this->assertSame( 200, $req( 'DELETE', '/storage/' . $id )->get_status() );

	}

	public function test_storage_page_renders(): void {
		$this->local_dest();
		$_GET['page'] = 'wp-nextgen-migration-storage';
		ob_start();
		( new \WPNextGenMigration\Admin\Admin( $this->c ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['page'] );
		$this->assertStringContainsString( 'Backup disk', $html );
		$this->assertStringContainsString( 'wpngm-dest-form', $html );
		$this->assertStringContainsString( 'admin-post.php?action=wpngm_oauth', $html );
	}
}

/** Delegates to a real adapter, failing a given operation the first N times. */
final class FlakyAdapter implements \WPNextGenMigration\Storage\StorageAdapter {

	public int $failures = 0;

	public function __construct( private \WPNextGenMigration\Storage\StorageAdapter $inner, private string $op, private RemoteException $e, private int $times ) {
	}

	private function maybe_fail( string $op ): void {
		if ( $op === $this->op && $this->failures < $this->times ) {
			++$this->failures;
			throw $this->e;
		}
	}

	public function test(): void {
		$this->inner->test();
	}

	public function upload_start( string $local, string $remote ): array {
		$this->maybe_fail( 'start' );
		return $this->inner->upload_start( $local, $remote );
	}

	public function upload_step( array $state ): array {
		$this->maybe_fail( 'step' );
		return $this->inner->upload_step( $state );
	}

	public function upload_abort( array $state ): void {
		$this->inner->upload_abort( $state );
	}

	public function download_start( string $remote, string $local ): array {
		return $this->inner->download_start( $remote, $local );
	}

	public function download_step( array $state ): array {
		return $this->inner->download_step( $state );
	}

	public function list( string $prefix ): array {
		return $this->inner->list( $prefix );
	}

	public function delete( string $remote ): void {
		$this->inner->delete( $remote );
	}

	public function size( string $remote ): ?int {
		return $this->inner->size( $remote );
	}

	public function capabilities(): array {
		return $this->inner->capabilities();
	}

	public function usage(): ?array {
		return $this->inner->usage();
	}
}
