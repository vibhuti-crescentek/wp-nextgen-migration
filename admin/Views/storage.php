<?php
/**
 * Remote storage destinations.
 *
 * @package WPNextGenMigration
 * @var \WPNextGenMigration\Core\Container $c
 */

use WPNextGenMigration\Core\Capabilities;
use WPNextGenMigration\Storage\SftpAdapter;
use WPNextGenMigration\Storage\StorageService;

defined( 'ABSPATH' ) || exit;

$wpngm_storage   = $c->get( 'storage' );
$wpngm_dests     = $wpngm_storage->all();
$wpngm_can_edit  = Capabilities::current_user_can( Capabilities::SETTINGS );
$wpngm_can_get   = Capabilities::current_user_can( Capabilities::MIGRATE );
$wpngm_can_del   = Capabilities::current_user_can( Capabilities::MANAGE );
$wpngm_oauth_res = get_transient( 'wpngm_oauth_result_' . get_current_user_id() );
if ( $wpngm_oauth_res ) {
	delete_transient( 'wpngm_oauth_result_' . get_current_user_id() );
}

$wpngm_labels = array(
	'path'          => array( __( 'Folder path on this server', 'wp-nextgen-migration' ), __( 'Absolute path, outside the website and outside the plugin storage folder (for example a mounted backup disk).', 'wp-nextgen-migration' ) ),
	'provider'      => array( __( 'Provider', 'wp-nextgen-migration' ), '' ),
	'bucket'        => array( __( 'Bucket', 'wp-nextgen-migration' ), '' ),
	'region'        => array( __( 'Region', 'wp-nextgen-migration' ), __( 'For example us-east-1 or eu-central-003. Leave empty for R2.', 'wp-nextgen-migration' ) ),
	'endpoint'      => array( __( 'Endpoint URL', 'wp-nextgen-migration' ), __( 'Only for other S3-compatible services (MinIO, etc.). Leave empty for the presets.', 'wp-nextgen-migration' ) ),
	'account'       => array( __( 'Cloudflare account ID', 'wp-nextgen-migration' ), '' ),
	'path_style'    => array( __( 'URL style', 'wp-nextgen-migration' ), '' ),
	'storage_class' => array( __( 'Storage class', 'wp-nextgen-migration' ), __( 'Optional, for example STANDARD_IA.', 'wp-nextgen-migration' ) ),
	'lock_mode'     => array( __( 'Immutable copies (Object Lock)', 'wp-nextgen-migration' ), __( 'The bucket must have Object Lock enabled. COMPLIANCE cannot be shortened by anyone, including the account owner; GOVERNANCE can be bypassed by users with special permission.', 'wp-nextgen-migration' ) ),
	'lock_days'     => array( __( 'Keep locked for (days)', 'wp-nextgen-migration' ), '' ),
	'host'          => array( __( 'Host', 'wp-nextgen-migration' ), '' ),
	'port'          => array( __( 'Port', 'wp-nextgen-migration' ), '' ),
	'tls'           => array( __( 'Use explicit TLS (FTPS)', 'wp-nextgen-migration' ), __( 'Strongly recommended: plain FTP sends the password unencrypted.', 'wp-nextgen-migration' ) ),
	'verify_tls'    => array( __( 'Verify the TLS certificate', 'wp-nextgen-migration' ), '' ),
	'fingerprint'   => array( __( 'Host key fingerprint (SHA-1)', 'wp-nextgen-migration' ), __( 'Leave empty to trust and pin the key seen at the first successful test.', 'wp-nextgen-migration' ) ),
	'url'           => array( __( 'WebDAV URL', 'wp-nextgen-migration' ), __( 'For Nextcloud: https://cloud.example.com/remote.php/dav/files/USERNAME', 'wp-nextgen-migration' ) ),
	'client_id'     => array( __( 'App client ID', 'wp-nextgen-migration' ), __( 'Register your own app with the provider and use the redirect URI shown below.', 'wp-nextgen-migration' ) ),
	'root'          => array( __( 'Folder at the destination', 'wp-nextgen-migration' ), '' ),
	'chunk_mb'      => array( __( 'Chunk size (MB)', 'wp-nextgen-migration' ), '' ),
	'access_key'    => array( __( 'Access key ID', 'wp-nextgen-migration' ), '' ),
	'secret_key'    => array( __( 'Secret access key', 'wp-nextgen-migration' ), '' ),
	'user'          => array( __( 'User name', 'wp-nextgen-migration' ), '' ),
	'password'      => array( __( 'Password', 'wp-nextgen-migration' ), '' ),
	'private_key'   => array( __( 'Private key (PEM)', 'wp-nextgen-migration' ), '' ),
	'public_key'    => array( __( 'Public key', 'wp-nextgen-migration' ), __( 'Needed by libssh2 together with the private key.', 'wp-nextgen-migration' ) ),
	'passphrase'    => array( __( 'Key passphrase', 'wp-nextgen-migration' ), '' ),
	'client_secret' => array( __( 'App client secret', 'wp-nextgen-migration' ), '' ),
);
$wpngm_enum = array(
	'provider'  => array( 'aws' => 'Amazon S3', 'r2' => 'Cloudflare R2', 'b2' => 'Backblaze B2', 'wasabi' => 'Wasabi', 'custom' => __( 'Other (custom endpoint)', 'wp-nextgen-migration' ) ),
	'path_style' => array( '' => __( 'Automatic (provider default)', 'wp-nextgen-migration' ), '1' => __( 'Path-style', 'wp-nextgen-migration' ), '0' => __( 'Virtual-hosted', 'wp-nextgen-migration' ) ),
	'lock_mode' => array( '' => __( 'Off', 'wp-nextgen-migration' ), 'GOVERNANCE' => 'GOVERNANCE', 'COMPLIANCE' => 'COMPLIANCE' ),
);
$wpngm_bool_on = array( 'tls', 'verify_tls' );

