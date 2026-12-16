<?php
/**
 * Overview. Shows only measured state; nothing is inferred or invented.
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 */

use WPNextGenMigration\Admin\Admin;
use WPNextGenMigration\Admin\Overview;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\Worker;

defined( 'ABSPATH' ) || exit;

$wpngm_o     = ( new Overview( $c ) )->collect();
$wpngm_now   = time();
$wpngm_start = $wpngm_now - Overview::DAYS * DAY_IN_SECONDS;
$wpngm_when  = static fn( int $ts ) => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
$wpngm_ago   = static fn( int $ts ) => sprintf( /* translators: %s: time difference */ __( '%s ago', 'wp-nextgen-migration' ), human_time_diff( $ts, time() ) );
$wpngm_state = array(
	'verified'   => __( 'Verified backup', 'wp-nextgen-migration' ),
	'unverified' => __( 'Backup that failed verification', 'wp-nextgen-migration' ),
	'failed'     => __( 'Failed backup', 'wp-nextgen-migration' ),
);
$wpngm_counts = array_count_values( array_column( $wpngm_o['points'], 'state' ) );
$wpngm_sev    = array(
	'critical' => __( 'Act now', 'wp-nextgen-migration' ),
	'warning'  => __( 'Check soon', 'wp-nextgen-migration' ),
	'info'     => __( 'For your information', 'wp-nextgen-migration' ),
);
$wpngm_rank   = array( 'critical' => 0, 'warning' => 1, 'info' => 2 );
$wpngm_alerts = $wpngm_o['alerts'];
usort( $wpngm_alerts, static fn( $a, $b ) => ( $wpngm_rank[ $a['severity'] ] ?? 3 ) <=> ( $wpngm_rank[ $b['severity'] ] ?? 3 ) );
?>
<section class="wpngm-timeline" aria-labelledby="wpngm-timeline-title">
	<div class="wpngm-timeline-head">
		<h2 id="wpngm-timeline-title"><?php esc_html_e( 'Restore points, last 30 days', 'wp-nextgen-migration' ); ?></h2>
		<p class="wpngm-timeline-facts">
			<span>
				<?php esc_html_e( 'Last good backup', 'wp-nextgen-migration' ); ?>
				<strong class="<?php echo ( ! $wpngm_o['last_good'] || $wpngm_now - $wpngm_o['last_good'] > 2 * DAY_IN_SECONDS ) ? 'wpngm-status-fail' : ''; ?>"><?php echo esc_html( $wpngm_o['last_good'] ? $wpngm_ago( $wpngm_o['last_good'] ) : __( 'none', 'wp-nextgen-migration' ) ); ?></strong>
			</span>
			<span>
				<?php esc_html_e( 'Next scheduled', 'wp-nextgen-migration' ); ?>
				<strong><?php echo esc_html( $wpngm_o['next_run'] ? $wpngm_when( $wpngm_o['next_run'] ) : __( 'not scheduled', 'wp-nextgen-migration' ) ); ?></strong>
			</span>
			<span>
				<?php esc_html_e( 'Storage used', 'wp-nextgen-migration' ); ?>
				<strong><?php echo esc_html( ( size_format( $wpngm_o['storage_bytes'] ) ?: '0 B' ) . ' / ' . sprintf( /* translators: %d: count */ _n( '%d backup', '%d backups', $wpngm_o['backups'], 'wp-nextgen-migration' ), $wpngm_o['backups'] ) ); ?></strong>
			</span>
		</p>
	</div>
	<?php if ( ! $wpngm_o['points'] ) : ?>
		<div class="wpngm-strip is-empty">
			<p><?php esc_html_e( 'No backups in the last 30 days, so there is nothing to restore if something goes wrong.', 'wp-nextgen-migration' ); ?></p>
			<a class="button button-primary" href="<?php echo esc_url( Admin::page_url( Admin::SLUG . '-backups' ) ); ?>"><?php esc_html_e( 'Back up now', 'wp-nextgen-migration' ); ?></a>
		</div>
	<?php else : ?>
		<p class="screen-reader-text">
			<?php
			/* translators: 1: verified, 2: failed */
			echo esc_html( sprintf( __( '%1$d verified and %2$d failed backups in the last 30 days.', 'wp-nextgen-migration' ), $wpngm_counts['verified'] ?? 0, ( $wpngm_counts['failed'] ?? 0 ) + ( $wpngm_counts['unverified'] ?? 0 ) ) );
			?>
		</p>
		<ol class="wpngm-strip" style="--wpngm-days: <?php echo (int) Overview::DAYS; ?>">
			<?php foreach ( $wpngm_o['points'] as $wpngm_p ) : ?>
				<?php $wpngm_pos = max( 0, min( 100, ( $wpngm_p['ts'] - $wpngm_start ) / ( $wpngm_now - $wpngm_start ) * 100 ) ); ?>
				<li class="wpngm-tick is-<?php echo esc_attr( $wpngm_p['state'] ); ?><?php echo $wpngm_p['offsite'] ? ' is-offsite' : ''; ?>" style="left: <?php echo esc_attr( number_format( $wpngm_pos, 2, '.', '' ) ); ?>%" title="<?php echo esc_attr( $wpngm_when( $wpngm_p['ts'] ) . ' — ' . $wpngm_state[ $wpngm_p['state'] ] . ( $wpngm_p['offsite'] ? ', ' . __( 'with a remote copy', 'wp-nextgen-migration' ) : '' ) ); ?>">
					<span class="screen-reader-text"><?php echo esc_html( $wpngm_when( $wpngm_p['ts'] ) . ': ' . $wpngm_state[ $wpngm_p['state'] ] ); ?></span>
				</li>
			<?php endforeach; ?>
		</ol>
		<div class="wpngm-strip-axis" aria-hidden="true"><span><?php esc_html_e( '30 days ago', 'wp-nextgen-migration' ); ?></span><span><?php esc_html_e( 'Today', 'wp-nextgen-migration' ); ?></span></div>
		<ul class="wpngm-strip-legend">
			<li><i class="wpngm-tick is-verified" aria-hidden="true"></i><?php esc_html_e( 'Verified', 'wp-nextgen-migration' ); ?></li>
			<li><i class="wpngm-tick is-verified is-offsite" aria-hidden="true"></i><?php esc_html_e( 'Verified, with a remote copy', 'wp-nextgen-migration' ); ?></li>
			<li><i class="wpngm-tick is-failed" aria-hidden="true"></i><?php esc_html_e( 'Failed', 'wp-nextgen-migration' ); ?></li>
		</ul>
	<?php endif; ?>
