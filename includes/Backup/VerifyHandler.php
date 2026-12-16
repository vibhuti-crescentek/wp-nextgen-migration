<?php
/**
 * Job handler for "backup.verify": re-checks an existing backup end to end
 * (signature, checksums, every segment decoded, every file hash).
 *
 * A failed check marks the backup unverified with the reason. It never
 * deletes or modifies the archive: it may be evidence, or partially usable.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\JobContext;
use WPNextGenMigration\Scheduler\JobHandler;
use WPNextGenMigration\Scheduler\LockManager;
use WPNextGenMigration\Scheduler\StepResult;

final class VerifyHandler implements JobHandler {

	public const TYPE = 'backup.verify';

	public function __construct(
		private BackupRepository $backups,
		private LockManager $locks,
		private KeyResolver $keys,
		private Logger $logger,
		private Clock $clock
	) {
	}

	public function type(): string {
		return self::TYPE;
	}

	public function step( Job $job, JobContext $ctx ): StepResult {
		$backup = $this->backups->find( (int) ( $job->payload['backup_id'] ?? 0 ) );
		if ( ! $backup || BackupRepository::COMPLETED !== $backup['status'] ) {
			return StepResult::fail( 'The backup does not exist or is not a completed backup.' );
		}
		$owner = 'job-' . $job->id;
		if ( ! $this->locks->refresh( BackupHandler::LOCK, $owner, BackupHandler::LOCK_TTL ) && ! $this->locks->acquire( BackupHandler::LOCK, $owner, BackupHandler::LOCK_TTL ) ) {
			return StepResult::fail( 'Another backup operation is running. Try again when it finishes.', true, $job->checkpoint );
		}

		$state    = $job->checkpoint['verify'] ?? BackupVerifier::initial_state();
		$verifier = new BackupVerifier( BackupHandler::backup_dir( $backup['uuid'] ), $this->keys->keyring_for( $backup ), $this->keys->signer_for( $backup ) );
		try {
			$state = $verifier->step( $state, static fn(): bool => $ctx->should_yield() );
		} catch ( VerificationException $e ) {
			$this->backups->update(
				(int) $backup['id'],
				array(
					'verified' => 0,
					'error'    => 'Verification failed: ' . $e->getMessage(),
				)
			);
			$this->locks->release( BackupHandler::LOCK, $owner );
			Plugin::audit( 'backup.verify', 'failure', 'backup', $backup['uuid'], array( 'error' => $e->getMessage() ) );
			/** A completed backup failed re-verification. */
			do_action( 'wpngm_verify_failed', $backup, $e->getMessage() );
			$this->logger->error( 'backup', sprintf( 'Backup %s FAILED verification: %s', $backup['uuid'], $e->getMessage() ), array( 'job_id' => $job->id ) );
			return StepResult::fail( 'Verification failed: ' . $e->getMessage() );
		}

		if ( ! $state['done'] ) {
			return StepResult::continue( array( 'verify' => $state ), self::progress( $state ), 'Verifying backup integrity.' );
		}

		$this->backups->update(
			(int) $backup['id'],
			array(
				'verified'    => 1,
				'verified_at' => $this->clock->mysql(),
				'error'       => null,
			)
		);
		$this->locks->release( BackupHandler::LOCK, $owner ); // cleanup() only runs for failed/cancelled jobs.
		$c       = $state['checked'];
		$message = sprintf( 'Backup verified: signature valid, %d files and %d SQL statements checked.', $c['files'], $c['statements'] );
		Plugin::audit( 'backup.verify', 'success', 'backup', $backup['uuid'], $c );
		$this->logger->info( 'backup', $message, array( 'job_id' => $job->id ) );
		return StepResult::complete( $message );
	}

	/** @param array<string, mixed> $state */
	private static function progress( array $state ): float {
		$order = array( 'manifest' => 0, 'hash' => 10, 'database' => 40, 'files' => 60, 'trailers' => 95 );
		return (float) ( $order[ $state['stage'] ] ?? 0 );
	}

	public function cleanup( Job $job, string $final_status ): void {
		$this->locks->release( BackupHandler::LOCK, 'job-' . $job->id );
	}
}
