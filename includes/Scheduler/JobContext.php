<?php
/**
 * Execution budget passed to handlers.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

use WPNextGenMigration\Logger\Logger;

final class JobContext {

	/** @var callable(): float */
	private $timer;

	/**
	 * @param callable(): float|null $timer Returns current time in seconds (microtime).
	 */
	public function __construct(
		private float $deadline,
		private Logger $logger,
		private int $memory_limit_bytes = 0,
		?callable $timer = null
	) {
		$this->timer = $timer ?? static fn(): float => microtime( true );
	}

	/** True when the handler should save a checkpoint and return. */
	public function should_yield(): bool {
		if ( ( $this->timer )() >= $this->deadline ) {
			return true;
		}
		// Yield at 80% of the memory limit so a step never fatals on OOM.
		return $this->memory_limit_bytes > 0 && memory_get_usage( true ) > 0.8 * $this->memory_limit_bytes;
	}

	public function seconds_left(): float {
		return max( 0.0, $this->deadline - ( $this->timer )() );
	}

	public function logger(): Logger {
		return $this->logger;
	}
}
