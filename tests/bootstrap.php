<?php
/**
 * Unit test bootstrap. Pure-logic classes are tested without WordPress; the
 * handful of WP functions they touch are stubbed here. Database-backed
 * classes are covered by integration tests (tests/Integration, WP test suite).
 */

declare(strict_types=1);

define( 'ABSPATH', sys_get_temp_dir() . '/wpngm-fake-wp/' );
define( 'WPNGM_DB_VERSION', 5 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

require dirname( __DIR__ ) . '/includes/autoload.php';
require __DIR__ . '/Support/InMemory.php';

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value ) {
		return $GLOBALS['wpngm_test_filters'][ $hook ] ?? $value;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}
