<?php
/**
 * Email notifications for failures and health problems.
 *
 * Each event kind is throttled (default 6 hours) so a broken schedule cannot
 * flood the inbox. Messages contain no secrets (passed through the Redactor)
 * and every send is logged with its result: whether wp_mail() accepted it,
 * not whether it was delivered (WordPress cannot know that).
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Security\Redactor;

final class Notifier {

	public const LOG_OPTION = 'wpngm_notify_log';
	public const THROTTLE   = 21600;

	public function __construct( private Settings $settings, private Redactor $redactor, private Logger $logger, private Clock $clock ) {
	}

	public function register(): void {
		add_action(
			'wpngm_backup_failed',
			function ( array $backup, string $status, string $error ): void {
				if ( 'cancelled' !== $status ) {
					$this->send(
						'backup_failed' . ( $backup['schedule_id'] ? '_' . $backup['schedule_id'] : '' ),
						__( 'A backup failed', 'wp-nextgen-migration' ),
						array(
							sprintf( /* translators: %s: label */ __( 'Backup: %s', 'wp-nextgen-migration' ), $backup['label'] ?: $backup['uuid'] ),
							sprintf( /* translators: %s: trigger */ __( 'Started by: %s', 'wp-nextgen-migration' ), $backup['trigger_source'] ),
							sprintf( /* translators: %s: error */ __( 'Reason: %s', 'wp-nextgen-migration' ), $error ),
						)
					);
				}
			},
			10,
			3
		);
		add_action(
			'wpngm_schedule_failed',
			function ( array $schedule, string $error ): void {
				$this->send( 'schedule_' . $schedule['id'], __( 'A scheduled backup could not start', 'wp-nextgen-migration' ), array( sprintf( /* translators: 1: schedule, 2: error */ __( 'Schedule "%1$s": %2$s', 'wp-nextgen-migration' ), $schedule['name'], $error ) ) );
			},
			10,
			2
		);
		add_action(
			'wpngm_verify_failed',
			function ( array $backup, string $error ): void {
				$this->send( 'verify_' . $backup['uuid'], __( 'A backup failed verification', 'wp-nextgen-migration' ), array( sprintf( /* translators: 1: label, 2: error */ __( 'Backup "%1$s" can no longer be trusted: %2$s', 'wp-nextgen-migration' ), $backup['label'] ?: $backup['uuid'], $error ) ) );
			},
			10,
			2
		);
		add_action(
			'wpngm_upload_failed',
			function ( array $copy, string $error ): void {
				$this->send( 'upload_' . $copy['destination_id'], __( 'Copying a backup to remote storage failed', 'wp-nextgen-migration' ), array( sprintf( /* translators: 1: backup id, 2: error */ __( 'Backup %1$s: %2$s', 'wp-nextgen-migration' ), $copy['backup_uuid'], $error ) ) );
			},
			10,
			2
		);
		add_action(
			'wpngm_backup_deleted',
			function ( array $backup ): void {
				// Unexpected deletions are an early sign of a compromised admin account.
				$this->send(
					'backup_deleted',
					__( 'A backup was deleted', 'wp-nextgen-migration' ),
					array(
						sprintf( /* translators: %s: label */ __( 'Backup: %s', 'wp-nextgen-migration' ), $backup['label'] ?: $backup['uuid'] ),
						sprintf( /* translators: %s: user */ __( 'Deleted by: %s', 'wp-nextgen-migration' ), function_exists( 'wp_get_current_user' ) && wp_get_current_user()->exists() ? wp_get_current_user()->user_login : __( 'automatic retention', 'wp-nextgen-migration' ) ),
					)
				);
			}
		);
		add_action(
			'wpngm_operation_rolled_back',
			function ( string $mode, string $error ): void {
				$this->send( 'operation_' . $mode, 'restore' === $mode ? __( 'A restore failed and was rolled back', 'wp-nextgen-migration' ) : __( 'A migration failed and was rolled back', 'wp-nextgen-migration' ), array( $error ) );
			},
			10,
			2
		);
	}

	/**
	 * @param list<string> $lines
	 * @return bool Whether an email was handed to wp_mail() and accepted.
	 */
	public function send( string $kind, string $subject, array $lines, bool $force = false ): bool {
		if ( ! $this->settings->get( 'notify_failures' ) && ! $force ) {
			return false;
		}
		$log = get_site_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		$now = $this->clock->now();
		if ( ! $force && isset( $log[ $kind ] ) && $now - (int) $log[ $kind ] < self::THROTTLE ) {
			$this->logger->debug( 'notify', sprintf( 'Notification "%s" throttled.', $kind ) );
			return false;
		}
		$to   = (string) $this->settings->get( 'notify_email' ) ?: (string) get_site_option( 'admin_email' );
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$body = implode(
			"\n",
			array_merge(
				array_map( fn( $l ) => (string) $this->redactor->redact( (string) $l ), $lines ),
				array( '', sprintf( /* translators: 1: site URL, 2: time */ __( 'Site: %1$s — %2$s UTC', 'wp-nextgen-migration' ), home_url(), gmdate( 'Y-m-d H:i', $now ) ), Admin_Url::backups() )
			)
		);
		$ok = (bool) wp_mail( $to, sprintf( '[%s] WP NextGEN Migration: %s', $site, $subject ), $body );
		$log[ $kind ] = $now;
		update_site_option( self::LOG_OPTION, array_slice( $log, -200, null, true ) );
		$this->logger->log( $ok ? 'info' : 'warning', 'notify', sprintf( 'Notification "%s" %s.', $subject, $ok ? 'handed to the mail system' : 'could NOT be sent (check the site\'s email configuration)' ) );
		return $ok;
	}
}

/** Admin links for messages (kept tiny to avoid a dependency on the admin layer). */
final class Admin_Url {
	public static function backups(): string {
		return ( is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) ) . '?page=wp-nextgen-migration-backups';
	}
}
