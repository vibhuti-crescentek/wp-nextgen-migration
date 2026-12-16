<?php
/**
 * Read-only key store backed by a base64 value defined in wp-config.php:
 *
 *   define( 'WPNGM_MASTER_KEY', 'base64-of-32-random-bytes' );
 *
 * Optionally, previous keys can be supplied for decryption of older data:
 *
 *   define( 'WPNGM_PREVIOUS_KEYS', 'b64key1,b64key2' );
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class ConstantKeyStore implements KeyStore {

	public function __construct( private string $active_b64, private string $previous_b64 = '' ) {
	}

	public function load(): ?array {
		$active = base64_decode( trim( $this->active_b64 ), true );
		if ( false === $active || Keyring::KEY_BYTES !== strlen( $active ) ) {
			throw new CryptoException( 'WPNGM_MASTER_KEY must be base64 of exactly 32 bytes.' );
		}
		$keys = array( Keyring::key_id( $active ) => $active );
		foreach ( array_filter( array_map( 'trim', explode( ',', $this->previous_b64 ) ) ) as $b64 ) {
			$key = base64_decode( $b64, true );
			if ( false === $key || Keyring::KEY_BYTES !== strlen( $key ) ) {
				throw new CryptoException( 'WPNGM_PREVIOUS_KEYS contains an invalid key.' );
			}
			$keys[ Keyring::key_id( $key ) ] = $key;
		}
		return array(
			'active' => Keyring::key_id( $active ),
			'keys'   => $keys,
		);
	}

	public function save( array $data ): void {
		throw new CryptoException( 'Keys defined in wp-config.php are read-only. Rotate them by editing wp-config.php.' );
	}

	public function is_writable(): bool {
		return false;
	}

	public function describe(): string {
		return 'constant:WPNGM_MASTER_KEY';
	}
}
