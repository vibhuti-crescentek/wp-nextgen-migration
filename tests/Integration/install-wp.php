<?php
/**
 * One-time setup for the disposable integration-test WordPress install.
 *
 *   WPNGM_WP_PATH=/path/to/disposable/wp php tests/Integration/install-wp.php
 *
 * WordPress dies on load when not installed, so installation must happen in a
 * separate process with WP_INSTALLING defined.
 */

declare(strict_types=1);

$wpngm_wp_path = getenv( 'WPNGM_WP_PATH' );
if ( ! $wpngm_wp_path || ! is_file( $wpngm_wp_path . '/wp-config.php' ) ) {
	fwrite( STDERR, "Set WPNGM_WP_PATH to a disposable WordPress install.\n" );
	exit( 1 );
}

$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
define( 'WP_INSTALLING', true );

require_once $wpngm_wp_path . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

if ( is_blog_installed() ) {
	echo "WordPress already installed.\n";
	exit( 0 );
}
$result = wp_install( 'WPNGM Test', 'admin', 'admin@example.com', true, '', wp_generate_password( 24 ) );
echo 'Installed WordPress ' . get_bloginfo( 'version' ) . ', admin user id ' . (int) $result['user_id'] . "\n";