/** Render one input; its wrapper is shown only for the types that use it. */
$wpngm_input = static function ( string $key, array $types, bool $secret, array $spec ) use ( $wpngm_labels, $wpngm_enum, $wpngm_bool_on ): void {
	$id   = 'wpngm-d-' . $key;
	$name = ( $secret ? 'secrets.' : 'config.' ) . $key;
	$lbl  = $wpngm_labels[ $key ] ?? array( $key, '' );
	echo '<div class="wpngm-field" data-types="' . esc_attr( implode( ' ', $types ) ) . '">';
	if ( 'bool' === ( $spec['type'] ?? '' ) ) {
		echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . ( in_array( $key, $wpngm_bool_on, true ) ? ' checked' : '' ) . '> ' . esc_html( $lbl[0] ) . '</label>';
	} else {
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $lbl[0] ) . '</label>';
		if ( isset( $wpngm_enum[ $key ] ) ) {
			echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
			foreach ( $wpngm_enum[ $key ] as $v => $t ) {
				echo '<option value="' . esc_attr( (string) $v ) . '">' . esc_html( $t ) . '</option>';
			}
			echo '</select>';
		} elseif ( in_array( $key, array( 'private_key', 'public_key' ), true ) ) {
			echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="4" class="large-text code" autocomplete="off" spellcheck="false" data-secret="1"></textarea>';
		} else {
			$type = $secret ? 'password' : ( 'int' === ( $spec['type'] ?? '' ) ? 'number' : 'text' );
			$val  = isset( $spec['default'] ) && ! is_bool( $spec['default'] ) ? (string) $spec['default'] : '';
			echo '<input id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" class="regular-text" autocomplete="' . ( $secret ? 'new-password' : 'off' ) . '" value="' . esc_attr( $val ) . '"' . ( $secret ? ' data-secret="1"' : '' ) . '>';
		}
	}
	if ( '' !== $lbl[1] ) {
		echo '<p class="description">' . esc_html( $lbl[1] ) . '</p>';
	}
	echo '</div>';
};

// Collect fields across types so each input is rendered once.
$wpngm_fields = array();
foreach ( StorageService::TYPES as $wpngm_t => $wpngm_spec ) {
	foreach ( $wpngm_spec['config'] as $wpngm_k => $wpngm_f ) {
		$wpngm_fields[ 'c:' . $wpngm_k ]['types'][] = $wpngm_t;
		$wpngm_fields[ 'c:' . $wpngm_k ]['spec']    = $wpngm_f;
	}
	foreach ( array_keys( $wpngm_spec['secrets'] ) as $wpngm_k ) {
		$wpngm_fields[ 's:' . $wpngm_k ]['types'][] = $wpngm_t;
		$wpngm_fields[ 's:' . $wpngm_k ]['spec']    = array();
	}
}
?>
<div class="wpngm-live" aria-live="polite"></div>

