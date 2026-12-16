<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

/**
 * Persists the keyring. Keys must never be stored inside backup archives
 * or inside the WordPress database (which is itself backed up).
 */
interface KeyStore {

	/**
	 * @return array{active: string, keys: array<string, string>}|null Raw 32-byte keys indexed by key id.
	 */
	public function load(): ?array;

	/**
	 * @param array{active: string, keys: array<string, string>} $data
	 */
	public function save( array $data ): void;

	public function is_writable(): bool;

	/** Human-readable description of where keys live (no secrets). */
	public function describe(): string;
}
