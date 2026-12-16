<?php
/**
 * Uninstall behavior (data retention):
 *
 *  - By default NOTHING is deleted except scheduled events: settings, logs,
 *    the audit trail, backups and encryption keys are kept so a reinstall can
 *    restore existing backups.
 *  - If "Delete plugin data on uninstall" is enabled, tables, options,
 *    capabilities and temporary files are removed.
 *  - Backup archives and encryption keys are removed ONLY if "Delete backups
 *    on uninstall" is also enabled. Deleting keys makes encrypted backups
 *    permanently unrecoverable, so both go together.
 *
 * @package WPNextGenMigration
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
	return;
}

require_once __DIR__ . '/includes/autoload.php';

if ( ! defined( 'WPNGM_DB_VERSION' ) ) {
	define( 'WPNGM_DB_VERSION', 2 );
}

wp_clear_scheduled_hook( 'wpngm_worker_tick' );
wp_clear_scheduled_hook( 'wpngm_daily_maintenance' );

$wpngm_settings = get_site_option( 'wpngm_settings', array() );
$wpngm_settings = is_array( $wpngm_settings ) ? $wpngm_settings : array();

if ( empty( $wpngm_settings['delete_data_on_uninstall'] ) ) {
	return;
}

\WPNextGenMigration\Database\Migrator::drop_all();
\WPNextGenMigration\Core\Capabilities::revoke_all();

foreach ( array( 'wpngm_settings', 'wpngm_credentials', 'wpngm_audit_head', 'wpngm_worker_last_run' ) as $wpngm_option ) {
	delete_site_option( $wpngm_option );
	delete_option( $wpngm_option );
}

global $wpdb;
// Rate-limit transients.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wpngm\\_%' OR option_name LIKE '\\_transient\\_timeout\\_wpngm\\_%'" ); // phpcs:ignore WordPress.DB

/**
 * Recursively delete a directory without following symlinks.
 */
$wpngm_rmdir = static function ( string $dir ) use ( &$wpngm_rmdir ): void {
	if ( ! is_dir( $dir ) || is_link( $dir ) ) {
		return;
	}
	foreach ( new \FilesystemIterator( $dir, \FilesystemIterator::SKIP_DOTS ) as $item ) {
		if ( $item->isDir() && ! $item->isLink() ) {
			$wpngm_rmdir( $item->getPathname() );
		} else {
			@unlink( $item->getPathname() ); // phpcs:ignore
		}
	}
	@rmdir( $dir ); // phpcs:ignore
};

$wpngm_storage = defined( 'WPNGM_STORAGE_DIR' ) ? (string) WPNGM_STORAGE_DIR : WP_CONTENT_DIR . '/wpngm-storage';
$wpngm_rmdir( $wpngm_storage . '/tmp' );

if ( ! empty( $wpngm_settings['delete_backups_on_uninstall'] ) ) {
	$wpngm_rmdir( $wpngm_storage );
	if ( ! defined( 'WPNGM_MASTER_KEY' ) ) {
		$wpngm_rmdir( defined( 'WPNGM_KEY_DIR' ) ? (string) WPNGM_KEY_DIR : WP_CONTENT_DIR . '/wpngm-keys' );
	}
}
