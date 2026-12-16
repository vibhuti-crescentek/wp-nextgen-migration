<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Core\Container;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Database\Schema;

abstract class IntegrationTestCase extends TestCase {

	protected Container $c;

	protected function setUp(): void {
		global $wpdb;
		// Worker::run() caps a request at budget + 30 s (correct for web requests);
		// a long PHPUnit process must not inherit that (on Windows it is wall time).
		set_time_limit( 0 );
		$this->c = Plugin::container();
		// Every test starts from default settings (e.g. a settings-form test saves
		// unchecked boxes as false, which must not leak into later tests).
		$this->c->get( 'settings' )->update( \WPNextGenMigration\Core\Settings::defaults() );
		foreach ( array( 'jobs', 'logs', 'locks' ) as $t ) {
			$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( $t ) ); // phpcs:ignore
		}
		// Clear rate-limit counters between tests.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient%wpngm\\_rl\\_%'" ); // phpcs:ignore
		wp_cache_flush();
		wp_set_current_user( 0 );
		// A failed test must not leave extra capabilities on the test users.
		foreach ( get_users( array( 'search' => 'wpngm_*', 'search_columns' => array( 'user_login' ) ) ) as $u ) {
			foreach ( \WPNextGenMigration\Core\Capabilities::all() as $cap ) {
				if ( isset( $u->caps[ $cap ] ) ) {
					$u->remove_cap( $cap );
				}
			}
		}
	}

	protected function admin_id(): int {
		$u = get_user_by( 'login', 'admin' );
		return (int) $u->ID;
	}

	protected function user_with_role( string $role ): int {
		$login = 'wpngm_' . $role;
		$u     = get_user_by( 'login', $login );
		if ( $u ) {
			return (int) $u->ID;
		}
		return (int) wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 20 ),
				'user_email' => $login . '@example.com',
				'role'       => $role,
			)
		);
	}
}
