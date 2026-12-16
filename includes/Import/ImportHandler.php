<?php
/**
 * Job handler for "import.process".
 *
 * stage "extract": stream the uploaded .tar into a private directory in
 *   bounded memory, resumably. Only the files a backup package may contain
 *   are accepted (manifest.json and known part names, all under one
 *   wpmai-backup-<uuid>/ folder); anything else fails the import.
 * stage "verify": after unlock, run the full BackupVerifier with the
 *   package's key; only then is the package moved into place and registered
 *   as a completed, verified backup.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Import;

use WPNextGenMigration\Archive\ArchiveException;
use WPNextGenMigration\Archive\TarReader;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\BackupVerifier;
use WPNextGenMigration\Backup\KeyResolver;
use WPNextGenMigration\Backup\Manifest;
use WPNextGenMigration\Backup\VerificationException;
use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\JobContext;
use WPNextGenMigration\Scheduler\JobHandler;
use WPNextGenMigration\Scheduler\StepResult;

final class ImportHandler implements JobHandler {

	public const TYPE       = 'import.process';
	private const READ_SIZE = 1048576;
	public const PART_RE    = '/^(?:manifest\.json|(?:database\.sql|files\.tar|files\.index\.jsonl|files\.deleted\.jsonl)\.gz(?:\.enc)?)$/';

	public function __construct(
		private ImportRepository $imports,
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
		$import = $this->imports->find( (int) ( $job->payload['import_id'] ?? 0 ) );
		if ( ! $import ) {
			return StepResult::fail( 'The import no longer exists.' );
		}
		return 'verify' === ( $job->payload['stage'] ?? '' )
			? $this->verify( $job, $import, $ctx )
			: $this->extract( $job, $import, $ctx );
	}

	private function extract( Job $job, array $import, JobContext $ctx ): StepResult {
		$dir  = ImportService::work_dir( $import['uuid'] );
		$tar  = (string) $job->payload['path'];
		$cp   = $job->checkpoint + array(
			'offset' => 0,
			'reader' => null,
			'cur'    => null,
			'files'  => array(),
			'prefix' => null,
			'bytes'  => 0,
		);
		if ( 0 === $cp['offset'] && ! $cp['files'] ) {
			BackupHandler::remove_dir( $dir );
			if ( ! wp_mkdir_p( $dir ) ) {
				return StepResult::fail( 'Unable to create the import directory.' );
			}
			Paths::protect( $dir );
		}
		$size = (int) @filesize( $tar ); // phpcs:ignore
		if ( $size !== (int) $import['size_bytes'] ) {
			return StepResult::fail( 'The uploaded package changed or disappeared during import.' );
		}

		$out = null;
		if ( $cp['cur'] ) {
			// Resume an entry: drop bytes written after the last checkpoint.
			$out = fopen( $dir . '/' . $cp['cur']['name'], 'c+b' ); // phpcs:ignore
			if ( ! $out || ! ftruncate( $out, (int) $cp['cur']['written'] ) || 0 !== fseek( $out, (int) $cp['cur']['written'] ) ) {
				return StepResult::fail( 'Unable to resume extraction.' );
			}
		}

		$reader           = new TarReader( $cp['reader'] );
		$reader->on_start = function ( array $e ) use ( &$cp, &$out, $dir ): void {
			if ( ! preg_match( '#^(wpmai-backup-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/([^/]+)$#', $e['name'], $m ) || ! preg_match( self::PART_RE, $m[2] ) ) {
				throw new ArchiveException( 'The package contains an unexpected file; it is not a WP NextGEN Migration backup package.' );
			}
			if ( null !== $cp['prefix'] && $cp['prefix'] !== $m[1] ) {
				throw new ArchiveException( 'The package mixes files from different backups.' );
			}
			if ( isset( $cp['files'][ $m[2] ] ) ) {
				throw new ArchiveException( 'The package contains a duplicate file.' );
			}
			$cp['prefix'] = $m[1];
			$out          = fopen( $dir . '/' . $m[2], 'wb' ); // phpcs:ignore -- may restart after a crash
			if ( ! $out ) {
				throw new ArchiveException( 'Unable to write an extracted file.' );
			}
			$cp['cur'] = array( 'name' => $m[2], 'written' => 0 );
		};
		$reader->on_data  = function ( array $e, string $chunk ) use ( &$cp, &$out ): void {
			if ( false === fwrite( $out, $chunk ) ) { // phpcs:ignore
				throw new ArchiveException( 'Writing an extracted file failed (disk full?).' );
			}
			$cp['cur']['written'] += strlen( $chunk );
		};
		$reader->on_end   = function ( array $e ) use ( &$cp, &$out ): void {
			if ( $out ) {
				fflush( $out );
				fclose( $out ); // phpcs:ignore
				$out = null;
			}
			$cp['files'][ $cp['cur']['name'] ] = $e['size'];
			$cp['bytes']                     += $e['size'];
			$cp['cur']                        = null;
		};

		$fh = fopen( $tar, 'rb' ); // phpcs:ignore
		try {
			if ( ! $fh || 0 !== fseek( $fh, (int) $cp['offset'] ) ) {
				throw new ArchiveException( 'Unable to read the uploaded package.' );
			}
			while ( ! $reader->finished() && $cp['offset'] < $size ) {
				$chunk = (string) fread( $fh, self::READ_SIZE ); // phpcs:ignore
				if ( '' === $chunk ) {
					break;
				}
				$reader->feed( $chunk );
				$cp['offset'] += strlen( $chunk );
				if ( $ctx->should_yield() ) {
					break;
				}
			}
		} catch ( ArchiveException $e ) {
			return $this->fail_import( $import, $e->getMessage() );
		} finally {
			if ( $fh ) {
				fclose( $fh ); // phpcs:ignore
			}
			if ( $out ) {
				fflush( $out );
				fclose( $out ); // phpcs:ignore
			}
		}
		$cp['reader'] = $reader->state();

		if ( ! $reader->finished() ) {
			if ( $cp['offset'] >= $size ) {
				return $this->fail_import( $import, 'The package is truncated (incomplete upload or copy).' );
			}
			return StepResult::continue( $cp, 90 * $cp['offset'] / max( 1, $size ), sprintf( 'Extracting package (%s of %s).', size_format( (int) $cp['offset'] ), size_format( $size ) ) );
		}
		if ( ! isset( $cp['files']['manifest.json'] ) || count( $cp['files'] ) < 2 ) {
			return $this->fail_import( $import, 'The package has no manifest or no data.' );
		}
		try {
			$peek = Manifest::peek( $dir );
		} catch ( VerificationException $e ) {
			return $this->fail_import( $import, $e->getMessage() );
		}
		if ( 'wpmai-backup-' . $peek['uuid'] !== $cp['prefix'] ) {
			return $this->fail_import( $import, 'The package folder does not match its manifest.' );
		}
		if ( 'upload' === $import['source'] ) {
			@unlink( $tar ); // phpcs:ignore -- extracted copy is kept; free the space.
		}
		$this->imports->update(
			(int) $import['id'],
			array(
				'status'      => ImportRepository::LOCKED,
				'backup_uuid' => $peek['uuid'],
				'portable'    => $peek['kdf'] ? 1 : 0,
			)
		);
		$msg = $peek['kdf'] ? 'Package extracted. Enter its passphrase to unlock it.' : 'Package extracted. Unlock it to verify it.';
		$this->logger->info( 'import', $msg, array( 'job_id' => $job->id ) );
		return StepResult::complete( $msg, $cp );
	}

	private function verify( Job $job, array $import, JobContext $ctx ): StepResult {
		$backup = $this->backups->find( (int) $job->payload['backup_id'] );
		if ( ! $backup ) {
			return $this->fail_import( $import, 'The imported backup record no longer exists.' );
		}
		$dir   = ImportService::work_dir( $import['uuid'] );
		$state = $job->checkpoint['verify'] ?? BackupVerifier::initial_state();
		try {
			$state = ( new BackupVerifier( $dir, $this->keys->keyring_for( $backup ), $this->keys->signer_for( $backup ) ) )->step( $state, static fn(): bool => $ctx->should_yield() );
		} catch ( VerificationException $e ) {
			$this->backups->delete( (int) $backup['id'] );
			return $this->fail_import( $import, 'The package failed verification: ' . $e->getMessage() );
		}
		if ( ! $state['done'] ) {
			return StepResult::continue( array( 'verify' => $state ), 50, 'Verifying the imported package.' );
		}

		$target = BackupHandler::backup_dir( $backup['uuid'] );
		if ( file_exists( $target ) || ! @rename( $dir, $target ) ) { // phpcs:ignore
			$this->backups->delete( (int) $backup['id'] );
			return $this->fail_import( $import, 'Unable to move the verified package into backup storage.' );
		}
		$now = $this->clock->mysql();
		$this->backups->update(
			(int) $backup['id'],
			array(
				'status'       => BackupRepository::COMPLETED,
				'verified'     => 1,
				'verified_at'  => $now,
				'completed_at' => $now,
			)
		);
		$this->imports->update( (int) $import['id'], array( 'status' => ImportRepository::READY, 'error' => null ) );
		$c   = $state['checked'];
		$msg = sprintf( 'Package imported and verified: %d files and %d SQL statements checked. It can now be used for migration.', $c['files'], $c['statements'] );
		Plugin::audit( 'import.verify', 'success', 'backup', $backup['uuid'], $c );
		$this->logger->info( 'import', $msg, array( 'job_id' => $job->id ) );
		return StepResult::complete( $msg );
	}

	private function fail_import( array $import, string $message ): StepResult {
		$this->imports->update(
			(int) $import['id'],
			array(
				'status' => ImportRepository::FAILED,
				'error'  => $message,
			)
		);
		ImportService::remove_files( $import );
		Plugin::audit( 'import.process', 'failure', 'import', $import['uuid'], array( 'error' => $message ) );
		return StepResult::fail( $message );
	}

	public function cleanup( Job $job, string $final_status ): void {
		$import = $this->imports->find( (int) ( $job->payload['import_id'] ?? 0 ) );
		if ( ! $import || ImportRepository::FAILED === $import['status'] ) {
			return;
		}
		if ( 'verify' === ( $job->payload['stage'] ?? '' ) && ! empty( $job->payload['backup_id'] ) ) {
			$b = $this->backups->find( (int) $job->payload['backup_id'] );
			if ( $b && BackupRepository::COMPLETED !== $b['status'] ) {
				$this->backups->delete( (int) $b['id'] );
			}
		}
		$this->imports->update(
			(int) $import['id'],
			array(
				'status' => ImportRepository::FAILED,
				'error'  => Job::CANCELLED === $final_status ? 'Cancelled.' : ( $job->error ?: 'The import failed.' ),
			)
		);
		ImportService::remove_files( $import );
	}
}
