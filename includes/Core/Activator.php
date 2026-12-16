<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

use WPNextGenMigration\Database\Migrator;
use WPNextGenMigration\Scheduler\Worker;

final class Activator {

	public static function activate( bool $network_wide = false ): void {
		if ( is_multisite() && ! $network_wide ) {
			wp_die(
				esc_html__( 'WP NextGEN Migration manages the whole network (backups and migrations are network-level). Please network-activate it.', 'wp-nextgen-migration' ),
				esc_html__( 'Network activation required', 'wp-nextgen-migration' ),
				array( 'back_link' => true )
			);
		}

		Migrator::migrate();

		$errors = Paths::ensure();
		if ( $errors ) {
			wp_die( esc_html( implode( ' ', $errors ) ), esc_html__( 'WP NextGEN Migration activation failed', 'wp-nextgen-migration' ), array( 'back_link' => true ) );
		}

		Capabilities::grant_defaults();

		if ( false === get_site_option( Settings::OPTION ) ) {
			add_site_option( Settings::OPTION, Settings::defaults() );
		}

		// Generate the keyring now so problems surface at activation, not mid-backup.
		try {
			Plugin::container()->get( 'keyring' )->active_id();
		} catch ( \Throwable $e ) {
			set_site_transient( 'wpngm_activation_warning', $e->getMessage(), DAY_IN_SECONDS );
		}

		add_filter( 'cron_schedules', array( Worker::class, 'cron_schedules' ) );
		Worker::ensure_scheduled();

		Plugin::audit( 'plugin.activate', 'success', 'plugin', WPNGM_VERSION );
	}
}
