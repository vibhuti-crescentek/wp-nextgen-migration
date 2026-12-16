<?php
/**
 * Reads archive parts written by SegmentedWriter, one segment at a time, in
 * bounded memory. Each segment is decrypted (if needed) and decompressed with
 * a fresh inflate context, so reading can resume at any segment boundary.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Archive;

use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\StreamDecryptor;

final class PartReader {

	// Compressed input fed to inflate at once: bounds each decompressed chunk
	// (zlib's maximum ratio is ~1032:1, so at most ~16 MiB per call).
	private const READ_SIZE = 16384;

	/**
	 * Decode segment $index and pass decompressed plaintext to $sink in pieces.
	 *
	 * @param array{file: string, segments: list<array{0: int, 1: int, 2: int, 3: int}>, encrypted: bool} $part
	 * @param callable(string): void $sink
	 * @return int Decompressed bytes produced.
	 */
	public static function decode_segment( array $part, int $index, ?Keyring $keyring, callable $sink, string $aad = '' ): int {
		if ( ! isset( $part['segments'][ $index ] ) ) {
			throw new ArchiveException( sprintf( 'Segment %d does not exist.', $index ) );
		}
		list( $offset, $counter, $length, $expected_plain ) = $part['segments'][ $index ];

		$fh = @fopen( $part['file'], 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			throw new ArchiveException( sprintf( 'Unable to open %s.', basename( $part['file'] ) ) );
		}
		try {
			$inflate  = inflate_init( ZLIB_ENCODING_GZIP );
			$produced = 0;
			$fed      = 0;
			$feed     = static function ( string $compressed ) use ( &$inflate, &$produced, &$fed, $sink ): void {
				$pos = 0;
				$len = strlen( $compressed );
				while ( $pos < $len ) {
					$piece = substr( $compressed, $pos, self::READ_SIZE );
					$pos  += strlen( $piece );
					if ( ZLIB_STREAM_END === inflate_get_status( $inflate ) ) {
						throw new ArchiveException( 'Unexpected data after the end of a compressed segment.' );
					}
					$out = @inflate_add( $inflate, $piece, ZLIB_SYNC_FLUSH ); // phpcs:ignore
					if ( false === $out ) {
						throw new ArchiveException( 'Compressed data is corrupt.' );
					}
					$fed += strlen( $piece );
					if ( '' !== $out ) {
						$produced += strlen( $out );
						$sink( $out );
					}
				}
			};

			if ( $part['encrypted'] ) {
				if ( ! $keyring ) {
					throw new ArchiveException( 'This archive part is encrypted and no key is available.' );
				}
				$dec = new StreamDecryptor( $keyring, $fh, $aad );
				if ( 0 !== fseek( $fh, $offset ) ) {
					throw new ArchiveException( 'Seek failed.' );
				}
				$end = $offset + $length;
				$ctr = $counter;
				while ( ftell( $fh ) < $end ) {
					list( $plain, $final ) = $dec->read_record( $ctr++ );
					if ( $final ) {
						throw new ArchiveException( 'Unexpected final record inside a segment.' );
					}
					$feed( $plain );
				}
				if ( ftell( $fh ) !== $end ) {
					throw new ArchiveException( 'Segment boundary does not align with encrypted records.' );
				}
			} else {
				if ( 0 !== fseek( $fh, $offset ) ) {
					throw new ArchiveException( 'Seek failed.' );
				}
				$left = $length;
				while ( $left > 0 ) {
					$chunk = fread( $fh, min( self::READ_SIZE, $left ) ); // phpcs:ignore
					if ( false === $chunk || '' === $chunk ) {
						throw new ArchiveException( 'Archive part is truncated.' );
					}
					$left -= strlen( $chunk );
					$feed( $chunk );
				}
			}

			if ( ZLIB_STREAM_END !== inflate_get_status( $inflate ) ) {
				throw new ArchiveException( sprintf( 'Compressed segment %d is incomplete.', $index ) );
			}
			if ( inflate_get_read_len( $inflate ) !== $fed ) {
				throw new ArchiveException( sprintf( 'Compressed segment %d has trailing data.', $index ) );
			}
			if ( $produced !== $expected_plain ) {
				throw new ArchiveException( sprintf( 'Segment %d decompressed to %d bytes, expected %d.', $index, $produced, $expected_plain ) );
			}
			return $produced;
		} finally {
			fclose( $fh ); // phpcs:ignore
		}
	}

	/**
	 * Check that the part ends exactly where expected: for encrypted parts, an
	 * authenticated empty final record must follow the last segment.
	 *
	 * @param array{file: string, segments: list<array<int, int>>, encrypted: bool, size: int, records: int} $part
	 */
	public static function verify_trailer( array $part, ?Keyring $keyring, string $aad = '' ): void {
		clearstatcache( true, $part['file'] );
		$size = filesize( $part['file'] );
		if ( false === $size || $size !== $part['size'] ) {
			throw new ArchiveException( sprintf( '%s has the wrong size (%s, expected %d).', basename( $part['file'] ), false === $size ? 'missing' : (string) $size, $part['size'] ) );
		}
		if ( ! $part['encrypted'] ) {
			return;
		}
		$last  = end( $part['segments'] );
		$start = $last ? $last[0] + $last[2] : null;
		$fh    = fopen( $part['file'], 'rb' ); // phpcs:ignore
		try {
			$dec = new StreamDecryptor( $keyring ?? throw new ArchiveException( 'No key available.' ), $fh, $aad );
			fseek( $fh, $start ?? $dec->header_length() );
			list( $plain, $final ) = $dec->read_record( $part['records'] - 1 );
			if ( ! $final || '' !== $plain || ftell( $fh ) !== $size ) {
				throw new ArchiveException( 'Encrypted part does not end with a valid final record.' );
			}
		} finally {
			fclose( $fh ); // phpcs:ignore
		}
	}

	/**
	 * Convert SegmentedWriter state into the reader descriptor stored in manifests.
	 *
	 * @param array<string, mixed> $state
	 * @return array{file: string, segments: list<array<int, int>>, encrypted: bool, size: int, records: int, sha256: ?string, plain: int}
	 */
	public static function descriptor( array $state ): array {
		return array(
			'file'      => (string) $state['file'],
			'segments'  => $state['segments'],
			'encrypted' => null !== $state['enc'],
			'size'      => (int) $state['committed'],
			'records'   => null !== $state['enc'] ? (int) $state['enc']['counter'] : 0,
			'sha256'    => $state['sha256'] ?? null,
			'plain'     => (int) $state['plain'],
		);
	}
}
