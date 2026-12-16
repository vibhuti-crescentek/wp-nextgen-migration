<?php
/**
 * Stores the keyring in a PHP-guarded file, outside the backup storage
 * directory and excluded from file backups.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class FileKeyStore implements KeyStore {

	private const GUARD = "<?php exit; ?>\n";

	public function __construct( private string $path ) {
	}

	public function path(): string {
		return $this->path;
	}

	public function load(): ?array {
		if ( ! is_file( $this->path ) ) {
			return null;
		}
		$raw = file_get_contents( $this->path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $raw || ! str_starts_with( $raw, self::GUARD ) ) {
			throw new CryptoException( 'Key file is unreadable or malformed.' );
		}
		$data = json_decode( substr( $raw, strlen( self::GUARD ) ), true );
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? null ) || ! isset( $data['active'], $data['keys'] ) || ! is_array( $data['keys'] ) ) {
			throw new CryptoException( 'Key file is malformed.' );
		}
		$keys = array();
		foreach ( $data['keys'] as $id => $b64 ) {
			$key = base64_decode( (string) $b64, true );
			if ( false === $key || Keyring::KEY_BYTES !== strlen( $key ) ) {
				throw new CryptoException( 'Key file contains an invalid key.' );
			}
			$keys[ (string) $id ] = $key;
		}
		if ( ! isset( $keys[ $data['active'] ] ) ) {
			throw new CryptoException( 'Key file active key is missing.' );
		}
		return array(
			'active' => (string) $data['active'],
			'keys'   => $keys,
		);
	}

	public function save( array $data ): void {
		$dir = dirname( $this->path );
		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			throw new CryptoException( 'Unable to create key directory.' );
		}
		$encoded = array();
		foreach ( $data['keys'] as $id => $key ) {
			$encoded[ $id ] = base64_encode( $key );
		}
		$json = json_encode(
			array(
				'v'      => 1,
				'active' => $data['active'],
				'keys'   => $encoded,
			)
		);
		$tmp = $this->path . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		if ( false === file_put_contents( $tmp, self::GUARD . $json, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			throw new CryptoException( 'Unable to write key file.' );
		}
		@chmod( $tmp, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! rename( $tmp, $this->path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			throw new CryptoException( 'Unable to move key file into place.' );
		}
	}

	public function is_writable(): bool {
		$dir = dirname( $this->path );
		return is_file( $this->path ) ? is_writable( $this->path ) : ( is_dir( $dir ) ? is_writable( $dir ) : is_writable( dirname( $dir ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public function describe(): string {
		return 'file:' . $this->path;
	}
}
