<?php
/**
 * Backup components and where they live on this site.
 *
 * Archive aliases decouple backups from the source layout, so a restore can
 * map "plugins/…" to whatever WP_PLUGIN_DIR is on the destination.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Core\Paths;

final class Components {

	public const DATABASE      = 'database';
	public const PLUGINS       = 'plugins';
	public const MU_PLUGINS    = 'mu_plugins';
	public const THEMES        = 'themes';
	public const UPLOADS       = 'uploads';
	public const CONTENT_OTHER = 'content_other';
	public const CORE          = 'core';
	public const CONFIG        = 'config';

	public const FILE_COMPONENTS = array( self::PLUGINS, self::MU_PLUGINS, self::THEMES, self::UPLOADS, self::CONTENT_OTHER, self::CORE, self::CONFIG );
	public const ALL             = array( self::DATABASE, self::PLUGINS, self::MU_PLUGINS, self::THEMES, self::UPLOADS, self::CONTENT_OTHER, self::CORE, self::CONFIG );

	/** Components selected by default for each backup type. */
	public const TYPE_DEFAULTS = array(
		'full'     => array( self::DATABASE, self::PLUGINS, self::MU_PLUGINS, self::THEMES, self::UPLOADS, self::CONTENT_OTHER ),
		'database' => array( self::DATABASE ),
		'files'    => array( self::PLUGINS, self::MU_PLUGINS, self::THEMES, self::UPLOADS, self::CONTENT_OTHER ),
	);

	/** @return array<string, string> component => label */
	public static function labels(): array {
		return array(
			self::DATABASE      => __( 'Database', 'wp-nextgen-migration' ),
			self::PLUGINS       => __( 'Plugins', 'wp-nextgen-migration' ),
			self::MU_PLUGINS    => __( 'Must-use plugins', 'wp-nextgen-migration' ),
			self::THEMES        => __( 'Themes', 'wp-nextgen-migration' ),
			self::UPLOADS       => __( 'Media uploads', 'wp-nextgen-migration' ),
			self::CONTENT_OTHER => __( 'Other wp-content files (languages, custom folders)', 'wp-nextgen-migration' ),
			self::CORE          => __( 'WordPress core files', 'wp-nextgen-migration' ),
			self::CONFIG        => __( 'wp-config.php (encrypted backups only)', 'wp-nextgen-migration' ),
		);
	}

	/** @return string|null Absolute path of wp-config.php. */
	public static function wp_config_path(): ?string {
		if ( is_file( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( ABSPATH ) . '/wp-config.php';
		return ( is_file( $up ) && ! is_file( dirname( ABSPATH ) . '/wp-settings.php' ) ) ? $up : null;
	}

	/**
	 * Directory roots (alias => absolute path) for the selected file components.
	 *
	 * @param list<string> $components
	 * @return array<string, string>
	 */
	public static function roots( array $components ): array {
		$map = array(
			self::PLUGINS       => array( 'plugins', WP_PLUGIN_DIR ),
			self::MU_PLUGINS    => array( 'mu-plugins', WPMU_PLUGIN_DIR ),
			self::THEMES        => array( 'themes', get_theme_root() ),
			self::UPLOADS       => array( 'uploads', wp_get_upload_dir()['basedir'] ),
			self::CONTENT_OTHER => array( 'wp-content', WP_CONTENT_DIR ),
			self::CORE          => array( 'core', rtrim( ABSPATH, '/\\' ) ),
		);
		$roots = array();
		foreach ( $components as $c ) {
			if ( isset( $map[ $c ] ) && is_dir( $map[ $c ][1] ) ) {
				$roots[ $map[ $c ][0] ] = str_replace( '\\', '/', $map[ $c ][1] );
			}
		}
		return $roots;
	}

	/**
	 * Directories that are never part of the scan of *another* root: other
	 * component roots (avoid duplicates), plugin storage, keys and wp-content
	 * inside core.
	 *
	 * Only directories strictly inside $root are returned (a root nested in an
	 * excluded parent, like plugins/ inside wp-content/, must stay included).
	 *
	 * @return list<string>
	 */
	public static function absolute_exclusions( string $for_alias, string $root ): array {
		$all = array(
			'plugins'    => WP_PLUGIN_DIR,
			'mu-plugins' => WPMU_PLUGIN_DIR,
			'themes'     => get_theme_root(),
			'uploads'    => wp_get_upload_dir()['basedir'],
			'wp-content' => WP_CONTENT_DIR,
		);
		$out = Paths::backup_exclusions();
		foreach ( $all as $alias => $dir ) {
			if ( $alias !== $for_alias ) {
				$out[] = $dir;
			}
		}
		$root_real = rtrim( str_replace( '\\', '/', (string) realpath( $root ) ), '/' );
		return array_values(
			array_filter(
				$out,
				static function ( string $dir ) use ( $root_real ): bool {
					$real = realpath( $dir );
					if ( false === $real ) {
						return false;
					}
					$real = rtrim( str_replace( '\\', '/', $real ), '/' );
					return 0 === strncasecmp( $real, $root_real . '/', strlen( $root_real ) + 1 );
				}
			)
		);
	}

	/**
	 * Single files that are excluded from every root (wp-config.php is only
	 * ever stored through the "config" component).
	 *
	 * @return list<string>
	 */
	public static function excluded_files(): array {
		$cfg = self::wp_config_path();
		return $cfg ? array( str_replace( '\\', '/', (string) realpath( $cfg ) ) ) : array();
	}
}
