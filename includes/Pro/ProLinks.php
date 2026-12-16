<?php
/**
 * Where "Upgrade" buttons point. No store URL is hard-coded: it comes from
 * the WPNGM_PURCHASE_URL constant, then config/pro.php, then the
 * "wpngm_purchase_url" filter. When nothing is configured the URL is empty
 * and the UI hides purchase buttons.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Pro;

final class ProLinks {

	public static function base_purchase_url(): string {
		$url = '';
		if ( defined( 'WPNGM_PURCHASE_URL' ) ) {
			$url = (string) constant( 'WPNGM_PURCHASE_URL' );
		} else {
			$file = dirname( __DIR__, 2 ) . '/config/pro.php';
			if ( is_file( $file ) ) {
				$cfg = include $file;
				$url = is_array( $cfg ) ? (string) ( $cfg['purchase_url'] ?? '' ) : '';
			}
		}
		$url = (string) apply_filters( 'wpngm_purchase_url', $url );
		return preg_match( '#^https?://[^\s"<>]+$#i', $url ) ? $url : '';
	}

	/** Purchase page, tagged with the feature that sent the user there. */
	public static function purchase_url( string $feature = '' ): string {
		$url = self::base_purchase_url();
		if ( '' === $url ) {
			return '';
		}
		$args = array( 'utm_source' => 'plugin', 'utm_medium' => 'lite' );
		if ( '' !== $feature && FeatureCatalog::is_known( $feature ) ) {
			$args = array( 'feature' => $feature ) + $args;
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
	}
}
