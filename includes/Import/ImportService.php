<?php
/**
 * Importing backup packages (.tar files produced by "Download").
 *
 * Sources:
 *  - browser upload in resumable chunks (each chunk SHA-256 checked, written
 *    at an explicit offset under a lock, so retries and parallel tabs are safe);
 *  - a .tar placed in wp-content/wpngm-storage/imports/ over (S)FTP, for
 *    packages too large for the browser.
 *
 * After extraction the package is "locked" until it is authenticated: with
 * the migration passphrase (portable packages) or with this site's key (its
 * own backups). Only then is it fully verified and registered as a backup.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Import;

use WPNextGenMigration\Archive\ArchiveException;
use WPNextGenMigration\Archive\TarReader;
use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\KeyResolver;
use WPNextGenMigration\Backup\Manifest;
use WPNextGenMigration\Backup\VerificationException;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\JobRepository;
use WPNextGenMigration\Scheduler\LockManager;
use WPNextGenMigration\Scheduler\Worker;
use WPNextGenMigration\Security\CryptoException;
use WPNextGenMigration\Security\ManifestSigner;
use WPNextGenMigration\Security\PassphraseKdf;
use WPNextGenMigration\Security\ValidationException;

final class ImportService {

	public const MAX_CHUNK = 16777216;
	public const RESERVE   = 104857600;

	public function __construct(
		private ImportRepository $imports,
		private BackupRepository $backups,
		private JobRepository $jobs,
		private LockManager $locks,
		private KeyResolver $keys,
		private Logger $logger,
		private ?Worker $worker = null
	) {
	}

	public static function work_dir( string $import_uuid ): string {
		if ( ! preg_match( '/^[0-9a-f\-]{36}$/', $import_uuid ) ) {
			throw new \InvalidArgumentException( 'Invalid import id.' );
		}
		return Paths::dir( 'backups' ) . '/import-' . $import_uuid;
	}

	/** @throws BackupException */
	public function get( string $uuid ): array {
		$row = preg_match( '/^[0-9a-f\-]{36}$/', $uuid ) ? $this->imports->find_by_uuid( $uuid ) : null;
		if ( ! $row ) {
			throw new BackupException( __( 'Import not found.', 'wp-nextgen-migration' ), 404 );
		}
		return $row;
	}

	/**
	 * Start a chunked upload.
	 *
	 * @throws ValidationException|BackupException
	 */
	public function start_upload( string $filename, int $size, int $user_id ): array {
		$filename = sanitize_file_name( $filename );
		if ( ! preg_match( '/\.tar$/i', $filename ) ) {
			throw new ValidationException( array( 'filename' => __( 'Upload the .tar file produced by "Download" on the source site.', 'wp-nextgen-migration' ) ) );
		}
		if ( $size < 2048 || $size > PHP_INT_MAX / 4 ) {
			throw new ValidationException( array( 'size' => __( 'The file size is not valid.', 'wp-nextgen-migration' ) ) );
		}
		$this->assert_space( $size );
		$row  = $this->imports->create(
			array(
				'source'     => 'upload',
				'filename'   => substr( $filename, 0, 255 ),
				'size_bytes' => $size,
				'created_by' => $user_id,
			)
		);
		$path = $this->upload_path( $row['uuid'] );
		if ( false === @file_put_contents( $path, '' ) ) { // phpcs:ignore
			$this->imports->delete( (int) $row['id'] );
			throw new BackupException( __( 'Unable to create the upload file. Check that wp-content is writable.', 'wp-nextgen-migration' ), 500 );
		}
		Plugin::audit( 'import.start', 'success', 'import', $row['uuid'], array( 'size' => $size, 'filename' => $row['filename'] ) );
		return $row;
	}

	private function upload_path( string $uuid ): string {
		return Paths::dir( 'imports' ) . '/upload-' . $uuid . '.tar';
	}

	/**
	 * Write one chunk at $offset. Idempotent for chunks already received.
	 *
	 * @throws BackupException
	 */
	public function put_chunk( string $uuid, int $offset, string $data, string $sha256 ): array {
		$row = $this->get( $uuid );
		if ( ImportRepository::UPLOADING !== $row['status'] ) {
			throw new BackupException( __( 'This upload is not accepting data.', 'wp-nextgen-migration' ), 409 );
		}
		$len = strlen( $data );
		if ( 0 === $len || $len > self::MAX_CHUNK || $offset < 0 || $offset + $len > $row['size_bytes'] ) {
			throw new BackupException( __( 'The chunk is empty, too large or outside the file.', 'wp-nextgen-migration' ), 400 );
		}
		if ( ! hash_equals( strtolower( $sha256 ), hash( 'sha256', $data ) ) ) {
			throw new BackupException( __( 'The chunk was corrupted in transit (checksum mismatch). It will be resent.', 'wp-nextgen-migration' ), 422, 'chunk_checksum' );
		}
		if ( $offset + $len <= $row['received_bytes'] ) {
			return $row; // Duplicate of a chunk already stored (client retry).
		}
		if ( $offset !== $row['received_bytes'] ) {
			throw new BackupException( sprintf( /* translators: %d: byte offset */ __( 'Unexpected offset. Resume from byte %d.', 'wp-nextgen-migration' ), $row['received_bytes'] ), 409, 'offset' );
		}
		if ( 0 === $offset ) {
			self::assert_package_header( $data );
		}

		$owner = 'upload-' . wp_generate_uuid4();
		if ( ! $this->locks->acquire( 'import-' . $uuid, $owner, 120 ) ) {
			throw new BackupException( __( 'Another chunk of this upload is being written. Retry shortly.', 'wp-nextgen-migration' ), 409, 'busy' );
		}
		try {
			$fh = @fopen( $this->upload_path( $uuid ), 'c+b' ); // phpcs:ignore
			if ( ! $fh || 0 !== fseek( $fh, $offset ) || fwrite( $fh, $data ) !== $len || ! fflush( $fh ) ) { // phpcs:ignore
				if ( $fh ) {
					fclose( $fh ); // phpcs:ignore
				}
				throw new BackupException( __( 'Writing the chunk failed (disk full?).', 'wp-nextgen-migration' ), 507 );
			}
			fclose( $fh ); // phpcs:ignore
			if ( ! $this->imports->advance( (int) $row['id'], $offset, $offset + $len ) ) {
				throw new BackupException( __( 'The upload changed concurrently. Resume from the current offset.', 'wp-nextgen-migration' ), 409, 'offset' );
			}
		} finally {
			$this->locks->release( 'import-' . $uuid, $owner );
		}

		$row = (array) $this->imports->find( (int) $row['id'] );
		if ( $row['received_bytes'] === $row['size_bytes'] ) {
			$this->queue_extract( $row, $this->upload_path( $uuid ) );
			$row = (array) $this->imports->find( (int) $row['id'] );
		}
		return $row;
	}

	/** First tar header must be a WP NextGEN Migration package entry. @throws BackupException */
	private static function assert_package_header( string $data ): void {
		$reader           = new TarReader();
		$name             = null;
		$reader->on_start = static function ( array $e ) use ( &$name ): void {
			$name = $name ?? $e['name'];
		};
		try {
			$reader->feed( substr( $data, 0, 8192 ) );
		} catch ( ArchiveException $e ) {
			throw new BackupException( __( 'This file is not a WP NextGEN Migration backup package (.tar).', 'wp-nextgen-migration' ), 415, 'format' );
		}
		if ( null !== $name && ! preg_match( '#^wpmai-backup-[0-9a-f\-]{36}/#', $name ) ) {
			throw new BackupException( __( 'This file is not a WP NextGEN Migration backup package (.tar).', 'wp-nextgen-migration' ), 415, 'format' );
		}
	}

	/** Packages placed in the imports folder by FTP/SFTP. @return list<array{name: string, size: int, mtime: int}> */
	public function server_files(): array {
		$out = array();
		foreach ( (array) @scandir( Paths::dir( 'imports' ) ) as $name ) { // phpcs:ignore
			$path = Paths::dir( 'imports' ) . '/' . $name;
			if ( preg_match( '/^[A-Za-z0-9][A-Za-z0-9._\-]*\.tar$/', (string) $name ) && ! str_starts_with( (string) $name, 'upload-' ) && is_file( $path ) && ! is_link( $path ) ) {
				$out[] = array(
					'name'  => (string) $name,
					'size'  => (int) filesize( $path ),
					'mtime' => (int) filemtime( $path ),
				);
			}
		}
		return $out;
	}

	/** @throws BackupException */
	public function start_server_file( string $name, int $user_id ): array {
		$match = array_values( array_filter( $this->server_files(), static fn( $f ) => $f['name'] === $name ) );
		if ( ! $match ) {
			throw new BackupException( __( 'That file is not in the imports folder.', 'wp-nextgen-migration' ), 404 );
		}
		$path = Paths::dir( 'imports' ) . '/' . $match[0]['name'];
		$fh   = fopen( $path, 'rb' ); // phpcs:ignore
		$head = $fh ? (string) fread( $fh, 8192 ) : ''; // phpcs:ignore
		if ( $fh ) {
			fclose( $fh ); // phpcs:ignore
		}
		self::assert_package_header( $head );
		$this->assert_space( 0, $match[0]['size'] );
		$row = $this->imports->create(
			array(
				'source'         => 'server',
				'status'         => ImportRepository::UPLOADED,
				'filename'       => $match[0]['name'],
				'size_bytes'     => $match[0]['size'],
				'received_bytes' => $match[0]['size'],
				'created_by'     => $user_id,
			)
		);
		Plugin::audit( 'import.start', 'success', 'import', $row['uuid'], array( 'source' => 'server', 'filename' => $row['filename'] ) );
		$this->queue_extract( $row, $path );
		return (array) $this->imports->find( (int) $row['id'] );
	}

	/** @param array<string, mixed> $row */
	private function queue_extract( array $row, string $path ): void {
		$job = $this->jobs->create( ImportHandler::TYPE, array( 'import_id' => (int) $row['id'], 'stage' => 'extract', 'path' => $path ), (int) $row['created_by'], 10, 3 );
		$this->imports->update( (int) $row['id'], array( 'status' => ImportRepository::EXTRACTING, 'job_id' => $job->id ) );
		$this->logger->info( 'import', sprintf( 'Package %s received (%s); extraction queued.', $row['filename'], size_format( (int) $row['size_bytes'] ) ), array( 'job_id' => $job->id ) );
		$this->worker?->kick();
	}

	/**
	 * Authenticate an extracted package and queue its full verification.
	 *
	 * @throws BackupException|ValidationException
	 */
	public function unlock( string $uuid, string $passphrase, int $user_id ): array {
		$row = $this->get( $uuid );
		if ( ImportRepository::LOCKED !== $row['status'] ) {
			throw new BackupException( __( 'This import is not waiting to be unlocked.', 'wp-nextgen-migration' ), 409 );
		}
		$dir = self::work_dir( $uuid );
		try {
			$peek = Manifest::peek( $dir );
		} catch ( VerificationException $e ) {
			throw new BackupException( $e->getMessage(), 422 );
		}

		$wrapped = null;
		if ( $peek['kdf'] ) {
			if ( '' === $passphrase ) {
				throw new ValidationException( array( 'passphrase' => __( 'Enter the passphrase that was set when this migration package was created.', 'wp-nextgen-migration' ) ) );
			}
			$limiter = Plugin::container()->get( 'rate_limiter' );
			if ( ! $limiter->hit( 'import-unlock', $uuid, 10, 600 ) ) {
				throw new BackupException( __( 'Too many wrong passphrases. Wait 10 minutes and try again.', 'wp-nextgen-migration' ), 429 );
			}
			try {
				$key = PassphraseKdf::derive( $passphrase, $peek['kdf'] );
			} catch ( CryptoException $e ) {
				throw new BackupException( $e->getMessage(), 422 );
			}
			$signer  = new ManifestSigner( PassphraseKdf::keyring( $key ) );
			$wrapped = $this->keys->wrap( $key, $peek['uuid'] );
		} else {
			$signer = new ManifestSigner( $this->keys->site_keyring() );
		}

		try {
			$m = Manifest::read( $dir, $signer );
		} catch ( VerificationException $e ) {
			Plugin::audit( 'import.unlock', 'rejected', 'import', $uuid );
			throw new BackupException(
				$peek['kdf']
					? __( 'Wrong passphrase, or the package was modified after it was created.', 'wp-nextgen-migration' )
					: __( 'This package was not created by this site and has no passphrase, so its authenticity cannot be checked. Create a migration package (with a passphrase) on the source site.', 'wp-nextgen-migration' ),
				422,
				'unauthenticated'
			);
		}
		if ( $m['uuid'] !== $peek['uuid'] ) {
			throw new BackupException( __( 'The package manifest is inconsistent.', 'wp-nextgen-migration' ), 422 );
		}
		if ( $this->backups->find_by_uuid( $peek['uuid'] ) ) {
			throw new BackupException( __( 'This package is already available on this site (same backup id).', 'wp-nextgen-migration' ), 409, 'duplicate' );
		}

		$size = 0;
		foreach ( $m['parts'] as $p ) {
			$size += (int) $p['size'];
		}
		$backup = $this->backups->create(
			array(
				'uuid'           => $peek['uuid'],
				'type'           => (string) ( $m['type'] ?? 'full' ),
				'trigger_source' => 'import',
				'status'         => BackupRepository::VERIFYING,
				'label'          => substr( sanitize_text_field( sprintf( 'Imported: %s', (string) ( $m['site']['home'] ?? '' ) ) ), 0, 191 ),
				'components'     => wp_json_encode( array_values( (array) $m['components'] ) ),
				'encrypted'      => (bool) array_filter( array_column( $m['parts'], 'encrypted' ) ) ? 1 : 0,
				'portable'       => $peek['kdf'] ? 1 : 0,
				'kdf'            => $peek['kdf'] ? wp_json_encode( $peek['kdf'] ) : null,
				'key_material'   => $wrapped,
				'source_site'    => substr( esc_url_raw( (string) ( $m['site']['home'] ?? '' ) ), 0, 255 ),
				'size_bytes'     => $size,
				'file_count'     => (int) ( $m['files']['count'] ?? 0 ),
				'format_version' => Manifest::FORMAT_VERSION,
				'archive_path'   => $peek['uuid'],
			)
		);
		$job = $this->jobs->create( ImportHandler::TYPE, array( 'import_id' => (int) $row['id'], 'stage' => 'verify', 'backup_id' => (int) $backup['id'] ), $user_id, 10, 3 );
		$this->imports->update(
			(int) $row['id'],
			array(
				'status'      => ImportRepository::VERIFYING,
				'backup_id'   => (int) $backup['id'],
				'backup_uuid' => $peek['uuid'],
				'job_id'      => $job->id,
				'error'       => null,
			)
		);
		Plugin::audit( 'import.unlock', 'success', 'import', $uuid, array( 'backup' => $peek['uuid'], 'source' => $m['site']['home'] ?? '' ) );
		$this->worker?->kick();
		return (array) $this->imports->find( (int) $row['id'] );
	}

	/** Remove an import that is not in progress (its files, not a registered backup). @throws BackupException */
	public function discard( string $uuid ): void {
		$row = $this->get( $uuid );
		if ( in_array( $row['status'], array( ImportRepository::EXTRACTING, ImportRepository::VERIFYING ), true ) ) {
			throw new BackupException( __( 'This import is being processed. Cancel its job first.', 'wp-nextgen-migration' ), 409 );
		}
		self::remove_files( $row );
		$this->imports->delete( (int) $row['id'] );
		Plugin::audit( 'import.discard', 'success', 'import', $uuid );
	}

	/** @param array<string, mixed> $row */
	public static function remove_files( array $row ): void {
		if ( 'upload' === $row['source'] ) {
			$path = Paths::dir( 'imports' ) . '/upload-' . $row['uuid'] . '.tar';
			if ( is_file( $path ) ) {
				@unlink( $path ); // phpcs:ignore
			}
		}
		BackupHandler::remove_dir( self::work_dir( $row['uuid'] ) );
	}

	/** @throws BackupException */
	private function assert_space( int $upload, int $extract = 0 ): void {
		$need = $upload + max( $upload, $extract ) + self::RESERVE;
		$free = @disk_free_space( Paths::dir( 'imports' ) ); // phpcs:ignore
		if ( false !== $free && $free < $need ) {
			throw new BackupException(
				sprintf(
					/* translators: 1: needed, 2: free */
					__( 'Not enough disk space: about %1$s is needed (package + extracted copy), %2$s is free.', 'wp-nextgen-migration' ),
					size_format( $need ),
					size_format( (int) $free )
				),
				507
			);
		}
	}
}
