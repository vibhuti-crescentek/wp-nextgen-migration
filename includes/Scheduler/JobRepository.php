<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

interface JobRepository {

	/** @param array<string, mixed> $payload */
	public function create( string $type, array $payload, int $created_by = 0, int $priority = 10, int $max_attempts = 3, int $delay_seconds = 0 ): Job;

	public function find( int $id ): ?Job;

	/**
	 * Atomically lease the next runnable job: queued, or running with an
	 * expired lease (crashed worker), and available_at <= now.
	 */
	public function claim_next( string $worker_id, int $lease_seconds ): ?Job;

	/** Atomically lease one specific job if it is runnable now; null otherwise. */
	public function claim( int $id, string $worker_id, int $lease_seconds ): ?Job;

	/** Persist all mutable fields. Lease fields are written as set on the job. */
	public function save( Job $job ): void;

	public function request_cancel( int $id ): bool;

	/** True if an unfinished job of this type exists. */
	public function has_active( string $type ): bool;

	/** @return list<Job> */
	public function recent( int $limit = 20 ): array;
}
