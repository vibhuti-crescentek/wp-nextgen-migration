<?php
/**
 * Outcome of one bounded unit of job work.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

final class StepResult {

	public const CONTINUE = 'continue';
	public const COMPLETE = 'complete';
	public const FAIL     = 'fail';
	public const WAIT     = 'wait';

	/** Seconds to wait before the job is run again (WAIT only). */
	public int $wait_seconds = 0;

	/**
	 * @param array<string, mixed> $checkpoint
	 */
	private function __construct(
		public string $outcome,
		public array $checkpoint,
		public ?float $progress,
		public string $message,
		public bool $retryable = false
	) {
	}

	/** More work remains. The checkpoint must be enough to resume after a crash. */
	public static function continue( array $checkpoint, ?float $progress = null, string $message = '' ): self {
		return new self( self::CONTINUE, $checkpoint, $progress, $message );
	}

	public static function complete( string $message = '', array $checkpoint = array() ): self {
		return new self( self::COMPLETE, $checkpoint, 100.0, $message );
	}

	/**
	 * Nothing to do until something else happens (e.g. another job finishes).
	 * The job is re-queued after $seconds without using up a retry attempt.
	 */
	public static function wait( int $seconds, array $checkpoint, string $message = '' ): self {
		$r               = new self( self::WAIT, $checkpoint, null, $message );
		$r->wait_seconds = $seconds;
		return $r;
	}

	/** Explicit failure. Retryable failures are re-queued with backoff until max_attempts. */
	public static function fail( string $message, bool $retryable = false, array $checkpoint = array() ): self {
		return new self( self::FAIL, $checkpoint, null, $message, $retryable );
	}
}
