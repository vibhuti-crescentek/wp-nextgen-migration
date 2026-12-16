<?php
/**
 * HMAC-SHA256 signatures over canonical JSON (recursively sorted keys).
 * Used for backup manifests and other integrity-critical documents.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class ManifestSigner {

	public const ALGORITHM = 'hmac-sha256';

	public function __construct( private Keyring $keyring ) {
	}

	/**
	 * @param array<mixed> $document
	 * @return array{algorithm: string, key_id: string, value: string}
	 */
	public function sign( array $document ): array {
		$key_id = $this->keyring->active_id();
		return array(
			'algorithm' => self::ALGORITHM,
			'key_id'    => $key_id,
			'value'     => hash_hmac( 'sha256', self::canonicalize( $document ), $this->keyring->subkey( 'sign', $key_id ) ),
		);
	}

	/**
	 * @param array<mixed>                                         $document
	 * @param array{algorithm?: string, key_id?: string, value?: string} $signature
	 */
	public function verify( array $document, array $signature ): bool {
		if ( self::ALGORITHM !== ( $signature['algorithm'] ?? null ) || ! isset( $signature['key_id'], $signature['value'] ) ) {
			return false;
		}
		if ( ! $this->keyring->has( (string) $signature['key_id'] ) ) {
			throw new CryptoException( 'The signing key for this document is not available on this site.' );
		}
		$expected = hash_hmac( 'sha256', self::canonicalize( $document ), $this->keyring->subkey( 'sign', (string) $signature['key_id'] ) );
		return hash_equals( $expected, (string) $signature['value'] );
	}

	/** Deterministic JSON: associative keys sorted at every level, lists keep order. */
	public static function canonicalize( array $document ): string {
		$json = json_encode( self::sort( $document ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR );
		return $json;
	}

	private static function sort( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $k => $v ) {
			$value[ $k ] = self::sort( $v );
		}
		return $value;
	}
}
