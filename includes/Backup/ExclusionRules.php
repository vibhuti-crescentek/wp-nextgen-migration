<?php
/**
 * Inclusion/exclusion rules for file backups.
 *
 * Patterns apply to archive paths ("plugins/akismet/readme.txt"):
 *   - "name"        matches that file/dir name at any depth
 *   - "dir/"        trailing slash: directories only
 *   - "a/b/*.log"   path pattern anchored at the archive root
 *   - "*", "?"      within one segment; "**" across segments
 *
 * Absolute exclusions (realpaths) remove whole directories regardless of
 * their archive alias, e.g. backup storage and the key directory.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

final class ExclusionRules {

	public const DEFAULT_PATTERNS = array(
		'.git/',
		'.svn/',
		'.hg/',
		'.DS_Store',
		'Thumbs.db',
		'wp-content/cache/',
		'wp-content/upgrade/',
		'wp-content/upgrade-temp-backup/',
		'wp-content/ai1wm-backups/',
		'wp-content/updraft/',
		'wp-content/backups-dup-lite/',
		'wp-content/backups-dup-pro/',
		'wp-content/backup-db/',
		'wp-content/backups/',
		'wp-content/wpvividbackups/',
		'wp-content/et-cache/',
		'uploads/backwpup-*/',
		'uploads/wp-file-manager-pro/fm_backup/',
	);

	/** @var list<array{regex: string, dir_only: bool, source: string}> */
	private array $rules = array();

	/** @var list<string> */
	private array $absolute = array();

	/**
	 * @param list<string> $patterns
	 * @param list<string> $absolute_dirs
	 */
	public function __construct( array $patterns = self::DEFAULT_PATTERNS, array $absolute_dirs = array() ) {
		foreach ( $patterns as $p ) {
			$this->add( $p );
		}
		foreach ( $absolute_dirs as $dir ) {
			$real = realpath( $dir );
			if ( false !== $real ) {
				$this->absolute[] = rtrim( str_replace( '\\', '/', $real ), '/' );
			}
		}
	}

	/** Parse a newline-separated user list (comments with "#"). @return list<string> */
	public static function parse_list( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\R/', $text ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' !== $line && ! str_starts_with( $line, '#' ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	public function add( string $pattern ): void {
		$pattern = trim( str_replace( '\\', '/', $pattern ) );
		if ( '' === $pattern || str_contains( $pattern, "\0" ) ) {
			return;
		}
		$dir_only = str_ends_with( $pattern, '/' );
		$pattern  = trim( $pattern, '/' );
		if ( '' === $pattern ) {
			return;
		}
		$anchored = str_contains( $pattern, '/' );
		$regex    = '';
		$len      = strlen( $pattern );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $pattern[ $i ];
			if ( '*' === $ch && $i + 1 < $len && '*' === $pattern[ $i + 1 ] ) {
				$regex .= '.*';
				++$i;
			} elseif ( '*' === $ch ) {
				$regex .= '[^/]*';
			} elseif ( '?' === $ch ) {
				$regex .= '[^/]';
			} else {
				$regex .= preg_quote( $ch, '#' );
			}
		}
		$this->rules[] = array(
			'regex'    => $anchored ? '#^' . $regex . '$#i' : '#(^|/)' . $regex . '$#i',
			'dir_only' => $dir_only,
			'source'   => $pattern . ( $dir_only ? '/' : '' ),
		);
	}

	/**
	 * @return string|null The matching rule (reason) or null if included.
	 */
	public function match( string $archive_path, string $absolute_path, bool $is_dir ): ?string {
		$abs = rtrim( str_replace( '\\', '/', $absolute_path ), '/' );
		foreach ( $this->absolute as $root ) {
			if ( 0 === strcasecmp( $abs, $root ) || 0 === strncasecmp( $abs, $root . '/', strlen( $root ) + 1 ) ) {
				return 'protected directory';
			}
		}
		foreach ( $this->rules as $rule ) {
			if ( $rule['dir_only'] && ! $is_dir ) {
				continue;
			}
			if ( preg_match( $rule['regex'], $archive_path ) ) {
				return 'rule: ' . $rule['source'];
			}
		}
		return null;
	}
}
