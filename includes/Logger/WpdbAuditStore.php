<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Logger;

use WPNextGenMigration\Database\Schema;

final class WpdbAuditStore implements AuditStore {

	public const HEAD_OPTION = 'wpngm_audit_head';

	public function with_lock( callable $fn ): mixed {
		global $wpdb;
		// Connection-scoped advisory lock: serializes concurrent appends.
		$got = (int) $wpdb->get_var( "SELECT GET_LOCK('wpngm_audit_append', 10)" ); // phpcs:ignore WordPress.DB
		if ( 1 !== $got ) {
			throw new \RuntimeException( 'Could not acquire audit log lock.' );
		}
		try {
			return $fn();
		} finally {
			$wpdb->query( "SELECT RELEASE_LOCK('wpngm_audit_append')" ); // phpcs:ignore WordPress.DB
		}
	}

	public function last_hash(): ?string {
		global $wpdb;
		$hash = $wpdb->get_var( 'SELECT hash FROM ' . Schema::table( 'audit_log' ) . ' ORDER BY id DESC LIMIT 1' ); // phpcs:ignore WordPress.DB
		return null === $hash ? null : (string) $hash;
	}

	public function append( array $row ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->insert( Schema::table( 'audit_log' ), $row, array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) );
		if ( false === $ok ) {
			throw new \RuntimeException( 'Audit insert failed.' );
		}
		return (int) $wpdb->insert_id;
	}

	public function each( callable $fn, int $batch = 500 ): void {
		global $wpdb;
		$table   = Schema::table( 'audit_log' );
		$last_id = 0;
		do {
			// phpcs:ignore WordPress.DB
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", $last_id, $batch ), ARRAY_A );
			foreach ( $rows ?: array() as $row ) {
				$last_id = (int) $row['id'];
				if ( false === $fn( $row ) ) {
					return;
				}
			}
		} while ( $rows && count( $rows ) === $batch );
	}

	public function head_pointer(): ?string {
		$v = get_site_option( self::HEAD_OPTION, null );
		return is_string( $v ) ? $v : null;
	}

	public function set_head_pointer( string $hash ): void {
		update_site_option( self::HEAD_OPTION, $hash );
	}

	/**
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public static function query( string $search = '', int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		$table  = Schema::table( 'audit_log' );
		$where  = '1=1';
		$params = array();
		if ( '' !== $search ) {
			$where    = '(action LIKE %s OR object_id LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$params   = array( $like, $like );
		}
		// phpcs:disable WordPress.DB
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) : "SELECT COUNT(*) FROM {$table}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, max( 0, ( $page - 1 ) * $per_page ) ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'rows'  => $rows ?: array(),
			'total' => $total,
		);
	}
}
