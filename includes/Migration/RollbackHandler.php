<?php
/**
 * Job handler for "migration.rollback": puts the site back the way it was
 * before the last migration, after a failure (automatic) or on request (undo).
 *
 *   database  one atomic RENAME: migrated tables → wpngmundo_*, wpngmold_* → live;
 *             then the undo tables are dropped
 *   files     journal replayed: originals moved back, files the migration
 *             created removed (resumable by journal offset)
 *   cleanup   staging tables and the rollback folder removed
 *
 * Every step is idempotent, so an interrupted rollback simply continues.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Migration;

use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\DatabaseExporter;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\JobContext;
use WPNextGenMigration\Scheduler\JobHandler;
use WPNextGenMigration\Scheduler\LockManager;
use WPNextGenMigration\Scheduler\StepResult;

final class RollbackHandler implements JobHandler {

	public const TYPE = 'migration.rollback';

	public function __construct( private LockManager $locks, private Logger $logger ) {
	}

	public function type(): string {
		return self::TYPE;
	}

	public function step( Job $job, JobContext $ctx ): StepResult {
		$owner = 'job-' . $job->id;
		if ( ! $this->locks->refresh( BackupHandler::LOCK, $owner, BackupHandler::LOCK_TTL ) && ! $this->locks->acquire( BackupHandler::LOCK, $owner, BackupHandler::LOCK_TTL ) ) {
			return StepResult::fail( 'Waiting for another backup operation to finish.', true, $job->checkpoint );
		}
		$cp = $job->checkpoint;
		if ( ! isset( $cp['phase'] ) ) {
			// Snapshot the state now: the options table holding it is about to change.
			$state = MigrationState::get();
			if ( ! $state || ! in_array( $state['status'] ?? '', array( 'applied', 'rolling_back' ), true ) ) {
				$this->locks->release( BackupHandler::LOCK, $owner );
				return StepResult::fail( 'There is no migration to undo.' );
			}
			$state['status'] = 'rolling_back';
			MigrationState::put( $state );
			$cp = array(
				'phase'   => 'database',
				'state'   => $state,
				'offset'  => 0,
				'files'   => 0,
				'removed' => 0,
			);
		}
		$state = (array) $cp['state'];

		if ( 'database' === $cp['phase'] ) {
			if ( ! empty( $state['swapped'] ) ) {
				$this->restore_tables( (array) $state['renames'] );
			}
			foreach ( Db::tables_like( Db::UNDO ) as $t ) {
				Db::drop( $t );
			}
			wp_cache_flush();
			$state['status'] = 'rolling_back';
			MigrationState::put( $state ); // Into the restored options table.
			$cp['phase'] = 'files';
			return StepResult::continue( $cp, 30, 'Database restored. Restoring files.' );
		}

		if ( 'files' === $cp['phase'] ) {
			$journal = (string) $state['rollback_dir'] . '/journal.jsonl';
			// Undo in REVERSE order: e.g. a file the operation created and a later
			// chain member deleted must end up absent (move back, then remove).
			// Read backwards in blocks; checkpoint = byte offset of the last undone line.
			if ( is_file( $journal ) ) {
				if ( ! isset( $cp['pos'] ) ) {
					$cp['pos'] = (int) filesize( $journal );
				}
				$fh    = fopen( $journal, 'rb' ); // phpcs:ignore
				$end   = (int) $cp['pos'];
				$block = 65536;
				while ( $end > 0 ) {
					$start = max( 0, $end - $block );
					fseek( $fh, $start );
					$lines = explode( "\n", (string) fread( $fh, $end - $start ) ); // phpcs:ignore
					$head  = 0;
					if ( $start > 0 ) {
						// The first piece is the tail of a line that starts earlier: leave it for the next block.
						$partial = (string) array_shift( $lines );
						if ( ! $lines ) {
							$block *= 2; // A single line longer than the block: read more.
							continue;
						}
						$head = strlen( $partial ) + 1;
					}
					$offs = array();
					$o    = $start + $head;
					foreach ( $lines as $k => $l ) {
						$offs[ $k ] = $o;
						$o         += strlen( $l ) + 1;
					}
					for ( $i = count( $lines ) - 1; $i >= 0; $i-- ) {
						$j = json_decode( $lines[ $i ], true );
						if ( is_array( $j ) ) {
							$this->undo_file( $j, (string) $state['rollback_dir'], $cp );
						}
						$cp['pos'] = $offs[ $i ]; // Everything from here on is undone.
						if ( $ctx->should_yield() ) {
							fclose( $fh ); // phpcs:ignore
							return StepResult::continue( $cp, 60, sprintf( 'Restoring files (%d restored, %d removed).', $cp['files'], $cp['removed'] ) );
						}
					}
					// Next block ends right after the partial line (it gets re-read whole).
					$end = 0 === $start ? 0 : $start + $head - 1;
				}
				fclose( $fh ); // phpcs:ignore
			}
			$cp['phase'] = 'cleanup';
		}

		// cleanup
		foreach ( Db::tables_like( Db::STAGE ) as $t ) {
			Db::drop( $t );
		}
		BackupHandler::remove_dir( (string) $state['rollback_dir'] );
		$state['status']         = 'rolled_back';
		$state['rolled_back_at'] = time();
		$state['swapped']        = false;
		MigrationState::put( $state );
		$this->locks->release( BackupHandler::LOCK, $owner );
		$msg = sprintf( 'The site was restored to its state before the migration (%d files restored, %d created files removed).', $cp['files'], $cp['removed'] );
		Plugin::audit( 'migration.rollback', 'success', 'job', (string) ( $state['job_id'] ?? '' ), array( 'reason' => $job->payload['reason'] ?? 'undo', 'files' => $cp['files'], 'removed' => $cp['removed'] ) );
		$this->logger->info( 'migration', $msg, array( 'job_id' => $job->id ) );
		return StepResult::complete( $msg );
	}

	/** @param list<array{suffix: string, live: string, old: bool}> $renames */
	private function restore_tables( array $renames ): void {
		$parts = array();
		foreach ( $renames as $r ) {
			$live = (string) $r['live'];
			$old  = Db::OLD . $r['suffix'];
			$undo = Db::UNDO . $r['suffix'];
			if ( Db::table_exists( $undo ) && ! Db::table_exists( $old ) ) {
				continue; // Already rolled back (interrupted earlier).
			}
			if ( Db::table_exists( $live ) ) {
				$parts[] = DatabaseExporter::ident( $live ) . ' TO ' . DatabaseExporter::ident( $undo );
			}
			if ( $r['old'] && Db::table_exists( $old ) ) {
				$parts[] = DatabaseExporter::ident( $old ) . ' TO ' . DatabaseExporter::ident( $live );
			}
		}
		if ( $parts ) {
			Db::exec( 'RENAME TABLE ' . implode( ', ', $parts ) ); // Atomic.
		}
	}

	/** @param array<string, mixed> $j @param array<string, mixed> $cp */
	private function undo_file( array $j, string $rollback_dir, array &$cp ): void {
		$dest = (string) ( $j['d'] ?? '' );
		if ( '' === $dest ) {
			return;
		}
		if ( 'r' === ( $j['t'] ?? '' ) ) {
			$orig = (string) ( $j['o'] ?? '' );
			// Only originals this migration set aside, inside its own rollback folder.
			if ( str_starts_with( str_replace( '\\', '/', $orig ), str_replace( '\\', '/', $rollback_dir ) . '/orig/' ) && is_file( $orig ) ) {
				if ( @rename( $orig, $dest ) ) { // phpcs:ignore
					++$cp['files'];
				} else {
					$this->logger->error( 'migration', 'Could not restore ' . $dest, array() );
				}
			}
		} elseif ( 'c' === ( $j['t'] ?? '' ) && is_file( $dest ) && ! is_link( $dest ) ) {
			if ( @unlink( $dest ) ) { // phpcs:ignore
				++$cp['removed'];
			}
		}
		if ( is_file( $dest . '.wpngm-tmp' ) ) {
			@unlink( $dest . '.wpngm-tmp' ); // phpcs:ignore
		}
	}

	public function cleanup( Job $job, string $final_status ): void {
		$this->locks->release( BackupHandler::LOCK, 'job-' . $job->id );
		$this->logger->critical( 'migration', sprintf( 'Rollback job %d %s: %s. The undo data was kept; retry the undo from the Migration page.', $job->id, $final_status, (string) $job->error ), array( 'job_id' => $job->id ) );
		Plugin::audit( 'migration.rollback', 'failure', 'job', (string) $job->id, array( 'error' => $job->error ) );
	}
}
