<?php
/**
 * In-place restore of this site (Phase 4), driven through the real job runner
 * with a tiny time budget.
 *
 * Worker crashes are simulated faithfully: the job row is snapshotted, one
 * runner pass does real work, then the row is put back to the snapshot and
 * marked as held by a dead worker. The next pass must recover from work that
 * was done but never checkpointed.
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WP_REST_Request;
use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Migration\Db;
use WPNextGenMigration\Migration\MigrationHandler;
use WPNextGenMigration\Migration\MigrationState;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Pro\NotEntitledException;
use WPNextGenMigration\Pro\ProBridge;
use WPNextGenMigration\Restore\RestoreService;

final class RestoreTest extends IntegrationTestCase {

	private const BUDGET = 0.05;

	private string $up;
	private string $plugin;

	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( 'backups' ) ); // phpcs:ignore
		BackupHandler::delete_tree( \WPNextGenMigration\Core\Paths::dir( 'backups' ) );
		\WPNextGenMigration\Core\Paths::ensure();
		$this->c->get( 'settings' )->update( array( 'loopback_enabled' => false ) );
		wp_set_current_user( $this->admin_id() );
		$this->up     = wp_get_upload_dir()['basedir'] . '/rfix';
		$this->plugin = WP_PLUGIN_DIR . '/rfix-plugin';
		wp_mkdir_p( $this->up );
		wp_mkdir_p( $this->plugin );
		file_put_contents( $this->up . '/keep.txt', 'original' );
		file_put_contents( $this->up . '/delete-me.txt', 'original 2' );
		file_put_contents( $this->plugin . '/rfix-plugin.php', '<?php // original plugin' );
		@unlink( $this->up . '/added-later.txt' );
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_title LIKE 'RESTORE %'" );
		wp_insert_post( array( 'post_title' => 'RESTORE ME', 'post_status' => 'publish', 'post_content' => 'original content' ) );
		update_option( 'rfix_option', 'original' );
	}

	protected function tearDown(): void {
		$s = MigrationState::get();
		if ( $s && 'applied' === ( $s['status'] ?? '' ) ) {
			$this->c->get( 'migration_service' )->finalize();
		}
		parent::tearDown();
	}

	private function run_all( ?callable $between = null, int $max = 50000 ): void {
		$runner = $this->c->get( 'runner' );
		for ( $i = 0; $i < $max; $i++ ) {
			if ( $between ) {
				$between(); // May turn a finished job back into a crashed one.
			}
			$active = array_filter( $this->c->get( 'jobs' )->recent( 20 ), static fn( Job $j ) => ! $j->is_terminal() );
			if ( ! $active ) {
				return;
			}
			$runner->run( self::BUDGET );
			// Jobs waiting for another job are not runnable yet: let time pass.
			foreach ( $active as $j ) {
				$fresh = $this->c->get( 'jobs' )->find( $j->id );
				if ( $fresh && Job::QUEUED === $fresh->status && $fresh->available_at > time() ) {
					global $wpdb;
					$wpdb->update( Schema::table( 'jobs' ), array( 'available_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'id' => $fresh->id ) ); // phpcs:ignore
				}
			}
		}
		self::fail( 'Jobs did not finish.' );
	}

	private function backup( array $req ): array {
		$res = $this->c->get( 'backup_service' )->request( $req + array( 'encrypt' => true ), $this->admin_id() );
		$this->run_all();
		$row = $this->c->get( 'backups' )->find( (int) $res['backup']['id'] );
		self::assertTrue( $row['verified'], (string) $row['error'] );
		return $row;
	}

	private function damage(): void {
		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->posts} SET post_title = 'RESTORE DAMAGED', post_content = 'defaced' WHERE post_title = 'RESTORE ME'" );
		update_option( 'rfix_option', 'hacked' );
		file_put_contents( $this->up . '/keep.txt', 'HACKED' );
		unlink( $this->up . '/delete-me.txt' );
		file_put_contents( $this->up . '/added-later.txt', 'new since backup' );
		file_put_contents( $this->plugin . '/rfix-plugin.php', '<?php // modified plugin' );
		wp_cache_flush();
	}

	private function site(): array {
		global $wpdb;
		wp_cache_flush();
		return array(
			'title'   => $wpdb->get_var( "SELECT post_title FROM {$wpdb->posts} WHERE post_title LIKE 'RESTORE %' LIMIT 1" ),
			'option'  => $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'rfix_option'" ),
			'keep'    => @file_get_contents( $this->up . '/keep.txt' ),
			'deleted' => @file_get_contents( $this->up . '/delete-me.txt' ),
			'added'   => @file_get_contents( $this->up . '/added-later.txt' ),
			'plugin'  => @file_get_contents( $this->plugin . '/rfix-plugin.php' ),
		);
	}

	private const ORIGINAL = array(
		'title'   => 'RESTORE ME',
		'option'  => 'original',
		'keep'    => 'original',
		'deleted' => 'original 2',
		'added'   => 'new since backup', // A restore overwrites; it does not delete newer files.
		'plugin'  => '<?php // original plugin',
	);

	private const DAMAGED = array(
		'title'   => 'RESTORE DAMAGED',
		'option'  => 'hacked',
		'keep'    => 'HACKED',
		'deleted' => false,
		'added'   => 'new since backup',
		'plugin'  => '<?php // modified plugin',
	);

	public function test_full_restore_with_safety_backup_report_and_undo(): void {
		$b = $this->backup( array( 'type' => 'custom', 'components' => array( 'database', 'uploads', 'plugins' ), 'label' => 'restore point' ) );
		$this->damage();

		$svc = $this->c->get( 'restore_service' );
		$pre = $svc->preflight( $b['uuid'], array( 'pre_backup' => true ) );
		self::assertTrue( $pre['ok'], (string) wp_json_encode( $pre['checks'] ) );
		self::assertContains( 'data_loss', array_column( $pre['checks'], 'id' ) );
		try {
			$svc->start( $b['uuid'], array( 'confirm' => 'restore' ), $this->admin_id() );
			self::fail( 'Started without typed confirmation.' );
		} catch ( \WPNextGenMigration\Security\ValidationException $e ) {
			self::assertArrayHasKey( 'confirm', $e->errors() );
		}

		$res = $svc->start( $b['uuid'], array( 'confirm' => 'RESTORE' ), $this->admin_id() );
		self::assertNotNull( $res['pre_backup'] );
		$this->run_all();

		$job = $this->c->get( 'jobs' )->find( $res['job_id'] );
		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		self::assertStringStartsWith( 'Restore complete', $job->message );
		self::assertSame( self::ORIGINAL, $this->site() );

		// The safety backup captured the damaged state and is itself verified.
		$safety = $this->c->get( 'backups' )->find_by_uuid( $res['pre_backup']['uuid'] );
		self::assertTrue( $safety['verified'] );
		self::assertSame( 'pre_restore', $safety['trigger_source'] );
		global $wpdb;
		$audit   = Schema::table( 'audit_log' );
		$saved   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$audit} WHERE action = 'backup.create' AND result = 'success' AND object_id = %s", $safety['uuid'] ) );
		$started = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$audit} WHERE action = 'restore.start' AND object_id = %s ORDER BY id DESC LIMIT 1", $b['uuid'] ) );
		self::assertGreaterThan( 0, $saved );
		self::assertGreaterThan( $saved, $started, 'The restore started only after the safety backup completed.' );

		$state = MigrationState::get();
		self::assertSame( 'applied', $state['status'] );
		self::assertSame( 'restore', $state['mode'] );
		self::assertSame( 'passed', $state['report']['checks']['check_table'] );
		self::assertSame( 'restore', $state['report']['mode'] );
		self::assertSame( 0, $state['report']['checks']['unreadable_files'] );
		self::assertNotEmpty( Db::tables_like( Db::OLD ) );

		// Undo returns to the (damaged) state right before the restore.
		$this->c->get( 'migration_service' )->undo( $this->admin_id() );
		$this->run_all();
		self::assertSame( self::DAMAGED, $this->site() );
		self::assertSame( 'rolled_back', MigrationState::get()['status'] );
		self::assertSame( array(), array_merge( Db::tables_like( Db::OLD ), Db::tables_like( Db::STAGE ), Db::tables_like( Db::UNDO ) ) );
	}

	public function test_selective_restore_of_one_plugin_folder_then_one_table(): void {
		global $wpdb;
		$b = $this->backup( array( 'type' => 'custom', 'components' => array( 'database', 'uploads', 'plugins' ) ) );
		$this->damage();

		// Without Pro: whole components only.
		try {
			$this->c->get( 'restore_service' )->preflight( $b['uuid'], array( 'paths' => array( 'plugins/rfix-plugin/' ) ) );
			self::fail( 'Selective restore needs Pro.' );
		} catch ( NotEntitledException $e ) {
			self::assertSame( 'selective_restore', $e->feature() );
		}
		$svc = $this->licensed_restore();

		// Browse the backup.
		$top = $svc->contents( $b['uuid'], '' );
		self::assertContains( 'plugins/', array_column( $top['entries'], 'path' ) );
		self::assertContains( $wpdb->options, $top['tables'] );
		$plugin_dir = $svc->contents( $b['uuid'], 'plugins/rfix-plugin/' );
		self::assertSame( array( 'plugins/rfix-plugin/rfix-plugin.php' ), array_column( $plugin_dir['entries'], 'path' ) );

		// 1. Only the plugin folder.
		$res = $svc->start( $b['uuid'], array( 'paths' => array( 'plugins/rfix-plugin/' ), 'pre_backup' => false, 'acknowledge_no_recent_backup' => true, 'confirm' => 'RESTORE' ), $this->admin_id() );
		$this->run_all();
		self::assertSame( Job::COMPLETED, $this->c->get( 'jobs' )->find( $res['job_id'] )->status );
		self::assertSame( array_merge( self::DAMAGED, array( 'plugin' => self::ORIGINAL['plugin'] ) ), $this->site() );
		self::assertSame( array(), Db::tables_like( Db::OLD ), 'A files-only restore does not touch the database.' );
		$this->c->get( 'migration_service' )->finalize();

		// 2. Only the options table.
		$res = $svc->start( $b['uuid'], array( 'components' => array( 'database' ), 'tables' => array( $wpdb->options ), 'pre_backup' => false, 'acknowledge_no_recent_backup' => true, 'confirm' => 'RESTORE' ), $this->admin_id() );
		$this->run_all();
		$job = $this->c->get( 'jobs' )->find( $res['job_id'] );
		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		$site = $this->site();
		self::assertSame( 'original', $site['option'] );
		self::assertSame( 'RESTORE DAMAGED', $site['title'], 'Posts were not selected.' );
		self::assertSame( array( Db::OLD . 'options' ), Db::tables_like( Db::OLD ) );

		// Selections that match nothing are refused up front.
		$pre = $svc->preflight( $b['uuid'], array( 'paths' => array( 'uploads/does-not-exist/' ), 'acknowledge_no_recent_backup' => true ) );
		self::assertFalse( $pre['ok'] );
		$pre = $svc->preflight( $b['uuid'], array( 'paths' => array( '../wp-config.php' ), 'acknowledge_no_recent_backup' => true ) );
		self::assertFalse( $pre['ok'] );
	}

	public function test_recovers_from_worker_crashes_in_database_files_and_swap(): void {
		$b = $this->backup( array( 'type' => 'custom', 'components' => array( 'database', 'uploads', 'plugins' ) ) );
		$this->damage();
		$res = $this->c->get( 'restore_service' )->start( $b['uuid'], array( 'pre_backup' => false, 'acknowledge_no_recent_backup' => true, 'confirm' => 'RESTORE' ), $this->admin_id() );
		$id  = $res['job_id'];

		$crashed  = array();
		$snapshot = null;
		$between  = function () use ( $id, &$crashed, &$snapshot ): void {
			$jobs = $this->c->get( 'jobs' );
			$now  = $jobs->find( $id );
			if ( $snapshot && in_array( $now->status, array( Job::QUEUED, Job::RUNNING, Job::COMPLETED ), true ) ) {
				$was   = $snapshot->checkpoint;
				$is    = $now->checkpoint;
				$point = null;
				if ( ! isset( $crashed['swap'] ) && empty( $was['swapped'] ) && ! empty( $is['swapped'] ) ) {
					$point = 'swap'; // The atomic table switch ran during this pass.
				} elseif ( ! isset( $crashed['database'] ) && 'database' === ( $was['phase'] ?? '' ) && ( $is['db']['statements'] ?? 0 ) > ( $was['db']['statements'] ?? 0 ) ) {
					$point = 'database';
				} elseif ( ! isset( $crashed['files'] ) && 'files' === ( $was['phase'] ?? '' ) && ( $is['files']['count'] ?? 0 ) > ( $was['files']['count'] ?? 0 ) ) {
					$point = 'files';
				}
				if ( null !== $point ) {
					// The worker did that work, then died before saving its checkpoint.
					$crashed[ $point ]  = true;
					$dead               = clone $snapshot;
					$dead->status       = Job::RUNNING;
					$dead->locked_by    = 'dead-worker';
					$dead->locked_until = time() - 5;
					$dead->finished_at  = null;
					$dead->attempts     = $now->attempts;
					$jobs->save( $dead );
				}
			}
			$snapshot = $jobs->find( $id );
		};
		$this->run_all( $between );

		$job = $this->c->get( 'jobs' )->find( $id );
		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		self::assertSame( array( 'database' => true, 'files' => true, 'swap' => true ), $crashed, 'Every crash point was exercised.' );
		self::assertGreaterThanOrEqual( 3, $job->attempts );
		self::assertSame( self::ORIGINAL, $this->site(), 'The result is exactly the backup despite three crashes.' );
		$state = MigrationState::get();
		self::assertNotEmpty( $state['renames'], 'The undo map survived the crash after the table switch.' );

		// Undo still works perfectly: the journal and table map were kept consistent.
		$this->c->get( 'migration_service' )->undo( $this->admin_id() );
		$this->run_all();
		self::assertSame( self::DAMAGED, $this->site() );
		self::assertSame( array(), array_merge( Db::tables_like( Db::OLD ), Db::tables_like( Db::STAGE ), Db::tables_like( Db::UNDO ) ) );
	}

	public function test_failed_safety_backup_means_nothing_changes(): void {
		$b = $this->backup( array( 'type' => 'database' ) );
		$this->damage();
		$res = $this->c->get( 'restore_service' )->start( $b['uuid'], array( 'confirm' => 'RESTORE' ), $this->admin_id() );
		$this->c->get( 'jobs' )->request_cancel( $res['pre_backup']['job_id'] );
		$this->run_all();
		$job = $this->c->get( 'jobs' )->find( $res['job_id'] );
		self::assertSame( Job::FAILED, $job->status );
		self::assertStringContainsString( 'safety backup', (string) $job->error );
		self::assertSame( self::DAMAGED, $this->site() );
		self::assertSame( 'failed', MigrationState::get()['status'] ?? 'failed' );
		self::assertSame( array(), Db::tables_like( Db::STAGE ) );
	}

	public function test_concurrent_restores_are_refused(): void {
		$b   = $this->backup( array( 'type' => 'database' ) );
		$svc = $this->c->get( 'restore_service' );
		$opt = array( 'pre_backup' => false, 'acknowledge_no_recent_backup' => true, 'confirm' => 'RESTORE' );
		$first = $svc->start( $b['uuid'], $opt, $this->admin_id() );
		try {
			$svc->start( $b['uuid'], $opt, $this->admin_id() );
			self::fail( 'A second restore was accepted while one is queued.' );
		} catch ( BackupException $e ) {
			self::assertSame( 'preflight', $e->reason );
		}
		$this->c->get( 'jobs' )->request_cancel( $first['job_id'] );
		$this->run_all();
		self::assertSame( Job::CANCELLED, $this->c->get( 'jobs' )->find( $first['job_id'] )->status );
		self::assertSame( array(), array_merge( Db::tables_like( Db::OLD ), Db::tables_like( Db::STAGE ) ) );
	}

	public function test_backup_whose_key_is_unavailable_is_refused(): void {
		global $wpdb;
		$b = $this->backup( array( 'type' => 'database', 'passphrase' => 'purple-otter-42-sings' ) );
		$wpdb->update( Schema::table( 'backups' ), array( 'key_material' => null ), array( 'id' => $b['id'] ) ); // phpcs:ignore
		$pre = $this->c->get( 'restore_service' )->preflight( $b['uuid'], array( 'acknowledge_no_recent_backup' => true ) );
		self::assertFalse( $pre['ok'] );
		self::assertSame( 'fail', $pre['checks'][0]['status'] );
		self::assertStringContainsString( 'key', strtolower( $pre['checks'][0]['message'] ) );
	}

	public function test_rest_permissions_and_validation(): void {
		$b = $this->backup( array( 'type' => 'database' ) );
		$req = static function ( string $method, string $path, array $body = array(), array $query = array() ) {
			$r = new WP_REST_Request( $method, '/wp-nextgen-migration/v1' . $path );
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( (string) wp_json_encode( $body ) );
			$r->set_query_params( $query );
			return rest_do_request( $r );
		};
		wp_set_current_user( $this->user_with_role( 'editor' ) );
		self::assertSame( 403, $req( 'POST', '/backups/' . $b['uuid'] . '/restore', array( 'confirm' => 'RESTORE' ) )->get_status() );
		self::assertSame( 403, $req( 'POST', '/restore/undo' )->get_status() );
		$editor = get_user_by( 'id', $this->user_with_role( 'editor' ) );
		$editor->add_cap( 'wpngm_backup' );
		try {
			// Same ID would return the cached user object without the new capability.
			wp_set_current_user( 0 );
			wp_set_current_user( $editor->ID );
			self::assertSame( 403, $req( 'POST', '/backups/' . $b['uuid'] . '/restore/preflight' )->get_status(), 'Backing up does not imply restoring.' );
			self::assertSame( 200, $req( 'GET', '/backups/' . $b['uuid'] . '/contents' )->get_status() );
		} finally {
			$editor->remove_cap( 'wpngm_backup' );
		}

		wp_set_current_user( $this->admin_id() );
		self::assertSame( 400, $req( 'POST', '/backups/' . $b['uuid'] . '/restore', array( 'pre_backup' => false ) )->get_status(), 'Confirmation required.' );
		self::assertSame( 400, $req( 'GET', '/backups/' . $b['uuid'] . '/contents', array(), array( 'prefix' => '../' ) )->get_status() );
		self::assertSame( 400, $req( 'POST', '/backups/' . $b['uuid'] . '/restore/preflight', array( 'tables' => array( 'x; DROP TABLE y' ) ) )->get_status() );
		$ok = $req( 'POST', '/backups/' . $b['uuid'] . '/restore/preflight', array( 'pre_backup' => true ) );
		self::assertSame( 200, $ok->get_status() );
		self::assertTrue( $ok->get_data()['ok'] );
		self::assertSame( 409, $req( 'POST', '/restore/undo' )->get_status() );
	}

	/** The restore service with a bridge that allows selective_restore (as Pro would). */
	private function licensed_restore(): RestoreService {
		$c   = $this->c;
		$pro = new class() implements ProBridge {
			public function is_active(): bool {
				return true;
			}
			public function allows( string $feature ): bool {
				return true;
			}
			public function state( string $feature ): string {
				return 'active';
			}
			public function message( string $feature ): string {
				return '';
			}
		};
		return new RestoreService( $c->get( 'backups' ), $c->get( 'preflight' ), $c->get( 'backup_service' ), $c->get( 'jobs' ), $c->get( 'key_resolver' ), $c->get( 'logger' ), $c->get( 'worker' ), $pro );
	}
}
