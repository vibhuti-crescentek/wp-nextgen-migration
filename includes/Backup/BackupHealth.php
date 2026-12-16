<?php
/**
 * Backup health from measured facts only: the newest verified backup, each
 * schedule's last success against its interval, consecutive failures, and
 * free disk space. No score is invented (the AI risk score is Phase 7).
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Core\Settings;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Scheduler\ScheduleCalculator;
use WPNextGenMigration\Scheduler\ScheduleService;
use WPNextGenMigration\Storage\StorageService;

final class BackupHealth {

	public function __construct( private ScheduleService $schedules, private Settings $settings, private Clock $clock, private ?StorageService $storage = null ) {
	}

	/**
	 * @return array{status: string, issues: list<array{level: string, message: string}>, newest_verified: ?string, schedules: list<array<string, mixed>>, offsite: ?array<string, mixed>}
	 */
	public function evaluate(): array {
		global $wpdb;
		$t      = Schema::table( 'backups' );
		$now    = $this->clock->now();
		$issues = array();
		$add    = static function ( string $level, string $message ) use ( &$issues ): void {
			$issues[] = compact( 'level', 'message' );
		};

		$newest = $wpdb->get_var( "SELECT created_at FROM {$t} WHERE status = 'completed' AND verified = 1 AND portable = 0 ORDER BY created_at DESC LIMIT 1" ); // phpcs:ignore WordPress.DB
		$max    = (int) $this->settings->get( 'health_max_age_hours' ) * 3600;
		if ( ! $newest ) {
			$add( 'fail', __( 'There is no verified backup of this site.', 'wp-nextgen-migration' ) );
		} elseif ( $now - (int) strtotime( $newest . ' UTC' ) > $max ) {
			$add( 'warn', sprintf( /* translators: %s: time ago */ __( 'The newest verified backup is %s old.', 'wp-nextgen-migration' ), human_time_diff( (int) strtotime( $newest . ' UTC' ), $now ) ) );
		}

		$sched = array();
		foreach ( $this->schedules->all() as $s ) {
			if ( ! $s['enabled'] ) {
				continue;
			}
			// phpcs:ignore WordPress.DB
			$last  = $wpdb->get_var( $wpdb->prepare( "SELECT completed_at FROM {$t} WHERE schedule_id = %d AND status = 'completed' AND verified = 1 ORDER BY completed_at DESC LIMIT 1", $s['id'] ) );
			$limit = 2 * ScheduleCalculator::interval( $s ) + 3600;
			$age   = $last ? $now - (int) strtotime( $last . ' UTC' ) : null;
			$state = 'pass';
			if ( (int) $s['failures'] >= 2 ) {
				$state = 'fail';
				$add( 'fail', sprintf( /* translators: 1: schedule, 2: count */ __( 'Schedule "%1$s" has failed %2$d times in a row.', 'wp-nextgen-migration' ), $s['name'], $s['failures'] ) );
			} elseif ( null !== $age && $age > $limit ) {
				$state = 'warn';
				$add( 'warn', sprintf( /* translators: %s: schedule */ __( 'Schedule "%s" is overdue: its last successful backup is older than twice its interval. Check that cron runs.', 'wp-nextgen-migration' ), $s['name'] ) );
			} elseif ( null === $age && $s['created_at'] && $now - (int) strtotime( $s['created_at'] . ' UTC' ) > $limit ) {
				$state = 'warn';
				$add( 'warn', sprintf( /* translators: %s: schedule */ __( 'Schedule "%s" has never completed a backup.', 'wp-nextgen-migration' ), $s['name'] ) );
			}
			$sched[] = array( 'id' => $s['id'], 'name' => $s['name'], 'status' => $state, 'last_success' => $last, 'next_run_at' => $s['next_run_at'], 'failures' => $s['failures'] );
		}

		$free  = @disk_free_space( Paths::storage_root() ); // phpcs:ignore
		$total = @disk_total_space( Paths::storage_root() ); // phpcs:ignore
		if ( false !== $free && false !== $total && $total > 0 && ( $free < 1073741824 || $free / $total < 0.1 ) ) {
			$add( 'warn', sprintf( /* translators: %s: size */ __( 'Low disk space for backups: %s free.', 'wp-nextgen-migration' ), size_format( (int) $free ) ) );
		}

		// 3-2-1: at least one copy of the newest restore point should live off this server.
		$offsite = null;
		if ( $this->storage ) {
			$uuid    = $wpdb->get_var( "SELECT uuid FROM {$t} WHERE status = 'completed' AND verified = 1 AND portable = 0 ORDER BY created_at DESC LIMIT 1" ); // phpcs:ignore WordPress.DB
			$offsite = $this->storage->offsite_status( $uuid ? (string) $uuid : null );
			if ( 0 === $offsite['destinations'] ) {
				$add( 'info', __( 'Backups are only stored on this server. Add a remote storage destination so a server failure or compromise cannot take the backups with it.', 'wp-nextgen-migration' ) );
			} elseif ( $uuid && ! $offsite['newest_offsite'] ) {
				$add( 'warn', __( 'The newest verified backup has no remote copy yet.', 'wp-nextgen-migration' ) );
			}
		}

		$levels = array_column( $issues, 'level' );
		return array(
			'status'          => in_array( 'fail', $levels, true ) ? 'fail' : ( in_array( 'warn', $levels, true ) ? 'warn' : 'pass' ),
			'issues'          => $issues,
			'newest_verified' => $newest ? (string) $newest : null,
			'schedules'       => $sched,
			'offsite'         => $offsite,
		);
	}
}
