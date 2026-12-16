<?php
/**
 * Random-access record reader for the StreamCipher file format: starts at
 * any record boundary given its file offset and record counter. Used to
 * verify and restore large encrypted archives segment by segment.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class StreamDecryptor {

	private string $header;
	private string $key;
	private int $chunk;
	private string $aad;

	/** @param resource $fh */
	public function __construct( Keyring $keyring, private $fh, string $aad = '' ) {
		Crypto::assert_supported();
		$this->aad = $aad;
		if ( 0 !== fseek( $fh, 0 ) ) {
			throw new CryptoException( 'Unable to read encrypted file header.' );
		}
		$fixed = (string) fread( $fh, 10 ); // phpcs:ignore
		if ( 10 !== strlen( $fixed ) || ! str_starts_with( $fixed, StreamCipher::MAGIC ) || StreamCipher::VERSION !== ord( $fixed[8] ) ) {
			throw new CryptoException( 'Not an encrypted WP NextGEN Migration file, or unsupported version.' );
		}
		$id_len = ord( $fixed[9] );
		$rest   = (string) fread( $fh, $id_len + 20 ); // phpcs:ignore
		if ( strlen( $rest ) !== $id_len + 20 ) {
			throw new CryptoException( 'Encrypted file header is truncated.' );
		}
		$this->header = $fixed . $rest;
		$key_id       = substr( $rest, 0, $id_len );
		$this->chunk  = unpack( 'N', substr( $rest, $id_len, 4 ) )[1];
		if ( $this->chunk < 1 || $this->chunk > StreamCipher::MAX_CHUNK_SIZE ) {
			throw new CryptoException( 'Encrypted file declares an invalid chunk size.' );
		}
		$this->key = $keyring->subkey( 'stream', $key_id, substr( $rest, $id_len + 4 ) );
	}

	public function header_length(): int {
		return strlen( $this->header );
	}

	public static function key_id_of( string $path ): ?string {
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			return null;
		}
		$fixed = (string) fread( $fh, 10 ); // phpcs:ignore
		$id    = strlen( $fixed ) === 10 && str_starts_with( $fixed, StreamCipher::MAGIC ) ? (string) fread( $fh, ord( $fixed[9] ) ) : null; // phpcs:ignore
		fclose( $fh ); // phpcs:ignore
		return $id;
	}

	/**
	 * Read and authenticate the record at the current file position.
	 *
	 * @return array{0: string, 1: bool} Plaintext and whether it is the final record.
	 */
	public function read_record( int $counter ): array {
		$head = (string) fread( $this->fh, 5 ); // phpcs:ignore
		if ( 5 !== strlen( $head ) ) {
			throw new CryptoException( 'Encrypted file is truncated (missing record).' );
		}
		$flag = ord( $head[0] );
		$len  = unpack( 'N', substr( $head, 1 ) )[1];
		if ( $flag > 1 || $len > $this->chunk ) {
			throw new CryptoException( 'Encrypted record is malformed.' );
		}
		$body = $len + Crypto::TAG_LEN;
		$data = '';
		while ( strlen( $data ) < $body ) {
			$part = fread( $this->fh, $body - strlen( $data ) ); // phpcs:ignore
			if ( false === $part || '' === $part ) {
				throw new CryptoException( 'Encrypted file is truncated (record body).' );
			}
			$data .= $part;
		}
		$final = 1 === $flag;
		$aad   = $this->header . pack( 'J', $counter ) . ( $final ? "\x01" : "\x00" ) . $this->aad;
		$plain = openssl_decrypt( substr( $data, 0, $len ), Crypto::CIPHER, $this->key, OPENSSL_RAW_DATA, "\0\0\0\0" . pack( 'J', $counter ), substr( $data, $len ), $aad );
		if ( false === $plain ) {
			throw new CryptoException( sprintf( 'Authentication failed at record %d: the file was modified or the wrong key was used.', $counter ) );
		}
		return array( $plain, $final );
	}
}
