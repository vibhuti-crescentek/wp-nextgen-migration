<?php
/**
 * Executes queued jobs within a time budget. Safe to invoke from WP-Cron,
 * loopback requests, server cron or WP-CLI; overlapping runners are
 * serialized by the "worker" lock and jobs are leased individually.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Logger\Logger;

final class JobRunner {

	public const WORKER_LOCK  = 'worker';
	public const LEASE        = 120;
	public const MAX_BACKOFF  = 3600;
	public const BASE_BACKOFF = 30;

	/** @var callable(): float */
	private $timer;

	/**
	 * @param callable(): float|null $timer
	 */
	public function __construct(
		private JobRepository $jobs,
		private HandlerRegistry $handlers,
		private LockManager $locks,
		private Logger $logger,
		private Clock $clock,
		?callable $timer = null,
		private int $memory_limit_bytes = 0
	) {
		$this->timer = $timer ?? static fn(): float => microtime( true );
	}

	/**
	 * Run jobs until the budget is spent or the queue is empty.
	 *
	 * @return int Number of steps executed.
	 */
	public function run( float $budget_seconds ): int {
		$worker_id = 'w-' . bin2hex( random_bytes( 8 ) );
		$deadline  = ( $this->timer )() + $budget_seconds;

		if ( ! $this->locks->acquire( self::WORKER_LOCK, $worker_id, (int) ceil( $budget_seconds ) + 60 ) ) {
			return 0; // Another worker is active.
		}

		$steps = 0;
		try {
			while ( ( $this->timer )() < $deadline ) {
				$job = $this->jobs->claim_next( $worker_id, self::LEASE );
				if ( ! $job ) {
					break;
				}
				$steps += $this->process( $job, $worker_id, $deadline );
			}
		} finally {
			$this->locks->release( self::WORKER_LOCK, $worker_id );
		}
		return $steps;
	}

	/**
	 * Run one specific job now, in this request, until it finishes or the
	 * budget runs out (e.g. a pre-update backup that must complete before the
	 * update proceeds). Waits briefly for a busy worker.
	 *
	 * @return bool True if the job reached a terminal state.
	 */
	public function run_one( int $job_id, float $budget_seconds ): bool {
		$worker_id = 'w-' . bin2hex( random_bytes( 8 ) );
		$deadline  = ( $this->timer )() + $budget_seconds;
		while ( ! $this->locks->acquire( self::WORKER_LOCK, $worker_id, (int) ceil( $budget_seconds ) + 60 ) ) {
			if ( ( $this->timer )() >= $deadline ) {
				return false;
			}
			usleep( 250000 );
		}
		try {
			while ( ( $this->timer )() < $deadline ) {
				$job = $this->jobs->claim( $job_id, $worker_id, self::LEASE );
				if ( ! $job ) {
					break;
				}
				$this->process( $job, $worker_id, $deadline );
			}
		} finally {
			$this->locks->release( self::WORKER_LOCK, $worker_id );
		}
		$job = $this->jobs->find( $job_id );
		return $job && $job->is_terminal();
	}

	private function process( Job $job, string $worker_id, float $deadline ): int {
		$now = $this->clock->now();

		// Graceful yields put jobs back to "queued", so a claimable job that is
		// still "running" had its lease expire: its worker died mid-step.
		if ( Job::RUNNING === $job->status ) {
			++$job->attempts;
			$this->logger->warning( 'jobs', sprintf( 'Job %d (%s) resumed after an interrupted worker.', $job->id, $job->type ), array( 'job_id' => $job->id, 'attempts' => $job->attempts ) );
			if ( $job->attempts >= $job->max_attempts ) {
				$this->finish( $job, Job::FAILED, 'The job was interrupted too many times and has been stopped. Check server time and memory limits.' );
				return 0;
			}
		}

		$handler = $this->handlers->get( $job->type );
		if ( ! $handler ) {
			$this->finish( $job, Job::FAILED, sprintf( 'No handler is registered for job type "%s".', $job->type ) );
			return 0;
		}

		if ( null === $job->started_at ) {
			$job->started_at = $now;
		}
		$job->status       = Job::RUNNING;
		$job->locked_by    = $worker_id;
		$job->locked_until = $now + self::LEASE;
		$this->jobs->save( $job );

		$steps = 0;
		while ( true ) {
			if ( $this->is_cancel_requested( $job ) ) {
				$this->finish( $job, Job::CANCELLED, 'Cancelled by user.', $handler );
				return $steps;
			}

			$context = new JobContext( $deadline, $this->logger, $this->memory_limit_bytes, $this->timer );
			try {
				$result = $handler->step( $job, $context );
			} catch ( \Throwable $e ) {
				$result = StepResult::fail( $e->getMessage(), true, $job->checkpoint );
				$this->logger->error( 'jobs', sprintf( 'Job %d step threw %s: %s', $job->id, get_class( $e ), $e->getMessage() ), array( 'job_id' => $job->id, 'file' => basename( $e->getFile() ) . ':' . $e->getLine() ) );
			}
			++$steps;

			if ( $result->checkpoint ) {
				$job->checkpoint = $result->checkpoint;
			}
			if ( null !== $result->progress ) {
				$job->progress = max( 0.0, min( 100.0, $result->progress ) );
			}
			if ( '' !== $result->message ) {
				$job->message = $result->message;
			}

			if ( StepResult::COMPLETE === $result->outcome ) {
				$this->finish( $job, Job::COMPLETED, $result->message );
				$this->logger->info( 'jobs', sprintf( 'Job %d (%s) completed.', $job->id, $job->type ), array( 'job_id' => $job->id ) );
				return $steps;
			}

			if ( StepResult::FAIL === $result->outcome ) {
				++$job->attempts;
				if ( $result->retryable && $job->attempts < $job->max_attempts ) {
					$delay              = min( self::MAX_BACKOFF, self::BASE_BACKOFF * ( 2 ** ( $job->attempts - 1 ) ) );
					$job->status        = Job::QUEUED;
					$job->error         = $result->message;
					$job->message       = sprintf( 'Retrying in %d seconds (attempt %d of %d).', $delay, $job->attempts + 1, $job->max_attempts );
					$job->available_at  = $this->clock->now() + $delay;
					$job->locked_by     = null;
					$job->locked_until  = null;
					$this->jobs->save( $job );
					$this->logger->warning( 'jobs', sprintf( 'Job %d failed and will retry: %s', $job->id, $result->message ), array( 'job_id' => $job->id ) );
				} else {
					$this->finish( $job, Job::FAILED, $result->message, $handler );
					$this->logger->error( 'jobs', sprintf( 'Job %d (%s) failed: %s', $job->id, $job->type, $result->message ), array( 'job_id' => $job->id ) );
				}
				return $steps;
			}

			if ( StepResult::WAIT === $result->outcome ) {
				// Waiting on something else (e.g. another job): re-queue for later without
				// counting an attempt, and free this worker for the other jobs.
				$job->status       = Job::QUEUED;
				$job->available_at = $this->clock->now() + max( 1, $result->wait_seconds );
				$job->locked_by    = null;
				$job->locked_until = null;
				$this->jobs->save( $job );
				return $steps;
			}

			// CONTINUE: persist checkpoint before doing anything else.
			if ( ( $this->timer )() >= $deadline ) {
				// Graceful yield: release the lease so any later runner resumes immediately.
				$job->status       = Job::QUEUED;
				$job->locked_by    = null;
				$job->locked_until = null;
				$this->jobs->save( $job );
				return $steps;
			}
			$job->locked_until = $this->clock->now() + self::LEASE;
			$this->jobs->save( $job );
		}
	}

	private function is_cancel_requested( Job $job ): bool {
		$fresh = $this->jobs->find( $job->id );
		return $fresh && $fresh->cancel_requested;
	}

	private function finish( Job $job, string $status, string $message, ?JobHandler $handler = null ): void {
		$job->status       = $status;
		$job->finished_at  = $this->clock->now();
		$job->locked_by    = null;
		$job->locked_until = null;
		if ( Job::COMPLETED === $status ) {
			$job->progress = 100.0;
			$job->error    = null;
			$job->message  = '' !== $message ? $message : 'Completed.';
		} else {
			$job->error   = $message;
			$job->message = $message;
		}
		$this->jobs->save( $job );

		if ( $handler && Job::COMPLETED !== $status ) {
			try {
				$handler->cleanup( $job, $status );
			} catch ( \Throwable $e ) {
				$this->logger->error( 'jobs', sprintf( 'Cleanup for job %d failed: %s', $job->id, $e->getMessage() ), array( 'job_id' => $job->id ) );
			}
		}
	}
}
