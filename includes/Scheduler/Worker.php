<?php
/**
 * Worker triggers. No single mechanism is assumed to work on every host:
 *
 *  1. WP-Cron tick every minute (works everywhere WP-Cron runs).
 *  2. Non-blocking loopback request right after a job is queued (fast start).
 *  3. Real server cron hitting the REST endpoint with a secret key
 *     (reliable on hosts with DISABLE_WP_CRON or low traffic).
 *  4. WP-CLI (Phase 11).
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

use WPNextGenMigration\Core\Settings;
use WPNextGenMigration\Security\CredentialVault;
use WPNextGenMigration\Security\Keyring;

final class Worker {

	public const CRON_HOOK        = 'wpngm_worker_tick';
	public const MAINTENANCE_HOOK = 'wpngm_daily_maintenance';
	public const AJAX_ACTION      = 'wpngm_worker';
	public const CRON_SECRET      = 'worker.cron_secret';
	public const LAST_RUN_OPTION  = 'wpngm_worker_last_run';

	public function __construct(
		private JobRunner $runner,
		private Settings $settings,
		private Keyring $keyring,
		private CredentialVault $vault,
		private JobRepository $jobs
	) {
	}

	public function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'cron_schedules' ) );
		add_action( self::CRON_HOOK, array( $this, 'tick' ) );
		add_action( self::MAINTENANCE_HOOK, array( $this, 'enqueue_maintenance' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_loopback' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'handle_loopback' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	/** @param array<string, array<string, mixed>> $schedules */
	public static function cron_schedules( array $schedules ): array {
		$schedules['wpngm_every_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (WP NextGEN Migration)', 'wp-nextgen-migration' ),
		);
		$schedules['wpngm_every_15_minutes'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (WP NextGEN Migration)', 'wp-nextgen-migration' ),
		);
		return $schedules;
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'wpngm_every_minute', self::CRON_HOOK );
		}
		if ( ! wp_next_scheduled( self::MAINTENANCE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::MAINTENANCE_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::MAINTENANCE_HOOK );
	}

	/** WP-Cron callback (actions must not return values). */
	public function tick(): void {
		$this->run( 'wp-cron' );
	}

	/** Run the queue for one budget. */
	public function run( string $trigger = 'cron' ): int {
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		$budget = $this->settings->worker_budget();
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( (int) $budget + 30 ); // phpcs:ignore
		}
		/**
		 * Before each worker run, whatever triggered it (WP-Cron, server cron,
		 * loopback, CLI): due schedules enqueue their backups here, so scheduling
		 * never depends on WP-Cron alone.
		 *
		 * @param string $trigger
		 */
		do_action( 'wpngm_before_worker_run', $trigger );
		$steps = $this->runner->run( $budget );
		update_site_option(
			self::LAST_RUN_OPTION,
			array(
				'time'    => time(),
				'trigger' => is_string( $trigger ) && '' !== $trigger ? substr( $trigger, 0, 20 ) : 'cron',
				'steps'   => $steps,
			)
		);

		// Keep going via loopback if work remains and loopback is permitted.
		if ( $steps > 0 && $this->settings->get( 'loopback_enabled' ) && $this->has_runnable() ) {
			$this->kick();
		}
		return $steps;
	}

	public function enqueue_maintenance(): void {
		if ( ! $this->jobs->has_active( MaintenanceHandler::TYPE ) ) {
			$this->jobs->create( MaintenanceHandler::TYPE, array(), 0, 50, 2 );
		}
	}

	private function has_runnable(): bool {
		foreach ( $this->jobs->recent( 50 ) as $job ) {
			if ( ! $job->is_terminal() && $job->available_at <= time() ) {
				return true;
			}
		}
		return false;
	}

	/** Fire a non-blocking loopback request to start the worker immediately. */
	public function kick(): void {
		if ( ! $this->settings->get( 'loopback_enabled' ) ) {
			return;
		}
		$ts = (string) time();
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ),
				'body'      => array(
					'action' => self::AJAX_ACTION,
					'ts'     => $ts,
					'sig'    => $this->loopback_signature( $ts ),
				),
			)
		);
	}

	public function loopback_signature( string $ts ): string {
		return hash_hmac( 'sha256', 'loopback|' . $ts, $this->keyring->subkey( 'worker' ) );
	}

	public function handle_loopback(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- authenticated by HMAC signature instead (unauthenticated loopback).
		$ts  = isset( $_POST['ts'] ) ? preg_replace( '/\D/', '', (string) wp_unslash( $_POST['ts'] ) ) : '';
		$sig = isset( $_POST['sig'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_POST['sig'] ) ) : '';
		// phpcs:enable
		if ( '' === $ts || abs( time() - (int) $ts ) > 120 || ! hash_equals( $this->loopback_signature( $ts ), (string) $sig ) ) {
			wp_send_json_error( array( 'message' => 'Invalid worker signature.' ), 403 );
		}
		$steps = $this->run( 'loopback' );
		wp_send_json_success( array( 'steps' => $steps ) );
	}

	/** Secret for server cron, created on first use and stored encrypted. */
	public function cron_secret(): string {
		$secret = $this->vault->get( self::CRON_SECRET );
		if ( null === $secret ) {
			$secret = bin2hex( random_bytes( 24 ) );
			$this->vault->put( self::CRON_SECRET, $secret );
		}
		return $secret;
	}

	public function verify_cron_secret( string $candidate ): bool {
		$secret = $this->vault->get( self::CRON_SECRET );
		return null !== $secret && '' !== $candidate && hash_equals( $secret, $candidate );
	}

	public function regenerate_cron_secret(): string {
		$this->vault->delete( self::CRON_SECRET );
		return $this->cron_secret();
	}
}
