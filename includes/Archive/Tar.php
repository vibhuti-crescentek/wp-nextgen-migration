<?php
/**
 * Minimal POSIX ustar/PAX writer helpers. Output is readable by GNU tar,
 * bsdtar and 7-Zip. Only regular files are written; long names and sizes over
 * 8 GiB use PAX extended headers.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Archive;

final class Tar {

	public const BLOCK = 512;

	/** Header bytes (possibly PAX + ustar) for a regular file entry. */
	public static function file_header( string $name, int $size, int $mtime, int $mode = 0644 ): string {
		if ( '' === $name || str_contains( $name, "\0" ) ) {
			throw new ArchiveException( 'Invalid tar entry name.' );
		}
		$pax = array();
		if ( strlen( $name ) > 100 || ! self::is_ascii( $name ) ) {
			$pax['path'] = $name;
		}
		if ( $size > 077777777777 ) {
			$pax['size'] = (string) $size;
		}
		$out = '';
		if ( $pax ) {
			$body = '';
			foreach ( $pax as $k => $v ) {
				$body .= self::pax_record( $k, $v );
			}
			$out .= self::ustar( 'PaxHeaders/' . substr( md5( $name ), 0, 16 ), strlen( $body ), $mtime, 0644, 'x' ) . $body . self::padding( strlen( $body ) );
		}
		$short = isset( $pax['path'] ) ? substr( preg_replace( '/[^\x20-\x7E]/', '_', basename( $name ) ) ?? 'file', 0, 100 ) : $name;
		return $out . self::ustar( $short, isset( $pax['size'] ) ? 0 : $size, $mtime, $mode, '0' );
	}

	public static function padding( int $size ): string {
		$rem = $size % self::BLOCK;
		return 0 === $rem ? '' : str_repeat( "\0", self::BLOCK - $rem );
	}

	public static function end(): string {
		return str_repeat( "\0", self::BLOCK * 2 );
	}

	private static function pax_record( string $key, string $value ): string {
		$payload = ' ' . $key . '=' . $value . "\n";
		$len     = strlen( $payload );
		$total   = $len + strlen( (string) $len );
		if ( strlen( (string) $total ) !== strlen( (string) $len ) ) {
			$total = $len + strlen( (string) $total );
		}
		return $total . $payload;
	}

	private static function ustar( string $name, int $size, int $mtime, int $mode, string $type ): string {
		$h  = str_pad( $name, 100, "\0" );
		$h .= sprintf( '%07o', $mode & 07777 ) . "\0";
		$h .= sprintf( '%07o', 0 ) . "\0";
		$h .= sprintf( '%07o', 0 ) . "\0";
		$h .= sprintf( '%011o', $size ) . "\0";
		$h .= sprintf( '%011o', max( 0, min( $mtime, 077777777777 ) ) ) . "\0";
		$h .= '        ';
		$h .= $type;
		$h .= str_repeat( "\0", 100 );
		$h .= "ustar\0" . '00';
		$h .= str_pad( '', 32, "\0" ) . str_pad( '', 32, "\0" );
		$h .= str_repeat( "\0", 16 );
		$h .= str_repeat( "\0", 155 );
		$h  = str_pad( $h, self::BLOCK, "\0" );
		$sum = 0;
		for ( $i = 0; $i < self::BLOCK; $i++ ) {
			$sum += ord( $h[ $i ] );
		}
		return substr_replace( $h, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}

	private static function is_ascii( string $s ): bool {
		return ! preg_match( '/[^\x20-\x7E]/', $s );
	}
}
