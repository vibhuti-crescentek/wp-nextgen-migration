<?php
/**
 * Change detection for incremental/differential backups (a Pro feature).
 *
 * Lite only defines this seam: it writes the archive parts (files, index,
 * deleted list) and can always READ and restore incremental chains, but the
 * decisions that make a backup incremental — which earlier backups form the
 * base chain, loading their file state, and deciding what is unchanged or
 * deleted — live in the Pro add-on, which supplies an implementation through
 * the "wpngm_change_tracker" filter. Without one every backup is full.
 *
 * All methods are resumable: state lives in the caller's checkpoint ($inc)
 * and in the per-job work table, never in the object.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

interface ChangeTracker {

	/**
	 * The chain an incremental/differential backup builds on, oldest first,
	 * or an empty list when no complete, verified base exists (→ full backup).
	 *
	 * @param list<string> $components
	 * @return list<int> backup ids
	 */
	public function chain( array $components, string $mode, ?int $schedule_id ): array;

	/** Prepare the per-job work table. */
	public function begin( int $job_id ): void;

	/**
	 * Load the base chain's file state into the work table, yielding when
	 * $yield() returns true. Returns the updated $inc with 'done' => true
	 * once everything is loaded.
	 *
	 * @param array<string, mixed> $inc
	 * @param callable(): bool     $yield
	 * @return array<string, mixed>
	 */
	public function load_base( int $job_id, array $inc, callable $yield ): array;

	/** Same archive path, size and modification time as in the base chain. */
	public function is_unchanged( int $job_id, string $name, int $size, int $mtime ): bool;

	/** @param list<string> $names archive paths present in this backup's scan */
	public function mark_seen( int $job_id, array $names ): void;

	/**
	 * A page of base-chain paths not seen in this scan (deletion candidates).
	 *
	 * @return array{names: list<string>, cursor: string}
	 */
	public function unseen( int $job_id, string $cursor ): array;
}
