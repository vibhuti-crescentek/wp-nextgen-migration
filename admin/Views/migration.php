<?php
/**
 * Migration: create a portable package, import one, migrate this site from
 * it, and undo or keep the last migration.
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 */

use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\Components;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Import\ImportRepository;
use WPNextGenMigration\Migration\MigrationHandler;
use WPNextGenMigration\Migration\RollbackHandler;
use WPNextGenMigration\Security\PassphraseKdf;

defined( 'ABSPATH' ) || exit;

$wpngm_labels   = Components::labels();
$wpngm_imports  = $c->get( 'imports' )->recent( 10 );
$wpngm_server   = $c->get( 'import_service' )->server_files();
$wpngm_packages = $c->get( 'backups' )->list( array( 'status' => BackupRepository::COMPLETED ), 1, 50 )['rows'];
$wpngm_packages = array_values( array_filter( $wpngm_packages, static fn( $b ) => $b['verified'] ) );
$wpngm_state    = $c->get( 'migration_service' )->state();
$wpngm_jobs     = array_values(
	array_filter(
		$c->get( 'jobs' )->recent( 20 ),
		static fn( $j ) => ! $j->is_terminal() && in_array( $j->type, array( MigrationHandler::TYPE, RollbackHandler::TYPE, \WPNextGenMigration\Import\ImportHandler::TYPE ), true )
	)
);
$wpngm_import_status = array(
	ImportRepository::UPLOADING  => __( 'Uploading', 'wp-nextgen-migration' ),
	ImportRepository::UPLOADED   => __( 'Uploaded', 'wp-nextgen-migration' ),
	ImportRepository::EXTRACTING => __( 'Extracting', 'wp-nextgen-migration' ),
	ImportRepository::LOCKED     => __( 'Waiting for passphrase', 'wp-nextgen-migration' ),
	ImportRepository::VERIFYING  => __( 'Verifying', 'wp-nextgen-migration' ),
	ImportRepository::READY      => __( 'Ready', 'wp-nextgen-migration' ),
	ImportRepository::FAILED     => __( 'Failed', 'wp-nextgen-migration' ),
);
?>
<?php if ( $wpngm_state && in_array( $wpngm_state['status'], array( 'applied', 'rolling_back', 'running' ), true ) ) : ?>
<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'Last migration', 'wp-nextgen-migration' ); ?></h2>
	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: source URL, 2: status */
				__( 'From %1$s — status: %2$s', 'wp-nextgen-migration' ),
				(string) ( $wpngm_state['source'] ?? '?' ),
				(string) $wpngm_state['status']
			)
		);
		?>
	</p>
	<?php if ( 'applied' === $wpngm_state['status'] ) : ?>
		<p class="wpngm-muted"><?php esc_html_e( 'The previous database tables and every overwritten file are kept. Undo restores them exactly (changes made since the migration are lost). Keep the migration to free that space.', 'wp-nextgen-migration' ); ?></p>
		<p>
			<button type="button" class="button" data-wpngm-action="undo-migration"><?php esc_html_e( 'Undo migration', 'wp-nextgen-migration' ); ?></button>
			<button type="button" class="button button-primary" data-wpngm-action="finalize-migration"><?php esc_html_e( 'Keep migration (delete undo data)', 'wp-nextgen-migration' ); ?></button>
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
	<p class="wpngm-muted"><?php esc_html_e( 'A migration that fails or is cancelled is rolled back automatically. While the database is being switched you may be logged out; the job continues in the background.', 'wp-nextgen-migration' ); ?></p>
</section>
<?php endif; ?>

