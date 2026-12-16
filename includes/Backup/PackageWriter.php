<?php
/**
 * Writes a backup as one uncompressed tar ("package") to any stream, in
 * bounded memory: wpmai-backup-<uuid>/manifest.json plus the part files,
 * unchanged. Used by the admin download and by tests and (Phase 11) CLI.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Archive\Tar;

final class PackageWriter {

	/** @param array<string, string> $files archive name => absolute path */
	public static function length( string $uuid, array $files ): int {
		$length = strlen( Tar::end() );
		foreach ( $files as $name => $path ) {
			$size    = (int) filesize( $path );
			$length += strlen( self::header( $uuid, $name, $path, $size ) ) + $size + strlen( Tar::padding( $size ) );
		}
		return $length;
	}

	private static function header( string $uuid, string $name, string $path, int $size ): string {
		return Tar::file_header( 'wpmai-backup-' . $uuid . '/' . $name, $size, (int) filemtime( $path ), 0600 );
	}

	/**
	 * @param array<string, string> $files
	 * @param resource              $out
	 * @param callable(): bool|null $aborted
	 * @return bool False if the output was cut short.
	 */
	public static function write( string $uuid, array $files, $out, ?callable $aborted = null ): bool {
		foreach ( $files as $name => $path ) {
			$size = (int) filesize( $path );
			fwrite( $out, self::header( $uuid, $name, $path, $size ) ); // phpcs:ignore
			$fh   = fopen( $path, 'rb' ); // phpcs:ignore
			$sent = 0;
			while ( $fh && $sent < $size && ! ( $aborted && $aborted() ) ) {
				$buf = fread( $fh, 1048576 ); // phpcs:ignore
				if ( false === $buf || '' === $buf ) {
					break;
				}
				if ( false === fwrite( $out, $buf ) ) { // phpcs:ignore
					break;
				}
				$sent += strlen( $buf );
				fflush( $out );
			}
			if ( $fh ) {
				fclose( $fh ); // phpcs:ignore
			}
			if ( $sent !== $size ) {
				return false;
			}
			fwrite( $out, Tar::padding( $size ) ); // phpcs:ignore
		}
		fwrite( $out, Tar::end() ); // phpcs:ignore
		fflush( $out );
		return true;
	}
}
