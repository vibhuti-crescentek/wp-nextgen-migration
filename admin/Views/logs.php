<?php
/**
 * Activity logs: operational log and tamper-evident audit trail.
 *
 * @package WPNextGenMigration
 */

use WPNextGenMigration\Admin\Admin;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Logger\WpdbAuditStore;
use WPNextGenMigration\Logger\WpdbLogWriter;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
$wpngm_tab    = isset( $_GET['tab'] ) && 'audit' === $_GET['tab'] ? 'audit' : 'logs';
$wpngm_search = isset( $_GET['s'] ) ? substr( sanitize_text_field( wp_unslash( $_GET['s'] ) ), 0, 200 ) : '';
$wpngm_level  = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : '';
$wpngm_paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
// phpcs:enable
$wpngm_level = isset( Logger::LEVELS[ $wpngm_level ] ) ? $wpngm_level : '';
$wpngm_per   = 50;

$wpngm_res = 'audit' === $wpngm_tab
	? WpdbAuditStore::query( $wpngm_search, $wpngm_paged, $wpngm_per )
	: WpdbLogWriter::query( array( 'level' => $wpngm_level, 'search' => $wpngm_search ), $wpngm_paged, $wpngm_per );
$wpngm_pages = max( 1, (int) ceil( $wpngm_res['total'] / $wpngm_per ) );
?>
<nav class="wpngm-subtabs">
	<a href="<?php echo esc_url( Admin::page_url( Admin::SLUG . '-logs' ) ); ?>" class="<?php echo 'logs' === $wpngm_tab ? 'is-active' : ''; ?>"><?php esc_html_e( 'Operational log', 'wp-nextgen-migration' ); ?></a>
	<a href="<?php echo esc_url( Admin::page_url( Admin::SLUG . '-logs', array( 'tab' => 'audit' ) ) ); ?>" class="<?php echo 'audit' === $wpngm_tab ? 'is-active' : ''; ?>"><?php esc_html_e( 'Audit trail', 'wp-nextgen-migration' ); ?></a>
</nav>

<section class="wpngm-card wpngm-wide">
	<form method="get" class="wpngm-filters">
		<input type="hidden" name="page" value="<?php echo esc_attr( Admin::SLUG . '-logs' ); ?>">
		<?php if ( 'audit' === $wpngm_tab ) : ?>
			<input type="hidden" name="tab" value="audit">
		<?php else : ?>
			<label>
				<span class="screen-reader-text"><?php esc_html_e( 'Level', 'wp-nextgen-migration' ); ?></span>
				<select name="level">
					<option value=""><?php esc_html_e( 'All levels', 'wp-nextgen-migration' ); ?></option>
					<?php foreach ( array_keys( Logger::LEVELS ) as $wpngm_l ) : ?>
						<option value="<?php echo esc_attr( $wpngm_l ); ?>" <?php selected( $wpngm_level, $wpngm_l ); ?>><?php echo esc_html( ucfirst( $wpngm_l ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		<?php endif; ?>
		<label>
			<span class="screen-reader-text"><?php esc_html_e( 'Search', 'wp-nextgen-migration' ); ?></span>
			<input type="search" name="s" value="<?php echo esc_attr( $wpngm_search ); ?>" placeholder="<?php esc_attr_e( 'Search…', 'wp-nextgen-migration' ); ?>">
		</label>
		<button class="button"><?php esc_html_e( 'Filter', 'wp-nextgen-migration' ); ?></button>
		<?php if ( 'audit' === $wpngm_tab ) : ?>
			<button type="button" class="button button-secondary" data-wpngm-action="verify-audit"><?php esc_html_e( 'Verify integrity', 'wp-nextgen-migration' ); ?></button>
			<span id="wpngm-audit-result" class="wpngm-inline-result"></span>
		<?php endif; ?>
	</form>

	<p class="wpngm-muted">
		<?php
		/* translators: %s: number of entries */
		echo esc_html( sprintf( _n( '%s entry', '%s entries', $wpngm_res['total'], 'wp-nextgen-migration' ), number_format_i18n( $wpngm_res['total'] ) ) );
		?>
	</p>

	<?php if ( ! $wpngm_res['rows'] ) : ?>
		<p><?php esc_html_e( 'No entries match.', 'wp-nextgen-migration' ); ?></p>
	<?php elseif ( 'audit' === $wpngm_tab ) : ?>
		<table class="widefat striped wpngm-table">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Time (UTC)', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'User', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'IP', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Action', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Object', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Result', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Details', 'wp-nextgen-migration' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $wpngm_res['rows'] as $wpngm_row ) : ?>
				<?php $wpngm_user = (int) $wpngm_row['user_id'] ? get_userdata( (int) $wpngm_row['user_id'] ) : null; ?>
				<tr>
					<td><?php echo esc_html( $wpngm_row['created_at'] ); ?></td>
					<td><?php echo esc_html( $wpngm_user ? $wpngm_user->user_login : ( (int) $wpngm_row['user_id'] ? '#' . $wpngm_row['user_id'] : __( 'System', 'wp-nextgen-migration' ) ) ); ?></td>
					<td><?php echo esc_html( $wpngm_row['ip'] ); ?></td>
					<td><code><?php echo esc_html( $wpngm_row['action'] ); ?></code></td>
					<td><?php echo esc_html( trim( $wpngm_row['object_type'] . ' ' . $wpngm_row['object_id'] ) ); ?></td>
					<td><span class="wpngm-badge wpngm-badge-<?php echo esc_attr( $wpngm_row['result'] ); ?>"><?php echo esc_html( $wpngm_row['result'] ); ?></span></td>
					<td><?php if ( $wpngm_row['details'] ) : ?><details><summary><?php esc_html_e( 'View', 'wp-nextgen-migration' ); ?></summary><pre><?php echo esc_html( (string) wp_json_encode( json_decode( $wpngm_row['details'], true ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre></details><?php endif; ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php else : ?>
		<table class="widefat striped wpngm-table">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Time (UTC)', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Level', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Channel', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Job', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Message', 'wp-nextgen-migration' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $wpngm_res['rows'] as $wpngm_row ) : ?>
				<tr>
					<td><?php echo esc_html( $wpngm_row['created_at'] ); ?></td>
					<td><span class="wpngm-badge wpngm-level-<?php echo esc_attr( $wpngm_row['level'] ); ?>"><?php echo esc_html( $wpngm_row['level'] ); ?></span></td>
					<td><?php echo esc_html( $wpngm_row['channel'] ); ?></td>
					<td><?php echo esc_html( (string) ( $wpngm_row['job_id'] ?? '' ) ); ?></td>
					<td>
						<?php echo esc_html( $wpngm_row['message'] ); ?>
						<?php if ( $wpngm_row['context'] ) : ?>
							<details><summary><?php esc_html_e( 'Context', 'wp-nextgen-migration' ); ?></summary><pre><?php echo esc_html( (string) wp_json_encode( json_decode( $wpngm_row['context'], true ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre></details>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<?php if ( $wpngm_pages > 1 ) : ?>
		<div class="tablenav"><div class="tablenav-pages">
			<?php
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $wpngm_paged,
						'total'   => $wpngm_pages,
					)
				)
			);
			?>
		</div></div>
	<?php endif; ?>
</section>
