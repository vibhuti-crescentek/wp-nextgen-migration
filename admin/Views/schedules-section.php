<?php
/**
 * Backup schedules (included in the Backups page).
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 */

use WPNextGenMigration\Backup\Components;
use WPNextGenMigration\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

$wpngm_schedules  = $c->get( 'schedules' )->all();
$wpngm_can_edit   = Capabilities::current_user_can( Capabilities::MANAGE );
$wpngm_freq_label = array(
	'every_15_minutes' => __( 'Every 15 minutes', 'wp-nextgen-migration' ),
	'hourly'           => __( 'Hourly', 'wp-nextgen-migration' ),
	'daily'            => __( 'Daily', 'wp-nextgen-migration' ),
	'weekly'           => __( 'Weekly', 'wp-nextgen-migration' ),
	'monthly'          => __( 'Monthly', 'wp-nextgen-migration' ),
	'custom'           => __( 'Every N hours', 'wp-nextgen-migration' ),
);
$wpngm_days = array( __( 'Sunday', 'wp-nextgen-migration' ), __( 'Monday', 'wp-nextgen-migration' ), __( 'Tuesday', 'wp-nextgen-migration' ), __( 'Wednesday', 'wp-nextgen-migration' ), __( 'Thursday', 'wp-nextgen-migration' ), __( 'Friday', 'wp-nextgen-migration' ), __( 'Saturday', 'wp-nextgen-migration' ) );

