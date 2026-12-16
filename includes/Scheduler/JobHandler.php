<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

interface JobHandler {

	public function type(): string;

	/**
	 * Perform a bounded amount of work, then return. Must be resumable from
	 * $job->checkpoint at any point (the process may die between steps).
	 * Call $context->should_yield() inside loops.
	 */
	public function step( Job $job, JobContext $context ): StepResult;

	/**
	 * Called once when the job ends as failed or cancelled: release resources,
	 * remove partial output, trigger rollback where applicable. Never delete
	 * verified backups or forensic evidence here.
	 */
	public function cleanup( Job $job, string $final_status ): void;
}
