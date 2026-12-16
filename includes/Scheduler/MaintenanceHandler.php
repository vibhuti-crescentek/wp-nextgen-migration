<?php
/**
 * Daily housekeeping job: purge old operational logs, remove stale temporary
 * files, drop expired locks. Never touches backups, quarantine or the audit log.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Core\Settings;
use WPNextGenMigration\Logger\WpdbLogWriter;

final class MaintenanceHandler implements JobHandler {

	public const TYPE        = 'maintenance.cleanup';
	public const TMP_MAX_AGE = DAY_IN_SECONDS;

	public function __construct( private Settings $settings, private WpdbLockManager $locks ) {
	}

	public function type(): string {
		return self::TYPE;
	}

	public function step( Job $job, JobContext $context ): StepResult {
		$cp    = $job->checkpoint + array(
			'phase'        => 'logs',
			'logs_deleted' => 0,
			'tmp_deleted'  => 0,
		);

		if ( 'logs' === $cp['phase'] ) {
			do {
				$n                   = WpdbLogWriter::purge_older_than( (int) $this->settings->get( 'log_retention_days' ) );
				$cp['logs_deleted'] += $n;
				if ( $context->should_yield() ) {
					return StepResult::continue( $cp, 30.0, 'Purging old log entries.' );
				}
			} while ( $n > 0 );
			$cp['phase'] = 'tmp';
		}

		if ( 'tmp' === $cp['phase'] ) {
			$cp['tmp_deleted'] += $this->clean_tmp( $context );
			if ( $context->should_yield() ) {
				return StepResult::continue( $cp, 70.0, 'Removing stale temporary files.' );
			}
			$cp['phase'] = 'locks';
		}

		$this->locks->purge_expired();
		/**
		 * Daily housekeeping hook: retention for every schedule, health
		 * notifications, registry cleanup.
		 */
		do_action( 'wpngm_daily_maintenance' );
		$msg = sprintf( 'Maintenance complete: %d log entries and %d temporary files removed.', $cp['logs_deleted'], $cp['tmp_deleted'] );
		$context->logger()->info( 'maintenance', $msg, array( 'job_id' => $job->id ) );
		return StepResult::complete( $msg, $cp );
	}

	/** Delete files older than TMP_MAX_AGE in the tmp directory (no symlink following). */
	private function clean_tmp( JobContext $context ): int {
		$dir = Paths::dir( 'tmp' );
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$deleted = 0;
		$cutoff  = time() - self::TMP_MAX_AGE;
		$keep    = array( '.htaccess', 'web.config', 'index.php' );
		$it      = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $file ) {
			/** @var \SplFileInfo $file */
			if ( $file->isLink() ) {
				@unlink( $file->getPathname() ); // phpcs:ignore -- remove the link itself, never its target.
				continue;
			}
			if ( $file->getPath() === $dir && in_array( $file->getFilename(), $keep, true ) ) {
				continue;
			}
			if ( $file->isDir() ) {
				@rmdir( $file->getPathname() ); // phpcs:ignore -- only succeeds when empty.
			} elseif ( $file->getMTime() < $cutoff && @unlink( $file->getPathname() ) ) { // phpcs:ignore
				++$deleted;
			}
			if ( $context->should_yield() ) {
				break;
			}
		}
		return $deleted;
	}

	public function cleanup( Job $job, string $final_status ): void {
		// Nothing to roll back.
	}
}
