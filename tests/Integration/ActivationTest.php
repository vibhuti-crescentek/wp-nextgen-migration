<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WPNextGenMigration\Core\Capabilities;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Core\SystemStatus;
use WPNextGenMigration\Database\Migrator;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Scheduler\Worker;

final class ActivationTest extends IntegrationTestCase {

	public function test_schema_created_and_versioned(): void {
		global $wpdb;
		$this->assertSame( WPNGM_DB_VERSION, Migrator::current() );
		foreach ( Schema::TABLES as $t ) {
			$this->assertSame( Schema::table( $t ), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::table( $t ) ) ) );
		}
		// Running migrations again is a no-op and must not fail.
		Migrator::migrate();
		Migrator::assert_tables_exist();
		$this->addToAssertionCount( 1 );
	}

	public function test_admin_gets_capabilities_others_do_not(): void {
		$admin = get_user_by( 'id', $this->admin_id() );
		foreach ( Capabilities::all() as $cap ) {
			$this->assertTrue( $admin->has_cap( $cap ), $cap );
		}
		$editor = get_user_by( 'id', $this->user_with_role( 'editor' ) );
		foreach ( Capabilities::all() as $cap ) {
			$this->assertFalse( $editor->has_cap( $cap ), $cap );
		}
	}

	public function test_storage_and_keys_are_created_separately_and_protected(): void {
		foreach ( array_merge( array( Paths::storage_root(), Paths::key_dir() ), array_map( array( Paths::class, 'dir' ), Paths::SUBDIRS ) ) as $dir ) {
			$this->assertDirectoryExists( $dir );
			$this->assertFileExists( $dir . '/.htaccess' );
			$this->assertFileExists( $dir . '/index.php' );
			$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $dir . '/.htaccess' ) );
		}
		$this->assertFileExists( Paths::key_file() );
		$this->assertStringStartsWith( '<?php exit; ?>', (string) file_get_contents( Paths::key_file() ) );
		$this->assertStringNotContainsString( Paths::storage_root(), Paths::key_file(), 'Keys must not live inside backup storage.' );

		global $wpdb;
		$this->assertSame( '0', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE '%keyring%' AND option_name LIKE 'wpngm%'" ) );
	}

	public function test_cron_events_scheduled(): void {
		$this->assertNotFalse( wp_next_scheduled( Worker::CRON_HOOK ) );
		$this->assertNotFalse( wp_next_scheduled( Worker::MAINTENANCE_HOOK ) );
		$this->assertArrayHasKey( 'wpngm_every_minute', wp_get_schedules() );
	}

	public function test_activation_was_audited_and_chain_is_valid(): void {
		global $wpdb;
		$this->assertGreaterThan( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'audit_log' ) . " WHERE action = 'plugin.activate'" ) );
		$res = $this->c->get( 'audit' )->verify();
		$this->assertTrue( $res['valid'], $res['reason'] );
	}

	public function test_system_status_reports_no_failures_for_core_checks(): void {
		$checks = $this->c->get( 'system_status' )->run( false );
		$by_id  = array_column( $checks, null, 'id' );
		foreach ( array( 'db_schema', 'keyring', 'aes_gcm', 'storage_writable', 'ext_openssl', 'worker_scheduled' ) as $id ) {
			$this->assertSame( SystemStatus::PASS, $by_id[ $id ]['status'], $id . ': ' . $by_id[ $id ]['value'] . ' ' . $by_id[ $id ]['help'] );
		}
		$this->assertStringContainsString( 'MariaDB', $by_id['db_server']['value'] );
	}
}
