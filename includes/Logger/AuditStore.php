<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Logger;

interface AuditStore {

	/** Run $fn while holding an exclusive append lock. */
	public function with_lock( callable $fn ): mixed;

	/** Hash of the most recent entry, or null if the log is empty. */
	public function last_hash(): ?string;

	/** @param array<string, mixed> $row Must include prev_hash and hash. */
	public function append( array $row ): int;

	/**
	 * Iterate entries in id order, in bounded batches.
	 *
	 * @param callable(array<string, mixed>): bool $fn Return false to stop.
	 */
	public function each( callable $fn, int $batch = 500 ): void;

	/** Hash recorded out-of-band (outside the table) for truncation detection. */
	public function head_pointer(): ?string;

	public function set_head_pointer( string $hash ): void;
}
