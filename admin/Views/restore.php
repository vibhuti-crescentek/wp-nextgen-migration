<?php
/**
 * Restore: one-click or selective restore of this site from its backups,
 * plus undo / keep for the last restore and its report.
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 */

use WPNextGenMigration\Admin\Admin;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\Components;
use WPNextGenMigration\Migration\MigrationHandler;
use WPNextGenMigration\Migration\RollbackHandler;

defined( 'ABSPATH' ) || exit;

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- preselection only.
$wpngm_selected = isset( $_GET['backup'] ) ? sanitize_key( wp_unslash( $_GET['backup'] ) ) : '';
$wpngm_backups  = array_values(
	array_filter(
		$c->get( 'backups' )->list( array( 'status' => BackupRepository::COMPLETED ), 1, 100 )['rows'],
		static fn( $b ) => $b['verified']
	)
);
$wpngm_state  = $c->get( 'migration_service' )->state();
$wpngm_labels = Components::labels();
$wpngm_jobs   = array_values(
	array_filter(
		$c->get( 'jobs' )->recent( 20 ),
		static fn( $j ) => ! $j->is_terminal() && in_array( $j->type, array( MigrationHandler::TYPE, RollbackHandler::TYPE, \WPNextGenMigration\Backup\BackupHandler::TYPE ), true )
	)
);
?>
<?php if ( $wpngm_state && in_array( $wpngm_state['status'] ?? '', array( 'applied', 'rolling_back', 'running', 'rolled_back', 'failed' ), true ) ) : ?>
<section class="wpngm-card wpngm-wide">
	<h2><?php echo esc_html( 'restore' === ( $wpngm_state['mode'] ?? '' ) ? __( 'Last restore', 'wp-nextgen-migration' ) : __( 'Last migration', 'wp-nextgen-migration' ) ); ?></h2>
	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: backup label, 2: backup date, 3: status */
				__( 'From "%1$s" (%2$s UTC) — status: %3$s', 'wp-nextgen-migration' ),
				(string) ( $wpngm_state['backup_label'] ?? $wpngm_state['backup_uuid'] ?? '?' ),
				(string) ( $wpngm_state['backup_date'] ?? '?' ),
				(string) $wpngm_state['status']
			)
		);
		?>
	</p>
	<?php if ( ! empty( $wpngm_state['error'] ) && 'applied' !== $wpngm_state['status'] ) : ?>
		<p class="wpngm-status-fail"><?php echo esc_html( (string) $wpngm_state['error'] ); ?></p>
	<?php endif; ?>
	<?php if ( ! empty( $wpngm_state['report'] ) ) : ?>
		<?php $wpngm_r = $wpngm_state['report']; ?>
		<p class="wpngm-muted">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: tables, 2: files, 3: values */
					__( '%1$d tables and %2$d files restored, %3$d values adapted. Checks: row counts, table consistency, site URLs — passed.', 'wp-nextgen-migration' ),
					(int) $wpngm_r['tables'],
					(int) $wpngm_r['files'],
					(int) $wpngm_r['values']
				)
			);
			?>
		</p>
		<?php foreach ( (array) ( $wpngm_r['notes'] ?? array() ) as $wpngm_note ) : ?>
			<p class="wpngm-status-warn"><?php echo esc_html( (string) $wpngm_note ); ?></p>
		<?php endforeach; ?>
		<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wpngm_download_report' ), 'wpngm_download_report' ) ); ?>"><?php esc_html_e( 'Download report (JSON)', 'wp-nextgen-migration' ); ?></a></p>
	<?php endif; ?>
	<?php if ( 'applied' === $wpngm_state['status'] ) : ?>
		<p class="wpngm-muted"><?php esc_html_e( 'The replaced tables and every overwritten file are kept. Undo puts them back exactly (changes made since are lost). Keep it to free that space.', 'wp-nextgen-migration' ); ?></p>
		<p>
			<button type="button" class="button" data-wpngm-action="undo-restore"><?php esc_html_e( 'Undo', 'wp-nextgen-migration' ); ?></button>
			<button type="button" class="button button-primary" data-wpngm-action="finalize-restore"><?php esc_html_e( 'Keep (delete undo data)', 'wp-nextgen-migration' ); ?></button>
		</p>
	<?php endif; ?>
</section>
<?php endif; ?>

<?php if ( $wpngm_jobs ) : ?>
<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'In progress', 'wp-nextgen-migration' ); ?></h2>
	<table class="widefat wpngm-table"><tbody>
	<?php foreach ( $wpngm_jobs as $wpngm_job ) : ?>
		<tr data-job-id="<?php echo esc_attr( (string) $wpngm_job->id ); ?>" data-terminal="0" data-reload="1">
			<td><code><?php echo esc_html( $wpngm_job->type ); ?></code></td>
			<td><span class="wpngm-badge wpngm-badge-<?php echo esc_attr( $wpngm_job->status ); ?>" data-field="status"><?php echo esc_html( $wpngm_job->status ); ?></span></td>
			<td><progress max="100" value="<?php echo esc_attr( (string) $wpngm_job->progress ); ?>" data-field="progress"></progress></td>
			<td data-field="message"><?php echo esc_html( $wpngm_job->message ); ?></td>
			<td><button type="button" class="button-link" data-wpngm-action="cancel-job" data-job-id="<?php echo esc_attr( (string) $wpngm_job->id ); ?>"><?php esc_html_e( 'Cancel', 'wp-nextgen-migration' ); ?></button></td>
		</tr>
	<?php endforeach; ?>
	</tbody></table>
	<p class="wpngm-muted"><?php esc_html_e( 'A restore that fails or is cancelled is rolled back automatically.', 'wp-nextgen-migration' ); ?></p>
