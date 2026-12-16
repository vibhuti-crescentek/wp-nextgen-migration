<?php
/**
 * Path traversal protection. Every user- or archive-supplied relative path
 * must be resolved through this class before touching the filesystem.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class PathGuard {

	private const MAX_PATH_LENGTH = 4096;

	private string $base;

	public function __construct( string $base_dir ) {
		$real = realpath( $base_dir );
		if ( false === $real || ! is_dir( $real ) ) {
			throw new SecurityException( 'Base directory does not exist.' );
		}
		$this->base = self::normalize_separators( $real );
	}

	public function base(): string {
		return $this->base;
	}

	/**
	 * Validate a relative path (forward-slash form) without touching disk.
	 * Returns the normalized relative path.
	 */
	public static function sanitize_relative( string $relative ): string {
		if ( '' === $relative || strlen( $relative ) > self::MAX_PATH_LENGTH ) {
			throw new SecurityException( 'Path is empty or too long.' );
		}
		if ( str_contains( $relative, "\0" ) || preg_match( '/[\x00-\x1F\x7F]/', $relative ) ) {
			throw new SecurityException( 'Path contains control characters.' );
		}
		$relative = str_replace( '\\', '/', $relative );
		if ( str_starts_with( $relative, '/' ) || preg_match( '#^[A-Za-z]:#', $relative ) || str_starts_with( $relative, '//' ) ) {
			throw new SecurityException( 'Absolute paths are not allowed.' );
		}
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $relative ) ) {
			throw new SecurityException( 'Stream wrappers are not allowed in paths.' );
		}
		$parts = array();
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				throw new SecurityException( 'Parent directory references are not allowed.' );
			}
			// Windows treats trailing dots/spaces as equivalent names ("..." or "foo. ").
			if ( rtrim( $segment, '. ' ) === '' ) {
				throw new SecurityException( 'Invalid path segment.' );
			}
			$parts[] = $segment;
		}
		if ( ! $parts ) {
			throw new SecurityException( 'Path resolves to the base directory.' );
		}
		return implode( '/', $parts );
	}

	/**
	 * Resolve a relative path to an absolute path inside the base directory.
	 * Existing path components are realpath-checked so symlinks cannot escape.
	 */
	public function resolve( string $relative ): string {
		$clean    = self::sanitize_relative( $relative );
		$absolute = $this->base . '/' . $clean;

		// Walk up to the deepest existing ancestor and verify its real location.
		$probe = $absolute;
		while ( ! file_exists( $probe ) && ! is_link( $probe ) ) {
			$parent = dirname( $probe );
			if ( $parent === $probe ) {
				break;
			}
			$probe = $parent;
		}
		$real = realpath( $probe );
		if ( false === $real ) {
			// Dangling symlink or unreadable component.
			throw new SecurityException( 'Path cannot be safely resolved.' );
		}
		if ( ! $this->is_within( self::normalize_separators( $real ) ) ) {
			throw new SecurityException( 'Path escapes the allowed directory.' );
		}
		return $absolute;
	}

	/** True if an absolute path lies inside the base directory (after realpath). */
	public function contains( string $absolute ): bool {
		$real = realpath( $absolute );
		return false !== $real && $this->is_within( self::normalize_separators( $real ) );
	}

	private function is_within( string $real ): bool {
		$base = rtrim( $this->base, '/' );
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			return 0 === strcasecmp( $real, $base ) || 0 === strncasecmp( $real, $base . '/', strlen( $base ) + 1 );
		}
		return $real === $base || str_starts_with( $real, $base . '/' );
	}

	public static function normalize_separators( string $path ): string {
		return str_replace( '\\', '/', $path );
	}
}
