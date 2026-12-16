<?php
/**
 * Boots a disposable WordPress install, installs it if needed and activates the
 * plugin through the real activation path.
 */

declare(strict_types=1);

$wpngm_wp_path = getenv( 'WPNGM_WP_PATH' );
if ( ! $wpngm_wp_path || ! is_file( $wpngm_wp_path . '/wp-config.php' ) ) {
	fwrite( STDERR, "Set WPNGM_WP_PATH to a disposable WordPress install.\n" );
	exit( 1 );
}
if ( ! getenv( 'WPNGM_I_UNDERSTAND_THIS_DB_IS_DISPOSABLE' ) ) {
	fwrite( STDERR, "Refusing to run: set WPNGM_I_UNDERSTAND_THIS_DB_IS_DISPOSABLE=1 (tests run uninstall and truncate tables).\n" );
	exit( 1 );
}

$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define( 'WP_INSTALLING_TESTS', true );

require_once $wpngm_wp_path . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

// (WordPress dies during wp-load if not installed: run tests/Integration/install-wp.php first.)

// The Lite suite tests Lite on its own: the Pro add-on must be inactive.
$wpngm_pro = 'wp-nextgen-migration-pro/wp-nextgen-migration-pro.php';
if ( is_plugin_active( $wpngm_pro ) ) {
	deactivate_plugins( $wpngm_pro, true );
	fwrite( STDERR, "The Pro add-on was active and has been deactivated: run the Lite suite again.
" );
	exit( 1 );
}

$plugin = 'wp-nextgen-migration/wp-nextgen-migration.php';
if ( ! is_plugin_active( $plugin ) ) {
	$result = activate_plugin( $plugin );
	if ( is_wp_error( $result ) ) {
		fwrite( STDERR, 'Activation failed: ' . $result->get_error_message() . "\n" );
		exit( 1 );
	}
}
// plugins_loaded already fired before activation on the first run: boot manually.
if ( ! did_action( 'wpngm_loaded' ) ) {
	\WPNextGenMigration\Core\Plugin::boot();
}
do_action( 'rest_api_init', rest_get_server() );

require_once __DIR__ . '/IntegrationTestCase.php';
