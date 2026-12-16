<?php
/**
 * Backup registry (wpngm_backups).
 *
 * Status lifecycle: pending → running → verifying → completed
 *                                       ↘ failed / cancelled
 * "completed" is only ever set after verification succeeds.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Database\Schema;

final class BackupRepository {

	public const PENDING   = 'pending';
	public const RUNNING   = 'running';
	public const VERIFYING = 'verifying';
	public const COMPLETED = 'completed';
	public const FAILED    = 'failed';
	public const CANCELLED = 'cancelled';

	public const ACTIVE = array( self::PENDING, self::RUNNING, self::VERIFYING );

	public function __construct( private Clock $clock ) {
	}

	private function table(): string {
		return Schema::table( 'backups' );
	}

	/** @param array<string, mixed> $data */
	public function create( array $data ): array {
		global $wpdb;
		$row = array_merge(
			array(
				'uuid'           => wp_generate_uuid4(),
				'type'           => 'full',
				'trigger_source' => 'manual',
				'status'         => self::PENDING,
				'label'          => '',
				'components'     => '[]',
				'encrypted'      => 0,
				'created_at'     => $this->clock->mysql(),
			),
			$data
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->insert( $this->table(), $row ) ) {
			throw new \RuntimeException( 'Unable to register the backup: ' . $wpdb->last_error );
		}
		return (array) $this->find( (int) $wpdb->insert_id );
	}

	public function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A );
		return $row ? self::normalize( $row ) : null;
	}

	public function find_by_uuid( string $uuid ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE uuid = %s", $uuid ), ARRAY_A );
		return $row ? self::normalize( $row ) : null;
	}

	/** @param array<string, mixed> $data */
	public function update( int $id, array $data ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->update( $this->table(), $data, array( 'id' => $id ) ) ) {
			throw new \RuntimeException( 'Unable to update the backup registry: ' . $wpdb->last_error );
		}
	}

	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * @param array{status?: string, search?: string} $filters
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public function list( array $filters = array(), int $page = 1, int $per_page = 25 ): array {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $filters['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $filters['status'];
		}
		if ( ! empty( $filters['search'] ) ) {
			$where[]  = '(label LIKE %s OR uuid LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$params[] = $like;
			$params[] = $like;
		}
		$w = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB
		$total = (int) $wpdb->get_var( $params ? $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE {$w}", $params ) : "SELECT COUNT(*) FROM {$this->table()}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE {$w} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, max( 0, ( $page - 1 ) * $per_page ) ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'rows'  => array_map( array( self::class, 'normalize' ), $rows ?: array() ),
			'total' => $total,
		);
	}

	public function count_verified(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE status = %s AND verified = 1", self::COMPLETED ) );
	}

	/** Remove registry rows of failed/cancelled backups (their files were already removed). */
	public function purge_failed( int $older_than ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table()} WHERE status IN ('failed','cancelled') AND created_at < %s", gmdate( 'Y-m-d H:i:s', $older_than ) ) );
	}

	/** True if another (non-failed) backup builds on this one. */
	public function has_dependents( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$this->table()} WHERE parent_id = %d AND status NOT IN ('failed','cancelled') LIMIT 1", $id ) );
	}

	/** Chain of a backup, oldest first (itself last). @return list<array<string, mixed>> */
	public function chain( array $backup ): array {
		$chain = array( $backup );
		$row   = $backup;
		for ( $i = 0; $i < 1000 && ! empty( $row['parent_id'] ); $i++ ) {
			$row = $this->find( (int) $row['parent_id'] );
			if ( ! $row ) {
				break;
			}
			array_unshift( $chain, $row );
		}
		return $chain;
	}

	public function has_active(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return (bool) $wpdb->get_var( "SELECT 1 FROM {$this->table()} WHERE status IN ('pending','running','verifying') LIMIT 1" );
	}

	/** @param array<string, mixed> $row */
	public static function normalize( array $row ): array {
		foreach ( array( 'id', 'parent_id', 'size_bytes', 'file_count', 'format_version', 'job_id', 'schedule_id' ) as $k ) {
			$row[ $k ] = null === ( $row[ $k ] ?? null ) ? null : (int) $row[ $k ];
		}
		foreach ( array( 'encrypted', 'verified', 'protected', 'portable' ) as $k ) {
			$row[ $k ] = (bool) (int) ( $row[ $k ] ?? 0 );
		}
		$row['components'] = json_decode( (string) $row['components'], true ) ?: array();
		$row['warnings']   = json_decode( (string) ( $row['warnings'] ?? '' ), true ) ?: array();
		return $row;
	}

	/** @param array<string, mixed> $row */
	public static function to_public( array $row ): array {
		return array(
			'uuid'         => $row['uuid'],
			'type'         => $row['type'],
			'trigger'      => $row['trigger_source'],
			'status'       => $row['status'],
			'label'        => $row['label'],
			'components'   => $row['components'],
			'size_bytes'   => $row['size_bytes'],
			'file_count'   => $row['file_count'],
			'encrypted'    => $row['encrypted'],
			'verified'     => $row['verified'],
			'verified_at'  => $row['verified_at'],
			'protected'    => $row['protected'],
			'portable'     => $row['portable'],
			'mode'         => $row['mode'] ?? 'full',
			'schedule_id'  => $row['schedule_id'] ?? null,
			'source_site'  => $row['source_site'] ?? '',
			'job_id'       => $row['job_id'],
			'error'        => $row['error'],
			'warnings'     => $row['warnings'],
			'created_at'   => $row['created_at'],
			'completed_at' => $row['completed_at'],
		);
	}
}
