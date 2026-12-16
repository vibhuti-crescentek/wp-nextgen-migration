<?php
/**
 * Archive extraction safeguards: entry name validation, ZIP-bomb limits
 * (entry count, per-entry size, total size, compression ratio), forbidden
 * executable types in data-only locations, and disk-space accounting.
 *
 * The guard is stateful: create one per extraction and feed it every entry
 * before writing it, then call record_written() as bytes are actually written
 * (declared sizes in archive headers can lie).
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class ExtractionGuard {

	private int $entries       = 0;
	private int $declared      = 0;
	private int $written_total = 0;

	/**
	 * @param array{max_entries?: int, max_entry_bytes?: int, max_total_bytes?: int, max_ratio?: int, ratio_min_bytes?: int, reserve_free_bytes?: int} $limits
	 */
	public function __construct( private array $limits = array() ) {
		$this->limits += array(
			'max_entries'        => 2000000,
			'max_entry_bytes'    => 20 * 1024 ** 3,
			'max_total_bytes'    => 500 * 1024 ** 3,
			'max_ratio'          => 200,
			'ratio_min_bytes'    => 10 * 1024 ** 2,
			'reserve_free_bytes' => 100 * 1024 ** 2,
		);
	}

	/**
	 * Validate an entry before extraction.
	 *
	 * @return string Sanitized relative path.
	 */
	public function check_entry( string $name, int $uncompressed_size, int $compressed_size = -1, bool $is_symlink = false ): string {
		if ( $is_symlink ) {
			throw new SecurityException( sprintf( 'Archive entry "%s" is a symbolic link; links are not extracted.', self::printable( $name ) ) );
		}
		$clean = PathGuard::sanitize_relative( $name );

		if ( ++$this->entries > $this->limits['max_entries'] ) {
			throw new SecurityException( 'Archive contains too many entries.' );
		}
		if ( $uncompressed_size < 0 || $uncompressed_size > $this->limits['max_entry_bytes'] ) {
			throw new SecurityException( sprintf( 'Archive entry "%s" exceeds the maximum allowed size.', self::printable( $clean ) ) );
		}
		$this->declared += $uncompressed_size;
		if ( $this->declared > $this->limits['max_total_bytes'] ) {
			throw new SecurityException( 'Archive exceeds the maximum total extracted size.' );
		}
		if ( $compressed_size >= 0 && $uncompressed_size >= $this->limits['ratio_min_bytes'] ) {
			$ratio = $uncompressed_size / max( 1, $compressed_size );
			if ( $ratio > $this->limits['max_ratio'] ) {
				throw new SecurityException( sprintf( 'Archive entry "%s" has a suspicious compression ratio (possible ZIP bomb).', self::printable( $clean ) ) );
			}
		}
		return $clean;
	}

	/**
	 * Account for bytes actually written; aborts if real output exceeds what
	 * was declared for the entry or the total limit.
	 */
	public function record_written( int $bytes, int $entry_written_so_far, int $entry_declared ): void {
		$this->written_total += $bytes;
		if ( $entry_written_so_far > $entry_declared ) {
			throw new SecurityException( 'Archive entry produced more data than declared.' );
		}
		if ( $this->written_total > $this->limits['max_total_bytes'] ) {
			throw new SecurityException( 'Extraction exceeded the maximum total size.' );
		}
	}

	/** Ensure the target volume keeps a reserve after writing $needed bytes. */
	public function assert_disk_space( string $directory, int $needed ): void {
		$free = @disk_free_space( $directory ); // phpcs:ignore
		if ( false === $free ) {
			return; // Unknown on some hosts; write errors are still detected.
		}
		if ( $free - $needed < $this->limits['reserve_free_bytes'] ) {
			throw new SecurityException( 'Not enough free disk space to extract safely.' );
		}
	}

	/** Paths that must never be written by an extraction into a data directory. */
	public static function is_executable_name( string $path ): bool {
		return (bool) preg_match( '/\.(php[0-9]?|phtml|phar|pht|phps|cgi|pl|py|sh|asp|aspx|jsp|exe|dll)$|(^|\/)\.(htaccess|user\.ini)$/i', $path );
	}

	public function entries(): int {
		return $this->entries;
	}

	private static function printable( string $name ): string {
		return substr( preg_replace( '/[^\x20-\x7E]/', '?', $name ) ?? '', 0, 200 );
	}
}
