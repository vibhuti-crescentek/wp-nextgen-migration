<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Logger;

use WPNextGenMigration\Database\Schema;

final class WpdbLogWriter implements LogWriter {

	public function write( array $entry ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->insert( Schema::table( 'logs' ), $entry, array( '%d', '%s', '%s', '%s', '%s', '%s' ) );
		if ( false === $ok ) {
			throw new \RuntimeException( 'Log insert failed.' );
		}
	}

	/**
	 * @param array{level?: string, channel?: string, job_id?: int, search?: string} $filters
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public static function query( array $filters, int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		$table  = Schema::table( 'logs' );
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $filters['level'] ) && isset( Logger::LEVELS[ $filters['level'] ] ) ) {
			$where[]  = 'level = %s';
			$params[] = $filters['level'];
		}
		if ( ! empty( $filters['channel'] ) ) {
			$where[]  = 'channel = %s';
			$params[] = $filters['channel'];
		}
		if ( ! empty( $filters['job_id'] ) ) {
			$where[]  = 'job_id = %d';
			$params[] = (int) $filters['job_id'];
		}
		if ( ! empty( $filters['search'] ) ) {
			$where[]  = 'message LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
		}
		$sql_where = implode( ' AND ', $where );
		$offset    = max( 0, ( $page - 1 ) * $per_page );

		// phpcs:disable WordPress.DB
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );
		$rows      = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, $offset ) ) ),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'rows'  => $rows ?: array(),
			'total' => $total,
		);
	}

	/** Delete entries older than $days in bounded batches. Returns rows deleted. */
	public static function purge_older_than( int $days, int $batch = 5000 ): int {
		global $wpdb;
		$table  = Schema::table( 'logs' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB
		$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT %d", $cutoff, $batch ) );
		return (int) $n;
	}
}
