<?php
/**
 * Resumable, record-at-a-time writer for the StreamCipher file format.
 *
 * Unlike StreamCipher::encrypt_file(), the encryptor's state is a plain array
 * that can be persisted in a job checkpoint, so a single encrypted file can be
 * produced across many HTTP requests. Output is byte-compatible with
 * StreamCipher::decrypt_file().
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class StreamEncryptor {

	private string $key;
	private string $header;

	/**
	 * @param array{key_id: string, header: string, counter: int, chunk: int, aad: string, final: bool} $state header/aad base64.
	 */
	private function __construct( Keyring $keyring, private array $state ) {
		$this->header = (string) base64_decode( $state['header'], true );
		$salt         = substr( $this->header, -16 );
		$this->key    = $keyring->subkey( 'stream', $state['key_id'], $salt );
	}

	/**
	 * Start a new encrypted stream.
	 *
	 * @return array{0: self, 1: string} Encryptor and the header bytes to write first.
	 */
	public static function start( Keyring $keyring, int $chunk_size, string $aad = '' ): array {
		Crypto::assert_supported();
		if ( $chunk_size < 1024 || $chunk_size > StreamCipher::MAX_CHUNK_SIZE ) {
			throw new \InvalidArgumentException( 'Invalid chunk size.' );
		}
		$key_id = $keyring->active_id();
		$header = StreamCipher::MAGIC . chr( StreamCipher::VERSION ) . chr( strlen( $key_id ) ) . $key_id . pack( 'N', $chunk_size ) . random_bytes( 16 );
		$enc    = new self(
			$keyring,
			array(
				'key_id'  => $key_id,
				'header'  => base64_encode( $header ),
				'counter' => 0,
				'chunk'   => $chunk_size,
				'aad'     => base64_encode( $aad ),
				'final'   => false,
			)
		);
		return array( $enc, $header );
	}

	/** @param array<string, mixed> $state */
	public static function resume( Keyring $keyring, array $state ): self {
		return new self( $keyring, $state );
	}

	/** @return array<string, mixed> */
	public function state(): array {
		return $this->state;
	}

	public function chunk_size(): int {
		return (int) $this->state['chunk'];
	}

	public function counter(): int {
		return (int) $this->state['counter'];
	}

	/** Smallest possible record on disk: flag + length + GCM tag. */
	public const RECORD_OVERHEAD = 5 + Crypto::TAG_LEN;

	/**
	 * Permanently retire the next $n counters (never reuse a nonce after an
	 * interrupted write). Files with gaps can only be read with per-segment
	 * counters (PartReader), not with StreamCipher::decrypt_file().
	 */
	public function skip( int $n ): void {
		if ( $n < 0 || $this->counter() > PHP_INT_MAX - $n ) {
			throw new \InvalidArgumentException( 'Invalid counter skip.' );
		}
		$this->state['counter'] = $this->counter() + $n;
	}

	/**
	 * Encrypt one record. $plain must not exceed the chunk size. After a final
	 * record no further records may be written.
	 */
	public function record( string $plain, bool $final = false ): string {
		if ( $this->state['final'] ) {
			throw new CryptoException( 'The encrypted stream is already finalized.' );
		}
		if ( strlen( $plain ) > $this->chunk_size() ) {
			throw new \InvalidArgumentException( 'Record exceeds chunk size.' );
		}
		$counter = $this->counter();
		$aad     = $this->header . pack( 'J', $counter ) . ( $final ? "\x01" : "\x00" ) . (string) base64_decode( (string) $this->state['aad'], true );
		$tag     = '';
		$ct      = openssl_encrypt( $plain, Crypto::CIPHER, $this->key, OPENSSL_RAW_DATA, "\0\0\0\0" . pack( 'J', $counter ), $tag, $aad, Crypto::TAG_LEN );
		if ( false === $ct ) {
			throw new CryptoException( 'Encryption failed.' );
		}
		$this->state['counter'] = $counter + 1;
		$this->state['final']   = $final;
		return chr( $final ? 1 : 0 ) . pack( 'N', strlen( $ct ) ) . $ct . $tag;
	}
}