<section class="wpngm-grid">
	<article class="wpngm-card">
		<h2><?php esc_html_e( '1. Create a migration package (on the source site)', 'wp-nextgen-migration' ); ?></h2>
		<form id="wpngm-package-form" class="wpngm-form">
			<fieldset class="wpngm-field">
				<legend><?php esc_html_e( 'Include', 'wp-nextgen-migration' ); ?></legend>
				<?php foreach ( array_diff( Components::ALL, array( Components::CONFIG ) ) as $wpngm_comp ) : ?>
					<label class="wpngm-check-inline">
						<input type="checkbox" name="components[]" value="<?php echo esc_attr( $wpngm_comp ); ?>" <?php checked( in_array( $wpngm_comp, Components::TYPE_DEFAULTS['full'], true ) ); ?>>
						<?php echo esc_html( $wpngm_labels[ $wpngm_comp ] ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>
			<div class="wpngm-field">
				<label for="wpngm-pass"><?php esc_html_e( 'Passphrase', 'wp-nextgen-migration' ); ?></label>
				<input type="password" id="wpngm-pass" name="passphrase" autocomplete="new-password" minlength="<?php echo esc_attr( (string) PassphraseKdf::MIN_LENGTH ); ?>" class="regular-text">
				<label for="wpngm-pass2"><?php esc_html_e( 'Repeat passphrase', 'wp-nextgen-migration' ); ?></label>
				<input type="password" id="wpngm-pass2" name="passphrase2" autocomplete="new-password" class="regular-text">
				<p class="description"><?php esc_html_e( 'The package is encrypted with this passphrase and can only be opened with it. It is never stored. wp-config.php is never included.', 'wp-nextgen-migration' ); ?></p>
			</div>
			<p><button type="button" class="button button-primary" data-wpngm-action="create-package"><?php esc_html_e( 'Create package', 'wp-nextgen-migration' ); ?></button></p>
			<p class="wpngm-muted"><?php esc_html_e( 'When it is ready, download it from the Backups page.', 'wp-nextgen-migration' ); ?></p>
		</form>
	</article>

	<article class="wpngm-card">
		<h2><?php esc_html_e( '2. Import a package (on the destination site)', 'wp-nextgen-migration' ); ?></h2>
		<div class="wpngm-field">
			<label for="wpngm-upload-file"><?php esc_html_e( 'Package file (.tar)', 'wp-nextgen-migration' ); ?></label>
			<input type="file" id="wpngm-upload-file" accept=".tar,application/x-tar">
		</div>
		<p><button type="button" class="button button-primary" data-wpngm-action="upload-package"><?php esc_html_e( 'Upload', 'wp-nextgen-migration' ); ?></button></p>
		<p><progress id="wpngm-upload-progress" max="100" value="0" hidden></progress> <span id="wpngm-upload-text" class="wpngm-muted"></span></p>
		<p class="wpngm-muted">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: folder */
					__( 'Very large package? Copy it by (S)FTP into %s and import it from the list below.', 'wp-nextgen-migration' ),
					str_replace( str_replace( '\\', '/', ABSPATH ), '', Paths::dir( 'imports' ) ) . '/'
				)
			);
			?>
		</p>
		<?php foreach ( $wpngm_server as $wpngm_f ) : ?>
			<p>
				<code><?php echo esc_html( $wpngm_f['name'] ); ?></code> (<?php echo esc_html( size_format( $wpngm_f['size'], 1 ) ); ?>)
				<button type="button" class="button button-small" data-wpngm-action="import-server-file" data-name="<?php echo esc_attr( $wpngm_f['name'] ); ?>"><?php esc_html_e( 'Import', 'wp-nextgen-migration' ); ?></button>
			</p>
		<?php endforeach; ?>
	</article>
</section>

