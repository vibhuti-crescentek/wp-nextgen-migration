<?php
/**
 * Storage destinations and the remote copies of backups (one row per
 * backup per destination). Secrets are never stored here: they live in the
 * encrypted credential vault under "dest.<id>".
 *
 * Copy rows are keyed by backup UUID and outlive the local backup: a remote
 * copy is exactly what you need after the local one is gone.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Database\Schema;

final class DestinationRepository {

	public const COPY_QUEUED    = 'queued';
	public const COPY_UPLOADING = 'uploading';
	public const COPY_UPLOADED  = 'uploaded';
	public const COPY_FAILED    = 'failed';

	public function __construct( private Clock $clock ) {
	}

	private static function t( string $name ): string {
		return Schema::table( $name );
	}

	/** @param array<string, mixed> $data */
	public function create( array $data ): array {
		global $wpdb;
		$now = $this->clock->mysql();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->insert( self::t( 'destinations' ), $data + array( 'created_at' => $now, 'updated_at' => $now ) ) ) {
			throw new \RuntimeException( 'Unable to save the destination: ' . $wpdb->last_error );
		}
		return (array) $this->find( (int) $wpdb->insert_id );
	}

	public function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'destinations' ) . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ? self::normalize( $row ) : null;
	}

	/** @return list<array<string, mixed>> */
	public function all(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SELECT * FROM ' . self::t( 'destinations' ) . ' ORDER BY id', ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map( array( self::class, 'normalize' ), $rows );
	}

	/** @param array<string, mixed> $data */
	public function update( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( self::t( 'destinations' ), $data + array( 'updated_at' => $this->clock->mysql() ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
	}

	public function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::t( 'destinations' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( self::t( 'backup_copies' ), array( 'destination_id' => $id ) ); // phpcs:ignore WordPress.DB
	}

	/** @param array<string, mixed> $row */
	public static function normalize( array $row ): array {
		foreach ( array( 'id', 'enabled', 'auto_sync', 'keep_remote' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		foreach ( array( 'usage_used', 'usage_total' ) as $k ) {
			$row[ $k ] = null === $row[ $k ] ? null : (int) $row[ $k ];
		}
		$row['config'] = (array) json_decode( (string) $row['config'], true );
		return $row;
	}

	// ---- copies ------------------------------------------------------------

	public function copy( string $backup_uuid, int $dest_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'backup_copies' ) . ' WHERE backup_uuid = %s AND destination_id = %d', $backup_uuid, $dest_id ), ARRAY_A );
		return $row ? self::normalize_copy( $row ) : null;
	}

	public function copy_by_id( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'backup_copies' ) . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ? self::normalize_copy( $row ) : null;
	}

	/** Insert or reset the copy row for a backup at a destination. @param array<string, mixed> $data */
	public function put_copy( string $backup_uuid, int $dest_id, array $data ): array {
		global $wpdb;
		$now = $this->clock->mysql();
		$old = $this->copy( $backup_uuid, $dest_id );
		if ( $old ) {
			$wpdb->update( self::t( 'backup_copies' ), $data + array( 'updated_at' => $now ), array( 'id' => $old['id'] ) ); // phpcs:ignore WordPress.DB
		} else {
			// phpcs:ignore WordPress.DB
			$wpdb->insert(
				self::t( 'backup_copies' ),
				$data + array(
					'backup_uuid'    => $backup_uuid,
					'destination_id' => $dest_id,
					'created_at'     => $now,
					'updated_at'     => $now,
				)
			);
		}
		return (array) $this->copy( $backup_uuid, $dest_id );
	}

	/** @param array<string, mixed> $data */
	public function update_copy( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( self::t( 'backup_copies' ), $data + array( 'updated_at' => $this->clock->mysql() ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
	}

	public function delete_copy( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::t( 'backup_copies' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
	}

	/** @return list<array<string, mixed>> */
	public function copies_for_backup( string $backup_uuid ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'backup_copies' ) . ' WHERE backup_uuid = %s ORDER BY destination_id', $backup_uuid ), ARRAY_A );
		return array_map( array( self::class, 'normalize_copy' ), $rows );
	}

	/** Uploaded copies at a destination, newest first. @return list<array<string, mixed>> */
	public function uploaded_at( int $dest_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'backup_copies' ) . ' WHERE destination_id = %d AND status = %s ORDER BY uploaded_at DESC, id DESC', $dest_id, self::COPY_UPLOADED ), ARRAY_A );
		return array_map( array( self::class, 'normalize_copy' ), $rows );
	}

	public function has_active_upload( string $backup_uuid ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t( 'backup_copies' ) . ' WHERE backup_uuid = %s AND status IN (%s, %s)', $backup_uuid, self::COPY_QUEUED, self::COPY_UPLOADING ) );
	}

	/** Backup UUIDs that have at least one uploaded copy at an enabled destination. @return array<string, list<int>> uuid => destination ids */
	public function offsite_index(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SELECT c.backup_uuid, c.destination_id FROM ' . self::t( 'backup_copies' ) . ' c JOIN ' . self::t( 'destinations' ) . " d ON d.id = c.destination_id WHERE c.status = 'uploaded' AND d.enabled = 1", ARRAY_A ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (string) $r['backup_uuid'] ][] = (int) $r['destination_id'];
		}
		return $out;
	}

	/** @param array<string, mixed> $row */
	public static function normalize_copy( array $row ): array {
		foreach ( array( 'id', 'destination_id', 'bytes' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		foreach ( array( 'backup_id', 'job_id' ) as $k ) {
			$row[ $k ] = null === $row[ $k ] ? null : (int) $row[ $k ];
		}
		return $row;
	}
}
