<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Database\Migrator;
use WPNextGenMigration\Database\Schema;

/**
 * Runs last: exercises uninstall, then re-activates so the install is reusable.
 */
final class UninstallTest extends IntegrationTestCase {

	private function run_uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'wp-nextgen-migration/wp-nextgen-migration.php' );
		}
		include WPNGM_DIR . 'uninstall.php';
		wp_cache_flush();
	}

	private function table_exists( string $name ): bool {
		global $wpdb;
		return Schema::table( $name ) === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::table( $name ) ) );
	}

	public function test_default_uninstall_keeps_all_data(): void {
		$this->c->get( 'settings' )->update( array( 'delete_data_on_uninstall' => false, 'delete_backups_on_uninstall' => false ) );
		file_put_contents( Paths::dir( 'backups' ) . '/sentinel.wpngm', 'backup' );
		$this->run_uninstall();

		$this->assertTrue( $this->table_exists( 'audit_log' ) );
		$this->assertNotFalse( get_site_option( 'wpngm_settings' ) );
		$this->assertFileExists( Paths::dir( 'backups' ) . '/sentinel.wpngm' );
		$this->assertFileExists( Paths::key_file() );
		$this->assertFalse( wp_next_scheduled( 'wpngm_worker_tick' ), 'Scheduled events are always cleared.' );
	}

	public function test_data_deletion_keeps_backups_and_keys_unless_separately_requested(): void {
		$this->c->get( 'settings' )->update( array( 'delete_data_on_uninstall' => true, 'delete_backups_on_uninstall' => false ) );
		$this->run_uninstall();

		foreach ( Schema::TABLES as $t ) {
			$this->assertFalse( $this->table_exists( $t ), $t );
		}
		$this->assertFalse( get_site_option( 'wpngm_settings' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'wpngm_manage' ) );
		$this->assertFileExists( Paths::dir( 'backups' ) . '/sentinel.wpngm', 'Backups survive data deletion.' );
		$this->assertFileExists( Paths::key_file(), 'Keys survive data deletion.' );

		unlink( Paths::dir( 'backups' ) . '/sentinel.wpngm' );
		$this->reactivate();
	}

	private function reactivate(): void {
		deactivate_plugins( 'wp-nextgen-migration/wp-nextgen-migration.php', true );
		$result = activate_plugin( 'wp-nextgen-migration/wp-nextgen-migration.php' );
		$this->assertNull( $result );
		$this->assertSame( WPNGM_DB_VERSION, Migrator::current() );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpngm_manage' ) );
	}
}
