<?php
/**
 * A remote (or secondary local) place to keep backup copies.
 *
 * Transfers are resumable state machines: *_start() returns a plain array
 * state (stored in the job checkpoint), each *_step() moves one bounded
 * chunk and returns the new state, until $state['done']. An interrupted
 * transfer continues from the last completed chunk.
 *
 * Paths are relative to the destination's root ("site/uuid/file"), with
 * forward slashes; adapters must reject traversal.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

interface StorageAdapter {

	/** Prove read/write/delete access with a small probe file. @throws RemoteException */
	public function test(): void;

	/** @return array<string, mixed> */
	public function upload_start( string $local, string $remote ): array;

	/** @param array<string, mixed> $state @return array<string, mixed> */
	public function upload_step( array $state ): array;

	/** Give up an unfinished upload and free remote resources. @param array<string, mixed> $state */
	public function upload_abort( array $state ): void;

	/** @return array<string, mixed> */
	public function download_start( string $remote, string $local ): array;

	/** @param array<string, mixed> $state @return array<string, mixed> */
	public function download_step( array $state ): array;

	/**
	 * Files under a prefix (recursive).
	 *
	 * @return list<array{path: string, size: int}>
	 */
	public function list( string $prefix ): array;

	public function delete( string $remote ): void;

	/** Remote size in bytes, or null if absent. */
	public function size( string $remote ): ?int;

	/**
	 * @return array{resume: bool, immutable: bool, usage: bool}
	 */
	public function capabilities(): array;

	/** Used/total bytes when the service reports them. @return array{used: ?int, total: ?int}|null */
	public function usage(): ?array;
}
