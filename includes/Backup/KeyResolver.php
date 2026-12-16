<?php
/**
 * Chooses the keys for a backup.
 *
 * Site backups use the site keyring. Portable backups (migration packages)
 * use a key derived from a passphrase; the derived key is kept locally only
 * in encrypted form (site key, bound to the backup UUID), so this site can
 * re-verify and use the package without asking for the passphrase again.
 * The passphrase itself is never stored.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Security\Crypto;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\ManifestSigner;
use WPNextGenMigration\Security\PassphraseKdf;

final class KeyResolver {

	public function __construct( private Keyring $site, private Crypto $crypto ) {
	}

	public function site_keyring(): Keyring {
		return $this->site;
	}

	/** @param array<string, mixed> $backup Registry row. */
	public function keyring_for( array $backup ): Keyring {
		if ( empty( $backup['portable'] ) ) {
			return $this->site;
		}
		if ( empty( $backup['key_material'] ) ) {
			throw new BackupException( __( 'The key for this migration package is not available on this site.', 'wp-nextgen-migration' ), 409 );
		}
		return PassphraseKdf::keyring( $this->unwrap( (string) $backup['key_material'], (string) $backup['uuid'] ) );
	}

	/** @param array<string, mixed> $backup */
	public function signer_for( array $backup ): ManifestSigner {
		return new ManifestSigner( $this->keyring_for( $backup ) );
	}

	/** Encrypt a derived key for storage in the registry. */
	public function wrap( string $raw_key, string $uuid ): string {
		return $this->crypto->encrypt_string( $raw_key, 'wpmai-portable-key:' . $uuid );
	}

	private function unwrap( string $wrapped, string $uuid ): string {
		return $this->crypto->decrypt_string( $wrapped, 'wpmai-portable-key:' . $uuid );
	}
}
