<?php
/**
 * Backups: create a backup, watch progress, and manage backup history.
 * A backup is shown as "Verified" only after BackupVerifier passed on it.
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 */

use WPNextGenMigration\Admin\Admin;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\Components;
use WPNextGenMigration\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
$wpngm_search = isset( $_GET['s'] ) ? substr( sanitize_text_field( wp_unslash( $_GET['s'] ) ), 0, 100 ) : '';
$wpngm_status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
$wpngm_paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
// phpcs:enable
$wpngm_statuses = array(
	BackupRepository::COMPLETED => __( 'Completed', 'wp-nextgen-migration' ),
	BackupRepository::RUNNING   => __( 'Running', 'wp-nextgen-migration' ),
	BackupRepository::VERIFYING => __( 'Verifying', 'wp-nextgen-migration' ),
	BackupRepository::PENDING   => __( 'Queued', 'wp-nextgen-migration' ),
	BackupRepository::FAILED    => __( 'Failed', 'wp-nextgen-migration' ),
	BackupRepository::CANCELLED => __( 'Cancelled', 'wp-nextgen-migration' ),
);
$wpngm_status = isset( $wpngm_statuses[ $wpngm_status ] ) ? $wpngm_status : '';
$wpngm_per    = 20;

/** @var BackupRepository $wpngm_repo */
$wpngm_repo   = $c->get( 'backups' );
$wpngm_res    = $wpngm_repo->list( array( 'status' => $wpngm_status, 'search' => $wpngm_search ), $wpngm_paged, $wpngm_per );
$wpngm_pages  = max( 1, (int) ceil( $wpngm_res['total'] / $wpngm_per ) );
$wpngm_active = $wpngm_repo->list( array( 'status' => BackupRepository::RUNNING ), 1, 5 )['rows'];
foreach ( array( BackupRepository::PENDING, BackupRepository::VERIFYING ) as $wpngm_s ) {
	$wpngm_active = array_merge( $wpngm_active, $wpngm_repo->list( array( 'status' => $wpngm_s ), 1, 5 )['rows'] );
}