<?php if ( $wpngm_oauth_res ) : ?>
	<div class="notice notice-<?php echo esc_attr( $wpngm_oauth_res['ok'] ? 'success' : 'error' ); ?>"><p><?php echo esc_html( $wpngm_oauth_res['message'] ); ?></p></div>
<?php endif; ?>

<section class="wpngm-card wpngm-wide">
	<h2><?php esc_html_e( 'Remote storage', 'wp-nextgen-migration' ); ?></h2>
	<p class="wpngm-muted"><?php esc_html_e( 'Keep copies of your backups away from this server (the 3-2-1 rule: 3 copies, 2 different media, 1 off-site). Backups are uploaded exactly as stored here: encrypted backups stay encrypted, and the storage provider never sees the key.', 'wp-nextgen-migration' ); ?></p>
	<?php if ( ! $wpngm_dests ) : ?>
		<p class="wpngm-status-warn"><?php esc_html_e( 'No destination yet: all backups live only on this server.', 'wp-nextgen-migration' ); ?></p>
	<?php else : ?>
		<table class="widefat striped wpngm-table">
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Destination', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Copies', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Space', 'wp-nextgen-migration' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Actions', 'wp-nextgen-migration' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $wpngm_dests as $wpngm_d ) : ?>
				<tr>
					<td>
						<strong><?php echo esc_html( $wpngm_d['name'] ); ?></strong><br>
						<span class="wpngm-muted"><?php echo esc_html( $wpngm_d['label'] ); ?></span>
						<?php if ( ! $wpngm_d['enabled'] ) : ?>
							<span class="wpngm-badge wpngm-badge-cancelled"><?php esc_html_e( 'Disabled', 'wp-nextgen-migration' ); ?></span>
						<?php endif; ?>
						<?php if ( 's3' === $wpngm_d['type'] && ! empty( $wpngm_d['config']['lock_mode'] ) ) : ?>
							<span class="wpngm-badge wpngm-badge-pass">
							<?php
							/* translators: %d: days */
							echo esc_html( sprintf( __( 'Immutable %d days', 'wp-nextgen-migration' ), (int) $wpngm_d['config']['lock_days'] ) );
							?>
							</span>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $wpngm_d['oauth'] && ! $wpngm_d['connected'] ) : ?>
							<span class="wpngm-badge wpngm-badge-warn"><?php esc_html_e( 'Not connected', 'wp-nextgen-migration' ); ?></span>
						<?php elseif ( 'ok' === $wpngm_d['last_status'] ) : ?>
							<span class="wpngm-badge wpngm-badge-pass"><?php esc_html_e( 'Working', 'wp-nextgen-migration' ); ?></span>
						<?php elseif ( 'error' === $wpngm_d['last_status'] ) : ?>
							<span class="wpngm-badge wpngm-badge-fail"><?php esc_html_e( 'Error', 'wp-nextgen-migration' ); ?></span>
							<br><span class="wpngm-status-fail"><?php echo esc_html( (string) $wpngm_d['last_error'] ); ?></span>
						<?php else : ?>
							<span class="wpngm-badge"><?php esc_html_e( 'Not tested', 'wp-nextgen-migration' ); ?></span>
						<?php endif; ?>
						<?php if ( $wpngm_d['last_test_at'] ) : ?>
							<br><span class="wpngm-muted">
							<?php
							/* translators: %s: date */
							echo esc_html( sprintf( __( 'Tested %s', 'wp-nextgen-migration' ), wp_date( 'Y-m-d H:i', (int) strtotime( $wpngm_d['last_test_at'] . ' UTC' ) ) ) );
							?>
							</span>
						<?php endif; ?>
					</td>
					<td>
						<?php echo esc_html( $wpngm_d['auto_sync'] ? __( 'Every new backup', 'wp-nextgen-migration' ) : __( 'Manual', 'wp-nextgen-migration' ) ); ?><br>
						<span class="wpngm-muted">
						<?php
						echo esc_html(
							$wpngm_d['keep_remote']
								/* translators: %d: count */
								? sprintf( __( 'keep newest %d', 'wp-nextgen-migration' ), $wpngm_d['keep_remote'] )
								: __( 'keep all', 'wp-nextgen-migration' )
						);
						?>
						</span>
					</td>
					<td>
						<?php
						if ( null !== $wpngm_d['usage_used'] ) {
							echo esc_html( size_format( (int) $wpngm_d['usage_used'] ) . ( $wpngm_d['usage_total'] ? ' / ' . size_format( (int) $wpngm_d['usage_total'] ) : '' ) );
						} else {
							echo '—';
						}
						?>
					</td>
					<td class="wpngm-actions">
						<button type="button" class="button button-small" data-wpngm-action="browse-destination" data-id="<?php echo esc_attr( (string) $wpngm_d['id'] ); ?>" data-name="<?php echo esc_attr( $wpngm_d['name'] ); ?>"><?php esc_html_e( 'Browse backups', 'wp-nextgen-migration' ); ?></button>
						<?php if ( $wpngm_can_edit ) : ?>
							<?php if ( $wpngm_d['oauth'] ) : ?>
								<button type="button" class="button button-small" data-wpngm-action="connect-destination" data-id="<?php echo esc_attr( (string) $wpngm_d['id'] ); ?>"><?php echo esc_html( $wpngm_d['connected'] ? __( 'Reconnect', 'wp-nextgen-migration' ) : __( 'Connect', 'wp-nextgen-migration' ) ); ?></button>
							<?php endif; ?>
							<button type="button" class="button button-small" data-wpngm-action="test-destination" data-id="<?php echo esc_attr( (string) $wpngm_d['id'] ); ?>"><?php esc_html_e( 'Test', 'wp-nextgen-migration' ); ?></button>
							<button type="button" class="button button-small" data-wpngm-action="edit-destination" data-destination="<?php echo esc_attr( (string) wp_json_encode( $wpngm_d ) ); ?>"><?php esc_html_e( 'Edit', 'wp-nextgen-migration' ); ?></button>
							<button type="button" class="button button-small button-link-delete" data-wpngm-action="delete-destination" data-id="<?php echo esc_attr( (string) $wpngm_d['id'] ); ?>"><?php esc_html_e( 'Remove', 'wp-nextgen-migration' ); ?></button>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<?php if ( $wpngm_can_edit ) : ?>
	<details id="wpngm-dest-box" <?php echo $wpngm_dests ? '' : 'open'; ?>>
		<summary><strong id="wpngm-dest-title"><?php esc_html_e( 'Add a destination', 'wp-nextgen-migration' ); ?></strong></summary>
		<form id="wpngm-dest-form" class="wpngm-form" autocomplete="off">
			<input type="hidden" name="id" value="">
			<div class="wpngm-field">
				<label for="wpngm-d-type"><?php esc_html_e( 'Type', 'wp-nextgen-migration' ); ?></label>
				<select id="wpngm-d-type" name="type">
					<?php foreach ( StorageService::TYPES as $wpngm_t => $wpngm_spec ) : ?>
						<option value="<?php echo esc_attr( $wpngm_t ); ?>" <?php disabled( 'sftp' === $wpngm_t && ! SftpAdapter::available() ); ?>><?php echo esc_html( $wpngm_spec['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php if ( ! SftpAdapter::available() ) : ?>
					<p class="description"><?php esc_html_e( 'SFTP is unavailable: the PHP ssh2 extension is not installed on this server. Ask your host to enable it, or use FTPS, WebDAV or S3.', 'wp-nextgen-migration' ); ?></p>
				<?php endif; ?>
			</div>
			<div class="wpngm-field">
				<label for="wpngm-d-name"><?php esc_html_e( 'Name', 'wp-nextgen-migration' ); ?></label>
				<input id="wpngm-d-name" name="name" type="text" class="regular-text" maxlength="191" value="">
			</div>
			<?php
			foreach ( $wpngm_fields as $wpngm_key => $wpngm_f ) {
				$wpngm_input( substr( $wpngm_key, 2 ), $wpngm_f['types'], 's:' === substr( $wpngm_key, 0, 2 ), $wpngm_f['spec'] );
			}
			?>
			<div class="wpngm-field" data-types="gdrive dropbox onedrive">
				<p class="description">
					<?php esc_html_e( 'Redirect URI to register with the provider:', 'wp-nextgen-migration' ); ?>
					<code><?php echo esc_html( StorageService::oauth_redirect_uri() ); ?></code><br>
					<?php esc_html_e( 'Access is limited to files this plugin creates (Google Drive "drive.file", OneDrive app folder). After saving, click "Connect".', 'wp-nextgen-migration' ); ?>
				</p>
			</div>
			<p class="description wpngm-secret-hint" hidden><?php esc_html_e( 'Stored secrets are never shown. Leave a secret field empty to keep its current value.', 'wp-nextgen-migration' ); ?></p>
			<?php
			$wpngm_input( 'root', array_keys( StorageService::TYPES ), false, array( 'default' => 'wpngm-backups' ) );
			$wpngm_input( 'chunk_mb', array_keys( StorageService::TYPES ), false, array( 'type' => 'int', 'default' => 8 ) );
			?>
			<fieldset class="wpngm-field">
				<legend><?php esc_html_e( 'Copies', 'wp-nextgen-migration' ); ?></legend>
				<label class="wpngm-check-inline"><input type="checkbox" name="auto_sync" value="1" checked> <?php esc_html_e( 'Copy every new backup here automatically', 'wp-nextgen-migration' ); ?></label>
				<label><?php esc_html_e( 'Keep the newest', 'wp-nextgen-migration' ); ?> <input name="keep_remote" type="number" min="0" max="1000" value="0"> <?php esc_html_e( 'copies (0 = keep all)', 'wp-nextgen-migration' ); ?></label>
				<p class="description"><?php esc_html_e( 'Remote retention never deletes immutable (locked) copies before their lock expires, nor copies of protected backups.', 'wp-nextgen-migration' ); ?></p>
			</fieldset>
			<div class="wpngm-field wpngm-check"><label><input type="checkbox" name="enabled" value="1" checked> <?php esc_html_e( 'Enabled', 'wp-nextgen-migration' ); ?></label></div>
			<p>
				<button type="button" class="button button-primary" data-wpngm-action="save-destination"><?php esc_html_e( 'Save destination', 'wp-nextgen-migration' ); ?></button>
				<button type="button" class="button-link" data-wpngm-action="new-destination"><?php esc_html_e( 'Reset form', 'wp-nextgen-migration' ); ?></button>
			</p>
		</form>
	</details>
	<?php endif; ?>
</section>

<section class="wpngm-card wpngm-wide" id="wpngm-remote" hidden data-can-download="<?php echo $wpngm_can_get ? '1' : '0'; ?>" data-can-delete="<?php echo $wpngm_can_del ? '1' : '0'; ?>" data-migration-url="<?php echo esc_url( \WPNextGenMigration\Admin\Admin::page_url( \WPNextGenMigration\Admin\Admin::SLUG . '-migration' ) ); ?>">
	<h2 id="wpngm-remote-title"><?php esc_html_e( 'Backups at the destination', 'wp-nextgen-migration' ); ?></h2>
	<p class="wpngm-muted"><?php esc_html_e( 'Downloading brings a backup back to this site as an import. It is then unlocked and fully verified on the Migration page before it can be restored; nothing downloaded is trusted before that.', 'wp-nextgen-migration' ); ?></p>
	<table class="widefat striped wpngm-table">
		<thead><tr>
			<th scope="col"><?php esc_html_e( 'Site', 'wp-nextgen-migration' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Backup', 'wp-nextgen-migration' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Size', 'wp-nextgen-migration' ); ?></th>
			<th scope="col"><?php esc_html_e( 'State', 'wp-nextgen-migration' ); ?></th>
			<th scope="col"><?php esc_html_e( 'Actions', 'wp-nextgen-migration' ); ?></th>
		</tr></thead>
		<tbody id="wpngm-remote-rows"></tbody>
	</table>
</section>
