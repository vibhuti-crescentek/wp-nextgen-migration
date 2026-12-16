<?php
/**
 * Storage locations and their hardening.
 *
 *   storage root  (WPNGM_STORAGE_DIR or wp-content/wpngm-storage)
 *     backups/    archives + manifests
 *     tmp/        working files, cleaned automatically
 *     quarantine/ forensic evidence (later phases)
 *     imports/    uploaded migration packages (also where FTP uploads go)
 *     rollback/   undo data of the last migration (original files), never auto-cleaned
 *   key directory (WPNGM_KEY_DIR or wp-content/wpngm-keys) - separate from backups
 *
 * Both default locations are excluded from file backups.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

final class Paths {

	public const SUBDIRS = array( 'backups', 'tmp', 'quarantine', 'imports', 'rollback' );

	public static function storage_root(): string {
		$dir = defined( 'WPNGM_STORAGE_DIR' ) ? (string) WPNGM_STORAGE_DIR : WP_CONTENT_DIR . '/wpngm-storage';
		return rtrim( str_replace( '\\', '/', $dir ), '/' );
	}

	public static function dir( string $sub ): string {
		if ( ! in_array( $sub, self::SUBDIRS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown storage directory.' );
		}
		return self::storage_root() . '/' . $sub;
	}

	public static function key_dir(): string {
		$dir = defined( 'WPNGM_KEY_DIR' ) ? (string) WPNGM_KEY_DIR : WP_CONTENT_DIR . '/wpngm-keys';
		return rtrim( str_replace( '\\', '/', $dir ), '/' );
	}

	public static function key_file(): string {
		return self::key_dir() . '/keyring.php';
	}

	/** Directories every file backup must exclude. @return list<string> */
	public static function backup_exclusions(): array {
		return array( self::storage_root(), self::key_dir() );
	}

	/**
	 * Create directories and deny web access (Apache, LiteSpeed, IIS).
	 * Nginx ignores these files; System Status verifies real HTTP access.
	 *
	 * @return list<string> Errors (empty on success).
	 */
	public static function ensure(): array {
		$errors = array();
		foreach ( array_merge( array( self::storage_root(), self::key_dir() ), array_map( array( self::class, 'dir' ), self::SUBDIRS ) ) as $dir ) {
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				$errors[] = sprintf( 'Unable to create directory %s.', $dir );
				continue;
			}
			self::protect( $dir );
		}
		return $errors;
	}

	public static function protect( string $dir ): void {
		$files = array(
			'.htaccess'  => "# WP NextGEN Migration: deny all web access\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\nOptions -Indexes\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $content ) {
			$path = $dir . '/' . $name;
			if ( ! is_file( $path ) ) {
				@file_put_contents( $path, $content ); // phpcs:ignore
			}
		}
	}
}