<?php if ( $wpngm_imports ) : ?>
<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'Imported packages', 'wp-nextgen-migration' ); ?></h2>
	<table class="widefat striped wpngm-table">
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'File', 'wp-nextgen-migration' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Status', 'wp-nextgen-migration' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Actions', 'wp-nextgen-migration' ); ?></th>
		</tr></thead>
		<tbody>
		<?php foreach ( $wpngm_imports as $wpngm_i ) : ?>
			<tr>
				<td><?php echo esc_html( $wpngm_i['filename'] ); ?><br><span class="wpngm-muted"><?php echo esc_html( size_format( (int) $wpngm_i['size_bytes'], 1 ) . ' · ' . $wpngm_i['created_at'] ); ?></span></td>
				<td>
					<span class="wpngm-badge wpngm-badge-<?php echo esc_attr( ImportRepository::READY === $wpngm_i['status'] ? 'pass' : ( ImportRepository::FAILED === $wpngm_i['status'] ? 'fail' : 'queued' ) ); ?>"><?php echo esc_html( $wpngm_import_status[ $wpngm_i['status'] ] ?? $wpngm_i['status'] ); ?></span>
					<?php if ( $wpngm_i['error'] ) : ?>
						<br><span class="wpngm-status-fail"><?php echo esc_html( $wpngm_i['error'] ); ?></span>
					<?php endif; ?>
				</td>
				<td class="wpngm-actions">
					<?php if ( ImportRepository::LOCKED === $wpngm_i['status'] ) : ?>
						<?php if ( $wpngm_i['portable'] ) : ?>
							<label class="screen-reader-text" for="wpngm-unlock-<?php echo esc_attr( $wpngm_i['uuid'] ); ?>"><?php esc_html_e( 'Passphrase', 'wp-nextgen-migration' ); ?></label>
							<input type="password" id="wpngm-unlock-<?php echo esc_attr( $wpngm_i['uuid'] ); ?>" placeholder="<?php esc_attr_e( 'Passphrase', 'wp-nextgen-migration' ); ?>" autocomplete="off">
						<?php endif; ?>
						<button type="button" class="button button-small button-primary" data-wpngm-action="unlock-import" data-uuid="<?php echo esc_attr( $wpngm_i['uuid'] ); ?>"><?php esc_html_e( 'Unlock & verify', 'wp-nextgen-migration' ); ?></button>
					<?php endif; ?>
					<?php if ( ! in_array( $wpngm_i['status'], array( ImportRepository::EXTRACTING, ImportRepository::VERIFYING, ImportRepository::READY ), true ) ) : ?>
						<button type="button" class="button button-small button-link-delete" data-wpngm-action="discard-import" data-uuid="<?php echo esc_attr( $wpngm_i['uuid'] ); ?>"><?php esc_html_e( 'Discard', 'wp-nextgen-migration' ); ?></button>
					<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
</section>
<?php endif; ?>

<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( '3. Migrate this site from a package', 'wp-nextgen-migration' ); ?></h2>
	<?php if ( ! $wpngm_packages ) : ?>
		<p class="wpngm-muted"><?php esc_html_e( 'No verified package is available yet. Import one above.', 'wp-nextgen-migration' ); ?></p>
	<?php else : ?>
		<form id="wpngm-migrate-form" class="wpngm-form">
			<div class="wpngm-field">
				<label for="wpngm-migrate-package"><?php esc_html_e( 'Package', 'wp-nextgen-migration' ); ?></label>
				<select id="wpngm-migrate-package" name="package">
					<?php foreach ( $wpngm_packages as $wpngm_b ) : ?>
						<option value="<?php echo esc_attr( $wpngm_b['uuid'] ); ?>">
							<?php echo esc_html( ( $wpngm_b['label'] ?: $wpngm_b['uuid'] ) . ' — ' . $wpngm_b['created_at'] . ( $wpngm_b['source_site'] ? ' — ' . $wpngm_b['source_site'] : '' ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<fieldset class="wpngm-field">
				<legend><?php esc_html_e( 'Migrate', 'wp-nextgen-migration' ); ?></legend>
				<?php foreach ( array_diff( Components::ALL, array( Components::CONFIG ) ) as $wpngm_comp ) : ?>
					<label class="wpngm-check-inline">
						<input type="checkbox" name="components[]" value="<?php echo esc_attr( $wpngm_comp ); ?>" checked>
						<?php echo esc_html( $wpngm_labels[ $wpngm_comp ] ); ?>
					</label>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'Components not in the package are ignored by the checks.', 'wp-nextgen-migration' ); ?></p>
			</fieldset>
			<p><button type="button" class="button" data-wpngm-action="migration-preflight"><?php esc_html_e( 'Run compatibility checks', 'wp-nextgen-migration' ); ?></button></p>
			<ul id="wpngm-preflight" class="wpngm-checklist" aria-live="polite"></ul>
			<div class="wpngm-field wpngm-check">
				<label><input type="checkbox" name="acknowledge_no_recent_backup" value="1"> <?php esc_html_e( 'I have no recent backup of this site and accept the risk (the built-in undo remains available).', 'wp-nextgen-migration' ); ?></label>
			</div>
			<div class="wpngm-field">
				<label for="wpngm-confirm"><?php esc_html_e( 'Type MIGRATE to confirm that this site\'s content will be replaced', 'wp-nextgen-migration' ); ?></label>
				<input type="text" id="wpngm-confirm" name="confirm" autocomplete="off" class="regular-text">
			</div>
			<p><button type="button" class="button button-primary" data-wpngm-action="start-migration"><?php esc_html_e( 'Start migration', 'wp-nextgen-migration' ); ?></button></p>
		</form>
	<?php endif; ?>
</section>