</section>

<div class="wpngm-overview">
	<section class="wpngm-card wpngm-attention" aria-labelledby="wpngm-attention-title">
		<h2 id="wpngm-attention-title"><?php esc_html_e( 'Needs your attention', 'wp-nextgen-migration' ); ?></h2>
		<?php if ( ! $wpngm_alerts ) : ?>
			<p class="wpngm-calm"><?php esc_html_e( 'Nothing right now. Alerts about backups, security and the server appear here.', 'wp-nextgen-migration' ); ?></p>
		<?php else : ?>
			<ul class="wpngm-alerts">
				<?php foreach ( array_slice( $wpngm_alerts, 0, 8 ) as $wpngm_a ) : ?>
					<li class="is-<?php echo esc_attr( $wpngm_a['severity'] ); ?>">
						<span class="wpngm-alert-level"><?php echo esc_html( $wpngm_sev[ $wpngm_a['severity'] ] ?? '' ); ?></span>
						<a href="<?php echo esc_url( $wpngm_a['url'] ); ?>"><?php echo esc_html( $wpngm_a['text'] ); ?></a>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</section>

	<section class="wpngm-card wpngm-scores" aria-labelledby="wpngm-scores-title">
		<h2 id="wpngm-scores-title"><?php esc_html_e( 'Site status', 'wp-nextgen-migration' ); ?></h2>
		<dl>
			<?php foreach ( $wpngm_o['scores'] as $wpngm_s ) : ?>
				<?php $wpngm_level = null === $wpngm_s['value'] ? 'none' : ( $wpngm_s['value'] >= 80 ? 'pass' : ( $wpngm_s['value'] >= 50 ? 'warn' : 'fail' ) ); ?>
				<div class="wpngm-score-row is-<?php echo esc_attr( $wpngm_level ); ?>">
					<dt><a href="<?php echo esc_url( $wpngm_s['url'] ); ?>"><?php echo esc_html( $wpngm_s['label'] ); ?></a></dt>
					<dd class="wpngm-score-value">
						<?php if ( null === $wpngm_s['value'] ) : ?>
							<span class="wpngm-muted">—</span>
						<?php else : ?>
							<?php echo esc_html( (string) $wpngm_s['value'] ); ?><small>/100</small>
							<meter min="0" max="100" low="50" high="80" optimum="100" value="<?php echo esc_attr( (string) $wpngm_s['value'] ); ?>"></meter>
						<?php endif; ?>
					</dd>
					<dd class="wpngm-score-text"><?php echo esc_html( $wpngm_s['text'] ); ?></dd>
				</div>
			<?php endforeach; ?>
			<div class="wpngm-score-row is-<?php echo esc_attr( 'failed' === $wpngm_o['migration']['status'] ? 'fail' : ( 'applied' === $wpngm_o['migration']['status'] ? 'warn' : 'none' ) ); ?>">
				<dt><a href="<?php echo esc_url( $wpngm_o['migration']['url'] ); ?>"><?php esc_html_e( 'Migration', 'wp-nextgen-migration' ); ?></a></dt>
				<dd class="wpngm-score-text"><?php echo esc_html( $wpngm_o['migration']['text'] ); ?></dd>
			</div>
		</dl>
	</section>

	<section class="wpngm-card" aria-labelledby="wpngm-reco-title">
		<h2 id="wpngm-reco-title"><?php esc_html_e( 'Recommended next steps', 'wp-nextgen-migration' ); ?></h2>
		<?php if ( ! $wpngm_o['recommendations'] ) : ?>
			<p class="wpngm-calm"><?php esc_html_e( 'Your setup covers the basics. Recommendations appear here when something can be improved.', 'wp-nextgen-migration' ); ?></p>
		<?php else : ?>
			<ul class="wpngm-reco">
				<?php foreach ( array_slice( $wpngm_o['recommendations'], 0, 5 ) as $wpngm_r ) : ?>
					<li><a href="<?php echo esc_url( $wpngm_r['url'] ); ?>"><?php echo esc_html( $wpngm_r['text'] ); ?></a><?php if ( ! empty( $wpngm_r['source'] ) ) : ?> <span class="wpngm-muted"><?php echo esc_html( (string) $wpngm_r['source'] ); ?></span><?php endif; ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</section>

	<section class="wpngm-card" aria-labelledby="wpngm-activity-title">
		<h2 id="wpngm-activity-title"><?php esc_html_e( 'Recent activity', 'wp-nextgen-migration' ); ?></h2>
		<?php if ( ! $wpngm_o['activity'] ) : ?>
			<p class="wpngm-calm"><?php esc_html_e( 'No activity yet.', 'wp-nextgen-migration' ); ?></p>
		<?php else : ?>
			<ul class="wpngm-activity">
				<?php foreach ( $wpngm_o['activity'] as $wpngm_x ) : ?>
					<li class="is-<?php echo esc_attr( $wpngm_x['result'] ); ?>">
						<span><?php echo esc_html( Overview::action_label( $wpngm_x['action'] ) ); ?><?php echo 'success' !== $wpngm_x['result'] ? ' (' . esc_html( $wpngm_x['result'] ) . ')' : ''; ?></span>
						<span class="wpngm-muted"><?php echo esc_html( $wpngm_x['user'] ); ?>, <time datetime="<?php echo esc_attr( gmdate( 'c', $wpngm_x['at'] ) ); ?>"><?php echo esc_html( $wpngm_ago( $wpngm_x['at'] ) ); ?></time></span>
					</li>
				<?php endforeach; ?>
			</ul>
			<a href="<?php echo esc_url( Admin::page_url( Admin::SLUG . '-logs' ) ); ?>"><?php esc_html_e( 'Open the activity log', 'wp-nextgen-migration' ); ?></a>
		<?php endif; ?>
	</section>
