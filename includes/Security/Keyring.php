<?php
/**
 * Master keyring with key ids and rotation. Purpose-specific subkeys are
 * derived with HKDF so a single master key is never used directly.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class Keyring {

	public const KEY_BYTES = 32;

	/** @var array{active: string, keys: array<string, string>}|null */
	private ?array $data = null;

	public function __construct( private KeyStore $store ) {
	}

	/** Deterministic, non-secret identifier for a key (16 hex chars). */
	public static function key_id( string $raw_key ): string {
		return substr( hash( 'sha256', 'wpmai-key-id|' . $raw_key ), 0, 16 );
	}

	public function store(): KeyStore {
		return $this->store;
	}

	/** Load keys, generating the first key when the store is empty and writable. */
	private function data(): array {
		if ( null !== $this->data ) {
			return $this->data;
		}
		$data = $this->store->load();
		if ( null === $data ) {
			if ( ! $this->store->is_writable() ) {
				throw new CryptoException( 'No encryption key exists and the key store is not writable.' );
			}
			$key  = random_bytes( self::KEY_BYTES );
			$data = array(
				'active' => self::key_id( $key ),
				'keys'   => array( self::key_id( $key ) => $key ),
			);
			$this->store->save( $data );
		}
		$this->data = $data;
		return $data;
	}

	public function active_id(): string {
		return $this->data()['active'];
	}

	public function has( string $id ): bool {
		return isset( $this->data()['keys'][ $id ] );
	}

	/** @return list<string> */
	public function ids(): array {
		return array_keys( $this->data()['keys'] );
	}

	/**
	 * Derive a purpose-bound subkey.
	 *
	 * @param string $purpose e.g. "enc", "stream", "sign", "vault".
	 */
	public function subkey( string $purpose, ?string $id = null, string $salt = '' ): string {
		$data = $this->data();
		$id ??= $data['active'];
		if ( ! isset( $data['keys'][ $id ] ) ) {
			throw new CryptoException( sprintf( 'Encryption key %s is not available on this site.', $id ) );
		}
		return hash_hkdf( 'sha256', $data['keys'][ $id ], self::KEY_BYTES, 'wpmai-v1-' . $purpose, $salt );
	}

	/**
	 * Generate a new active key while keeping old keys for decryption.
	 *
	 * @return string New key id.
	 */
	public function rotate(): string {
		$data = $this->data();
		if ( ! $this->store->is_writable() ) {
			throw new CryptoException( 'The key store is read-only; keys cannot be rotated from the dashboard.' );
		}
		$key                     = random_bytes( self::KEY_BYTES );
		$id                      = self::key_id( $key );
		$data['keys'][ $id ]     = $key;
		$data['active']          = $id;
		$this->store->save( $data );
		$this->data = $data;
		return $id;
	}
}
