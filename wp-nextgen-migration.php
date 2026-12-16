<?php
/**
 * Plugin Name:       WP NextGEN Migration Lite
 * Plugin URI:        https://example.com/wp-nextgen-migration
 * Description:       Migration, backup, restoration and AI-assisted cyber recovery for WordPress.
 * Version:           0.16.0
 * Requires at least: 6.3
 * Requires PHP:      8.0
 * Author:            WP NextGEN Migration
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-nextgen-migration
 * Domain Path:       /languages
 * Network:           false
 *
 * This file must stay parseable by old PHP versions so that the version gate
 * below can show a friendly notice instead of a fatal error.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPNGM_VERSION', '0.16.0' );
define( 'WPNGM_DB_VERSION', 5 );
define( 'WPNGM_FILE', __FILE__ );
define( 'WPNGM_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPNGM_URL', plugin_dir_url( __FILE__ ) );
define( 'WPNGM_MIN_PHP', '8.0' );
define( 'WPNGM_MIN_WP', '6.3' );

if ( version_compare( PHP_VERSION, WPNGM_MIN_PHP, '<' ) || version_compare( get_bloginfo( 'version' ), WPNGM_MIN_WP, '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: required PHP version, 2: required WordPress version */
					__( 'WP NextGEN Migration requires PHP %1$s+ and WordPress %2$s+. The plugin has not been loaded.', 'wp-nextgen-migration' ),
					WPNGM_MIN_PHP,
					WPNGM_MIN_WP
				)
			);
			echo '</p></div>';
		}
	);
	return;
}

require_once WPNGM_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( 'WPNextGenMigration\\Core\\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPNextGenMigration\\Core\\Deactivator', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'WPNextGenMigration\\Core\\Plugin', 'boot' ) );
