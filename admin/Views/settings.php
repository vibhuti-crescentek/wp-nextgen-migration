<?php
/**
 * Settings.
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 */

use WPNextGenMigration\Core\Capabilities;
use WPNextGenMigration\Logger\Logger;

defined( 'ABSPATH' ) || exit;

$wpngm_s       = $c->get( 'settings' )->all();
$wpngm_post    = admin_url( 'admin-post.php' );
$wpngm_keyring = $c->get( 'keyring' );
try {
	$wpngm_key_id    = $wpngm_keyring->active_id();
	$wpngm_key_store = $wpngm_keyring->store();
} catch ( \Throwable $e ) {
	$wpngm_key_id    = null;
	$wpngm_key_store = null;
}
try {
	$wpngm_cron_secret = $c->get( 'worker' )->cron_secret();
} catch ( \Throwable $e ) {
	$wpngm_cron_secret = null;
}
?>
<form method="post" action="<?php echo esc_url( $wpngm_post ); ?>" class="wpngm-card wpngm-wide wpngm-form">
	<input type="hidden" name="action" value="wpngm_save_settings">
	<?php wp_nonce_field( 'wpngm_save_settings' ); ?>

	<h2><?php esc_html_e( 'Logging', 'wp-nextgen-migration' ); ?></h2>
	<div class="wpngm-field">
		<label for="wpngm-log-level"><?php esc_html_e( 'Minimum log level', 'wp-nextgen-migration' ); ?></label>
		<select id="wpngm-log-level" name="wpngm[log_level]">
			<?php foreach ( array_keys( Logger::LEVELS ) as $wpngm_l ) : ?>
				<option value="<?php echo esc_attr( $wpngm_l ); ?>" <?php selected( $wpngm_s['log_level'], $wpngm_l ); ?>><?php echo esc_html( ucfirst( $wpngm_l ) ); ?></option>
			<?php endforeach; ?>
		</select>
	</div>
	<div class="wpngm-field">
		<label for="wpngm-log-retention"><?php esc_html_e( 'Keep operational logs for (days)', 'wp-nextgen-migration' ); ?></label>
		<input id="wpngm-log-retention" type="number" min="1" max="3650" name="wpngm[log_retention_days]" value="<?php echo esc_attr( (string) $wpngm_s['log_retention_days'] ); ?>">
		<p class="description"><?php esc_html_e( 'The audit trail is never purged automatically.', 'wp-nextgen-migration' ); ?></p>
	</div>

	<h2><?php esc_html_e( 'Resources', 'wp-nextgen-migration' ); ?></h2>
	<div class="wpngm-field">
		<label for="wpngm-budget"><?php esc_html_e( 'Worker time per run (seconds)', 'wp-nextgen-migration' ); ?></label>
		<input id="wpngm-budget" type="number" min="5" max="300" name="wpngm[worker_budget_seconds]" value="<?php echo esc_attr( (string) $wpngm_s['worker_budget_seconds'] ); ?>">
		<p class="description"><?php esc_html_e( 'Automatically capped below the server max_execution_time. Lower it on restrictive shared hosting.', 'wp-nextgen-migration' ); ?></p>
	</div>
	<div class="wpngm-field">
		<label for="wpngm-mem"><?php esc_html_e( 'Memory ceiling (MB, 0 = use PHP memory_limit)', 'wp-nextgen-migration' ); ?></label>
		<input id="wpngm-mem" type="number" min="0" max="8192" name="wpngm[memory_limit_mb]" value="<?php echo esc_attr( (string) $wpngm_s['memory_limit_mb'] ); ?>">
		<p class="description"><?php esc_html_e( 'Jobs pause and resume when 80% of this is used.', 'wp-nextgen-migration' ); ?></p>
	</div>
	<div class="wpngm-field">
		<label for="wpngm-chunk"><?php esc_html_e( 'Processing chunk size (MB)', 'wp-nextgen-migration' ); ?></label>
		<input id="wpngm-chunk" type="number" min="1" max="16" name="wpngm[chunk_size_mb]" value="<?php echo esc_attr( (string) $wpngm_s['chunk_size_mb'] ); ?>">
	</div>
	<div class="wpngm-field wpngm-check">
		<label><input type="checkbox" name="wpngm[loopback_enabled]" value="1" <?php checked( $wpngm_s['loopback_enabled'] ); ?>> <?php esc_html_e( 'Start background jobs immediately with loopback requests', 'wp-nextgen-migration' ); ?></label>
	</div>

	<h2><?php esc_html_e( 'Backups', 'wp-nextgen-migration' ); ?></h2>
	<div class="wpngm-field wpngm-check">
		<label><input type="checkbox" name="wpngm[backup_encrypt_default]" value="1" <?php checked( $wpngm_s['backup_encrypt_default'] ); ?>> <?php esc_html_e( 'Encrypt new backups by default', 'wp-nextgen-migration' ); ?></label>
	</div>
	<div class="wpngm-field">
		<label for="wpngm-level"><?php esc_html_e( 'Compression level (1 = fastest, 9 = smallest)', 'wp-nextgen-migration' ); ?></label>
		<input id="wpngm-level" type="number" min="1" max="9" name="wpngm[backup_compression_level]" value="<?php echo esc_attr( (string) $wpngm_s['backup_compression_level'] ); ?>">
	</div>
	<div class="wpngm-field">
		<label for="wpngm-exclusions"><?php esc_html_e( 'Always exclude (one pattern per line, # for comments)', 'wp-nextgen-migration' ); ?></label>
		<textarea id="wpngm-exclusions" name="wpngm[backup_exclusions]" rows="5" class="large-text code" placeholder="uploads/large-videos/&#10;*.log"><?php echo esc_textarea( (string) $wpngm_s['backup_exclusions'] ); ?></textarea>
		<p class="description"><?php esc_html_e( 'Caches, other backup plugins\' archives and version-control folders are always excluded. Plugin storage and the key directory can never be included.', 'wp-nextgen-migration' ); ?></p>
	</div>

	<h2><?php esc_html_e( 'Notifications and health', 'wp-nextgen-migration' ); ?></h2>
	<div class="wpngm-field wpngm-check">
		<label><input type="checkbox" name="wpngm[notify_failures]" value="1" <?php checked( $wpngm_s['notify_failures'] ); ?>> <?php esc_html_e( 'Email me when a backup, verification, restore or schedule fails, or backups need attention', 'wp-nextgen-migration' ); ?></label>
	</div>
	<div class="wpngm-field">
		<label for="wpngm-notify-email"><?php esc_html_e( 'Send to (empty = site admin email)', 'wp-nextgen-migration' ); ?></label>
		<input id="wpngm-notify-email" type="email" name="wpngm[notify_email]" class="regular-text" value="<?php echo esc_attr( (string) $wpngm_s['notify_email'] ); ?>" placeholder="<?php echo esc_attr( (string) get_site_option( 'admin_email' ) ); ?>">
	</div>
	<div class="wpngm-field">
		<label for="wpngm-health-age"><?php esc_html_e( 'Warn when the newest verified backup is older than (hours)', 'wp-nextgen-migration' ); ?></label>
		<input id="wpngm-health-age" type="number" min="1" max="8760" name="wpngm[health_max_age_hours]" value="<?php echo esc_attr( (string) $wpngm_s['health_max_age_hours'] ); ?>">
	</div>
	<?php if ( $c->get( 'pro' )->allows( 'pre_update_backup' ) ) : ?>
	<div class="wpngm-field wpngm-check">
		<label><input type="checkbox" name="wpngm[pre_update_backup]" value="1" <?php checked( $wpngm_s['pre_update_backup'] ); ?>> <?php esc_html_e( 'Back up a plugin or theme right before WordPress updates it', 'wp-nextgen-migration' ); ?></label>
	</div>
	<?php else : ?>
	<input type="hidden" name="wpngm[pre_update_backup]" value="<?php echo $wpngm_s['pre_update_backup'] ? '1' : ''; ?>">
	<div class="wpngm-field wpngm-check wpngm-locked">
		<label><input type="checkbox" disabled> <?php esc_html_e( 'Back up a plugin or theme right before WordPress updates it', 'wp-nextgen-migration' ); ?> <span class="wpngm-pro-badge">Pro</span></label>
		<?php $wpngm_feature = 'pre_update_backup'; include __DIR__ . '/pro-lock.php'; ?>
	</div>
	<?php endif; ?>

	<h2><?php esc_html_e( 'Uninstall', 'wp-nextgen-migration' ); ?></h2>
	<div class="wpngm-field wpngm-check">
		<label><input type="checkbox" name="wpngm[delete_data_on_uninstall]" value="1" <?php checked( $wpngm_s['delete_data_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete settings, logs and database tables when the plugin is deleted', 'wp-nextgen-migration' ); ?></label>
	</div>
	<div class="wpngm-field wpngm-check">
		<label><input type="checkbox" name="wpngm[delete_backups_on_uninstall]" value="1" <?php checked( $wpngm_s['delete_backups_on_uninstall'] ); ?>> <?php esc_html_e( 'Also delete all local backups and encryption keys (irreversible)', 'wp-nextgen-migration' ); ?></label>
		<p class="description"><?php esc_html_e( 'Only applies when the option above is enabled. Backups stored in the cloud are never deleted by uninstall.', 'wp-nextgen-migration' ); ?></p>
	</div>

	<p><button class="button button-primary"><?php esc_html_e( 'Save settings', 'wp-nextgen-migration' ); ?></button></p>
</form>

<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'Server cron (recommended)', 'wp-nextgen-migration' ); ?></h2>
	<p><?php esc_html_e( 'WP-Cron only runs when someone visits the site. For reliable scheduling, add this to your server crontab to run the worker every minute:', 'wp-nextgen-migration' ); ?></p>
	<?php if ( $wpngm_cron_secret ) : ?>
		<label class="screen-reader-text" for="wpngm-cron-cmd"><?php esc_html_e( 'Cron command', 'wp-nextgen-migration' ); ?></label>
		<input id="wpngm-cron-cmd" class="large-text code" readonly onfocus="this.select()" value="<?php echo esc_attr( '* * * * * curl -s -X POST -H "X-WPNGM-Worker-Key: ' . $wpngm_cron_secret . '" ' . rest_url( 'wp-nextgen-migration/v1/worker/run' ) . ' > /dev/null' ); ?>">
		<p class="description"><?php esc_html_e( 'Treat this key like a password. It only allows running queued jobs.', 'wp-nextgen-migration' ); ?></p>
		<form method="post" action="<?php echo esc_url( $wpngm_post ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'The current cron command will stop working. Continue?', 'wp-nextgen-migration' ) ); ?>');">
			<input type="hidden" name="action" value="wpngm_regenerate_worker_key">
			<?php wp_nonce_field( 'wpngm_regenerate_worker_key' ); ?>
			<button class="button"><?php esc_html_e( 'Generate a new key', 'wp-nextgen-migration' ); ?></button>
		</form>
	<?php else : ?>
		<p class="wpngm-status-fail"><?php esc_html_e( 'Unavailable because the encryption keyring could not be loaded. See System Status.', 'wp-nextgen-migration' ); ?></p>
	<?php endif; ?>
