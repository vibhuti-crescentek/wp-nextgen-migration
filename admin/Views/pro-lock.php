<?php
/**
 * Inline "this is a Pro feature" note with an upgrade link.
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 * @var string $wpngm_feature Feature id from FeatureCatalog.
 */

use WPNextGenMigration\Admin\Admin;
use WPNextGenMigration\Pro\ProLinks;

defined( 'ABSPATH' ) || exit;

$wpngm_bridge = $c->get( 'pro' );
$wpngm_buy    = ProLinks::purchase_url( $wpngm_feature );
?>
<p class="wpngm-pro-lock description">
	<span class="dashicons dashicons-lock" aria-hidden="true"></span>
	<?php echo esc_html( $wpngm_bridge->message( $wpngm_feature ) ); ?>
	<?php if ( $wpngm_bridge->is_active() ) : ?>
		<a href="<?php echo esc_url( Admin::page_url( Admin::SLUG . '-license' ) ); ?>"><?php esc_html_e( 'Manage license', 'wp-nextgen-migration' ); ?></a>
	<?php elseif ( '' !== $wpngm_buy ) : ?>
		<a href="<?php echo esc_url( $wpngm_buy ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Upgrade to Pro', 'wp-nextgen-migration' ); ?></a>
	<?php endif; ?>
</p>
