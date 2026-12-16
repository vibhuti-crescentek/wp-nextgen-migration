<?php
/**
 * Admin menu, assets and form handlers. Pages are registered only for
 * modules that are implemented, so no navigation item leads to a dead end.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Admin;

use WPNextGenMigration\Backup\PackageWriter;
use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\VerificationException;
use WPNextGenMigration\Core\Capabilities;
use WPNextGenMigration\Core\Container;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Core\SystemStatus;
use WPNextGenMigration\Security\RequestGuard;
use WPNextGenMigration\Security\ValidationException;

final class Admin {

	public const SLUG = 'wp-nextgen-migration';

	public function __construct( private Container $c ) {
	}

	public function register(): void {
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_wpngm_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_wpngm_rotate_key', array( $this, 'rotate_key' ) );
		add_action( 'admin_post_wpngm_regenerate_worker_key', array( $this, 'regenerate_worker_key' ) );
		add_action( 'admin_post_wpngm_export_status', array( $this, 'export_status' ) );
		add_action( 'admin_post_wpngm_download_backup', array( $this, 'download_backup' ) );
		add_action( 'admin_post_wpngm_download_report', array( $this, 'download_report' ) );
		add_action( 'wp_ajax_wpngm_set_theme', array( $this, 'set_theme' ) );
		add_action( is_multisite() ? 'network_admin_notices' : 'admin_notices', array( $this, 'activation_warning' ) );
		add_filter( 'parent_file', array( $this, 'parent_file' ) );
		add_filter( 'submenu_file', array( $this, 'submenu_file' ) );
	}

	/** @return array<string, array{title: string, cap: string, view: string}> */
	public static function pages(): array {
		$pages = array(
			self::SLUG                => array( 'title' => __( 'Dashboard', 'wp-nextgen-migration' ), 'cap' => Capabilities::MANAGE, 'view' => 'dashboard' ),
			self::SLUG . '-backups'   => array( 'title' => __( 'Backups', 'wp-nextgen-migration' ), 'cap' => Capabilities::BACKUP, 'view' => 'backups' ),
			self::SLUG . '-restore'   => array( 'title' => __( 'Restore', 'wp-nextgen-migration' ), 'cap' => Capabilities::RESTORE, 'view' => 'restore' ),
			self::SLUG . '-migration' => array( 'title' => __( 'Migration', 'wp-nextgen-migration' ), 'cap' => Capabilities::MIGRATE, 'view' => 'migration' ),
			self::SLUG . '-storage'   => array( 'title' => __( 'Remote Storage', 'wp-nextgen-migration' ), 'cap' => Capabilities::BACKUP, 'view' => 'storage' ),
			self::SLUG . '-schedules' => array( 'title' => __( 'Backup Schedules', 'wp-nextgen-migration' ), 'cap' => Capabilities::BACKUP, 'view' => 'schedules' ),
			self::SLUG . '-logs'      => array( 'title' => __( 'Activity Logs', 'wp-nextgen-migration' ), 'cap' => Capabilities::LOGS, 'view' => 'logs' ),
			self::SLUG . '-settings'  => array( 'title' => __( 'Settings', 'wp-nextgen-migration' ), 'cap' => Capabilities::SETTINGS, 'view' => 'settings' ),
			self::SLUG . '-status'    => array( 'title' => __( 'System Status', 'wp-nextgen-migration' ), 'cap' => Capabilities::SETTINGS, 'view' => 'status' ),
			self::SLUG . '-pro'       => array( 'title' => __( 'Pro Features', 'wp-nextgen-migration' ), 'cap' => Capabilities::MANAGE, 'view' => 'pro' ),
		);
		/** Modules add their admin pages here (slug => title, cap, view file path or callable). */
		return apply_filters( 'wpngm_admin_pages', $pages );
	}

	public function menu(): void {
		add_menu_page(
			__( 'WP NextGEN Migration', 'wp-nextgen-migration' ),
			__( 'WP NextGEN Migration', 'wp-nextgen-migration' ),
			Capabilities::MANAGE,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-shield-alt',
			76
		);
		$pages   = self::pages();
		$landing = array();
		foreach ( self::groups() as $group ) {
			if ( '' !== $group['landing'] ) {
				$landing[ $group['landing'] ] = $group['label'];
			}
		}
		foreach ( $pages as $slug => $page ) {
			if ( isset( $landing[ $slug ] ) ) {
				add_submenu_page( self::SLUG, $page['title'] . ' – WP NextGEN Migration', $landing[ $slug ], $page['cap'], $slug, array( $this, 'render' ) );
			} else {
				// Registered without a sidebar entry (reached through the section navigation).
				add_submenu_page( '', $page['title'] . ' – WP NextGEN Migration', $page['title'], $page['cap'], $slug, array( $this, 'render' ) );
			}
		}
	}

	/**
	 * Sections of the plugin (the dashboard's top navigation). Pages are
	 * assigned by slug; unknown pages join "settings". Each section lists only
	 * the pages the current user may open; "landing" is the first of them.
	 *
	 * @return array<string, array{label: string, pages: list<string>, links: list<array{title: string, url: string}>, landing: string}>
	 */
	public static function groups(): array {
		$s      = self::SLUG;
		$groups = array(
			'overview'   => array( __( 'Overview', 'wp-nextgen-migration' ), array( $s ) ),
			'backup'     => array( __( 'Backup & Restore', 'wp-nextgen-migration' ), array( "$s-backups", "$s-restore", "$s-smart-restore", "$s-backup-safety" ) ),
			'migration'  => array( __( 'Migration', 'wp-nextgen-migration' ), array( "$s-migration", "$s-planner", "$s-rehearsal", "$s-drift", "$s-recovery" ) ),
			'assistant'  => array( __( 'AI Assistant', 'wp-nextgen-migration' ), array( "$s-assistant" ) ),
			'security'   => array( __( 'ThreatGuard', 'wp-nextgen-migration' ), array( "$s-threatguard" ) ),
			'health'     => array( __( 'Website Health', 'wp-nextgen-migration' ), array( "$s-health" ) ),
			'storage'    => array( __( 'Cloud Storage', 'wp-nextgen-migration' ), array( "$s-storage" ) ),
			'automation' => array( __( 'Automation', 'wp-nextgen-migration' ), array( "$s-schedules" ) ),
			'agency'     => array( __( 'Multi-Site', 'wp-nextgen-migration' ), array( "$s-agency-connection" ) ),
			'reports'    => array( __( 'Reports', 'wp-nextgen-migration' ), array( "$s-logs" ) ),
			'license'    => array( __( 'License & Plans', 'wp-nextgen-migration' ), array( "$s-license", "$s-pro" ) ),
			'settings'   => array( __( 'Settings', 'wp-nextgen-migration' ), array( "$s-settings", "$s-ai", "$s-status" ) ),
		);
		$pages  = self::pages();
		$known  = array();
		$out    = array();
		foreach ( $groups as $id => [ $label, $slugs ] ) {
			$known = array_merge( $known, $slugs );
			$out[ $id ] = array( 'label' => $label, 'pages' => array_values( array_filter( $slugs, static fn( $x ) => isset( $pages[ $x ] ) ) ), 'links' => array() );
		}
		foreach ( array_keys( $pages ) as $slug ) {
			if ( ! in_array( $slug, $known, true ) ) {
				$out['settings']['pages'][] = $slug;
			}
		}
		/**
		 * Sections of the plugin navigation. Add external links with
		 * $groups[ id ]['links'][] = array( 'title' => …, 'url' => … ).
		 */
		$out = (array) apply_filters( 'wpngm_admin_groups', $out );
		foreach ( $out as $id => $g ) {
			$allowed               = array_values( array_filter( (array) $g['pages'], static fn( $x ) => isset( $pages[ $x ] ) && ( ! function_exists( 'wp_get_current_user' ) || Capabilities::current_user_can( $pages[ $x ]['cap'] ) ) ) );
			$out[ $id ]['pages']   = $allowed;
			$out[ $id ]['links']   = array_values( (array) ( $g['links'] ?? array() ) );
			$out[ $id ]['landing'] = $allowed[0] ?? '';
		}
		return array_filter( $out, static fn( $g ) => '' !== $g['landing'] || $g['links'] );
	}

	/** Section id of a page. */
	public static function group_of( string $slug ): string {
		foreach ( self::groups() as $id => $g ) {
			if ( in_array( $slug, $g['pages'], true ) ) {
				return (string) $id;
			}
		}
		return 'overview';
	}

	/** Keep the plugin menu open on pages without their own sidebar entry. */
	/**
	 * @param string|null $file
	 * @return string|null
	 */
	public function parent_file( $file ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return isset( self::pages()[ $page ] ) ? self::SLUG : $file;
	}

	/** Highlight the page's section in the sidebar. */
	/**
	 * @param string|null $file
	 * @return string|null
	 */
	public function submenu_file( $file ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ! isset( self::pages()[ $page ] ) ) {
			return $file;
		}
		$groups = self::groups();
		return $groups[ self::group_of( $page ) ]['landing'] ?? $file;
	}

	public static function page_url( string $slug, array $args = array() ): string {
		$base = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), $base );
	}

	public function assets( string $hook ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ! isset( self::pages()[ $page ] ) ) {
			return;
		}
		wp_enqueue_style( 'wpngm-admin', WPNGM_URL . 'admin/Assets/css/admin.css', array(), WPNGM_VERSION );
		wp_enqueue_script( 'wpngm-admin', WPNGM_URL . 'admin/Assets/js/admin.js', array( 'wp-api-fetch', 'wp-i18n' ), WPNGM_VERSION, true );
		wp_localize_script(
			'wpngm-admin',
			'WPNGM',
			array(
				'restNs'     => '/' . \WPNextGenMigration\API\RestRouter::NS,
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'themeNonce' => wp_create_nonce( 'wpngm_set_theme' ),
				// Raw POST bodies over post_max_size are discarded by PHP.
				'maxChunk'   => self::max_chunk(),
			)
		);
	}

	/** Upload chunk size: below post_max_size (0 = unlimited), at most 8 MiB. */
	public static function max_chunk(): int {
		$limit = (int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		return $limit > 0 ? max( 262144, min( 8388608, $limit - 65536 ) ) : 8388608;
	}

	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$slug  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::SLUG;
		$pages = self::pages();
		if ( ! isset( $pages[ $slug ] ) || ! Capabilities::current_user_can( $pages[ $slug ]['cap'] ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'wp-nextgen-migration' ), 403 );
		}
		$c     = $this->c;
		$theme = self::user_theme();
		$view  = $pages[ $slug ]['view'];

		echo '<div class="wrap wpngm wpngm-theme-' . esc_attr( $theme ) . '">';
		include __DIR__ . '/Views/header.php';
		$this->render_notice();
		if ( is_callable( $view ) ) {
			$view( $c );
		} else {
			$file = str_contains( (string) $view, '/' ) ? (string) $view : __DIR__ . '/Views/' . sanitize_file_name( (string) $view ) . '.php';
			if ( is_file( $file ) ) {
				include $file;
			}
		}
		echo '</div>';
	}

	public static function user_theme(): string {
		$t = get_user_meta( get_current_user_id(), 'wpngm_theme', true );
		return in_array( $t, array( 'light', 'dark' ), true ) ? $t : 'auto';
	}

	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( empty( $_GET['wpngm_notice'] ) ) {
			return;
		}
		$key = sanitize_key( wp_unslash( $_GET['wpngm_notice'] ) );
		$msg = isset( $_GET['wpngm_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['wpngm_msg'] ) ) : '';
		// phpcs:enable
		$map = array(
			'settings_saved'  => array( 'success', __( 'Settings saved.', 'wp-nextgen-migration' ) ),
			'settings_error'  => array( 'error', __( 'Settings were not saved: ', 'wp-nextgen-migration' ) . $msg ),
			'key_rotated'     => array( 'success', __( 'A new encryption key is active. Previous keys are kept so existing data can still be decrypted. Update your offline copy of the key file.', 'wp-nextgen-migration' ) ),
			'key_error'       => array( 'error', __( 'Key rotation failed: ', 'wp-nextgen-migration' ) . $msg ),
			'worker_key'      => array( 'success', __( 'A new server-cron key was generated. Update your cron command.', 'wp-nextgen-migration' ) ),
		);
		if ( isset( $map[ $key ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $map[ $key ][0] ), esc_html( $map[ $key ][1] ) );
		}
	}

	private function redirect( string $slug, array $args ): void {
		wp_safe_redirect( self::page_url( $slug, $args ) );
		exit;
	}

	public function save_settings(): void {
		RequestGuard::enforce( 'wpngm_save_settings', Capabilities::SETTINGS );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in enforce().
		$raw   = isset( $_POST['wpngm'] ) && is_array( $_POST['wpngm'] ) ? wp_unslash( $_POST['wpngm'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
		$input = map_deep( array_diff_key( $raw, array( 'backup_exclusions' => 1 ) ), 'sanitize_text_field' );
		if ( isset( $raw['backup_exclusions'] ) && is_string( $raw['backup_exclusions'] ) ) {
			$input['backup_exclusions'] = sanitize_textarea_field( $raw['backup_exclusions'] ); // Keep one pattern per line.
		}
		try {
			$before = $this->c->get( 'settings' )->all();
			$after  = $this->c->get( 'settings' )->update( $input, true );
			$diff   = array();
			foreach ( $after as $k => $v ) {
				if ( ( $before[ $k ] ?? null ) !== $v ) {
					$diff[ $k ] = array( 'from' => $before[ $k ] ?? null, 'to' => $v );
				}
			}
			Plugin::audit( 'settings.update', 'success', 'settings', '', $diff );
			$this->redirect( self::SLUG . '-settings', array( 'wpngm_notice' => 'settings_saved' ) );
		} catch ( ValidationException $e ) {
			Plugin::audit( 'settings.update', 'rejected', 'settings', '', array( 'errors' => $e->errors() ) );
			$this->redirect( self::SLUG . '-settings', array( 'wpngm_notice' => 'settings_error', 'wpngm_msg' => implode( ' ', $e->errors() ) ) );
		}
	}

	public function rotate_key(): void {
		RequestGuard::enforce( 'wpngm_rotate_key', Capabilities::MANAGE );
		try {
			$id = $this->c->get( 'keyring' )->rotate();
			Plugin::audit( 'key.rotate', 'success', 'key', $id );
			$this->redirect( self::SLUG . '-settings', array( 'wpngm_notice' => 'key_rotated' ) );
		} catch ( \Throwable $e ) {
			Plugin::audit( 'key.rotate', 'failure', 'key', '', array( 'error' => $e->getMessage() ) );
			$this->redirect( self::SLUG . '-settings', array( 'wpngm_notice' => 'key_error', 'wpngm_msg' => $e->getMessage() ) );
		}
	}

	public function regenerate_worker_key(): void {
		RequestGuard::enforce( 'wpngm_regenerate_worker_key', Capabilities::SETTINGS );
		$this->c->get( 'worker' )->regenerate_cron_secret();
		Plugin::audit( 'worker.key_regenerate', 'success', 'worker' );
		$this->redirect( self::SLUG . '-settings', array( 'wpngm_notice' => 'worker_key' ) );
	}

	/** Download the system status report as JSON (secrets redacted). */
	public function export_status(): void {
		RequestGuard::enforce( 'wpngm_export_status', Capabilities::SETTINGS );
		$checks = $this->c->get( 'system_status' )->run( true );
		$report = $this->c->get( 'redactor' )->redact(
			array(
				'generated_at'   => gmdate( 'c' ),
				'plugin_version' => WPNGM_VERSION,
				'site'           => home_url(),
				'summary'        => SystemStatus::summarize( $checks ),
				'checks'         => $checks,
			)
		);
		Plugin::audit( 'status.export', 'success', 'report' );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wpngm-system-status-' . gmdate( 'Ymd-His' ) . '.json"' );
		echo wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/**
	 * Stream a completed backup as one uncompressed tar (manifest.json + parts,
	 * already compressed/encrypted). Bounded memory; nothing is buffered.
	 */
	public function download_backup(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by enforce() below.
		$uuid = isset( $_GET['uuid'] ) ? sanitize_key( wp_unslash( $_GET['uuid'] ) ) : '';
		RequestGuard::enforce( 'wpngm_download_backup_' . $uuid, Capabilities::BACKUP );
		try {
			$files = $this->c->get( 'backup_service' )->files_for_download( $uuid );
		} catch ( BackupException | VerificationException $e ) {
			Plugin::audit( 'backup.download', 'rejected', 'backup', $uuid, array( 'error' => $e->getMessage() ) );
			wp_die( esc_html( $e->getMessage() ), esc_html__( 'Download unavailable', 'wp-nextgen-migration' ), array( 'response' => 409, 'back_link' => true ) );
		}

		$length = PackageWriter::length( $uuid, $files );
		Plugin::audit( 'backup.download', 'success', 'backup', $uuid, array( 'bytes' => $length ) );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/x-tar' );
		header( 'Content-Disposition: attachment; filename="wpmai-backup-' . $uuid . '.tar"' );
		header( 'Content-Length: ' . $length );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore
		// A short write leaves a short Content-Length: the client never gets a silently corrupt file.
		PackageWriter::write( $uuid, $files, $out, static fn(): bool => (bool) connection_aborted() );
		exit;
	}

	/** The last restore/migration report as JSON (no secrets: paths and counts only). */
	public function download_report(): void {
		RequestGuard::enforce( 'wpngm_download_report', Capabilities::RESTORE );
		$state = $this->c->get( 'migration_service' )->state();
		if ( ! $state || empty( $state['report'] ) ) {
			wp_die( esc_html__( 'There is no report yet.', 'wp-nextgen-migration' ), '', array( 'response' => 404 ) );
		}
		$doc = $this->c->get( 'redactor' )->redact(
			array(
				'generated_at'   => gmdate( 'c' ),
				'plugin_version' => WPNGM_VERSION,
				'site'           => home_url(),
				'operation'      => $state,
			)
		);
		Plugin::audit( 'report.download', 'success', 'job', (string) ( $state['job_id'] ?? '' ) );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wpngm-' . ( ( $state['mode'] ?? 'migrate' ) === 'restore' ? 'restore' : 'migration' ) . '-report-' . gmdate( 'Ymd-His' ) . '.json"' );
		echo wp_json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public function set_theme(): void {
		check_ajax_referer( 'wpngm_set_theme' );
		if ( ! Capabilities::current_user_can( Capabilities::LOGS ) ) {
			wp_send_json_error( null, 403 );
		}
		$theme = isset( $_POST['theme'] ) ? sanitize_key( wp_unslash( $_POST['theme'] ) ) : 'auto';
		if ( ! in_array( $theme, array( 'auto', 'light', 'dark' ), true ) ) {
			wp_send_json_error( null, 400 );
		}
		update_user_meta( get_current_user_id(), 'wpngm_theme', $theme );
		wp_send_json_success( array( 'theme' => $theme ) );
	}

	public function activation_warning(): void {
		$warning = get_site_transient( 'wpngm_activation_warning' );
		if ( $warning && Capabilities::current_user_can( Capabilities::MANAGE ) ) {
			printf(
				'<div class="notice notice-warning"><p><strong>WP NextGEN Migration:</strong> %s</p></div>',
				esc_html__( 'The encryption keyring could not be created, so encrypted backups are unavailable. Details: ', 'wp-nextgen-migration' ) . esc_html( (string) $warning )
			);
		}
	}
}
