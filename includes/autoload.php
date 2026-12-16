<?php
/**
 * PSR-4 autoloader. The plugin does not require Composer at runtime.
 *
 * WPNextGenMigration\Admin\*  => admin/
 * WPNextGenMigration\*        => includes/
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'WPNextGenMigration\\';
		if ( strncmp( $class, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}
		$relative = substr( $class, strlen( $prefix ) );
		$base     = dirname( __DIR__ ) . '/';

		if ( strncmp( $relative, 'Admin\\', 6 ) === 0 ) {
			$file = $base . 'admin/' . str_replace( '\\', '/', substr( $relative, 6 ) ) . '.php';
		} else {
			$file = $base . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		}

		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);
