<?php
/**
 * Read-only key store holding a single in-memory key (e.g. derived from a
 * migration passphrase). Never written anywhere.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class StaticKeyStore implements KeyStore {

	public function __construct( private string $raw_key ) {
		if ( Keyring::KEY_BYTES !== strlen( $raw_key ) ) {
			throw new CryptoException( 'Invalid key length.' );
		}
	}

	public function load(): ?array {
		$id = Keyring::key_id( $this->raw_key );
		return array(
			'active' => $id,
			'keys'   => array( $id => $this->raw_key ),
		);
	}

	public function save( array $data ): void {
		throw new CryptoException( 'This key store is read-only.' );
	}

	public function is_writable(): bool {
		return false;
	}

	public function describe(): string {
		return 'passphrase-derived key';
	}
}
