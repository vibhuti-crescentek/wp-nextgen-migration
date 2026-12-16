<?php
/**
 * Derives a master key from a migration passphrase.
 *
 * New packages always use PBKDF2-HMAC-SHA256 with 600,000 iterations: a
 * migration package must open on ANY destination host, and Argon2id needs the
 * native libsodium extension (WordPress's sodium_compat polyfill does not
 * implement it). Argon2id packages remain readable where libsodium exists.
 *
 * Parameters travel with the package (unsigned, but
 * wrong parameters only produce a wrong key, which fails the signature). They
 * are bounded on read so a crafted package cannot exhaust the server.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class PassphraseKdf {

	public const MIN_LENGTH       = 12;
	public const PBKDF2_ITER      = 600000;
	private const MAX_PBKDF2_ITER = 5000000;
	private const MAX_ARGON_MEM   = 268435456; // 256 MiB
	private const MAX_ARGON_OPS   = 10;

	/** @throws ValidationException */
	public static function assert_strength( string $passphrase ): void {
		if ( mb_strlen( $passphrase ) < self::MIN_LENGTH ) {
			throw new ValidationException( array( 'passphrase' => sprintf( 'The passphrase must be at least %d characters.', self::MIN_LENGTH ) ) );
		}
		if ( count( array_unique( preg_split( '//u', $passphrase, -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) ) < 5 ) {
			throw new ValidationException( array( 'passphrase' => 'The passphrase is too repetitive.' ) );
		}
	}

	/** Fresh parameters for a new package. @return array<string, mixed> */
	public static function new_params(): array {
		$salt = base64_encode( random_bytes( 16 ) );
		return array(
			'alg'  => 'pbkdf2-sha256',
			'iter' => self::PBKDF2_ITER,
			'salt' => $salt,
		);
	}

	public static function argon_available(): bool {
		// The sodium_compat polyfill defines the function but cannot run Argon2.
		return extension_loaded( 'sodium' ) && function_exists( 'sodium_crypto_pwhash' ) && defined( 'SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13' );
	}

	/**
	 * @param array<string, mixed> $params
	 * @return string 32-byte key
	 * @throws CryptoException
	 */
	public static function derive( string $passphrase, array $params ): string {
		$salt = base64_decode( (string) ( $params['salt'] ?? '' ), true );
		if ( false === $salt || strlen( $salt ) < 16 || strlen( $salt ) > 64 ) {
			throw new CryptoException( 'Invalid key-derivation salt.' );
		}
		switch ( $params['alg'] ?? '' ) {
			case 'pbkdf2-sha256':
				$iter = (int) ( $params['iter'] ?? 0 );
				if ( $iter < 100000 || $iter > self::MAX_PBKDF2_ITER ) {
					throw new CryptoException( 'Unsupported key-derivation parameters.' );
				}
				return hash_pbkdf2( 'sha256', $passphrase, $salt, $iter, Keyring::KEY_BYTES, true );

			case 'argon2id13':
				if ( ! self::argon_available() ) {
					throw new CryptoException( 'This package was protected with Argon2id, which this server\'s PHP does not support (libsodium missing).' );
				}
				$ops = (int) ( $params['ops'] ?? 0 );
				$mem = (int) ( $params['mem'] ?? 0 );
				if ( $ops < 1 || $ops > self::MAX_ARGON_OPS || $mem < 8388608 || $mem > self::MAX_ARGON_MEM || 16 !== strlen( $salt ) ) {
					throw new CryptoException( 'Unsupported key-derivation parameters.' );
				}
				try {
					return sodium_crypto_pwhash( Keyring::KEY_BYTES, $passphrase, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13 );
				} catch ( \Throwable $e ) {
					throw new CryptoException( 'Argon2id key derivation failed: ' . $e->getMessage() );
				}
		}
		throw new CryptoException( 'Unknown key-derivation algorithm.' );
	}

	/** A read-only keyring holding exactly one key. */
	public static function keyring( string $raw_key ): Keyring {
		return new Keyring( new StaticKeyStore( $raw_key ) );
	}
}
