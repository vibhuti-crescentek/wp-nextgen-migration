<?php
/**
 * Bounded-memory, chunked AES-256-GCM file encryption (STREAM construction).
 *
 * File layout:
 *   magic "WPMAIENC" (8) | version (1) | key-id length (1) | key id |
 *   chunk size uint32 BE (4) | salt (16)
 *   then repeated records:
 *   flag (1: 0x00 = more, 0x01 = final) | ciphertext length uint32 BE (4) | ciphertext | tag (16)
 *
 * A per-file key is derived from the stream subkey and the random salt, so
 * the deterministic nonce (record counter) is never reused under one key.
 * Each record's AAD binds header, counter and final flag: reordering,
 * truncation, extension and header tampering are all detected.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class StreamCipher {

	public const MAGIC              = 'WPMAIENC';
	public const VERSION            = 1;
	public const DEFAULT_CHUNK_SIZE = 1048576;
	public const MAX_CHUNK_SIZE     = 16777216;

	private const SALT_LEN = 16;

	public function __construct( private Keyring $keyring, private int $chunk_size = self::DEFAULT_CHUNK_SIZE ) {
		if ( $chunk_size < 1024 || $chunk_size > self::MAX_CHUNK_SIZE ) {
			throw new \InvalidArgumentException( 'Chunk size must be between 1 KiB and 16 MiB.' );
		}
	}

	/** True when the file begins with the encrypted-stream magic bytes. */
	public static function is_encrypted_file( string $path ): bool {
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			return false;
		}
		$magic = fread( $fh, strlen( self::MAGIC ) ); // phpcs:ignore
		fclose( $fh ); // phpcs:ignore
		return self::MAGIC === $magic;
	}

	public function encrypt_file( string $source, string $destination, string $aad = '' ): void {
		Crypto::assert_supported();
		$in = $this->open( $source, 'rb' );
		$tmp = $destination . '.part';
		$out = $this->open( $tmp, 'wb' );

		try {
			$key_id = $this->keyring->active_id();
			$salt   = random_bytes( self::SALT_LEN );
			$header = self::MAGIC . chr( self::VERSION ) . chr( strlen( $key_id ) ) . $key_id . pack( 'N', $this->chunk_size ) . $salt;
			$key    = $this->keyring->subkey( 'stream', $key_id, $salt );
			$this->write( $out, $header );

			$counter = 0;
			$current = $this->read_full( $in, $this->chunk_size );
			while ( true ) {
				$next  = '' === $current ? '' : $this->read_full( $in, $this->chunk_size );
				$final = '' === $next;
				$tag   = '';
				$ct    = openssl_encrypt( $current, Crypto::CIPHER, $key, OPENSSL_RAW_DATA, $this->nonce( $counter ), $tag, $this->aad( $header, $counter, $final, $aad ), Crypto::TAG_LEN );
				if ( false === $ct ) {
					throw new CryptoException( 'Encryption failed.' );
				}
				$this->write( $out, chr( $final ? 1 : 0 ) . pack( 'N', strlen( $ct ) ) . $ct . $tag );
				if ( $final ) {
					break;
				}
				$current = $next;
				++$counter;
			}
			fclose( $in ); // phpcs:ignore
			$in = null;
			$this->close_and_commit( $out, $tmp, $destination );
			$out = null;
		} finally {
			if ( $in ) {
				fclose( $in ); // phpcs:ignore
			}
			if ( $out ) {
				fclose( $out ); // phpcs:ignore
				@unlink( $tmp ); // phpcs:ignore
			}
		}
	}

	public function decrypt_file( string $source, string $destination, string $aad = '' ): void {
		Crypto::assert_supported();
		$in  = $this->open( $source, 'rb' );
		$tmp = $destination . '.part';
		$out = $this->open( $tmp, 'wb' );

		try {
			$fixed = $this->read_exact( $in, strlen( self::MAGIC ) + 2, 'header' );
			if ( ! str_starts_with( $fixed, self::MAGIC ) || self::VERSION !== ord( $fixed[8] ) ) {
				throw new CryptoException( 'Not an encrypted WP NextGEN Migration file, or unsupported version.' );
			}
			$key_id = $this->read_exact( $in, ord( $fixed[9] ), 'key id' );
			$rest   = $this->read_exact( $in, 4 + self::SALT_LEN, 'header' );
			$header = $fixed . $key_id . $rest;
			$chunk  = unpack( 'N', substr( $rest, 0, 4 ) )[1];
			if ( $chunk < 1 || $chunk > self::MAX_CHUNK_SIZE ) {
				throw new CryptoException( 'Encrypted file declares an invalid chunk size.' );
			}
			$key = $this->keyring->subkey( 'stream', $key_id, substr( $rest, 4 ) );

			$counter = 0;
			while ( true ) {
				$rec_head = fread( $in, 5 ); // phpcs:ignore
				if ( false === $rec_head || 5 !== strlen( $rec_head ) ) {
					throw new CryptoException( 'Encrypted file is truncated (missing final record).' );
				}
				$flag = ord( $rec_head[0] );
				$len  = unpack( 'N', substr( $rec_head, 1 ) )[1];
				if ( $flag > 1 || $len > $chunk ) {
					throw new CryptoException( 'Encrypted file record is malformed.' );
				}
				$ct    = $len > 0 ? $this->read_exact( $in, $len, 'record' ) : '';
				$tag   = $this->read_exact( $in, Crypto::TAG_LEN, 'tag' );
				$final = 1 === $flag;
				$plain = openssl_decrypt( $ct, Crypto::CIPHER, $key, OPENSSL_RAW_DATA, $this->nonce( $counter ), $tag, $this->aad( $header, $counter, $final, $aad ) );
				if ( false === $plain ) {
					throw new CryptoException( sprintf( 'Authentication failed at record %d: the file was modified or the wrong key was used.', $counter ) );
				}
				$this->write( $out, $plain );
				if ( $final ) {
					if ( '' !== (string) fread( $in, 1 ) ) { // phpcs:ignore
						throw new CryptoException( 'Encrypted file has unexpected trailing data.' );
					}
					break;
				}
				++$counter;
			}
			fclose( $in ); // phpcs:ignore
			$in = null;
			$this->close_and_commit( $out, $tmp, $destination );
			$out = null;
		} finally {
			if ( $in ) {
				fclose( $in ); // phpcs:ignore
			}
			if ( $out ) {
				fclose( $out ); // phpcs:ignore
				@unlink( $tmp ); // phpcs:ignore
			}
		}
	}

	private function nonce( int $counter ): string {
		return "\0\0\0\0" . pack( 'J', $counter );
	}

	private function aad( string $header, int $counter, bool $final, string $user_aad ): string {
		return $header . pack( 'J', $counter ) . ( $final ? "\x01" : "\x00" ) . $user_aad;
	}

	/** @return resource */
	private function open( string $path, string $mode ) {
		$fh = @fopen( $path, $mode ); // phpcs:ignore
		if ( ! $fh ) {
			throw new CryptoException( sprintf( 'Unable to open file "%s".', basename( $path ) ) );
		}
		return $fh;
	}

	/** @param resource $fh */
	private function read_full( $fh, int $length ): string {
		$buffer = '';
		while ( strlen( $buffer ) < $length && ! feof( $fh ) ) {
			$part = fread( $fh, $length - strlen( $buffer ) ); // phpcs:ignore
			if ( false === $part ) {
				throw new CryptoException( 'Read error.' );
			}
			if ( '' === $part ) {
				break;
			}
			$buffer .= $part;
		}
		return $buffer;
	}

	/** @param resource $fh */
	private function read_exact( $fh, int $length, string $what ): string {
		if ( 0 === $length ) {
			return '';
		}
		$data = $this->read_full( $fh, $length );
		if ( strlen( $data ) !== $length ) {
			throw new CryptoException( sprintf( 'Encrypted file is truncated (%s).', $what ) );
		}
		return $data;
	}

	/** @param resource $fh */
	private function write( $fh, string $data ): void {
		$len     = strlen( $data );
		$written = 0;
		while ( $written < $len ) {
			$n = fwrite( $fh, substr( $data, $written ) ); // phpcs:ignore
			if ( false === $n || 0 === $n ) {
				throw new CryptoException( 'Write error (disk full?).' );
			}
			$written += $n;
		}
	}

	/** @param resource $fh */
	private function close_and_commit( $fh, string $tmp, string $destination ): void {
		if ( ! fflush( $fh ) || ! fclose( $fh ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore
			throw new CryptoException( 'Unable to finalize output file.' );
		}
		if ( is_file( $destination ) ) {
			@unlink( $destination ); // phpcs:ignore
		}
		if ( ! rename( $tmp, $destination ) ) { // phpcs:ignore
			@unlink( $tmp ); // phpcs:ignore
			throw new CryptoException( 'Unable to move output file into place.' );
		}
	}
}
