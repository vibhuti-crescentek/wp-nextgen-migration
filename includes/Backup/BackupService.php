<?php
/**
 * Backup operations shared by the REST API, admin screens and (Phase 11)
 * WP-CLI. Validates requests, enforces the safety rules and queues jobs.
 *
 * Safety rules:
 *  - one backup/verify/delete at a time (the "backup" lock);
 *  - protected backups cannot be deleted until unprotected;
 *  - the last verified backup is only deleted with explicit confirmation;
 *  - wp-config.php is only ever stored in encrypted backups.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Core\Settings;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\JobRepository;
use WPNextGenMigration\Scheduler\LockManager;
use WPNextGenMigration\Scheduler\Worker;
use WPNextGenMigration\Pro\NotEntitledException;
use WPNextGenMigration\Pro\NullProBridge;
use WPNextGenMigration\Pro\ProBridge;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\PassphraseKdf;
use WPNextGenMigration\Security\ValidationException;
use WPNextGenMigration\Security\Validator;

final class BackupService {

	public const TYPES    = array( 'full', 'database', 'files', 'custom' );
	public const TRIGGERS = array( 'manual', 'scheduled', 'pre_update', 'pre_migration', 'pre_restore', 'emergency', 'api', 'cli' );

	public function __construct(
		private BackupRepository $backups,
		private JobRepository $jobs,
		private LockManager $locks,
		private Keyring $keyring,
		private KeyResolver $keys,
		private Settings $settings,
		private Logger $logger,
		private ?Worker $worker = null,
		private ?ChangeTracker $tracker = null,
		private ?ProBridge $pro = null
	) {
		$this->pro = $pro ?? new NullProBridge();
	}

	/** @return array<string, array<string, mixed>> */
	public static function request_schema(): array {
		return array(
			'type'       => array( 'type' => 'enum', 'values' => self::TYPES, 'default' => 'full' ),
			'components' => array( 'type' => 'list', 'max' => 8, 'items' => array( 'type' => 'enum', 'values' => Components::ALL ) ),
			'encrypt'    => array( 'type' => 'bool' ),
			'label'      => array( 'type' => 'string', 'max' => 191, 'default' => '' ),
			'exclusions' => array( 'type' => 'list', 'max' => 500, 'items' => array( 'type' => 'string', 'max' => 255 ) ),
			// Set to create a portable migration package (always encrypted).
			'passphrase' => array( 'type' => 'string', 'max' => 1024 ),
			// Files only: incremental = changes since the previous backup, differential = since the last full one.
			'mode'       => array( 'type' => 'enum', 'values' => array( 'full', 'incremental', 'differential' ), 'default' => 'full' ),
			// Only these plugin/theme folders or files (e.g. before an update): "plugins/akismet".
			'include'    => array( 'type' => 'list', 'max' => 20, 'items' => array( 'type' => 'string', 'max' => 255, 'pattern' => '#^(plugins|mu-plugins|themes)/[A-Za-z0-9._\-]+$#' ) ),
		);
	}

	/**
	 * The chain an incremental/differential backup builds on, oldest first,
	 * or an empty list (→ full backup). Decided by the Pro change tracker;
	 * without one every backup is full.
	 *
	 * @param list<string> $components
	 * @return list<int> backup ids
	 */
	public function resolve_chain( array $components, string $mode, ?int $schedule_id ): array {
		if ( 'full' === $mode || null === $this->tracker ) {
			return array();
		}
		return $this->tracker->chain( $components, $mode, $schedule_id );
	}

	/**
	 * Validate and queue a backup.
	 *
	 * @param array<string, mixed> $input
	 * @return array{backup: array<string, mixed>, job_id: int}
	 * @throws ValidationException|BackupException
	 */
	public function request( array $input, int $user_id, string $trigger = 'manual', ?int $schedule_id = null ): array {
		$in = Validator::validate( $input, self::request_schema() );
		if ( ! in_array( $trigger, self::TRIGGERS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown trigger.' );
		}

		$components = 'custom' === $in['type'] || ! empty( $in['components'] )
			? array_values( array_unique( (array) ( $in['components'] ?? array() ) ) )
			: Components::TYPE_DEFAULTS[ $in['type'] ];
		if ( ! $components ) {
			throw new ValidationException( array( 'components' => __( 'Select at least one component to back up.', 'wp-nextgen-migration' ) ) );
		}
		$encrypt  = array_key_exists( 'encrypt', $in ) ? (bool) $in['encrypt'] : (bool) $this->settings->get( 'backup_encrypt_default' );
		$portable = isset( $in['passphrase'] ) && '' !== $in['passphrase'];
		if ( $portable ) {
			PassphraseKdf::assert_strength( (string) $in['passphrase'] );
			if ( in_array( Components::CONFIG, $components, true ) ) {
				throw new ValidationException( array( 'components' => __( 'Migration packages never include wp-config.php: the destination keeps its own configuration.', 'wp-nextgen-migration' ) ) );
			}
			$encrypt = true;
		}
		if ( in_array( Components::CONFIG, $components, true ) && ! $encrypt ) {
			throw new ValidationException( array( 'components' => __( 'wp-config.php contains database credentials and can only be included in encrypted backups.', 'wp-nextgen-migration' ) ) );
		}
		if ( $encrypt && ! $portable ) {
			try {
				$this->keyring->active_id();
			} catch ( \Throwable $e ) {
				throw new BackupException( __( 'Encryption is unavailable because the encryption key could not be loaded. See System Status.', 'wp-nextgen-migration' ) );
			}
		}

		$exclusions = array_merge(
			ExclusionRules::parse_list( (string) $this->settings->get( 'backup_exclusions' ) ),
			array_values( array_filter( array_map( 'trim', (array) ( $in['exclusions'] ?? array() ) ) ) )
		);

		if ( $this->backups->has_active() ) {
			throw new BackupException( __( 'A backup is already queued or running. Wait for it to finish.', 'wp-nextgen-migration' ), 409 );
		}

		$type  = 'custom' === $in['type'] ? self::infer_type( $components ) : $in['type'];
		$include = array_values( array_unique( (array) ( $in['include'] ?? array() ) ) );
		foreach ( $include as $inc ) {
			$alias = strstr( $inc, '/', true );
			$root  = Components::roots( array( \WPNextGenMigration\Restore\RestoreService::ALIAS_COMPONENTS[ $alias ] ) )[ $alias ] ?? null;
			if ( null === $root || ! file_exists( $root . substr( $inc, strlen( $alias ) ) ) || ! in_array( \WPNextGenMigration\Restore\RestoreService::ALIAS_COMPONENTS[ $alias ], $components, true ) ) {
				throw new ValidationException( array( 'include' => sprintf( 'Nothing to back up at %s.', $inc ) ) );
			}
		}
		$mode  = $portable || $include ? 'full' : (string) $in['mode']; // Packages and partial backups are self-contained.
		if ( 'full' !== $mode && ( null === $this->tracker || ! $this->pro->allows( 'incremental_backup' ) ) ) {
			if ( 'manual' === $trigger || 'api' === $trigger || 'cli' === $trigger ) {
				throw new NotEntitledException( 'incremental_backup', $this->pro->message( 'incremental_backup' ) );
			}
			// Automated runs never fail or get dropped for licensing: they fall back to a full backup.
			$this->logger->info( 'backup', sprintf( 'A %s backup needs an active Pro license (incremental_backup): making a full backup instead.', $mode ) );
			$mode = 'full';
		}
		$chain = $this->resolve_chain( $components, $mode, $schedule_id );
		if ( 'full' !== $mode && ! $chain ) {
			$this->logger->info( 'backup', sprintf( 'No verified base backup for a %s backup: making a full backup instead.', $mode ) );
			$mode = 'full';
		}
		$data = array(
			'uuid'           => wp_generate_uuid4(),
			'type'           => $type,
			'trigger_source' => $trigger,
			'label'          => sanitize_text_field( (string) $in['label'] ),
			'components'     => wp_json_encode( $components ),
			'encrypted'      => $encrypt ? 1 : 0,
			'mode'           => $mode,
			'schedule_id'    => $schedule_id,
		);
		if ( $portable ) {
			$kdf                  = PassphraseKdf::new_params();
			$data['portable']     = 1;
			$data['kdf']          = wp_json_encode( $kdf );
			$data['key_material'] = $this->keys->wrap( PassphraseKdf::derive( (string) $in['passphrase'], $kdf ), $data['uuid'] );
			if ( '' === $data['label'] ) {
				$data['label'] = __( 'Migration package', 'wp-nextgen-migration' );
			}
		}
		$row = $this->backups->create( $data );
		$job = $this->jobs->create(
			BackupHandler::TYPE,
			array(
				'backup_id'  => (int) $row['id'],
				'components' => $components,
				'encrypt'    => $encrypt,
				'exclusions' => $exclusions,
				'level'      => (int) $this->settings->get( 'backup_compression_level' ),
				'mode'       => $mode,
				'chain'      => $chain,
				'include'    => $include,
			),
			$user_id,
			'emergency' === $trigger ? 1 : 10,
			3
		);
		$this->backups->update( (int) $row['id'], array( 'job_id' => $job->id ) );
		Plugin::audit( 'backup.queue', 'success', 'backup', $row['uuid'], array( 'components' => $components, 'encrypted' => $encrypt, 'portable' => $portable, 'trigger' => $trigger ) );
		$this->logger->info( 'backup', sprintf( 'Backup %s queued (job %d).', $row['uuid'], $job->id ), array( 'job_id' => $job->id ) );
		$this->worker?->kick();
		return array(
			'backup' => (array) $this->backups->find( (int) $row['id'] ),
			'job_id' => $job->id,
		);
	}

	/** @param list<string> $components */
	public static function infer_type( array $components ): string {
		$has_db    = in_array( Components::DATABASE, $components, true );
		$has_files = (bool) array_intersect( Components::FILE_COMPONENTS, $components );
		if ( $has_db && ! $has_files ) {
			return 'database';
		}
		if ( ! $has_db && $has_files ) {
			return 'files';
		}
		return array() === array_diff( Components::TYPE_DEFAULTS['full'], $components ) ? 'full' : 'custom';
	}

	/** @throws BackupException */
	public function get( string $uuid ): array {
		$row = preg_match( '/^[0-9a-f\-]{36}$/', $uuid ) ? $this->backups->find_by_uuid( $uuid ) : null;
		if ( ! $row ) {
			throw new BackupException( __( 'Backup not found.', 'wp-nextgen-migration' ), 404 );
		}
		return $row;
	}

	/** Queue a full re-verification. @throws BackupException */
	public function request_verify( string $uuid, int $user_id ): int {
		$row = $this->get( $uuid );
		if ( BackupRepository::COMPLETED !== $row['status'] ) {
			throw new BackupException( __( 'Only completed backups can be verified.', 'wp-nextgen-migration' ), 409 );
		}
		if ( $this->jobs->has_active( VerifyHandler::TYPE ) ) {
			throw new BackupException( __( 'A verification is already queued or running.', 'wp-nextgen-migration' ), 409 );
		}
		$job = $this->jobs->create( VerifyHandler::TYPE, array( 'backup_id' => (int) $row['id'] ), $user_id, 20, 3 );
		Plugin::audit( 'backup.verify_queue', 'success', 'backup', $uuid );
		$this->worker?->kick();
		return $job->id;
	}

	/** @throws BackupException */
	public function set_protected( string $uuid, bool $protected ): array {
		$row = $this->get( $uuid );
		if ( BackupRepository::COMPLETED !== $row['status'] ) {
			throw new BackupException( __( 'Only completed backups can be protected.', 'wp-nextgen-migration' ), 409 );
		}
		$this->backups->update( (int) $row['id'], array( 'protected' => $protected ? 1 : 0 ) );
		Plugin::audit( $protected ? 'backup.protect' : 'backup.unprotect', 'success', 'backup', $uuid );
		return (array) $this->backups->find( (int) $row['id'] );
	}

	/**
	 * Delete a backup's files and registry row.
	 *
	 * @throws BackupException
	 */
	public function delete( string $uuid, bool $confirm_last = false ): void {
		$row = $this->get( $uuid );
		if ( in_array( $row['status'], BackupRepository::ACTIVE, true ) ) {
			throw new BackupException( __( 'This backup is still running. Cancel its job first.', 'wp-nextgen-migration' ), 409 );
		}
		/**
		 * Return a non-empty reason to refuse deleting this backup right now.
		 *
		 * @param string $reason
		 * @param array  $row
		 */
		$blocked = (string) apply_filters( 'wpngm_backup_delete_blocked', '', $row );
		if ( '' !== $blocked ) {
			throw new BackupException( $blocked, 409, 'busy' );
		}
		if ( $this->backups->has_dependents( (int) $row['id'] ) ) {
			throw new BackupException( __( 'Newer incremental or differential backups depend on this backup. Delete those first.', 'wp-nextgen-migration' ), 409, 'has_dependents' );
		}
		if ( $row['protected'] ) {
			Plugin::audit( 'backup.delete', 'rejected', 'backup', $uuid, array( 'reason' => 'protected' ) );
			throw new BackupException( __( 'This backup is protected. Remove the protection first if you really want to delete it.', 'wp-nextgen-migration' ), 403 );
		}
		if ( $row['verified'] && BackupRepository::COMPLETED === $row['status'] && $this->backups->count_verified() <= 1 && ! $confirm_last ) {
			throw new BackupException( __( 'This is your only verified backup. Deleting it leaves the site with no restore point. Confirm explicitly to continue.', 'wp-nextgen-migration' ), 409, 'last_verified' );
		}
		$owner = 'delete-' . $uuid;
		if ( ! $this->locks->acquire( BackupHandler::LOCK, $owner, 300 ) ) {
			throw new BackupException( __( 'Another backup operation is running. Try again when it finishes.', 'wp-nextgen-migration' ), 409 );
		}
		try {
			$dir = BackupHandler::backup_dir( $uuid );
			if ( is_dir( $dir ) ) {
				BackupHandler::remove_dir( $dir );
				clearstatcache();
				if ( file_exists( $dir ) ) { // Re-check after deletion (not narrowed like is_dir()).
					throw new BackupException( __( 'Some backup files could not be deleted. Check file permissions; the backup record was kept.', 'wp-nextgen-migration' ), 500 );
				}
			}
			$this->backups->delete( (int) $row['id'] );
		} finally {
			$this->locks->release( BackupHandler::LOCK, $owner );
		}
		Plugin::audit( 'backup.delete', 'success', 'backup', $uuid, array( 'size' => $row['size_bytes'], 'was_verified' => $row['verified'] ) );
		$this->logger->info( 'backup', sprintf( 'Backup %s deleted.', $uuid ) );
		/**
		 * Fires after a local backup was deleted (remote copies are kept).
		 *
		 * @param array $row
		 */
		do_action( 'wpngm_backup_deleted', $row );
	}

	/**
	 * Files that make up a backup, for download. Paths come from the signed
	 * manifest, never from user input.
	 *
	 * @return array<string, string> archive name => absolute path
	 * @throws BackupException
	 */
	public function files_for_download( string $uuid ): array {
		return self::package_files( $this->get( $uuid ), $this->keys );
	}

	/**
	 * Files of a completed backup, from its verified (signed) manifest.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, string> archive name => absolute path
	 * @throws BackupException|VerificationException
	 */
	public static function package_files( array $row, KeyResolver $keys ): array {
		if ( BackupRepository::COMPLETED !== $row['status'] ) {
			throw new BackupException( __( 'Only completed backups can be downloaded.', 'wp-nextgen-migration' ), 409 );
		}
		$dir   = BackupHandler::backup_dir( (string) $row['uuid'] );
		$m     = Manifest::read( $dir, $keys->signer_for( $row ) );
		$files = array( Manifest::FILE => $dir . '/' . Manifest::FILE );
		foreach ( array_keys( $m['parts'] ?? array() ) as $name ) {
			if ( ! preg_match( '/^[a-z0-9.\-]+$/', (string) $name ) || ! is_file( $dir . '/' . $name ) ) {
				throw new BackupException( __( 'The backup is incomplete on disk. Run verification for details.', 'wp-nextgen-migration' ), 409 );
			}
			$files[ (string) $name ] = $dir . '/' . $name;
		}
		return $files;
	}
}
