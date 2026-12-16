<?php
/**
 * Lite without the Pro add-on: Pro features are refused in the backend (not
 * only hidden), automated runs fall back safely, and nothing Lite offers is
 * taken away.
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WP_REST_Request;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Pro\NotEntitledException;
use WPNextGenMigration\Pro\NullProBridge;
use WPNextGenMigration\Scheduler\Job;

final class ProGatingTest extends IntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		foreach ( array( 'backups', 'schedules' ) as $t ) {
			$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( $t ) ); // phpcs:ignore
		}
		BackupHandler::delete_tree( Paths::dir( 'backups' ) );
		Paths::ensure();
		$this->c->get( 'settings' )->update( array( 'loopback_enabled' => false ) );
		wp_set_current_user( $this->admin_id() );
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

	public function test_lite_ships_locked_defaults(): void {
		self::assertInstanceOf( NullProBridge::class, $this->c->get( 'pro' ) );
		self::assertNull( $this->c->get( 'change_tracker' ) );
		self::assertFalse( has_filter( 'upgrader_pre_install' ) && $this->c->has( 'pre_update' ), 'Pre-update backups are not part of Lite.' );
	}

	public function test_manual_incremental_backup_is_refused(): void {
		$this->expectException( NotEntitledException::class );
		$this->c->get( 'backup_service' )->request( array( 'type' => 'custom', 'components' => array( 'uploads' ), 'mode' => 'incremental' ), $this->admin_id() );
	}

	public function test_rest_incremental_backup_is_403_not_entitled(): void {
		$r = new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/backups' );
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( (string) wp_json_encode( array( 'type' => 'custom', 'components' => array( 'uploads' ), 'mode' => 'differential' ) ) );
		$res = rest_do_request( $r );
		self::assertSame( 403, $res->get_status() );
		self::assertSame( 'wpngm_not_entitled', $res->get_data()['code'] );
		self::assertSame( 'incremental_backup', $res->get_data()['data']['feature'] );
		self::assertSame( 0, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'backups' ) ) ); // phpcs:ignore
	}

	public function test_full_backups_still_work_in_lite(): void {
		$res = $this->c->get( 'backup_service' )->request( array( 'type' => 'database' ), $this->admin_id() );
		$this->run_all();
		$row = $this->c->get( 'backups' )->find( (int) $res['backup']['id'] );
		self::assertSame( 'completed', $row['status'] );
		self::assertTrue( $row['verified'] );
	}

	public function test_creating_an_incremental_schedule_is_refused(): void {
		$this->expectException( NotEntitledException::class );
		$this->c->get( 'schedules' )->create(
			array(
				'name'      => 'Files',
				'frequency' => 'daily',
				'time'      => '03:00',
				'backup'    => array( 'components' => array( 'uploads' ), 'mode' => 'incremental' ),
			)
		);
	}

	public function test_existing_incremental_schedule_runs_full_and_stays_editable(): void {
		global $wpdb;
		$s = $this->c->get( 'schedules' )->create(
			array(
				'name'      => 'Files',
				'frequency' => 'daily',
				'time'      => '03:00',
				'backup'    => array( 'components' => array( 'uploads' ), 'mode' => 'full' ),
				'retention' => array( 'keep_last' => 5 ),
			)
		);
		// A schedule created while Pro was licensed.
		$backup         = $s['backup'];
		$backup['mode'] = 'incremental';
		$wpdb->update( Schema::table( 'schedules' ), array( 'backup' => wp_json_encode( $backup ) ), array( 'id' => $s['id'] ) ); // phpcs:ignore

		for ( $i = 0; $i < 2; $i++ ) {
			$this->c->get( 'schedules' )->run_now( $s['id'] );
			$this->run_all();
		}
		$modes = $wpdb->get_col( $wpdb->prepare( 'SELECT mode FROM ' . Schema::table( 'backups' ) . ' WHERE schedule_id = %d ORDER BY id', $s['id'] ) ); // phpcs:ignore
		self::assertSame( array( 'full', 'full' ), $modes );
		$row = $this->c->get( 'schedules' )->find( $s['id'] );
		self::assertSame( 'completed', $row['last_status'] );

		// Renaming it keeps its (Pro) mode without needing a license.
		$updated = $this->c->get( 'schedules' )->update(
			$s['id'],
			array(
				'name'      => 'Files renamed',
				'frequency' => 'daily',
				'time'      => '03:00',
				'backup'    => $backup,
				'retention' => array( 'keep_last' => 5 ),
			)
		);
		self::assertSame( 'Files renamed', $updated['name'] );
		self::assertSame( 'incremental', $updated['backup']['mode'] );
	}

	public function test_pro_features_page_lists_every_feature_locked(): void {
		ob_start();
		$c = $this->c;
		include WPNGM_DIR . 'admin/Views/pro.php';
		$html = (string) ob_get_clean();
		foreach ( \WPNextGenMigration\Pro\FeatureCatalog::ids() as $id ) {
			self::assertStringContainsString( 'data-feature="' . $id . '"', $html );
		}
		self::assertStringNotContainsString( 'License & Plans', $html );
	}
}
