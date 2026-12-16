<?php
/**
 * Pro Features overview: every Pro feature with its current state. Lite
 * shows this page so users can see what Pro adds; it contains no Pro logic.
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 */

use WPNextGenMigration\Admin\Admin;
use WPNextGenMigration\Pro\FeatureCatalog;
use WPNextGenMigration\Pro\ProBridge;
use WPNextGenMigration\Pro\ProLinks;

defined( 'ABSPATH' ) || exit;

$wpngm_bridge = $c->get( 'pro' );
$wpngm_buy    = ProLinks::purchase_url();
$wpngm_groups = array(
	'backup'       => __( 'Backup', 'wp-nextgen-migration' ),
	'restore'      => __( 'Restore', 'wp-nextgen-migration' ),
	'migration'    => __( 'Migration', 'wp-nextgen-migration' ),
	'security'     => __( 'Security & Recovery', 'wp-nextgen-migration' ),
	'intelligence' => __( 'AI & Intelligence', 'wp-nextgen-migration' ),
	'agency'       => __( 'Agency', 'wp-nextgen-migration' ),
);
$wpngm_state_labels = array(
	ProBridge::AVAILABLE => __( 'Active', 'wp-nextgen-migration' ),
	ProBridge::GRACE     => __( 'Active (grace period)', 'wp-nextgen-migration' ),
	ProBridge::EXPIRED   => __( 'License expired', 'wp-nextgen-migration' ),
	ProBridge::LOCKED    => __( 'Locked', 'wp-nextgen-migration' ),
);
$wpngm_state_badges = array(
	ProBridge::AVAILABLE => 'pass',
	ProBridge::GRACE     => 'warn',
	ProBridge::EXPIRED   => 'fail',
	ProBridge::LOCKED    => 'queued',
);
?>
<section class="wpngm-card wpngm-pro-hero">
	<h2><?php esc_html_e( 'WP NextGEN Migration Pro', 'wp-nextgen-migration' ); ?></h2>
	<?php if ( $wpngm_bridge->is_active() ) : ?>
		<p><?php esc_html_e( 'The Pro add-on is installed. Feature availability depends on your license.', 'wp-nextgen-migration' ); ?></p>
		<p><a class="button button-primary" href="<?php echo esc_url( Admin::page_url( Admin::SLUG . '-license' ) ); ?>"><?php esc_html_e( 'License & Plans', 'wp-nextgen-migration' ); ?></a></p>
	<?php else : ?>
		<p><?php esc_html_e( 'Backup, restore and migration stay fully usable in Lite. Pro adds incremental and pre-update backups and the AI Migration Planner today, with ThreatGuard and agency tools on the way.', 'wp-nextgen-migration' ); ?></p>
		<?php if ( '' !== $wpngm_buy ) : ?>
			<p><a class="button button-primary" href="<?php echo esc_url( $wpngm_buy ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get WP NextGEN Migration Pro', 'wp-nextgen-migration' ); ?></a></p>
		<?php endif; ?>
	<?php endif; ?>
</section>

<?php foreach ( $wpngm_groups as $wpngm_group => $wpngm_group_label ) : ?>
	<h2><?php echo esc_html( $wpngm_group_label ); ?></h2>
	<div class="wpngm-grid wpngm-pro-grid">
		<?php foreach ( FeatureCatalog::all() as $wpngm_id => $wpngm_f ) : ?>
			<?php
			if ( $wpngm_f['group'] !== $wpngm_group ) {
				continue;
			}
			$wpngm_state = $wpngm_f['available'] ? $wpngm_bridge->state( $wpngm_id ) : 'soon';
			?>
			<article class="wpngm-card wpngm-pro-feature" data-feature="<?php echo esc_attr( $wpngm_id ); ?>">
				<h3><?php echo esc_html( $wpngm_f['label'] ); ?></h3>
				<p class="wpngm-muted"><?php echo esc_html( $wpngm_f['description'] ); ?></p>
				<?php if ( 'soon' === $wpngm_state ) : ?>
					<span class="wpngm-badge"><?php esc_html_e( 'Coming soon', 'wp-nextgen-migration' ); ?></span>
				<?php else : ?>
					<span class="wpngm-badge wpngm-badge-<?php echo esc_attr( $wpngm_state_badges[ $wpngm_state ] ?? 'queued' ); ?>"><?php echo esc_html( $wpngm_state_labels[ $wpngm_state ] ?? $wpngm_state ); ?></span>
					<?php if ( ProBridge::AVAILABLE !== $wpngm_state && ! $wpngm_bridge->is_active() && '' !== ProLinks::purchase_url( $wpngm_id ) ) : ?>
						<a href="<?php echo esc_url( ProLinks::purchase_url( $wpngm_id ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Upgrade', 'wp-nextgen-migration' ); ?></a>
					<?php endif; ?>
				<?php endif; ?>
			</article>
		<?php endforeach; ?>
	</div>
<?php endforeach; ?>
