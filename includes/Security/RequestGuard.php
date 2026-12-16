<?php
/**
 * Nonce + capability enforcement for admin-post and AJAX handlers, plus
 * client identification for rate limiting and audit logging.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

use WPNextGenMigration\Core\Capabilities;

final class RequestGuard {

	/**
	 * Abort with 403 unless the current request carries a valid nonce for the
	 * action and the user holds the capability.
	 */
	public static function enforce( string $action, string $capability, string $nonce_field = '_wpnonce' ): void {
		if ( ! Capabilities::current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'wp-nextgen-migration' ), 403 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$nonce = isset( $_REQUEST[ $nonce_field ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $nonce_field ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			wp_die( esc_html__( 'Your session has expired or the request is invalid. Please reload the page and try again.', 'wp-nextgen-migration' ), 403 );
		}
	}

	/**
	 * Best-effort client IP. Proxy headers are only honored when the direct
	 * peer is listed in the "wpngm_trusted_proxies" filter, so attackers cannot
	 * spoof X-Forwarded-For to evade rate limits.
	 */
	public static function client_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore
		$remote = filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '0.0.0.0';

		$trusted = function_exists( 'apply_filters' ) ? (array) apply_filters( 'wpngm_trusted_proxies', array() ) : array();
		if ( in_array( $remote, $trusted, true ) && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) { // phpcs:ignore
			$chain = array_map( 'trim', explode( ',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'] ) ); // phpcs:ignore
			foreach ( array_reverse( $chain ) as $ip ) {
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) && ! in_array( $ip, $trusted, true ) ) {
					return $ip;
				}
			}
		}
		return $remote;
	}
}
