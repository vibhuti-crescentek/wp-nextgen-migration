<?php
/**
 * Writes one archive part across many requests.
 *
 * Each open()…close() cycle produces one *segment*: a complete gzip member,
 * optionally wrapped in StreamCipher records. The writer's state is a plain
 * array saved in the job checkpoint together with the caller's own progress,
 * so after a crash the file is truncated back to the last committed byte and
 * the lost segment is simply rewritten.
 *
 * Part state:
 *   file       absolute path
 *   committed  bytes durably accepted
 *   hash       serialized SHA-256 context over committed bytes (base64)
 *   segments   list of [file offset, record counter, length, plaintext bytes]
 *   enc        StreamEncryptor state or null
 *   plain      total uncompressed bytes written
 *   level      gzip level
 *   finalized  bool, sha256 (when finalized)
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Archive;

use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\StreamEncryptor;

final class SegmentedWriter {

	/** @var resource|null */
	private $fh = null;
	/** @var \DeflateContext|resource|null */
	private $deflate = null;
	private ?\HashContext $hash = null;
	private ?StreamEncryptor $enc = null;
	private string $enc_buffer = '';
	private int $seg_offset = 0;
	private int $seg_counter = 0;
	private int $seg_plain = 0;

	/** @param array<string, mixed> $state */
	private function __construct( private array $state ) {
	}

	/**
	 * Create a new part file. Pass a keyring to encrypt.
	 *
	 * @return array<string, mixed> Initial state.
	 */
	public static function create( string $file, ?Keyring $keyring, int $chunk_size = 1048576, int $level = 6, string $aad = '' ): array {
		$fh = @fopen( $file, 'xb' ); // phpcs:ignore -- fail if it exists
		if ( ! $fh ) {
			throw new ArchiveException( sprintf( 'Unable to create archive part %s.', basename( $file ) ) );
		}
		$hash   = hash_init( 'sha256' );
		$enc    = null;
		$header = '';
		if ( $keyring ) {
			list( $encryptor, $header ) = StreamEncryptor::start( $keyring, $chunk_size, $aad );
			$enc                        = $encryptor->state();
		}
		self::write_all( $fh, $header );
		hash_update( $hash, $header );
		if ( ! fflush( $fh ) || ! fclose( $fh ) ) { // phpcs:ignore
			throw new ArchiveException( 'Unable to write archive part header.' );
		}
		return array(
			'file'      => $file,
			'committed' => strlen( $header ),
			'hash'      => base64_encode( serialize( $hash ) ),
			'segments'  => array(),
			'enc'       => $enc,
			'plain'     => 0,
			'level'     => max( 1, min( 9, $level ) ),
			'finalized' => false,
			'sha256'    => null,
		);
	}

	/**
	 * Begin a segment. Truncates any uncommitted bytes left by a crash.
	 *
	 * @param array<string, mixed> $state
	 */
	public static function open( array $state, ?Keyring $keyring ): self {
		if ( ! empty( $state['finalized'] ) ) {
			throw new ArchiveException( 'Archive part is already finalized.' );
		}
		$w     = new self( $state );
		$w->fh = @fopen( $state['file'], 'c+b' ); // phpcs:ignore
		if ( ! $w->fh ) {
			throw new ArchiveException( sprintf( 'Unable to open archive part %s.', basename( $state['file'] ) ) );
		}
		$stat = fstat( $w->fh );
		$tail = $stat ? max( 0, (int) $stat['size'] - (int) $state['committed'] ) : 0;
		if ( ! ftruncate( $w->fh, (int) $state['committed'] ) || 0 !== fseek( $w->fh, (int) $state['committed'] ) ) {
			throw new ArchiveException( 'Unable to rewind archive part to its last checkpoint.' );
		}
		$hash = unserialize( (string) base64_decode( $state['hash'], true ), array( 'allowed_classes' => array( \HashContext::class ) ) );
		if ( ! $hash instanceof \HashContext ) {
			throw new ArchiveException( 'Archive checksum state is corrupt.' );
		}
		$w->hash = $hash;
		if ( null !== $state['enc'] ) {
			if ( ! $keyring ) {
				throw new ArchiveException( 'An encrypted part needs the keyring.' );
			}
			$w->enc = StreamEncryptor::resume( $keyring, $state['enc'] );
			if ( $tail > 0 ) {
				// An interrupted attempt already encrypted records with the next
				// counters. Rewriting them with different plaintext would reuse
				// GCM nonces, so jump past every record that tail could hold.
				// Readers take each segment's starting counter from the manifest.
				$w->enc->skip( intdiv( $tail, StreamEncryptor::RECORD_OVERHEAD ) + 1 );
			}
		}
		$w->seg_offset  = (int) $state['committed'];
		$w->seg_counter = $w->enc ? $w->enc->counter() : 0;
		$w->deflate     = deflate_init( ZLIB_ENCODING_GZIP, array( 'level' => (int) $state['level'] ) );
		if ( false === $w->deflate ) {
			throw new ArchiveException( 'Unable to initialize compression.' );
		}
		return $w;
	}

	public function write( string $data ): void {
		if ( '' === $data ) {
			return;
		}
		$this->seg_plain += strlen( $data );
		$out              = deflate_add( $this->deflate, $data, ZLIB_NO_FLUSH );
		if ( false === $out ) {
			throw new ArchiveException( 'Compression failed.' );
		}
		$this->emit( $out, false );
	}

	/**
	 * End the segment and commit it.
	 *
	 * @return array<string, mixed> New state (persist it together with caller progress).
	 */
	public function close(): array {
		$tail = deflate_add( $this->deflate, '', ZLIB_FINISH );
		if ( false === $tail ) {
			throw new ArchiveException( 'Compression failed.' );
		}
		$this->emit( $tail, true );
		if ( ! fflush( $this->fh ) ) {
			throw new ArchiveException( 'Unable to flush archive part (disk full?).' );
		}
		$end = ftell( $this->fh );
		fclose( $this->fh ); // phpcs:ignore
		$this->fh = null;

		$this->state['segments'][] = array( $this->seg_offset, $this->seg_counter, $end - $this->seg_offset, $this->seg_plain );
		$this->state['committed']  = $end;
		$this->state['plain']     += $this->seg_plain;
		$this->state['hash']       = base64_encode( serialize( $this->hash ) );
		if ( $this->enc ) {
			$this->state['enc'] = $this->enc->state();
		}
		return $this->state;
	}

	/** Abandon an open segment without committing (the next open() truncates it). */
	public function abort(): void {
		if ( $this->fh ) {
			fclose( $this->fh ); // phpcs:ignore
			$this->fh = null;
		}
	}

	/**
	 * Seal the part: write the final encryption record and compute the checksum.
	 *
	 * @param array<string, mixed> $state
	 * @return array<string, mixed>
	 */
	public static function finalize( array $state, ?Keyring $keyring ): array {
		$w = self::open( $state, $keyring );
		// open() created a deflate context; discard it - no segment is written.
		if ( $w->enc ) {
			$record = $w->enc->record( '', true );
			self::write_all( $w->fh, $record );
			hash_update( $w->hash, $record );
			$w->state['enc'] = $w->enc->state();
		}
		if ( ! fflush( $w->fh ) ) {
			throw new ArchiveException( 'Unable to flush archive part.' );
		}
		$w->state['committed'] = ftell( $w->fh );
		fclose( $w->fh ); // phpcs:ignore
		$w->state['sha256']    = hash_final( $w->hash );
		$w->state['hash']      = '';
		$w->state['finalized'] = true;
		return $w->state;
	}

	private function emit( string $bytes, bool $flush ): void {
		if ( $this->enc ) {
			$this->enc_buffer .= $bytes;
			$chunk             = $this->enc->chunk_size();
			while ( strlen( $this->enc_buffer ) >= $chunk || ( $flush && '' !== $this->enc_buffer ) ) {
				$record           = $this->enc->record( substr( $this->enc_buffer, 0, $chunk ) );
				$this->enc_buffer = (string) substr( $this->enc_buffer, $chunk );
				self::write_all( $this->fh, $record );
				hash_update( $this->hash, $record );
			}
			return;
		}
		if ( '' !== $bytes ) {
			self::write_all( $this->fh, $bytes );
			hash_update( $this->hash, $bytes );
		}
	}

	/** @param resource $fh */
	private static function write_all( $fh, string $data ): void {
		$len = strlen( $data );
		$off = 0;
		while ( $off < $len ) {
			$n = fwrite( $fh, 0 === $off ? $data : substr( $data, $off ) ); // phpcs:ignore
			if ( false === $n || 0 === $n ) {
				throw new ArchiveException( 'Write failed (disk full or quota exceeded).' );
			}
			$off += $n;
		}
	}
}
