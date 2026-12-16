<?php
/**
 * Named, expiring locks that survive across HTTP requests. Used to prevent
 * concurrent destructive operations (restore, migration import, recovery).
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

interface LockManager {

	public function acquire( string $name, string $owner, int $ttl_seconds ): bool;

	/** Extend a held lock. Returns false if the lock is no longer owned. */
	public function refresh( string $name, string $owner, int $ttl_seconds ): bool;

	public function release( string $name, string $owner ): void;

	/** @return array{owner: string, expires_at: int}|null */
	public function holder( string $name ): ?array;
}
