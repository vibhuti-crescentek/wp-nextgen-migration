<?php
/**
 * Real environment diagnostics. Every value is measured, never assumed.
 * These checks double as the pre-migration compatibility check.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

use WPNextGenMigration\Database\Migrator;
use WPNextGenMigration\Security\Crypto;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Scheduler\Worker;

final class SystemStatus {

	public const PASS = 'pass';
	public const WARN = 'warn';
	public const FAIL = 'fail';
	public const INFO = 'info';

	public function __construct( private Keyring $keyring ) {
	}

	/**
	 * @param bool $network_checks Include checks that make HTTP requests (slower).
	 * @return list<array{id: string, group: string, label: string, status: string, value: string, help: string}>
	 */
	public function run( bool $network_checks = true ): array {
		global $wpdb, $wp_version;
		$checks = array();
		$add    = static function ( string $id, string $group, string $label, string $status, string $value, string $help = '' ) use ( &$checks ): void {
			$checks[] = compact( 'id', 'group', 'label', 'status', 'value', 'help' );
		};

		// --- Platform.
		$add( 'php_version', 'platform', 'PHP version', version_compare( PHP_VERSION, '8.1', '>=' ) ? self::PASS : self::WARN, PHP_VERSION, version_compare( PHP_VERSION, '8.1', '<' ) ? 'PHP 8.0 is end-of-life. Upgrade to PHP 8.1+ for security fixes.' : '' );
		$add( 'wp_version', 'platform', 'WordPress version', self::PASS, (string) $wp_version );
		$add( 'multisite', 'platform', 'Multisite', self::INFO, is_multisite() ? 'Yes' : 'No' );
		$add( 'web_server', 'platform', 'Web server', self::INFO, isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'Unknown' ); // phpcs:ignore
		$add( 'os', 'platform', 'Operating system', self::INFO, PHP_OS_FAMILY . ( PHP_INT_SIZE === 8 ? ' (64-bit)' : ' (32-bit)' ) );
		if ( PHP_INT_SIZE < 8 ) {
			$add( 'int_size', 'platform', '64-bit PHP', self::FAIL, 'No', 'Files larger than 2 GB require 64-bit PHP.' );
		}

		// --- Extensions.
		$required = array(
			'openssl'  => 'Encryption (AES-256-GCM) and TLS transfers.',
			'json'     => 'Manifests and API.',
			'mysqli'   => 'Database access.',
			'mbstring' => 'Safe text handling.',
			'hash'     => 'Integrity checksums.',
		);
		$optional = array(
			'zip'     => 'ZIP import/export compatibility.',
			'zlib'    => 'Compressed archives.',
			'curl'    => 'Cloud storage transfers.',
			'sodium'  => 'Faster modern cryptography.',
			'fileinfo'=> 'File type validation.',
		);
		foreach ( $required as $ext => $why ) {
			$ok = extension_loaded( $ext );
			$add( 'ext_' . $ext, 'extensions', $ext, $ok ? self::PASS : self::FAIL, $ok ? 'Loaded' : 'Missing', $ok ? '' : 'Required for: ' . $why );
		}
		foreach ( $optional as $ext => $why ) {
			$ok = extension_loaded( $ext );
			$add( 'ext_' . $ext, 'extensions', $ext, $ok ? self::PASS : self::WARN, $ok ? 'Loaded' : 'Missing', $ok ? '' : 'Recommended for: ' . $why );
		}
		$gcm = Crypto::is_supported();
		$add( 'aes_gcm', 'extensions', 'AES-256-GCM cipher', $gcm ? self::PASS : self::FAIL, $gcm ? 'Available' : 'Unavailable', $gcm ? '' : 'Encrypted backups cannot be created.' );

		// --- Limits.
		$mem = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$add( 'memory_limit', 'limits', 'PHP memory limit', ( $mem <= 0 || $mem >= 128 * MB_IN_BYTES ) ? self::PASS : self::WARN, $mem <= 0 ? 'Unlimited' : size_format( $mem ), ( $mem > 0 && $mem < 128 * MB_IN_BYTES ) ? 'Processing is bounded-memory, but 128 MB+ is recommended.' : '' );
		$met = (int) ini_get( 'max_execution_time' );
		$add( 'max_execution_time', 'limits', 'Max execution time', ( 0 === $met || $met >= 30 ) ? self::PASS : self::WARN, 0 === $met ? 'Unlimited' : $met . ' s', ( $met > 0 && $met < 30 ) ? 'Jobs will run in shorter steps; this is handled automatically.' : '' );
		$add( 'upload_max', 'limits', 'Max upload size', self::INFO, size_format( wp_max_upload_size() ), 'Large backup uploads are split into chunks, so this limit does not cap backup size.' );
		$stl = function_exists( 'set_time_limit' ) && ! in_array( 'set_time_limit', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true );
		$add( 'set_time_limit', 'limits', 'set_time_limit() allowed', $stl ? self::PASS : self::INFO, $stl ? 'Yes' : 'No' );
		$shell = function_exists( 'proc_open' ) && ! in_array( 'proc_open', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true );
		$add( 'shell', 'limits', 'Shell access (proc_open)', self::INFO, $shell ? 'Available' : 'Unavailable', 'Not required. The plugin never depends on shell access.' );

		// --- Database.
		$db_server = (string) $wpdb->get_var( 'SELECT VERSION()' ); // phpcs:ignore WordPress.DB
		$is_maria  = stripos( $db_server, 'mariadb' ) !== false;
		$add( 'db_server', 'database', 'Database server', self::PASS, ( $is_maria ? 'MariaDB ' : 'MySQL ' ) . $db_server );
		$packet = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' ); // phpcs:ignore WordPress.DB
		$add( 'max_packet', 'database', 'max_allowed_packet', $packet >= 4 * MB_IN_BYTES ? self::PASS : self::WARN, size_format( $packet ), $packet < 4 * MB_IN_BYTES ? 'Very large rows may need to be split during import.' : '' );
		$add( 'db_charset', 'database', 'Charset / collation', self::INFO, $wpdb->charset . ' / ' . ( $wpdb->collate ?: 'default' ) );
		$schema_ok = ! Migrator::needs_migration();
		$add( 'db_schema', 'database', 'Plugin schema version', $schema_ok ? self::PASS : self::FAIL, Migrator::current() . ' / ' . WPNGM_DB_VERSION, $schema_ok ? '' : 'Deactivate and reactivate the plugin to create missing tables.' );

		// --- Storage.
		$root     = Paths::storage_root();
		$writable = is_dir( $root ) && wp_is_writable( $root );
		$add( 'storage_writable', 'storage', 'Backup storage directory', $writable ? self::PASS : self::FAIL, $root, $writable ? '' : 'Create the directory and make it writable by PHP.' );
		$free = is_dir( $root ) ? @disk_free_space( $root ) : false; // phpcs:ignore
		if ( false === $free ) {
			$add( 'disk_free', 'storage', 'Free disk space', self::WARN, 'Unknown', 'The host does not report free space; out-of-space errors are still detected during writes.' );
		} else {
			$site_size = $this->estimate_uploads_size();
			$status    = $free < 1024 * MB_IN_BYTES ? self::WARN : self::PASS;
			$add( 'disk_free', 'storage', 'Free disk space', $status, size_format( (int) $free ), self::PASS === $status ? '' : 'Less than 1 GB free. Full backups need roughly the size of the site in free space.' . ( $site_size ? ' Uploads alone are about ' . size_format( $site_size ) . '.' : '' ) );
		}
		$in_webroot = str_starts_with( str_replace( '\\', '/', $root ), str_replace( '\\', '/', ABSPATH ) );
		$add( 'storage_location', 'storage', 'Storage outside web root', $in_webroot ? self::INFO : self::PASS, $in_webroot ? 'No' : 'Yes', $in_webroot ? 'Storage is inside the web root and protected by deny rules. For maximum safety, define WPNGM_STORAGE_DIR in wp-config.php to a path outside the web root.' : '' );
		if ( $network_checks && $in_webroot && $writable ) {
			$add( ...$this->check_public_access( $root ) );
		}

		// --- Encryption keys.
		try {
			$key_id = $this->keyring->active_id();
			$store  = $this->keyring->store();
			$add( 'keyring', 'security', 'Encryption keyring', self::PASS, 'Active key ' . $key_id . ' (' . count( $this->keyring->ids() ) . ' total)', '' );
			$add( 'key_location', 'security', 'Key storage', str_starts_with( $store->describe(), 'constant:' ) ? self::PASS : self::INFO, $store->describe(), str_starts_with( $store->describe(), 'constant:' ) ? '' : 'Keep an offline copy of the key file. Backups encrypted with it cannot be restored without it.' );
		} catch ( \Throwable $e ) {
			$add( 'keyring', 'security', 'Encryption keyring', self::FAIL, 'Unavailable', $e->getMessage() );
		}
		$add( 'https', 'security', 'Site uses HTTPS', is_ssl() || str_starts_with( home_url(), 'https://' ) ? self::PASS : self::WARN, home_url(), str_starts_with( home_url(), 'https://' ) ? '' : 'Administrative traffic and backup downloads are not encrypted in transit.' );

		// --- Background processing.
		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$add( 'wp_cron', 'background', 'WP-Cron', $cron_disabled ? self::INFO : self::PASS, $cron_disabled ? 'Disabled (DISABLE_WP_CRON)' : 'Enabled', $cron_disabled ? 'Configure the server cron command shown below so scheduled jobs run.' : '' );
		$next = wp_next_scheduled( Worker::CRON_HOOK );
		$add( 'worker_scheduled', 'background', 'Worker scheduled', $next ? self::PASS : self::FAIL, $next ? gmdate( 'Y-m-d H:i:s', (int) $next ) . ' UTC' : 'Not scheduled' );
		$last = get_site_option( Worker::LAST_RUN_OPTION );
		if ( is_array( $last ) && isset( $last['time'] ) ) {
			$age = time() - (int) $last['time'];
			$add( 'worker_last_run', 'background', 'Worker last ran', $age < 15 * MINUTE_IN_SECONDS ? self::PASS : self::WARN, human_time_diff( (int) $last['time'] ) . ' ago via ' . sanitize_key( (string) ( $last['trigger'] ?? '' ) ), $age >= 15 * MINUTE_IN_SECONDS ? 'The worker has not run recently. Scheduled jobs may be delayed.' : '' );
		} else {
			$add( 'worker_last_run', 'background', 'Worker last ran', self::INFO, 'Never' );
		}
		if ( $network_checks ) {
			$add( ...$this->check_loopback() );
		}

		return $checks;
	}

	/** @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string} */
	private function check_public_access( string $root ): array {
		$canary = $root . '/wpngm-access-test.txt';
		$token  = wp_generate_password( 20, false );
		if ( false === @file_put_contents( $canary, $token ) ) { // phpcs:ignore
			return array( 'storage_public', 'storage', 'Storage blocked from the web', self::WARN, 'Not tested', 'Could not write a test file.' );
		}
		$url = content_url( substr( str_replace( '\\', '/', $root ), strlen( str_replace( '\\', '/', WP_CONTENT_DIR ) ) ) . '/wpngm-access-test.txt' );
		$res = wp_remote_get( $url, array( 'timeout' => 8, 'sslverify' => false, 'redirection' => 0 ) );
		@unlink( $canary ); // phpcs:ignore
		if ( is_wp_error( $res ) ) {
			return array( 'storage_public', 'storage', 'Storage blocked from the web', self::WARN, 'Not tested', 'The site could not request its own URL: ' . $res->get_error_message() );
		}
		$exposed = 200 === wp_remote_retrieve_response_code( $res ) && str_contains( (string) wp_remote_retrieve_body( $res ), $token );
		return $exposed
			? array( 'storage_public', 'storage', 'Storage blocked from the web', self::FAIL, 'EXPOSED', 'Backup files can be downloaded by anyone. On Nginx add: location ~* /wpngm-(storage|keys)/ { deny all; } or set WPNGM_STORAGE_DIR outside the web root.' )
			: array( 'storage_public', 'storage', 'Storage blocked from the web', self::PASS, 'Blocked (HTTP ' . wp_remote_retrieve_response_code( $res ) . ')', '' );
	}

	/** @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string} */
	private function check_loopback(): array {
		$res = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 8,
				'sslverify' => false,
				'body'      => array( 'action' => 'wpngm_loopback_probe' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 'loopback', 'background', 'Loopback requests', self::WARN, 'Failed', 'Background jobs will start on the next WP-Cron run instead of immediately. ' . $res->get_error_message() );
		}
		$code = wp_remote_retrieve_response_code( $res );
		return $code < 500
			? array( 'loopback', 'background', 'Loopback requests', self::PASS, 'Working (HTTP ' . $code . ')', '' )
			: array( 'loopback', 'background', 'Loopback requests', self::WARN, 'HTTP ' . $code, 'Background jobs will start on the next WP-Cron run instead of immediately.' );
	}

	/** Cheap bounded estimate: sum file sizes in uploads, capped at 20k files. */
	private function estimate_uploads_size(): int {
		$dir = wp_get_upload_dir()['basedir'] ?? '';
		if ( ! $dir || ! is_dir( $dir ) ) {
			return 0;
		}
		$size  = 0;
		$count = 0;
		try {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				$size += (int) $f->getSize();
				if ( ++$count > 20000 ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			return 0;
		}
		return $size;
	}

	/** @param list<array<string, string>> $checks */
	public static function summarize( array $checks ): array {
		$counts = array( self::PASS => 0, self::WARN => 0, self::FAIL => 0, self::INFO => 0 );
		foreach ( $checks as $c ) {
			++$counts[ $c['status'] ];
		}
		return $counts;
	}
}
