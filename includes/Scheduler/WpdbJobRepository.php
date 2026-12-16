<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Database\Schema;

final class WpdbJobRepository implements JobRepository {

	public function __construct( private Clock $clock ) {
	}

	private function table(): string {
		return Schema::table( 'jobs' );
	}

	public function create( string $type, array $payload, int $created_by = 0, int $priority = 10, int $max_attempts = 3, int $delay_seconds = 0 ): Job {
		global $wpdb;
		$now = $this->clock->now();
		$row = array(
			'uuid'         => wp_generate_uuid4(),
			'type'         => $type,
			'status'       => Job::QUEUED,
			'priority'     => max( 0, min( 255, $priority ) ),
			'payload'      => wp_json_encode( $payload ),
			'checkpoint'   => '{}',
			'max_attempts' => max( 1, $max_attempts ),
			'available_at' => $this->clock->mysql( $now + max( 0, $delay_seconds ) ),
			'created_by'   => $created_by,
			'created_at'   => $this->clock->mysql( $now ),
			'updated_at'   => $this->clock->mysql( $now ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->insert( $this->table(), $row, array( '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%s' ) ) ) {
			throw new \RuntimeException( 'Unable to create job: ' . $wpdb->last_error );
		}
		$job = $this->find( (int) $wpdb->insert_id );
		if ( ! $job ) {
			throw new \RuntimeException( 'Created job could not be read back.' );
		}
		return $job;
	}

	public function find( int $id ): ?Job {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	public function claim_next( string $worker_id, int $lease_seconds ): ?Job {
		global $wpdb;
		$now   = $this->clock->mysql();
		$until = $this->clock->mysql( $this->clock->now() + $lease_seconds );

		// phpcs:disable WordPress.DB
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$this->table()}
				WHERE status IN ('queued','running') AND available_at <= %s
				AND (locked_until IS NULL OR locked_until < %s)
				ORDER BY priority ASC, id ASC LIMIT 5",
				$now,
				$now
			)
		);
		foreach ( $ids as $id ) {
			// Conditional update = atomic compare-and-set across concurrent workers.
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$this->table()} SET locked_by = %s, locked_until = %s
					WHERE id = %d AND status IN ('queued','running') AND (locked_until IS NULL OR locked_until < %s)",
					$worker_id,
					$until,
					(int) $id,
					$now
				)
			);
			if ( 1 === $claimed ) {
				return $this->find( (int) $id );
			}
		}
		// phpcs:enable
		return null;
	}

	public function claim( int $id, string $worker_id, int $lease_seconds ): ?Job {
		global $wpdb;
		$now = $this->clock->mysql();
		// phpcs:ignore WordPress.DB
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET locked_by = %s, locked_until = %s WHERE id = %d AND status IN ('queued','running') AND available_at <= %s AND (locked_until IS NULL OR locked_until < %s)", $worker_id, $this->clock->mysql( $this->clock->now() + $lease_seconds ), $id, $now, $now ) );
		return 1 === (int) $claimed ? $this->find( $id ) : null;
	}

	public function save( Job $job ): void {
		global $wpdb;
		$job->updated_at = $this->clock->now();
		$data            = array(
			'status'           => $job->status,
			'checkpoint'       => wp_json_encode( $job->checkpoint ),
			'progress'         => max( 0, min( 100, $job->progress ) ),
			'message'          => mb_substr( $job->message, 0, 255 ),
			'attempts'         => $job->attempts,
			'available_at'     => $this->clock->mysql( $job->available_at ),
			'locked_by'        => $job->locked_by,
			'locked_until'     => null === $job->locked_until ? null : $this->clock->mysql( $job->locked_until ),
			'error'            => $job->error,
			'started_at'       => null === $job->started_at ? null : $this->clock->mysql( $job->started_at ),
			'updated_at'       => $this->clock->mysql( $job->updated_at ),
			'finished_at'      => null === $job->finished_at ? null : $this->clock->mysql( $job->finished_at ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok = $wpdb->update( $this->table(), $data, array( 'id' => $job->id ), array( '%s', '%s', '%f', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ), array( '%d' ) );
		if ( false === $ok ) {
			throw new \RuntimeException( 'Unable to save job state: ' . $wpdb->last_error );
		}
	}

	public function request_cancel( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET cancel_requested = 1 WHERE id = %d AND status IN ('queued','running')", $id ) );
	}

	public function has_active( string $type ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$this->table()} WHERE type = %s AND status IN ('queued','running') LIMIT 1", $type ) );
	}

	public function recent( int $limit = 20 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		return array_map( array( $this, 'hydrate' ), $rows ?: array() );
	}

	/** @return array<string, int> status => count */
	public function counts(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$this->table()} GROUP BY status", ARRAY_A );
		$out  = array();
		foreach ( $rows ?: array() as $r ) {
			$out[ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/** @param array<string, mixed> $row */
	private function hydrate( array $row ): Job {
		$ts                    = static fn( $v ): ?int => ( null === $v || '' === $v ) ? null : (int) strtotime( $v . ' UTC' );
		$job                   = new Job();
		$job->id               = (int) $row['id'];
		$job->uuid             = (string) $row['uuid'];
		$job->type             = (string) $row['type'];
		$job->status           = (string) $row['status'];
		$job->priority         = (int) $row['priority'];
		$job->payload          = json_decode( (string) $row['payload'], true ) ?: array();
		$job->checkpoint       = json_decode( (string) $row['checkpoint'], true ) ?: array();
		$job->progress         = (float) $row['progress'];
		$job->message          = (string) $row['message'];
		$job->attempts         = (int) $row['attempts'];
		$job->max_attempts     = (int) $row['max_attempts'];
		$job->available_at     = (int) $ts( $row['available_at'] );
		$job->locked_by        = $row['locked_by'];
		$job->locked_until     = $ts( $row['locked_until'] );
		$job->cancel_requested = (bool) $row['cancel_requested'];
		$job->error            = $row['error'];
		$job->created_by       = (int) $row['created_by'];
		$job->created_at       = (int) $ts( $row['created_at'] );
		$job->started_at       = $ts( $row['started_at'] );
		$job->updated_at       = (int) $ts( $row['updated_at'] );
		$job->finished_at      = $ts( $row['finished_at'] );
		return $job;
	}
}
