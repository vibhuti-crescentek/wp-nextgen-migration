<?php
/**
 * System status (live checks, including HTTP-based checks).
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 */

use WPNextGenMigration\Core\SystemStatus;

defined( 'ABSPATH' ) || exit;

$wpngm_checks  = $c->get( 'system_status' )->run( true );
set_site_transient( 'wpngm_status_cache', $wpngm_checks, 10 * MINUTE_IN_SECONDS );
$wpngm_summary = SystemStatus::summarize( $wpngm_checks );
$wpngm_groups  = array(
	'platform'   => __( 'Platform', 'wp-nextgen-migration' ),
	'extensions' => __( 'PHP extensions', 'wp-nextgen-migration' ),
	'limits'     => __( 'Server limits', 'wp-nextgen-migration' ),
	'database'   => __( 'Database', 'wp-nextgen-migration' ),
	'storage'    => __( 'Storage', 'wp-nextgen-migration' ),
	'security'   => __( 'Security', 'wp-nextgen-migration' ),
	'background' => __( 'Background processing', 'wp-nextgen-migration' ),
);
$wpngm_icons   = array(
	'pass' => __( 'Pass', 'wp-nextgen-migration' ),
	'warn' => __( 'Warning', 'wp-nextgen-migration' ),
	'fail' => __( 'Fail', 'wp-nextgen-migration' ),
	'info' => __( 'Info', 'wp-nextgen-migration' ),
);
?>
<section class="wpngm-card wpngm-wide wpngm-status-head">
	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: passed, 2: warnings, 3: failures */
				__( '%1$d passed · %2$d warnings · %3$d failures', 'wp-nextgen-migration' ),
				$wpngm_summary['pass'],
				$wpngm_summary['warn'],
				$wpngm_summary['fail']
			)
		);
		?>
	</p>
	<div class="wpngm-actions">
		<a class="button" href=""><?php esc_html_e( 'Re-run checks', 'wp-nextgen-migration' ); ?></a>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wpngm_export_status">
			<?php wp_nonce_field( 'wpngm_export_status' ); ?>
			<button class="button"><?php esc_html_e( 'Download report (JSON)', 'wp-nextgen-migration' ); ?></button>
		</form>
	</div>
</section>

<?php foreach ( $wpngm_groups as $wpngm_gid => $wpngm_glabel ) : ?>
	<?php $wpngm_rows = array_filter( $wpngm_checks, static fn( $r ) => $r['group'] === $wpngm_gid ); ?>
	<?php if ( ! $wpngm_rows ) { continue; } ?>
	<section class="wpngm-card wpngm-wide">
		<h2><?php echo esc_html( $wpngm_glabel ); ?></h2>
		<table class="widefat striped wpngm-table">
			<tbody>
			<?php foreach ( $wpngm_rows as $wpngm_r ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $wpngm_r['label'] ); ?></th>
					<td><span class="wpngm-badge wpngm-badge-<?php echo esc_attr( $wpngm_r['status'] ); ?>"><?php echo esc_html( $wpngm_icons[ $wpngm_r['status'] ] ); ?></span></td>
					<td><code><?php echo esc_html( $wpngm_r['value'] ); ?></code></td>
					<td class="wpngm-muted"><?php echo esc_html( $wpngm_r['help'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</section>
<?php endforeach; ?>