$wpngm_settings  = $c->get( 'settings' );
$wpngm_can_crypt = true;
try {
	$c->get( 'keyring' )->active_id();
} catch ( \Throwable $e ) {
	$wpngm_can_crypt = false;
}
$wpngm_can_manage = Capabilities::current_user_can( Capabilities::MANAGE );
$wpngm_labels     = Components::labels();
$wpngm_types      = array(
	'full'     => __( 'Full site (database + all wp-content files)', 'wp-nextgen-migration' ),
	'database' => __( 'Database only', 'wp-nextgen-migration' ),
	'files'    => __( 'Files only', 'wp-nextgen-migration' ),
	'custom'   => __( 'Custom selection', 'wp-nextgen-migration' ),
);
?>
<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'Create a backup', 'wp-nextgen-migration' ); ?></h2>
	<form id="wpngm-backup-form" class="wpngm-form" data-defaults="<?php echo esc_attr( (string) wp_json_encode( Components::TYPE_DEFAULTS ) ); ?>">
		<fieldset class="wpngm-field">
			<legend><?php esc_html_e( 'What to back up', 'wp-nextgen-migration' ); ?></legend>
			<?php foreach ( $wpngm_types as $wpngm_value => $wpngm_text ) : ?>
				<label class="wpngm-radio">
					<input type="radio" name="type" value="<?php echo esc_attr( $wpngm_value ); ?>" <?php checked( 'full', $wpngm_value ); ?>>
					<?php echo esc_html( $wpngm_text ); ?>
				</label>
			<?php endforeach; ?>
		</fieldset>

		<fieldset class="wpngm-field wpngm-components">
			<legend><?php esc_html_e( 'Components', 'wp-nextgen-migration' ); ?></legend>
			<?php foreach ( $wpngm_labels as $wpngm_comp => $wpngm_text ) : ?>
				<label class="wpngm-check-inline">
					<input type="checkbox" name="components[]" value="<?php echo esc_attr( $wpngm_comp ); ?>"
						<?php checked( in_array( $wpngm_comp, Components::TYPE_DEFAULTS['full'], true ) ); ?>
						<?php echo Components::CONFIG === $wpngm_comp ? 'data-requires-encryption="1"' : ''; ?>>
					<?php echo esc_html( $wpngm_text ); ?>
				</label>
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'Choose "Custom selection" to change components. WordPress core files can be re-downloaded and are not included by default.', 'wp-nextgen-migration' ); ?></p>
		</fieldset>

		<div class="wpngm-field wpngm-check">
			<label>
				<input type="checkbox" name="encrypt" value="1" <?php checked( $wpngm_can_crypt && (bool) $wpngm_settings->get( 'backup_encrypt_default' ) ); ?> <?php disabled( ! $wpngm_can_crypt ); ?>>
				<?php esc_html_e( 'Encrypt this backup (AES-256-GCM)', 'wp-nextgen-migration' ); ?>
			</label>
			<p class="description">
				<?php
				echo $wpngm_can_crypt
					? esc_html__( 'Encrypted backups can only be restored with this site\'s key file. Keep an offline copy of the key (Settings → Encryption).', 'wp-nextgen-migration' )
					: esc_html__( 'Encryption is unavailable: the key could not be loaded. See System Status.', 'wp-nextgen-migration' );
				?>
			</p>
		</div>

		<div class="wpngm-field">
			<label for="wpngm-backup-label"><?php esc_html_e( 'Label (optional)', 'wp-nextgen-migration' ); ?></label>
			<input type="text" id="wpngm-backup-label" name="label" maxlength="191" class="regular-text">
		</div>

		<div class="wpngm-field">
			<label for="wpngm-backup-exclusions"><?php esc_html_e( 'Extra exclusions for this backup (optional, one per line)', 'wp-nextgen-migration' ); ?></label>
			<textarea id="wpngm-backup-exclusions" name="exclusions" rows="3" class="large-text code" placeholder="uploads/videos/&#10;*.log"></textarea>
			<p class="description"><?php esc_html_e( 'Paths start with plugins/, themes/, uploads/ or wp-content/. "name" matches at any depth, a trailing / matches folders only, * and ** are wildcards. Permanent exclusions are set in Settings.', 'wp-nextgen-migration' ); ?></p>
		</div>

		<p><button type="button" class="button button-primary" data-wpngm-action="create-backup"><?php esc_html_e( 'Start backup', 'wp-nextgen-migration' ); ?></button></p>
	</form>
</section>

<?php if ( $wpngm_active ) : ?>
<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'In progress', 'wp-nextgen-migration' ); ?></h2>
	<table class="widefat wpngm-table">
		<tbody>
		<?php foreach ( $wpngm_active as $wpngm_b ) : ?>
			<?php $wpngm_job = $wpngm_b['job_id'] ? $c->get( 'jobs' )->find( (int) $wpngm_b['job_id'] ) : null; ?>
			<tr data-job-id="<?php echo esc_attr( (string) $wpngm_b['job_id'] ); ?>" data-terminal="<?php echo $wpngm_job && $wpngm_job->is_terminal() ? '1' : '0'; ?>" data-reload="1">
				<td><code><?php echo esc_html( substr( $wpngm_b['uuid'], 0, 8 ) ); ?></code> <?php echo esc_html( $wpngm_b['label'] ); ?></td>
				<td><span class="wpngm-badge wpngm-badge-<?php echo esc_attr( $wpngm_job ? $wpngm_job->status : 'queued' ); ?>" data-field="status"><?php echo esc_html( $wpngm_job ? $wpngm_job->status : 'queued' ); ?></span></td>
				<td><progress max="100" value="<?php echo esc_attr( (string) ( $wpngm_job ? $wpngm_job->progress : 0 ) ); ?>" data-field="progress"></progress></td>
				<td data-field="message"><?php echo esc_html( $wpngm_job ? $wpngm_job->message : '' ); ?></td>
				<td>
					<?php if ( $wpngm_job && ! $wpngm_job->is_terminal() ) : ?>
						<button type="button" class="button-link" data-wpngm-action="cancel-job" data-job-id="<?php echo esc_attr( (string) $wpngm_job->id ); ?>"><?php esc_html_e( 'Cancel', 'wp-nextgen-migration' ); ?></button>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</section>