</section>
<?php endif; ?>

<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'Restore this site', 'wp-nextgen-migration' ); ?></h2>
	<?php if ( ! $wpngm_backups ) : ?>
		<p class="wpngm-muted">
			<?php esc_html_e( 'There is no verified backup to restore from.', 'wp-nextgen-migration' ); ?>
			<a href="<?php echo esc_url( Admin::page_url( Admin::SLUG . '-backups' ) ); ?>"><?php esc_html_e( 'Create a backup', 'wp-nextgen-migration' ); ?></a>
		</p>
	<?php else : ?>
		<form id="wpngm-restore-form" class="wpngm-form">
			<div class="wpngm-field">
				<label for="wpngm-restore-backup"><?php esc_html_e( 'Restore point', 'wp-nextgen-migration' ); ?></label>
				<select id="wpngm-restore-backup" name="backup">
					<?php foreach ( $wpngm_backups as $wpngm_b ) : ?>
						<option value="<?php echo esc_attr( $wpngm_b['uuid'] ); ?>" <?php selected( $wpngm_selected, $wpngm_b['uuid'] ); ?>>
							<?php
							echo esc_html(
								$wpngm_b['created_at'] . ' UTC — ' . ( $wpngm_b['label'] ?: ucfirst( $wpngm_b['type'] ) ) . ' — '
								. implode( ', ', array_map( static fn( $x ) => $wpngm_labels[ $x ] ?? $x, $wpngm_b['components'] ) )
								. ( $wpngm_b['source_site'] ? ' — ' . $wpngm_b['source_site'] : '' )
							);
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>

			<fieldset class="wpngm-field">
				<legend><?php esc_html_e( 'What to restore', 'wp-nextgen-migration' ); ?></legend>
				<label class="wpngm-radio"><input type="radio" name="scope" value="all" checked> <?php esc_html_e( 'Everything in this backup', 'wp-nextgen-migration' ); ?></label>
				<label class="wpngm-radio"><input type="radio" name="scope" value="selective"> <?php esc_html_e( 'Choose what to restore', 'wp-nextgen-migration' ); ?></label>
			</fieldset>

			<div id="wpngm-selective" hidden>
				<fieldset class="wpngm-field">
					<legend><?php esc_html_e( 'Components', 'wp-nextgen-migration' ); ?></legend>
					<?php foreach ( array_diff( Components::ALL, array( Components::CONFIG ) ) as $wpngm_comp ) : ?>
						<label class="wpngm-check-inline"><input type="checkbox" name="components[]" value="<?php echo esc_attr( $wpngm_comp ); ?>"> <?php echo esc_html( $wpngm_labels[ $wpngm_comp ] ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<?php if ( $c->get( 'pro' )->allows( 'selective_restore' ) ) : ?>
				<details class="wpngm-field" id="wpngm-tables-box">
					<summary><?php esc_html_e( 'Database tables (all by default)', 'wp-nextgen-migration' ); ?></summary>
					<div id="wpngm-tables" class="wpngm-scroll"></div>
				</details>
				<div class="wpngm-field">
					<p><strong><?php esc_html_e( 'Specific folders or files (optional)', 'wp-nextgen-migration' ); ?></strong> — <span class="wpngm-muted"><?php esc_html_e( 'e.g. one plugin, one theme or a media folder. When chosen, only these are restored from the file components.', 'wp-nextgen-migration' ); ?></span></p>
					<div id="wpngm-browser" class="wpngm-scroll" aria-live="polite"></div>
					<p><span class="wpngm-muted"><?php esc_html_e( 'Selected:', 'wp-nextgen-migration' ); ?></span> <span id="wpngm-paths"></span></p>
				</div>
				<?php else : ?>
				<div class="wpngm-field">
					<p><strong><?php esc_html_e( 'Individual tables, folders or files', 'wp-nextgen-migration' ); ?></strong></p>
					<?php $wpngm_feature = 'selective_restore'; include __DIR__ . '/pro-lock.php'; ?>
				</div>
				<?php endif; ?>
			</div>

			<div class="wpngm-field wpngm-check">
				<label><input type="checkbox" name="pre_backup" value="1" checked> <?php esc_html_e( 'First create a verified backup of what will be replaced (recommended)', 'wp-nextgen-migration' ); ?></label>
				<label id="wpngm-ack" hidden><input type="checkbox" name="acknowledge_no_recent_backup" value="1"> <?php esc_html_e( 'I accept restoring without a fresh safety backup (the built-in undo remains available).', 'wp-nextgen-migration' ); ?></label>
			</div>
			<p><button type="button" class="button" data-wpngm-action="restore-preflight"><?php esc_html_e( 'Check before restoring', 'wp-nextgen-migration' ); ?></button></p>
			<ul id="wpngm-restore-checks" class="wpngm-checklist" aria-live="polite"></ul>
			<div class="wpngm-field">
				<label for="wpngm-restore-confirm"><?php esc_html_e( 'Type RESTORE to confirm', 'wp-nextgen-migration' ); ?></label>
				<input type="text" id="wpngm-restore-confirm" autocomplete="off" class="regular-text">
			</div>
			<p><button type="button" class="button button-primary" data-wpngm-action="start-restore"><?php esc_html_e( 'Restore now', 'wp-nextgen-migration' ); ?></button></p>
		</form>
	<?php endif; ?>
</section>
