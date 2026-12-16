<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Logger\WpdbLogWriter;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\MaintenanceHandler;
use WPNextGenMigration\Scheduler\WpdbJobRepository;
use WPNextGenMigration\Scheduler\WpdbLockManager;
use WPNextGenMigration\Security\ValidationException;

final class StorageBackendsTest extends IntegrationTestCase {

	public function test_job_repository_round_trip(): void {
		$repo = new WpdbJobRepository( new Clock() );
		$job  = $repo->create( 'test.type', array( 'a' => 1, 'nested' => array( 'b' => 'c' ) ), 7, 5, 4 );
		$this->assertGreaterThan( 0, $job->id );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $job->uuid );
		$this->assertSame( Job::QUEUED, $job->status );
		$this->assertSame( array( 'a' => 1, 'nested' => array( 'b' => 'c' ) ), $job->payload );
		$this->assertSame( 4, $job->max_attempts );

		$job->checkpoint = array( 'offset' => 123 );
		$job->progress   = 42.5;
		$job->message    = 'Working';
		$job->started_at = time();
		$repo->save( $job );

		$fresh = $repo->find( $job->id );
		$this->assertSame( array( 'offset' => 123 ), $fresh->checkpoint );
		$this->assertSame( 42.5, $fresh->progress );
		$this->assertSame( 'Working', $fresh->message );
		$this->assertNull( $fresh->locked_until );
		$this->assertNull( $fresh->finished_at );
		$this->assertTrue( $repo->has_active( 'test.type' ) );
		$this->assertSame( 1, $repo->counts()[ Job::QUEUED ] );
	}

	public function test_claim_is_exclusive_until_lease_expires(): void {
		$clock = Clock::frozen( time() );
		$repo  = new WpdbJobRepository( $clock );
		$job   = $repo->create( 'test.type', array() );

		$first = $repo->claim_next( 'worker-a', 60 );
		$this->assertSame( $job->id, $first->id );
		$this->assertSame( 'worker-a', $first->locked_by );
		$this->assertNull( $repo->claim_next( 'worker-b', 60 ), 'Leased job cannot be claimed twice.' );

		$clock->advance( 61 );
		$this->assertSame( 'worker-b', $repo->claim_next( 'worker-b', 60 )->locked_by, 'Expired lease is reclaimable.' );
	}

	public function test_delayed_job_not_claimable_early(): void {
		$repo = new WpdbJobRepository( new Clock() );
		$repo->create( 'test.type', array(), 0, 10, 3, 3600 );
		$this->assertNull( $repo->claim_next( 'w', 60 ) );
	}

	public function test_cancel_only_affects_active_jobs(): void {
		$repo = new WpdbJobRepository( new Clock() );
		$job  = $repo->create( 'test.type', array() );
		$this->assertTrue( $repo->request_cancel( $job->id ) );
		$this->assertTrue( $repo->find( $job->id )->cancel_requested );

		$job->status = Job::COMPLETED;
		$repo->save( $job );
		$this->assertFalse( $repo->request_cancel( $job->id ) );
		$this->assertTrue( $repo->find( $job->id )->cancel_requested, 'save() must not clear a cancel flag.' );
	}

	public function test_lock_manager(): void {
		$clock = Clock::frozen( time() );
		$locks = new WpdbLockManager( $clock );
		$this->assertTrue( $locks->acquire( 'restore', 'a', 30 ) );
		$this->assertFalse( $locks->acquire( 'restore', 'b', 30 ) );
		$this->assertSame( 'a', $locks->holder( 'restore' )['owner'] );

		$locks->release( 'restore', 'b' ); // non-owner release is a no-op
		$this->assertFalse( $locks->acquire( 'restore', 'b', 30 ) );

		$this->assertTrue( $locks->refresh( 'restore', 'a', 30 ) );
		$this->assertFalse( $locks->refresh( 'restore', 'b', 30 ) );

		$clock->advance( 31 );
		$this->assertNull( $locks->holder( 'restore' ) );
		$this->assertTrue( $locks->acquire( 'restore', 'b', 30 ), 'Expired lock is reclaimed.' );
		$locks->release( 'restore', 'b' );
		$this->assertNull( $locks->holder( 'restore' ) );
	}

	public function test_runner_executes_maintenance_end_to_end(): void {
		global $wpdb;
		// Old log entry (beyond retention) and a fresh one.
		$wpdb->insert( Schema::table( 'logs' ), array( 'level' => 'info', 'channel' => 't', 'message' => 'old', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS ) ) );
		$this->c->get( 'logger' )->info( 't', 'fresh' );

		$tmp   = Paths::dir( 'tmp' );
		$stale = $tmp . '/stale.part';
		$fresh = $tmp . '/fresh.part';
		file_put_contents( $stale, 'x' );
		file_put_contents( $fresh, 'y' );
		touch( $stale, time() - 2 * DAY_IN_SECONDS );

		$job   = $this->c->get( 'jobs' )->create( MaintenanceHandler::TYPE, array() );
		$steps = $this->c->get( 'runner' )->run( 20 );

		$done = $this->c->get( 'jobs' )->find( $job->id );
		$this->assertGreaterThanOrEqual( 1, $steps );
		$this->assertSame( Job::COMPLETED, $done->status, (string) $done->error );
		$this->assertStringContainsString( '1 log entries', $done->message );
		$this->assertFileDoesNotExist( $stale );
		$this->assertFileExists( $fresh );
		$this->assertFileExists( $tmp . '/.htaccess', 'Protection files must survive cleanup.' );
		// Daily maintenance also runs health checks that may log notifications; assert what this test is about.
		$logged = $wpdb->get_col( 'SELECT message FROM ' . Schema::table( 'logs' ) . ' ORDER BY id' );
		$this->assertNotContains( 'old', $logged, 'Entries beyond retention are purged.' );
		$this->assertContains( 'fresh', $logged );
		$this->assertContains( 'Job ' . $job->id . ' (maintenance.cleanup) completed.', $logged );
		$this->assertNull( $this->c->get( 'locks' )->holder( 'worker' ), 'Worker lock released.' );
		unlink( $fresh );
	}

	public function test_logger_persists_redacted_entries_and_query_filters(): void {
		$this->c->get( 'logger' )->error( 'db', 'Connection failed with password=' . DB_PASSWORD . 'x secret', array( 'api_key' => 'k-123', 'job_id' => 9 ) );
		$this->c->get( 'logger' )->info( 'other', 'unrelated message' );

		$res = WpdbLogWriter::query( array( 'level' => 'error' ) );
		$this->assertSame( 1, $res['total'] );
		$row = $res['rows'][0];
		$this->assertSame( '9', (string) $row['job_id'] );
		$this->assertStringNotContainsString( 'k-123', (string) $row['context'] );
		$this->assertStringContainsString( '[REDACTED]', $row['message'] );

		$this->assertSame( 1, WpdbLogWriter::query( array( 'search' => 'unrelated' ) )['total'] );
		$this->assertSame( 0, WpdbLogWriter::query( array( 'search' => "' OR 1=1 -- " ) )['total'], 'Search is parameterized.' );
	}

	public function test_audit_tampering_in_database_is_detected(): void {
		global $wpdb;
		$audit = $this->c->get( 'audit' );
		$audit->record( 'test.one', 'success', 'x', '1' );
		$audit->record( 'test.two', 'success', 'x', '2' );
		$this->assertTrue( $audit->verify()['valid'] );

		$table = Schema::table( 'audit_log' );
		$id    = (int) $wpdb->get_var( "SELECT id FROM {$table} WHERE action = 'test.one' ORDER BY id DESC LIMIT 1" );
		$wpdb->update( $table, array( 'result' => 'failure' ), array( 'id' => $id ) );
		$res = $audit->verify();
		$this->assertFalse( $res['valid'] );
		$this->assertSame( $id, $res['first_invalid_id'] );

		// Restore so later tests (and the real chain) stay valid.
		$wpdb->update( $table, array( 'result' => 'success' ), array( 'id' => $id ) );
		$this->assertTrue( $audit->verify()['valid'] );
	}

	public function test_settings_validation_and_persistence(): void {
		$settings = $this->c->get( 'settings' );
		$saved    = $settings->update( array( 'log_retention_days' => '45', 'loopback_enabled' => '1' ), true );
		$this->assertSame( 45, $saved['log_retention_days'] );
		$this->assertTrue( $saved['loopback_enabled'] );
		$this->assertFalse( $saved['delete_data_on_uninstall'], 'Unchecked boxes become false.' );
		$this->assertSame( 45, get_site_option( 'wpngm_settings' )['log_retention_days'] );

		$this->expectException( ValidationException::class );
		$settings->update( array( 'log_retention_days' => '0' ) );
	}

	public function test_credential_vault_stores_ciphertext_only(): void {
		$vault = $this->c->get( 'vault' );
		$vault->put( 'test.secret', 'plain-secret-value' );
		$raw = (string) wp_json_encode( get_option( 'wpngm_credentials' ) );
		$this->assertStringNotContainsString( 'plain-secret-value', $raw );
		$this->assertSame( 'plain-secret-value', $vault->get( 'test.secret' ) );
		$vault->delete( 'test.secret' );
	}
}