</div>

<?php
$wpngm_jobs   = $c->get( 'jobs' )->recent( 10 );
$wpngm_jcount = $c->get( 'jobs' )->counts();
$wpngm_last   = get_site_option( Worker::LAST_RUN_OPTION );
?>
<details class="wpngm-card wpngm-wide wpngm-system">
	<summary>
		<?php esc_html_e( 'Background tasks and audit trail', 'wp-nextgen-migration' ); ?>
		<span class="wpngm-muted">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: last run, 2: queued, 3: running, 4: failed */
					__( 'Worker last ran %1$s; %2$d queued, %3$d running, %4$d failed.', 'wp-nextgen-migration' ),
					is_array( $wpngm_last ) && isset( $wpngm_last['time'] ) ? $wpngm_ago( (int) $wpngm_last['time'] ) : __( 'never', 'wp-nextgen-migration' ),
					$wpngm_jcount[ Job::QUEUED ] ?? 0,
					$wpngm_jcount[ Job::RUNNING ] ?? 0,
					$wpngm_jcount[ Job::FAILED ] ?? 0
				)
			);
			?>
		</span>
	</summary>
	<p>
		<button type="button" class="button" data-wpngm-action="maintenance"><?php esc_html_e( 'Run maintenance now', 'wp-nextgen-migration' ); ?></button>
		<button type="button" class="button" data-wpngm-action="verify-audit"><?php esc_html_e( 'Verify the audit trail', 'wp-nextgen-migration' ); ?></button>
		<span id="wpngm-audit-result" class="wpngm-muted"></span>
	</p>
	<p class="wpngm-muted"><?php esc_html_e( 'Each audit entry is cryptographically chained to the previous one; verification detects edited, inserted or deleted entries.', 'wp-nextgen-migration' ); ?></p>
	<?php if ( $wpngm_jobs ) : ?>
		<table class="widefat striped wpngm-table" data-wpngm-jobs>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'ID', 'wp-nextgen-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Task', 'wp-nextgen-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'wp-nextgen-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Progress', 'wp-nextgen-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Message', 'wp-nextgen-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Created', 'wp-nextgen-migration' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'wp-nextgen-migration' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $wpngm_jobs as $wpngm_job ) : ?>
				<tr data-job-id="<?php echo esc_attr( (string) $wpngm_job->id ); ?>" data-terminal="<?php echo $wpngm_job->is_terminal() ? '1' : '0'; ?>">
					<td><?php echo esc_html( (string) $wpngm_job->id ); ?></td>
					<td><code><?php echo esc_html( $wpngm_job->type ); ?></code></td>
					<td><span class="wpngm-badge wpngm-badge-<?php echo esc_attr( $wpngm_job->status ); ?>" data-field="status"><?php echo esc_html( $wpngm_job->status ); ?></span></td>
					<td><progress max="100" value="<?php echo esc_attr( (string) $wpngm_job->progress ); ?>" data-field="progress"><?php echo esc_html( round( $wpngm_job->progress ) . '%' ); ?></progress></td>
					<td data-field="message"><?php echo esc_html( $wpngm_job->message ); ?></td>
					<td><?php echo esc_html( $wpngm_ago( $wpngm_job->created_at ) ); ?></td>
					<td>
						<?php if ( ! $wpngm_job->is_terminal() ) : ?>
							<button type="button" class="button-link" data-wpngm-action="cancel-job" data-job-id="<?php echo esc_attr( (string) $wpngm_job->id ); ?>"><?php esc_html_e( 'Cancel', 'wp-nextgen-migration' ); ?></button>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</details>
