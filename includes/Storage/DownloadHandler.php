<?php
/**
 * Job handler "storage.download": fetches a backup from a destination into
 * an import's private work directory, resumably. Only file names a backup
 * package may contain are accepted. The import then waits to be unlocked and
 * fully verified exactly like an uploaded package; nothing downloaded is
 * trusted before that.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\Manifest;
use WPNextGenMigration\Backup\VerificationException;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Import\ImportHandler;
use WPNextGenMigration\Import\ImportRepository;
use WPNextGenMigration\Import\ImportService;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\JobContext;
use WPNextGenMigration\Scheduler\JobHandler;
use WPNextGenMigration\Scheduler\StepResult;

final class DownloadHandler implements JobHandler {

	public const TYPE = 'storage.download';

	public function __construct(
		private StorageService $storage,
		private DestinationRepository $repo,
		private ImportRepository $imports,
		private Logger $logger
	) {
	}

	public function type(): string {
		return self::TYPE;
	}

	public function step( Job $job, JobContext $ctx ): StepResult {
		$import = $this->imports->find( (int) ( $job->payload['import_id'] ?? 0 ) );
		if ( ! $import ) {
			return StepResult::fail( 'The import no longer exists.' );
		}
		$dest = $this->repo->find( (int) ( $job->payload['destination_id'] ?? 0 ) );
		if ( ! $dest ) {
			return $this->fail_import( $import, 'The destination no longer exists.' );
		}
		$dir     = ImportService::work_dir( $import['uuid'] );
		$prefix  = (string) $job->payload['prefix'];
		$adapter = $this->storage->adapter( $dest );
		$cp      = $job->checkpoint + array( 'files' => null, 'idx' => 0, 'state' => null, 'done' => 0, 'total' => 0 );

		try {
			if ( null === $cp['files'] ) {
				$cp['files'] = array();
				foreach ( $adapter->list( $prefix ) as $it ) {
					$name = substr( (string) $it['path'], strlen( $prefix ) + 1 );
					if ( ! str_starts_with( (string) $it['path'], $prefix . '/' ) || ! preg_match( ImportHandler::PART_RE, $name ) ) {
						return $this->fail_import( $import, 'The remote folder contains an unexpected file (' . sanitize_file_name( $name ) . '); it was not downloaded.' );
					}
					$cp['files'][] = array( 'name' => $name, 'size' => (int) $it['size'] );
					$cp['total']  += (int) $it['size'];
				}
				if ( ! in_array( Manifest::FILE, array_column( $cp['files'], 'name' ), true ) || count( $cp['files'] ) < 2 ) {
					return $this->fail_import( $import, 'The remote copy is incomplete (no manifest or no data). It may still be uploading or an upload failed.' );
				}
				$free = @disk_free_space( Paths::dir( 'backups' ) ); // phpcs:ignore
				if ( false !== $free && $free < $cp['total'] + ImportService::RESERVE ) {
					return $this->fail_import( $import, sprintf( 'Not enough disk space: %s needed, %s free.', size_format( $cp['total'] + ImportService::RESERVE ), size_format( (int) $free ) ) );
				}
				BackupHandler::remove_dir( $dir );
				if ( ! wp_mkdir_p( $dir ) ) {
					return $this->fail_import( $import, 'Unable to create the import directory.' );
				}
				Paths::protect( $dir );
				$this->imports->update( (int) $import['id'], array( 'size_bytes' => $cp['total'] ) );
			}

			while ( $cp['idx'] < count( $cp['files'] ) ) {
				$f = $cp['files'][ $cp['idx'] ];
				if ( null === $cp['state'] ) {
					$cp['state'] = $adapter->download_start( $prefix . '/' . $f['name'], $dir . '/' . $f['name'] );
				}
				while ( empty( $cp['state']['done'] ) ) {
					$before      = (int) $cp['state']['offset'];
					$cp['state'] = $adapter->download_step( $cp['state'] );
					$cp['done'] += (int) $cp['state']['offset'] - $before;
					if ( $ctx->should_yield() ) {
						$this->imports->update( (int) $import['id'], array( 'received_bytes' => (int) $cp['done'] ) );
						return StepResult::continue( $cp, 100 * $cp['done'] / max( 1, $cp['total'] ), sprintf( 'Downloading %s (%s of %s).', $f['name'], size_format( (int) $cp['done'] ), size_format( (int) $cp['total'] ) ) );
					}
				}
				clearstatcache( true, $dir . '/' . $f['name'] );
				if ( (int) filesize( $dir . '/' . $f['name'] ) !== $f['size'] ) {
					$cp['done'] -= (int) $cp['state']['offset'];
					$cp['state'] = null;
					return StepResult::fail( 'Downloaded ' . $f['name'] . ' has the wrong size; retrying.', true, $cp );
				}
				$cp['state'] = null;
				++$cp['idx'];
			}
		} catch ( RemoteException $e ) {
			if ( ! $e->transient ) {
				return $this->fail_import( $import, $e->getMessage() );
			}
			return StepResult::fail( $e->getMessage(), true, $cp );
		}

		try {
			$peek = Manifest::peek( $dir );
		} catch ( VerificationException $e ) {
			return $this->fail_import( $import, $e->getMessage() );
		}
		if ( ! str_ends_with( $prefix, '/' . $peek['uuid'] ) ) {
			return $this->fail_import( $import, 'The remote folder does not match its manifest.' );
		}
		$this->imports->update(
			(int) $import['id'],
			array(
				'status'         => ImportRepository::LOCKED,
				'backup_uuid'    => $peek['uuid'],
				'portable'       => $peek['kdf'] ? 1 : 0,
				'received_bytes' => (int) $cp['total'],
			)
		);
		$msg = sprintf( 'Downloaded from "%s" (%s). %s', $dest['name'], size_format( (int) $cp['total'] ), $peek['kdf'] ? 'Enter its passphrase to unlock it.' : 'Unlock it to verify it.' );
		$this->logger->info( 'storage', $msg, array( 'job_id' => $job->id ) );
		return StepResult::complete( $msg, $cp );
	}

	/** @param array<string, mixed> $import */
	private function fail_import( array $import, string $message ): StepResult {
		$this->imports->update( (int) $import['id'], array( 'status' => ImportRepository::FAILED, 'error' => $message ) );
		ImportService::remove_files( $import );
		Plugin::audit( 'storage.download', 'failure', 'import', $import['uuid'], array( 'error' => $message ) );
		return StepResult::fail( $message );
	}

	public function cleanup( Job $job, string $final_status ): void {
		$import = $this->imports->find( (int) ( $job->payload['import_id'] ?? 0 ) );
		if ( ! $import || ImportRepository::FAILED === $import['status'] ) {
			return;
		}
		$this->imports->update( (int) $import['id'], array( 'status' => ImportRepository::FAILED, 'error' => Job::CANCELLED === $final_status ? 'Cancelled.' : ( $job->error ?: 'The download failed.' ) ) );
		ImportService::remove_files( $import );
	}
}
