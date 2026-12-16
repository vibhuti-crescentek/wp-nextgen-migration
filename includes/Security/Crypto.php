<?php
/**
 * AES-256-GCM authenticated encryption for small values (credentials,
 * settings secrets, manifests). Use StreamCipher for files.
 *
 * Binary envelope:
 *   0x01 | key-id length (1) | key id | nonce (12) | tag (16) | ciphertext
 *
 * The version byte and key id are bound into the AAD, so they cannot be
 * swapped without detection.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class Crypto {

	public const CIPHER    = 'aes-256-gcm';
	public const VERSION   = 1;
	public const NONCE_LEN = 12;
	public const TAG_LEN   = 16;

	public function __construct( private Keyring $keyring ) {
	}

	public static function is_supported(): bool {
		return extension_loaded( 'openssl' ) && in_array( self::CIPHER, openssl_get_cipher_methods(), true );
	}

	public function keyring(): Keyring {
		return $this->keyring;
	}

	public function encrypt( string $plaintext, string $aad = '' ): string {
		self::assert_supported();
		$key_id = $this->keyring->active_id();
		$header = chr( self::VERSION ) . chr( strlen( $key_id ) ) . $key_id;
		$nonce  = random_bytes( self::NONCE_LEN );
		$tag    = '';
		$cipher = openssl_encrypt(
			$plaintext,
			self::CIPHER,
			$this->keyring->subkey( 'enc', $key_id ),
			OPENSSL_RAW_DATA,
			$nonce,
			$tag,
			$header . $aad,
			self::TAG_LEN
		);
		if ( false === $cipher ) {
			throw new CryptoException( 'Encryption failed.' );
		}
		return $header . $nonce . $tag . $cipher;
	}

	public function decrypt( string $envelope, string $aad = '' ): string {
		self::assert_supported();
		if ( strlen( $envelope ) < 2 || self::VERSION !== ord( $envelope[0] ) ) {
			throw new CryptoException( 'Unsupported or corrupted encrypted value.' );
		}
		$id_len = ord( $envelope[1] );
		$min    = 2 + $id_len + self::NONCE_LEN + self::TAG_LEN;
		if ( strlen( $envelope ) < $min ) {
			throw new CryptoException( 'Encrypted value is truncated.' );
		}
		$key_id = substr( $envelope, 2, $id_len );
		$header = substr( $envelope, 0, 2 + $id_len );
		$nonce  = substr( $envelope, 2 + $id_len, self::NONCE_LEN );
		$tag    = substr( $envelope, 2 + $id_len + self::NONCE_LEN, self::TAG_LEN );
		$cipher = substr( $envelope, $min );

		$plain = openssl_decrypt(
			$cipher,
			self::CIPHER,
			$this->keyring->subkey( 'enc', $key_id ),
			OPENSSL_RAW_DATA,
			$nonce,
			$tag,
			$header . $aad
		);
		if ( false === $plain ) {
			throw new CryptoException( 'Decryption failed: the data was modified or the wrong key was used.' );
		}
		return $plain;
	}

	/** Text-safe variant for database/option storage. */
	public function encrypt_string( string $plaintext, string $aad = '' ): string {
		return 'wpmai:' . base64_encode( $this->encrypt( $plaintext, $aad ) );
	}

	public function decrypt_string( string $value, string $aad = '' ): string {
		if ( ! str_starts_with( $value, 'wpmai:' ) ) {
			throw new CryptoException( 'Value is not an encrypted WP NextGEN Migration string.' );
		}
		$raw = base64_decode( substr( $value, 6 ), true );
		if ( false === $raw ) {
			throw new CryptoException( 'Encrypted string is not valid base64.' );
		}
		return $this->decrypt( $raw, $aad );
	}

	/** Key id an envelope was encrypted with (non-secret). */
	public static function envelope_key_id( string $envelope ): ?string {
		if ( strlen( $envelope ) < 2 || self::VERSION !== ord( $envelope[0] ) ) {
			return null;
		}
		return substr( $envelope, 2, ord( $envelope[1] ) );
	}

	public static function assert_supported(): void {
		if ( ! self::is_supported() ) {
			throw new CryptoException( 'The OpenSSL extension with AES-256-GCM support is required for encryption.' );
		}
	}
}
