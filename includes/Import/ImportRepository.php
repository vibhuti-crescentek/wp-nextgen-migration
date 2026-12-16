<?php
/**
 * Import sessions (wpngm_imports).
 *
 * Lifecycle: uploading → uploaded → extracting → locked (needs passphrase)
 *            → verifying → ready ; any → failed
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Import;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Database\Schema;

final class ImportRepository {

	public const UPLOADING  = 'uploading';
	public const UPLOADED   = 'uploaded';
	public const EXTRACTING = 'extracting';
	public const LOCKED     = 'locked';
	public const VERIFYING  = 'verifying';
	public const READY      = 'ready';
	public const FAILED     = 'failed';

	public function __construct( private Clock $clock ) {
	}

	private function table(): string {
		return Schema::table( 'imports' );
	}

	/** @param array<string, mixed> $data */
	public function create( array $data ): array {
		global $wpdb;
		$now = $this->clock->mysql();
		$row = array_merge(
			array(
				'uuid'       => wp_generate_uuid4(),
				'status'     => self::UPLOADING,
				'created_at' => $now,
				'updated_at' => $now,
			),
			$data
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->insert( $this->table(), $row ) ) {
			throw new \RuntimeException( 'Unable to register the import: ' . $wpdb->last_error );
		}
		return (array) $this->find_by_uuid( $row['uuid'] );
	}

	public function find_by_uuid( string $uuid ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE uuid = %s", $uuid ), ARRAY_A );
		return $row ? self::normalize( $row ) : null;
	}

	public function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A );
		return $row ? self::normalize( $row ) : null;
	}

	/** @param array<string, mixed> $data */
	public function update( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = $this->clock->mysql();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->update( $this->table(), $data, array( 'id' => $id ) ) ) {
			throw new \RuntimeException( 'Unable to update the import: ' . $wpdb->last_error );
		}
	}

	/**
	 * Atomically advance received_bytes only if it still equals $expected
	 * (two concurrent chunk requests can never both succeed).
	 */
	public function advance( int $id, int $expected, int $new ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET received_bytes = %d, updated_at = %s WHERE id = %d AND received_bytes = %d AND status = %s", $new, $this->clock->mysql(), $id, $expected, self::UPLOADING ) );
	}

	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
	}

	/** @return list<array<string, mixed>> */
	public function recent( int $limit = 20 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		return array_map( array( self::class, 'normalize' ), $rows ?: array() );
	}

	/** @param array<string, mixed> $row */
	public static function normalize( array $row ): array {
		foreach ( array( 'id', 'size_bytes', 'received_bytes', 'backup_id', 'job_id', 'created_by' ) as $k ) {
			$row[ $k ] = null === $row[ $k ] ? null : (int) $row[ $k ];
		}
		$row['portable'] = (bool) (int) $row['portable'];
		return $row;
	}

	/** @param array<string, mixed> $row */
	public static function to_public( array $row ): array {
		return array(
			'uuid'           => $row['uuid'],
			'status'         => $row['status'],
			'source'         => $row['source'],
			'filename'       => $row['filename'],
			'size_bytes'     => $row['size_bytes'],
			'received_bytes' => $row['received_bytes'],
			'backup_uuid'    => $row['backup_uuid'],
			'portable'       => $row['portable'],
			'job_id'         => $row['job_id'],
			'error'          => $row['error'],
			'created_at'     => $row['created_at'],
		);
	}
}