</section>

<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'Encryption key', 'wp-nextgen-migration' ); ?></h2>
	<?php if ( $wpngm_key_id ) : ?>
		<p>
			<?php
			/* translators: 1: key id, 2: location */
			echo esc_html( sprintf( __( 'Active key %1$s, stored in %2$s.', 'wp-nextgen-migration' ), $wpngm_key_id, $wpngm_key_store->describe() ) );
			?>
		</p>
		<p class="description"><?php esc_html_e( 'Keep an offline copy of the key file or define WPNGM_MASTER_KEY in wp-config.php. Without the key, encrypted backups cannot be restored.', 'wp-nextgen-migration' ); ?></p>
		<?php if ( $wpngm_key_store->is_writable() && Capabilities::current_user_can( Capabilities::MANAGE ) ) : ?>
			<form method="post" action="<?php echo esc_url( $wpngm_post ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Rotate the encryption key? New data will use a new key; old keys are kept for decryption.', 'wp-nextgen-migration' ) ); ?>');">
				<input type="hidden" name="action" value="wpngm_rotate_key">
				<?php wp_nonce_field( 'wpngm_rotate_key' ); ?>
				<button class="button"><?php esc_html_e( 'Rotate key', 'wp-nextgen-migration' ); ?></button>
			</form>
		<?php endif; ?>
	<?php else : ?>
		<p class="wpngm-status-fail"><?php esc_html_e( 'The keyring could not be loaded. See System Status for details.', 'wp-nextgen-migration' ); ?></p>
	<?php endif; ?>
</section>
