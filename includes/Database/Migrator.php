<?php
/**
 * Versioned schema migrations. Runs on activation and whenever the stored
 * schema version is behind the code (plugin updates do not trigger activation).
 *
 * To add a migration: increase WPNGM_DB_VERSION and add a step to steps().
 * Steps must be idempotent.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Database;

final class Migrator {

	public const OPTION = 'wpngm_db_version';

	public static function current(): int {
		return (int) get_site_option( self::OPTION, 0 );
	}

	public static function needs_migration(): bool {
		return self::current() < WPNGM_DB_VERSION;
	}

	/** @return array<int, callable(): void> */
	private static function steps(): array {
		// dbDelta() converges any older schema to the current definitions, so
		// additive steps reuse it. Data migrations get their own closures.
		$sync = static function (): void {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			foreach ( Schema::definitions() as $sql ) {
				dbDelta( $sql );
			}
		};
		return array(
			1 => $sync,
			2 => $sync, // 0.2.0: wpngm_backups.warnings
			3 => $sync, // 0.3.0: portable backups, wpngm_imports
			4 => $sync, // 0.5.0: schedules, incremental/differential backups
			5 => $sync, // 0.6.0: storage destinations, remote backup copies
		);
	}

	/**
	 * Apply all pending migrations in order.
	 *
	 * @throws \RuntimeException When a step fails; the version is left at the last good step.
	 */
	public static function migrate(): void {
		$from = self::current();
		foreach ( self::steps() as $version => $step ) {
			if ( $version <= $from || $version > WPNGM_DB_VERSION ) {
				continue;
			}
			$step();
			self::assert_tables_exist();
			update_site_option( self::OPTION, $version );
		}
	}

	public static function assert_tables_exist(): void {
		global $wpdb;
		foreach ( Schema::TABLES as $name ) {
			$table = Schema::table( $name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				throw new \RuntimeException( sprintf( 'Database table %s could not be created. Check that the database user has CREATE privileges.', $table ) );
			}
		}
	}

	public static function drop_all(): void {
		global $wpdb;
		foreach ( Schema::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . Schema::table( $name ) ); // phpcs:ignore WordPress.DB
		}
		delete_site_option( self::OPTION );
	}
}
