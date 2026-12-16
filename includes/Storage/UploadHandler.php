<?php
/**
 * Job handler "storage.upload": copies one completed backup to one
 * destination, file by file, chunk by chunk. The adapter's resumable state
 * is checkpointed after every chunk, so a crash or timeout resumes where it
 * stopped. Parts go first and the manifest last; each file's remote size is
 * checked before moving on.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\BackupService;
use WPNextGenMigration\Backup\KeyResolver;
use WPNextGenMigration\Backup\Manifest;
use WPNextGenMigration\Backup\VerificationException;
use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\JobContext;
use WPNextGenMigration\Scheduler\JobHandler;
use WPNextGenMigration\Scheduler\StepResult;

final class UploadHandler implements JobHandler {

	public const TYPE = 'storage.upload';

	public function __construct(
		private StorageService $storage,
		private DestinationRepository $repo,
		private BackupRepository $backups,
		private KeyResolver $keys,
		private Logger $logger,
		private Clock $clock
	) {
	}

	public function type(): string {
		return self::TYPE;
	}

	public function step( Job $job, JobContext $ctx ): StepResult {
		$copy = $this->repo->copy_by_id( (int) ( $job->payload['copy_id'] ?? 0 ) );
		if ( ! $copy ) {
			return StepResult::fail( 'The copy record no longer exists (destination removed?).' );
		}
		$dest = $this->repo->find( (int) $copy['destination_id'] );
		if ( ! $dest ) {
			return StepResult::fail( 'The destination no longer exists.' );
		}
		$cp = $job->checkpoint + array( 'files' => null, 'idx' => 0, 'state' => null, 'done' => 0, 'total' => 0 );

		if ( null === $cp['files'] ) {
			try {
				$row = $this->backups->find_by_uuid( (string) $copy['backup_uuid'] );
				if ( ! $row ) {
					return StepResult::fail( 'The local backup was deleted before it could be copied.' );
				}
				$all = BackupService::package_files( $row, $this->keys ); // Re-checks the manifest signature.
			} catch ( BackupException | VerificationException $e ) {
				return StepResult::fail( 'The backup cannot be copied: ' . $e->getMessage() );
			}
			$manifest = $all[ Manifest::FILE ];
			unset( $all[ Manifest::FILE ] );
			$all[ Manifest::FILE ] = $manifest; // Manifest last: its presence marks a complete remote copy.
			$cp['files']           = array();
			foreach ( $all as $name => $path ) {
				$size          = (int) filesize( $path );
				$cp['files'][] = array( 'name' => $name, 'path' => $path, 'size' => $size );
				$cp['total']  += $size;
			}
			$this->repo->update_copy( (int) $copy['id'], array( 'status' => DestinationRepository::COPY_UPLOADING, 'error' => null ) );
		}

		$adapter = $this->storage->adapter( $dest );
		$prefix  = (string) $copy['remote_path'];
		try {
			while ( $cp['idx'] < count( $cp['files'] ) ) {
				$f = $cp['files'][ $cp['idx'] ];
				clearstatcache( true, $f['path'] );
				if ( ! is_file( $f['path'] ) || (int) filesize( $f['path'] ) !== $f['size'] ) {
					return StepResult::fail( 'The local backup changed or was deleted during the upload.' );
				}
				$remote = $prefix . '/' . $f['name'];
				if ( null === $cp['state'] ) {
					$cp['state'] = $adapter->upload_start( $f['path'], $remote );
				}
				while ( empty( $cp['state']['done'] ) ) {
					$before      = (int) $cp['state']['offset'];
					$cp['state'] = $adapter->upload_step( $cp['state'] );
					$cp['done'] += (int) $cp['state']['offset'] - $before;
					if ( $ctx->should_yield() ) {
						return $this->progress( $cp, $f['name'] );
					}
				}
				$got = $adapter->size( $remote );
				if ( $got !== $f['size'] ) {
					$cp['state'] = null; // Start this file again.
					$cp['done'] -= $f['size'];
					return StepResult::fail( sprintf( 'The uploaded %s has the wrong size at the destination (%s instead of %d bytes).', $f['name'], var_export( $got, true ), $f['size'] ), true, $cp );
				}
				$cp['state'] = null;
				++$cp['idx'];
				if ( $ctx->should_yield() && $cp['idx'] < count( $cp['files'] ) ) {
					return $this->progress( $cp, $f['name'] );
				}
			}
		} catch ( RemoteException $e ) {
			// Transient errors retry from the checkpoint; permanent ones (auth, quota) fail now.
			return StepResult::fail( $e->getMessage(), $e->transient, $cp );
		}

		$lock_days = 's3' === $dest['type'] && ! empty( $dest['config']['lock_mode'] ) ? (int) ( $dest['config']['lock_days'] ?? 0 ) : 0;
		$this->repo->update_copy(
			(int) $copy['id'],
			array(
				'status'       => DestinationRepository::COPY_UPLOADED,
				'bytes'        => (int) $cp['total'],
				'uploaded_at'  => $this->clock->mysql(),
				'locked_until' => $lock_days ? gmdate( 'Y-m-d H:i:s', $this->clock->now() + $lock_days * DAY_IN_SECONDS ) : null,
				'error'        => null,
			)
		);
		Plugin::audit( 'storage.upload', 'success', 'backup', (string) $copy['backup_uuid'], array( 'destination' => (int) $dest['id'], 'bytes' => $cp['total'] ) );
		$msg = sprintf( 'Backup copied to "%s" (%s, %d files).', $dest['name'], size_format( (int) $cp['total'] ), count( $cp['files'] ) );
		$this->logger->info( 'storage', $msg, array( 'job_id' => $job->id ) );
		$this->storage->apply_remote_retention( (int) $dest['id'] );
		return StepResult::complete( $msg );
	}

	/** @param array<string, mixed> $cp */
	private function progress( array $cp, string $name ): StepResult {
		return StepResult::continue( $cp, 100 * $cp['done'] / max( 1, $cp['total'] ), sprintf( 'Uploading %s (%s of %s).', $name, size_format( (int) $cp['done'] ), size_format( (int) $cp['total'] ) ) );
	}

	public function cleanup( Job $job, string $final_status ): void {
		$copy = $this->repo->copy_by_id( (int) ( $job->payload['copy_id'] ?? 0 ) );
		if ( ! $copy ) {
			return;
		}
		$dest = $this->repo->find( (int) $copy['destination_id'] );
		if ( $dest && ! empty( $job->checkpoint['state'] ) ) {
			try {
				$this->storage->adapter( $dest )->upload_abort( (array) $job->checkpoint['state'] );
			} catch ( \Throwable $e ) {
				unset( $e ); // Best effort: abandoned multipart uploads are also expired by bucket lifecycle rules.
			}
		}
		$error = Job::CANCELLED === $final_status ? 'Cancelled.' : ( $job->error ?: 'The upload failed.' );
		$this->repo->update_copy( (int) $copy['id'], array( 'status' => DestinationRepository::COPY_FAILED, 'error' => $error ) );
		Plugin::audit( 'storage.upload', 'failure', 'backup', (string) $copy['backup_uuid'], array( 'destination' => (int) $copy['destination_id'], 'error' => $error ) );
		/**
		 * Fires when copying a backup to remote storage failed for good.
		 *
		 * @param array  $copy
		 * @param string $error
		 */
		do_action( 'wpngm_upload_failed', $copy, $error );
	}
}
