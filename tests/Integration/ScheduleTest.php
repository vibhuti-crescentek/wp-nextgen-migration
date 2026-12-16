<?php
/**
 * Schedules, retention, notifications and health (Phase 5). Incremental schedules
 * and pre-update backups are Pro features, tested in the Pro add-on.
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WP_REST_Request;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Core\Notifier;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Scheduler\Job;

final class ScheduleTest extends IntegrationTestCase {

	/** @var list<array<string, mixed>> */
	private array $mails = array();

	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		foreach ( array( 'backups', 'schedules' ) as $t ) {
			$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( $t ) ); // phpcs:ignore
		}
		BackupHandler::delete_tree( Paths::dir( 'backups' ) );
		Paths::ensure();
		delete_site_option( Notifier::LOG_OPTION );
		$this->c->get( 'settings' )->update( array( 'loopback_enabled' => false, 'notify_failures' => true, 'notify_email' => 'owner@example.com' ) );
		wp_set_current_user( $this->admin_id() );
		$this->mails = array();
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		parent::tearDown();
	}

	public function capture_mail( $short, array $atts ) {
		$this->mails[] = $atts;
		return true; // Accepted; nothing is sent.
	}

	private function run_all(): void {
		$runner = $this->c->get( 'runner' );
		for ( $i = 0; $i < 20000; $i++ ) {
			if ( ! array_filter( $this->c->get( 'jobs' )->recent( 20 ), static fn( Job $j ) => ! $j->is_terminal() ) ) {
				return;
			}
			$runner->run( 0.2 );
		}
		self::fail( 'Jobs did not finish.' );
	}

	private function make_due( int $id ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'schedules' ), array( 'next_run_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $id ) ); // phpcs:ignore
	}

	private function schedule( array $over = array() ): array {
		return $this->c->get( 'schedules' )->create(
			array_replace_recursive(
				array(
					'name'      => 'Nightly DB',
					'frequency' => 'daily',
					'time'      => '03:00',
					'backup'    => array( 'components' => array( 'database' ), 'encrypt' => true ),
					'retention' => array( 'keep_last' => 2 ),
				),
				$over
			)
		);
	}

	private function backups_of( int $schedule_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'backups' ) . " WHERE schedule_id = %d AND status = 'completed' ORDER BY id", $schedule_id ), ARRAY_A ); // phpcs:ignore
	}

	public function test_due_schedule_fires_on_any_worker_tick_exactly_once(): void {
		$s = $this->schedule();
		self::assertGreaterThan( time(), strtotime( $s['next_run_at'] . ' UTC' ) );
		self::assertSame( array(), $this->c->get( 'schedules' )->tick(), 'Not due yet.' );

		$this->make_due( $s['id'] );
		// The worker run fires due schedules itself (server cron, WP-Cron and loopback all call it).
		$this->c->get( 'worker' )->run( 'test' );
		self::assertSame( array(), $this->c->get( 'schedules' )->tick(), 'A second tick must not fire the same run.' );
		$this->run_all();

		$row = $this->c->get( 'schedules' )->find( $s['id'] );
		self::assertSame( 'completed', $row['last_status'] );
		self::assertGreaterThan( time(), strtotime( $row['next_run_at'] . ' UTC' ), 'Next run moved to the future (no catch-up storm).' );
		$b = $this->backups_of( $s['id'] );
		self::assertCount( 1, $b );
		self::assertSame( 'scheduled', $b[0]['trigger_source'] );
		self::assertSame( '1', $b[0]['verified'] );
	}

	public function test_due_while_another_backup_runs_is_postponed_not_skipped(): void {
		$s = $this->schedule();
		$this->c->get( 'backup_service' )->request( array( 'type' => 'database' ), $this->admin_id() );
		$this->make_due( $s['id'] );
		self::assertSame( array(), $this->c->get( 'schedules' )->tick() );
		$row = $this->c->get( 'schedules' )->find( $s['id'] );
		$in  = strtotime( $row['next_run_at'] . ' UTC' ) - time();
		self::assertGreaterThan( 200, $in );
		self::assertLessThanOrEqual( 300, $in, 'Retried in 5 minutes.' );
		$this->run_all();
	}

	public function test_retention_keeps_the_newest_and_protected_backups(): void {
		$s   = $this->schedule( array( 'retention' => array( 'keep_last' => 2 ) ) );
		$svc = $this->c->get( 'schedules' );
		$all = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$svc->run_now( $s['id'] );
			$this->run_all();
			$b     = $this->backups_of( $s['id'] );
			$all[] = end( $b )['uuid'];
			if ( 0 === $i ) {
				$this->c->get( 'backup_service' )->set_protected( $all[0], true );
			}
		}
		$left = array_column( $this->backups_of( $s['id'] ), 'uuid' );
		sort( $left );
		$expect = array( $all[0], $all[2], $all[3] );
		sort( $expect );
		self::assertSame( $expect, $left, 'Newest 2 + the protected first one; the second was deleted.' );
		self::assertDirectoryDoesNotExist( BackupHandler::backup_dir( $all[1] ) );
	}

	public function test_failures_notify_once_per_window_and_show_in_health(): void {
		$s = $this->schedule();
		// Another process holds the backup lock: the scheduled backup fails in "prepare".
		$this->c->get( 'locks' )->acquire( BackupHandler::LOCK, 'someone-else', 600 );
		try {
			for ( $i = 0; $i < 2; $i++ ) {
				$this->c->get( 'schedules' )->run_now( $s['id'] );
				$this->run_all();
			}
		} finally {
			$this->c->get( 'locks' )->release( BackupHandler::LOCK, 'someone-else' );
		}
		$row = $this->c->get( 'schedules' )->find( $s['id'] );
		self::assertSame( 'failed', $row['last_status'] );
		self::assertSame( 2, $row['failures'] );

		self::assertCount( 1, $this->mails, 'The second failure is throttled.' );
		self::assertSame( 'owner@example.com', $this->mails[0]['to'] );
		self::assertStringContainsString( 'A backup failed', $this->mails[0]['subject'] );
		self::assertStringContainsString( 'Another backup or restore is in progress', $this->mails[0]['message'] );
		self::assertStringNotContainsString( DB_PASSWORD, $this->mails[0]['message'] );

		$health = $this->c->get( 'health' )->evaluate();
		self::assertSame( 'fail', $health['status'] );
		self::assertStringContainsString( 'failed 2 times in a row', implode( ' ', array_column( $health['issues'], 'message' ) ) );

		// Recovery resets the counter.
		$this->c->get( 'schedules' )->run_now( $s['id'] );
		$this->run_all();
		self::assertSame( 0, $this->c->get( 'schedules' )->find( $s['id'] )['failures'] );
		self::assertNotSame( 'fail', $this->c->get( 'health' )->evaluate()['status'] );
	}

	public function test_rest_permissions_and_validation(): void {
		$req = static function ( string $method, string $path, array $body = array() ) {
			$r = new WP_REST_Request( $method, '/wp-nextgen-migration/v1' . $path );
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( (string) wp_json_encode( $body ) );
			return rest_do_request( $r );
		};
		$valid = array( 'name' => 'Weekly', 'frequency' => 'weekly', 'weekday' => 0, 'time' => '04:00' );

		wp_set_current_user( $this->user_with_role( 'editor' ) );
		self::assertSame( 403, $req( 'POST', '/schedules', $valid )->get_status() );
		$editor = get_user_by( 'id', $this->user_with_role( 'editor' ) );
		$editor->add_cap( 'wpngm_backup' );
		try {
			wp_set_current_user( 0 );
			wp_set_current_user( $editor->ID );
			self::assertSame( 403, $req( 'POST', '/schedules', $valid )->get_status(), 'Retention deletes backups: managing schedules needs full rights.' );
			self::assertSame( 200, $req( 'GET', '/schedules' )->get_status() );
			self::assertSame( 200, $req( 'GET', '/health' )->get_status() );
		} finally {
			$editor->remove_cap( 'wpngm_backup' );
		}

		wp_set_current_user( $this->admin_id() );
		self::assertSame( 400, $req( 'POST', '/schedules', array( 'name' => 'x', 'frequency' => 'daily', 'time' => '25:00' ) )->get_status() );
		self::assertSame( 400, $req( 'POST', '/schedules', array( 'name' => 'x', 'frequency' => 'hourly-ish' ) )->get_status() );
		self::assertSame( 400, $req( 'POST', '/schedules', array( 'name' => 'x', 'frequency' => 'daily', 'backup' => array( 'components' => array( 'config' ), 'encrypt' => false ) ) )->get_status() );
		$res = $req( 'POST', '/schedules', $valid );
		self::assertSame( 201, $res->get_status() );
		$id = $res->get_data()['id'];
		self::assertSame( 200, $req( 'PUT', '/schedules/' . $id, array_merge( $valid, array( 'enabled' => false ) ) )->get_status() );
		self::assertNull( $this->c->get( 'schedules' )->find( $id )['next_run_at'], 'A disabled schedule has no next run.' );
		self::assertSame( 202, $req( 'POST', '/schedules/' . $id . '/run' )->get_status() );
		$this->run_all();
		self::assertSame( 200, $req( 'DELETE', '/schedules/' . $id )->get_status() );
		self::assertSame( 404, $req( 'DELETE', '/schedules/' . $id )->get_status() );
	}
}
