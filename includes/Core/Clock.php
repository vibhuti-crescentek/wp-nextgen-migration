<?php
/**
 * Clock abstraction so time-dependent logic is testable.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

class Clock {

	private ?int $frozen = null;

	public static function frozen( int $timestamp ): self {
		$clock         = new self();
		$clock->frozen = $timestamp;
		return $clock;
	}

	public function now(): int {
		return $this->frozen ?? time();
	}

	public function advance( int $seconds ): void {
		if ( null === $this->frozen ) {
			throw new \LogicException( 'Only a frozen clock can be advanced.' );
		}
		$this->frozen += $seconds;
	}

	/** MySQL DATETIME string in UTC. */
	public function mysql( ?int $timestamp = null ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp ?? $this->now() );
	}
}
