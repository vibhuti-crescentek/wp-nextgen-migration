<?php
/**
 * Direct statement execution for migrations. Statements go straight to the
 * mysqli connection: wpdb::query() would re-scan every statement for invalid
 * text and could alter values. Only statements produced by SqlRewriter or by
 * this plugin (with escaped identifiers) are executed here.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Migration;

use WPNextGenMigration\Backup\DatabaseExporter;

final class Db {

	public const STAGE = 'wpngmstg_';
	public const OLD   = 'wpngmold_';
	public const UNDO  = 'wpngmundo_';

	public static function exec( string $sql ): void {
		global $wpdb;
		$dbh = $wpdb->dbh;
		if ( ! $dbh instanceof \mysqli ) {
			throw new \RuntimeException( 'Migrations need the mysqli database driver.' );
		}
		if ( ! mysqli_query( $dbh, $sql ) ) {
			throw new \RuntimeException( 'Database error: ' . mysqli_error( $dbh ) . ' — in: ' . substr( preg_replace( '/[^\x20-\x7E]/', '?', $sql ) ?? '', 0, 160 ) );
		}
	}

	/** Session settings matching the dump; call at the start of each step. */
	public static function import_session(): void {
		foreach ( array( 'SET NAMES utf8mb4', 'SET foreign_key_checks = 0', 'SET unique_checks = 0', "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'", "SET time_zone = '+00:00'" ) as $sql ) {
			self::exec( $sql );
		}
	}

	/** Restore WordPress's normal session settings. */
	public static function normal_session(): void {
		global $wpdb;
		self::exec( 'SET foreign_key_checks = 1' );
		self::exec( 'SET unique_checks = 1' );
		self::exec( 'SET time_zone = SYSTEM' );
		$wpdb->set_sql_mode();
	}

	/** @return list<string> Tables in this database starting with $prefix. */
	public static function tables_like( string $prefix ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ) );
	}

	public static function table_exists( string $table ): bool {
		return in_array( $table, self::tables_like( $table ), true );
	}

	public static function count( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DatabaseExporter::ident( $table ) ); // phpcs:ignore WordPress.DB
	}

	public static function drop( string $table ): void {
		self::exec( 'DROP TABLE IF EXISTS ' . DatabaseExporter::ident( $table ) );
	}
}