$wpngm_describe = static function ( array $s ) use ( $wpngm_freq_label, $wpngm_days ): string {
	switch ( $s['frequency'] ) {
		case 'every_15_minutes':
			return $wpngm_freq_label['every_15_minutes'];
		case 'hourly':
			/* translators: %s: minute */
			return sprintf( __( 'Hourly at :%s', 'wp-nextgen-migration' ), substr( $s['time'], 3 ) );
		case 'weekly':
			/* translators: 1: weekday, 2: time */
			return sprintf( __( '%1$s at %2$s', 'wp-nextgen-migration' ), $wpngm_days[ (int) $s['weekday'] ], $s['time'] );
		case 'monthly':
			/* translators: 1: day of month, 2: time */
			return sprintf( __( 'Monthly on day %1$d at %2$s', 'wp-nextgen-migration' ), (int) $s['monthday'], $s['time'] );
		case 'custom':
			/* translators: 1: hours, 2: time */
			return sprintf( __( 'Every %1$d hours from %2$s', 'wp-nextgen-migration' ), (int) $s['interval_hours'], $s['time'] );
		default:
			/* translators: %s: time */
			return sprintf( __( 'Daily at %s', 'wp-nextgen-migration' ), $s['time'] );
	}
};
?>
<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'Schedules', 'wp-nextgen-migration' ); ?></h2>
	<p class="wpngm-muted">
		<?php
		echo esc_html(
			sprintf(
				/* translators: %s: timezone */
				__( 'Times are in the site timezone (%s). Schedules run from the background worker; for reliable timing configure the server cron command shown in Settings.', 'wp-nextgen-migration' ),
				wp_timezone_string()
			)
		);
		?>
	</p>
	<?php if ( ! $wpngm_schedules ) : ?>
		<p class="wpngm-status-warn"><?php esc_html_e( 'No schedule yet: backups only happen when someone starts one.', 'wp-nextgen-migration' ); ?></p>
	<?php else : ?>
		<table class="widefat striped wpngm-table">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Schedule', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'What', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Keep', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Next run', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Last result', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Actions', 'wp-nextgen-migration' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $wpngm_schedules as $wpngm_s ) : ?>
				<?php
				$wpngm_r   = $wpngm_s['retention'];
				$wpngm_keep = array_filter(
					array(
						$wpngm_r['keep_last'] ?? 0 ? sprintf( /* translators: %d */ __( 'last %d', 'wp-nextgen-migration' ), $wpngm_r['keep_last'] ) : '',
						$wpngm_r['keep_days'] ?? 0 ? sprintf( /* translators: %d */ __( '%d days', 'wp-nextgen-migration' ), $wpngm_r['keep_days'] ) : '',
						$wpngm_r['daily'] ?? 0 ? sprintf( /* translators: %d */ __( '%d daily', 'wp-nextgen-migration' ), $wpngm_r['daily'] ) : '',
						$wpngm_r['weekly'] ?? 0 ? sprintf( /* translators: %d */ __( '%d weekly', 'wp-nextgen-migration' ), $wpngm_r['weekly'] ) : '',
						$wpngm_r['monthly'] ?? 0 ? sprintf( /* translators: %d */ __( '%d monthly', 'wp-nextgen-migration' ), $wpngm_r['monthly'] ) : '',
					)
				);
				$wpngm_mode = (string) ( $wpngm_s['backup']['mode'] ?? 'full' );
				?>
				<tr>
					<td>
						<strong><?php echo esc_html( $wpngm_s['name'] ); ?></strong><br>
						<span class="wpngm-muted"><?php echo esc_html( $wpngm_describe( $wpngm_s ) ); ?></span>
						<?php if ( ! $wpngm_s['enabled'] ) : ?>
							<span class="wpngm-badge wpngm-badge-cancelled"><?php esc_html_e( 'Paused', 'wp-nextgen-migration' ); ?></span>
						<?php endif; ?>
					</td>
					<td>
						<?php echo esc_html( implode( ', ', array_map( static fn( $x ) => Components::labels()[ $x ] ?? $x, (array) ( $wpngm_s['backup']['components'] ?? array() ) ) ) ); ?>
						<br><span class="wpngm-muted">
						<?php
						echo esc_html(
							'full' === $wpngm_mode
								? __( 'full backups', 'wp-nextgen-migration' )
								/* translators: 1: mode, 2: number */
								: sprintf( __( '%1$s, full every %2$d', 'wp-nextgen-migration' ), $wpngm_mode, (int) ( $wpngm_s['backup']['full_every'] ?? 7 ) )
						);
						?>
						</span>
					</td>
					<td><?php echo esc_html( $wpngm_keep ? implode( ', ', $wpngm_keep ) : __( 'all', 'wp-nextgen-migration' ) ); ?></td>
					<td><?php echo esc_html( $wpngm_s['next_run_at'] ? wp_date( 'Y-m-d H:i', (int) strtotime( $wpngm_s['next_run_at'] . ' UTC' ) ) : '—' ); ?></td>
					<td>
						<?php if ( $wpngm_s['last_status'] ) : ?>
							<span class="wpngm-badge wpngm-badge-<?php echo esc_attr( 'completed' === $wpngm_s['last_status'] ? 'pass' : ( 'failed' === $wpngm_s['last_status'] ? 'fail' : 'running' ) ); ?>"><?php echo esc_html( $wpngm_s['last_status'] ); ?></span>
							<?php if ( $wpngm_s['failures'] > 1 ) : ?>
								<br><span class="wpngm-status-fail">
								<?php
								/* translators: %d: count */
								echo esc_html( sprintf( __( '%d failures in a row', 'wp-nextgen-migration' ), $wpngm_s['failures'] ) );
								?>
								</span>
							<?php endif; ?>
						<?php else : ?>
							—
						<?php endif; ?>
					</td>
					<td class="wpngm-actions">
						<button type="button" class="button button-small" data-wpngm-action="run-schedule" data-id="<?php echo esc_attr( (string) $wpngm_s['id'] ); ?>"><?php esc_html_e( 'Run now', 'wp-nextgen-migration' ); ?></button>
						<?php if ( $wpngm_can_edit ) : ?>
							<button type="button" class="button button-small" data-wpngm-action="edit-schedule" data-schedule="<?php echo esc_attr( (string) wp_json_encode( $wpngm_s ) ); ?>"><?php esc_html_e( 'Edit', 'wp-nextgen-migration' ); ?></button>
							<button type="button" class="button button-small button-link-delete" data-wpngm-action="delete-schedule" data-id="<?php echo esc_attr( (string) $wpngm_s['id'] ); ?>"><?php esc_html_e( 'Delete', 'wp-nextgen-migration' ); ?></button>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<?php if ( $wpngm_can_edit ) : ?>
	<details id="wpngm-schedule-box" <?php echo $wpngm_schedules ? '' : 'open'; ?>>
		<summary><strong id="wpngm-schedule-title"><?php esc_html_e( 'Add a schedule', 'wp-nextgen-migration' ); ?></strong></summary>
		<form id="wpngm-schedule-form" class="wpngm-form">
			<input type="hidden" name="id" value="">
			<div class="wpngm-field">
				<label for="wpngm-s-name"><?php esc_html_e( 'Name', 'wp-nextgen-migration' ); ?></label>
				<input id="wpngm-s-name" name="name" type="text" class="regular-text" maxlength="191" value="<?php esc_attr_e( 'Nightly backup', 'wp-nextgen-migration' ); ?>">
			</div>
			<div class="wpngm-field">
				<label for="wpngm-s-frequency"><?php esc_html_e( 'How often', 'wp-nextgen-migration' ); ?></label>
				<select id="wpngm-s-frequency" name="frequency">
					<?php foreach ( $wpngm_freq_label as $wpngm_k => $wpngm_v ) : ?>
						<option value="<?php echo esc_attr( $wpngm_k ); ?>" <?php selected( 'daily', $wpngm_k ); ?>><?php echo esc_html( $wpngm_v ); ?></option>
					<?php endforeach; ?>
				</select>
				<label><?php esc_html_e( 'at', 'wp-nextgen-migration' ); ?> <input name="time" type="time" value="03:00"></label>
				<label data-show="weekly"><?php esc_html_e( 'on', 'wp-nextgen-migration' ); ?>
					<select name="weekday"><?php foreach ( $wpngm_days as $wpngm_i => $wpngm_d ) : ?><option value="<?php echo esc_attr( (string) $wpngm_i ); ?>"><?php echo esc_html( $wpngm_d ); ?></option><?php endforeach; ?></select>
				</label>
				<label data-show="monthly"><?php esc_html_e( 'on day', 'wp-nextgen-migration' ); ?> <input name="monthday" type="number" min="1" max="31" value="1"></label>
				<label data-show="custom"><?php esc_html_e( 'every', 'wp-nextgen-migration' ); ?> <input name="interval_hours" type="number" min="1" max="168" value="6"> <?php esc_html_e( 'hours', 'wp-nextgen-migration' ); ?></label>
			</div>
			<fieldset class="wpngm-field">
				<legend><?php esc_html_e( 'Back up', 'wp-nextgen-migration' ); ?></legend>
				<?php foreach ( Components::labels() as $wpngm_comp => $wpngm_text ) : ?>
					<label class="wpngm-check-inline"><input type="checkbox" name="components[]" value="<?php echo esc_attr( $wpngm_comp ); ?>" <?php checked( in_array( $wpngm_comp, Components::TYPE_DEFAULTS['full'], true ) ); ?>> <?php echo esc_html( $wpngm_text ); ?></label>
				<?php endforeach; ?>
				<label class="wpngm-check-inline"><input type="checkbox" name="encrypt" value="1" checked> <?php esc_html_e( 'Encrypt', 'wp-nextgen-migration' ); ?></label>
			</fieldset>
			<div class="wpngm-field">
				<label for="wpngm-s-mode"><?php esc_html_e( 'Files', 'wp-nextgen-migration' ); ?></label>
				<select id="wpngm-s-mode" name="mode">
					<option value="full"><?php esc_html_e( 'Full copy every time', 'wp-nextgen-migration' ); ?></option>
					<?php $wpngm_inc_ok = $c->get( 'pro' )->allows( 'incremental_backup' ); ?>
					<option value="incremental" <?php disabled( ! $wpngm_inc_ok ); ?>><?php esc_html_e( 'Incremental (only changes since the previous backup)', 'wp-nextgen-migration' ); ?><?php echo $wpngm_inc_ok ? '' : ' – Pro'; ?></option>
					<option value="differential" <?php disabled( ! $wpngm_inc_ok ); ?>><?php esc_html_e( 'Differential (changes since the last full backup)', 'wp-nextgen-migration' ); ?><?php echo $wpngm_inc_ok ? '' : ' – Pro'; ?></option>
				</select>
				<?php if ( ! $wpngm_inc_ok ) : ?>
					<?php $wpngm_feature = 'incremental_backup'; include __DIR__ . '/pro-lock.php'; ?>
				<?php endif; ?>
				<label data-show-mode="1"><?php esc_html_e( 'full backup every', 'wp-nextgen-migration' ); ?> <input name="full_every" type="number" min="1" max="365" value="7"> <?php esc_html_e( 'runs', 'wp-nextgen-migration' ); ?></label>
				<p class="description"><?php esc_html_e( 'The database is always backed up completely. Incremental and differential backups need the backups they build on; retention never deletes those while they are needed.', 'wp-nextgen-migration' ); ?></p>
			</div>
			<fieldset class="wpngm-field">
				<legend><?php esc_html_e( 'Keep (older backups of this schedule are deleted automatically)', 'wp-nextgen-migration' ); ?></legend>
				<label><?php esc_html_e( 'the last', 'wp-nextgen-migration' ); ?> <input name="keep_last" type="number" min="0" max="1000" value="7"></label>
				<label><?php esc_html_e( 'all from the last', 'wp-nextgen-migration' ); ?> <input name="keep_days" type="number" min="0" max="3650" value="0"> <?php esc_html_e( 'days', 'wp-nextgen-migration' ); ?></label>
				<label><?php esc_html_e( 'one per day for', 'wp-nextgen-migration' ); ?> <input name="daily" type="number" min="0" max="366" value="0"> <?php esc_html_e( 'days', 'wp-nextgen-migration' ); ?></label>
				<label><?php esc_html_e( 'one per week for', 'wp-nextgen-migration' ); ?> <input name="weekly" type="number" min="0" max="520" value="0"> <?php esc_html_e( 'weeks', 'wp-nextgen-migration' ); ?></label>
				<label><?php esc_html_e( 'one per month for', 'wp-nextgen-migration' ); ?> <input name="monthly" type="number" min="0" max="120" value="0"> <?php esc_html_e( 'months', 'wp-nextgen-migration' ); ?></label>
				<p class="description"><?php esc_html_e( 'All zeros keeps everything. Protected backups and the newest verified backup are never deleted.', 'wp-nextgen-migration' ); ?></p>
			</fieldset>
			<div class="wpngm-field wpngm-check"><label><input type="checkbox" name="enabled" value="1" checked> <?php esc_html_e( 'Enabled', 'wp-nextgen-migration' ); ?></label></div>
			<p>
				<button type="button" class="button button-primary" data-wpngm-action="save-schedule"><?php esc_html_e( 'Save schedule', 'wp-nextgen-migration' ); ?></button>
				<button type="button" class="button-link" data-wpngm-action="new-schedule"><?php esc_html_e( 'Reset form', 'wp-nextgen-migration' ); ?></button>
			</p>
		</form>
	</details>
	<?php endif; ?>
</section>