<?php endif; ?>

<p class="wpngm-muted"><?php esc_html_e( 'Automatic backups are set up under Automation.', 'wp-nextgen-migration' ); ?> <a href="<?php echo esc_url( Admin::page_url( Admin::SLUG . '-schedules' ) ); ?>"><?php esc_html_e( 'Manage backup schedules', 'wp-nextgen-migration' ); ?></a></p>

<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'Backup history', 'wp-nextgen-migration' ); ?></h2>
	<form method="get" class="wpngm-filters">
		<input type="hidden" name="page" value="<?php echo esc_attr( Admin::SLUG . '-backups' ); ?>">
		<label>
			<span class="screen-reader-text"><?php esc_html_e( 'Status', 'wp-nextgen-migration' ); ?></span>
			<select name="status">
				<option value=""><?php esc_html_e( 'All statuses', 'wp-nextgen-migration' ); ?></option>
				<?php foreach ( $wpngm_statuses as $wpngm_value => $wpngm_text ) : ?>
					<option value="<?php echo esc_attr( $wpngm_value ); ?>" <?php selected( $wpngm_status, $wpngm_value ); ?>><?php echo esc_html( $wpngm_text ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label>
			<span class="screen-reader-text"><?php esc_html_e( 'Search', 'wp-nextgen-migration' ); ?></span>
			<input type="search" name="s" value="<?php echo esc_attr( $wpngm_search ); ?>" placeholder="<?php esc_attr_e( 'Label or ID…', 'wp-nextgen-migration' ); ?>">
		</label>
		<button class="button"><?php esc_html_e( 'Filter', 'wp-nextgen-migration' ); ?></button>
	</form>

	<?php if ( ! $wpngm_res['rows'] ) : ?>
		<p class="wpngm-muted"><?php echo $wpngm_search || $wpngm_status ? esc_html__( 'No backups match.', 'wp-nextgen-migration' ) : esc_html__( 'No backups yet. Create your first backup above.', 'wp-nextgen-migration' ); ?></p>
	<?php else : ?>
		<table class="widefat striped wpngm-table">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Created (UTC)', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Backup', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Contents', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Size', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Actions', 'wp-nextgen-migration' ); ?></th>
			</tr></thead>
			<tbody>
			<?php $wpngm_dests = array_values( array_filter( $c->get( 'storage' )->all(), static fn( $d ) => $d['enabled'] ) ); ?>
			<?php foreach ( $wpngm_res['rows'] as $wpngm_b ) : ?>
				<?php
				$wpngm_done  = BackupRepository::COMPLETED === $wpngm_b['status'];
				$wpngm_warn  = (int) ( $wpngm_b['warnings']['skipped_count'] ?? 0 ) + (int) ( $wpngm_b['warnings']['changed_count'] ?? 0 ) + (int) ( $wpngm_b['warnings']['vanished_count'] ?? 0 );
				$wpngm_badge = $wpngm_done ? ( $wpngm_b['verified'] ? 'pass' : 'fail' ) : $wpngm_b['status'];
				$wpngm_text  = $wpngm_done ? ( $wpngm_b['verified'] ? __( 'Verified', 'wp-nextgen-migration' ) : __( 'Verification failed', 'wp-nextgen-migration' ) ) : ( $wpngm_statuses[ $wpngm_b['status'] ] ?? $wpngm_b['status'] );
				?>
				<tr data-backup="<?php echo esc_attr( $wpngm_b['uuid'] ); ?>">
					<td><?php echo esc_html( $wpngm_b['created_at'] ); ?></td>
					<td>
						<strong><?php echo esc_html( '' !== $wpngm_b['label'] ? $wpngm_b['label'] : ucfirst( $wpngm_b['type'] ) . ' backup' ); ?></strong><br>
						<code title="<?php echo esc_attr( $wpngm_b['uuid'] ); ?>"><?php echo esc_html( substr( $wpngm_b['uuid'], 0, 8 ) ); ?></code>
						<span class="wpngm-muted"><?php echo esc_html( $wpngm_b['trigger_source'] ); ?></span>
						<?php if ( 'full' !== ( $wpngm_b['mode'] ?? 'full' ) ) : ?>
							<span class="wpngm-badge wpngm-badge-queued" title="<?php esc_attr_e( 'Contains only changed files; restoring it applies the backups it builds on first.', 'wp-nextgen-migration' ); ?>"><?php echo esc_html( $wpngm_b['mode'] ); ?></span>
						<?php endif; ?>
						<?php if ( $wpngm_b['protected'] ) : ?>
							<span class="wpngm-badge wpngm-badge-pass" title="<?php esc_attr_e( 'Protected: cannot be deleted until unprotected.', 'wp-nextgen-migration' ); ?>"><?php esc_html_e( 'Protected', 'wp-nextgen-migration' ); ?></span>
						<?php endif; ?>
					</td>
					<td>
						<?php echo esc_html( implode( ', ', array_map( static fn( $x ) => $wpngm_labels[ $x ] ?? $x, $wpngm_b['components'] ) ) ); ?>
						<br><span class="wpngm-muted">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: number of files, 2: encrypted or not */
								__( '%1$s files · %2$s', 'wp-nextgen-migration' ),
								number_format_i18n( (int) $wpngm_b['file_count'] ),
								$wpngm_b['encrypted'] ? __( 'encrypted', 'wp-nextgen-migration' ) : __( 'not encrypted', 'wp-nextgen-migration' )
							)
						);
						?>
						</span>
					</td>
					<td><?php echo esc_html( $wpngm_b['size_bytes'] ? size_format( (int) $wpngm_b['size_bytes'], 1 ) : '—' ); ?></td>
					<td>
						<span class="wpngm-badge wpngm-badge-<?php echo esc_attr( $wpngm_badge ); ?>"><?php echo esc_html( $wpngm_text ); ?></span>
						<?php if ( $wpngm_b['verified_at'] ) : ?>
							<br><span class="wpngm-muted">
							<?php
							/* translators: %s: date */
							echo esc_html( sprintf( __( 'checked %s', 'wp-nextgen-migration' ), $wpngm_b['verified_at'] ) );
							?>
							</span>
						<?php endif; ?>
						<?php
						$wpngm_copies = $c->get( 'storage' )->copies( $wpngm_b['uuid'] );
						foreach ( $wpngm_copies as $wpngm_cp ) :
							$wpngm_cbadge = array( 'uploaded' => 'pass', 'failed' => 'fail' )[ $wpngm_cp['status'] ] ?? 'running';
							?>
							<br><span class="wpngm-badge wpngm-badge-<?php echo esc_attr( $wpngm_cbadge ); ?>" title="<?php echo esc_attr( (string) ( $wpngm_cp['error'] ?? '' ) ); ?>">
							<?php
							/* translators: 1: destination, 2: status */
							echo esc_html( sprintf( __( '%1$s: %2$s', 'wp-nextgen-migration' ), $wpngm_cp['destination_name'], $wpngm_cp['status'] ) );
							?>
							</span>
						<?php endforeach; ?>
						<?php if ( $wpngm_done && $wpngm_dests ) : ?>
							<br><label class="screen-reader-text" for="wpngm-copy-dest-<?php echo esc_attr( $wpngm_b['uuid'] ); ?>"><?php esc_html_e( 'Copy to', 'wp-nextgen-migration' ); ?></label>
							<select id="wpngm-copy-dest-<?php echo esc_attr( $wpngm_b['uuid'] ); ?>">
								<?php foreach ( $wpngm_dests as $wpngm_dd ) : ?>
									<option value="<?php echo esc_attr( (string) $wpngm_dd['id'] ); ?>"><?php echo esc_html( $wpngm_dd['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<button type="button" class="button button-small" data-wpngm-action="copy-backup" data-uuid="<?php echo esc_attr( $wpngm_b['uuid'] ); ?>"><?php esc_html_e( 'Copy', 'wp-nextgen-migration' ); ?></button>
						<?php endif; ?>
						<?php if ( $wpngm_b['error'] || $wpngm_warn ) : ?>
							<details>
								<summary>
									<?php
									echo $wpngm_b['error']
										? esc_html__( 'Error details', 'wp-nextgen-migration' )
										/* translators: %d: number of warnings */
										: esc_html( sprintf( _n( '%d warning', '%d warnings', $wpngm_warn, 'wp-nextgen-migration' ), $wpngm_warn ) );
									?>
								</summary>
								<?php if ( $wpngm_b['error'] ) : ?>
									<p><?php echo esc_html( $wpngm_b['error'] ); ?></p>
								<?php endif; ?>
								<?php
								$wpngm_groups = array(
									'skipped'  => __( 'Skipped (unreadable, links):', 'wp-nextgen-migration' ),
									'changed'  => __( 'Changed while being backed up:', 'wp-nextgen-migration' ),
									'vanished' => __( 'Deleted before they could be copied:', 'wp-nextgen-migration' ),
								);
								foreach ( $wpngm_groups as $wpngm_key => $wpngm_title ) :
									if ( empty( $wpngm_b['warnings'][ $wpngm_key ] ) ) {
										continue;
									}
									?>
									<p><strong><?php echo esc_html( $wpngm_title ); ?></strong></p>
									<pre><?php
									foreach ( array_slice( (array) $wpngm_b['warnings'][ $wpngm_key ], 0, 50 ) as $wpngm_item ) {
										echo esc_html( is_array( $wpngm_item ) ? $wpngm_item['path'] . ' (' . $wpngm_item['reason'] . ')' : (string) $wpngm_item ) . "\n";
									}
									?></pre>
								<?php endforeach; ?>
							</details>
						<?php endif; ?>
					</td>
					<td class="wpngm-actions">
						<?php if ( $wpngm_done ) : ?>
							<?php if ( Capabilities::current_user_can( Capabilities::RESTORE ) ) : ?>
								<a class="button button-small button-primary" href="<?php echo esc_url( Admin::page_url( Admin::SLUG . '-restore', array( 'backup' => $wpngm_b['uuid'] ) ) ); ?>"><?php esc_html_e( 'Restore', 'wp-nextgen-migration' ); ?></a>
							<?php endif; ?>
							<button type="button" class="button button-small" data-wpngm-action="verify-backup" data-uuid="<?php echo esc_attr( $wpngm_b['uuid'] ); ?>"><?php esc_html_e( 'Verify', 'wp-nextgen-migration' ); ?></button>
							<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wpngm_download_backup&uuid=' . rawurlencode( $wpngm_b['uuid'] ) ), 'wpngm_download_backup_' . $wpngm_b['uuid'] ) ); ?>"><?php esc_html_e( 'Download', 'wp-nextgen-migration' ); ?></a>
							<?php if ( ! $wpngm_b['protected'] ) : ?>
								<button type="button" class="button button-small" data-wpngm-action="protect-backup" data-uuid="<?php echo esc_attr( $wpngm_b['uuid'] ); ?>"><?php esc_html_e( 'Protect', 'wp-nextgen-migration' ); ?></button>
							<?php elseif ( $wpngm_can_manage ) : ?>
								<button type="button" class="button button-small" data-wpngm-action="unprotect-backup" data-uuid="<?php echo esc_attr( $wpngm_b['uuid'] ); ?>"><?php esc_html_e( 'Unprotect', 'wp-nextgen-migration' ); ?></button>
							<?php endif; ?>
						<?php endif; ?>
						<?php if ( $wpngm_can_manage && ! $wpngm_b['protected'] && ! in_array( $wpngm_b['status'], BackupRepository::ACTIVE, true ) ) : ?>
							<button type="button" class="button button-small button-link-delete" data-wpngm-action="delete-backup" data-uuid="<?php echo esc_attr( $wpngm_b['uuid'] ); ?>"><?php esc_html_e( 'Delete', 'wp-nextgen-migration' ); ?></button>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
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
	<?php endif; ?>
</section>
