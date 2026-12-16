<?php
/**
 * Restores this site from one of its backups (full or selective) using the
 * staged, journaled, atomic engine of MigrationHandler in "restore" mode.
 *
 * Safety:
 *  - the backup is fully re-verified before anything is applied;
 *  - by default a verified backup of the current site is taken first (only
 *    of what the restore overwrites) and the restore waits for it; if that
 *    backup fails, nothing is changed;
 *  - every restore keeps undo data (previous tables + overwritten files)
 *    until the administrator keeps it; failures roll back automatically;
 *  - the administrator must type RESTORE.
 *
 * Restoring whole components is free; choosing individual tables, files or
 * folders needs the Pro feature "selective_restore".
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Restore;

use WPNextGenMigration\Backup\BackupBrowser;
use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\BackupService;
use WPNextGenMigration\Backup\Components;
use WPNextGenMigration\Backup\KeyResolver;
use WPNextGenMigration\Backup\Manifest;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Migration\MigrationHandler;
use WPNextGenMigration\Migration\Preflight;
use WPNextGenMigration\Pro\NotEntitledException;
use WPNextGenMigration\Pro\NullProBridge;
use WPNextGenMigration\Pro\ProBridge;
use WPNextGenMigration\Scheduler\JobRepository;
use WPNextGenMigration\Scheduler\Worker;
use WPNextGenMigration\Security\ValidationException;
use WPNextGenMigration\Security\Validator;

final class RestoreService {

	/** Archive alias => component. */
	public const ALIAS_COMPONENTS = array(
		'plugins'    => Components::PLUGINS,
		'mu-plugins' => Components::MU_PLUGINS,
		'themes'     => Components::THEMES,
		'uploads'    => Components::UPLOADS,
		'wp-content' => Components::CONTENT_OTHER,
		'core'       => Components::CORE,
	);

	public function __construct(
		private BackupRepository $backups,
		private Preflight $preflight,
		private BackupService $backup_service,
		private JobRepository $jobs,
		private KeyResolver $keys,
		private Logger $logger,
		private ?Worker $worker = null,
		private ?ProBridge $pro = null
	) {
		$this->pro = $pro ?? new NullProBridge();
	}

	/** @return array<string, array<string, mixed>> */
	public static function options_schema(): array {
		return array(
			'components'                   => array( 'type' => 'list', 'max' => 8, 'items' => array( 'type' => 'enum', 'values' => Components::ALL ) ),
			'tables'                       => array( 'type' => 'list', 'max' => 5000, 'items' => array( 'type' => 'string', 'max' => 64, 'pattern' => '/^[A-Za-z0-9_$]+$/' ) ),
			'paths'                        => array( 'type' => 'list', 'max' => 500, 'items' => array( 'type' => 'string', 'max' => 1024 ) ),
			'pre_backup'                   => array( 'type' => 'bool', 'default' => true ),
			'acknowledge_no_recent_backup' => array( 'type' => 'bool', 'default' => false ),
			'confirm'                      => array( 'type' => 'string', 'max' => 20, 'default' => '' ),
		);
	}

	/** @throws BackupException */
	public function backup( string $uuid ): array {
		$row = preg_match( '/^[0-9a-f\-]{36}$/', $uuid ) ? $this->backups->find_by_uuid( $uuid ) : null;
		if ( ! $row ) {
			throw new BackupException( __( 'Backup not found.', 'wp-nextgen-migration' ), 404 );
		}
		return $row;
	}

	/**
	 * Normalize options: selected paths imply their components when no
	 * components were chosen explicitly.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function options( array $input ): array {
		$in         = Validator::validate( $input, self::options_schema() );
		$in['mode'] = 'restore';
		// Whole components are free; individual tables, files and folders are Pro (selective_restore).
		if ( ( ! empty( $in['paths'] ) || ! empty( $in['tables'] ) ) && ! $this->pro->allows( 'selective_restore' ) ) {
			throw new NotEntitledException( 'selective_restore', $this->pro->message( 'selective_restore' ) );
		}
		if ( ! empty( $in['paths'] ) && ! isset( $in['components'] ) ) {
			$components = array();
			foreach ( (array) $in['paths'] as $p ) {
				$alias = strstr( (string) $p, '/', true );
				if ( false !== $alias && isset( self::ALIAS_COMPONENTS[ $alias ] ) ) {
					$components[] = self::ALIAS_COMPONENTS[ $alias ];
				}
			}
			$in['components'] = array_values( array_unique( $components ) );
		}
		return $in;
	}

	/** @param array<string, mixed> $input */
	public function preflight( string $uuid, array $input ): array {
		return $this->preflight->run( $this->backup( $uuid ), $this->options( $input ) );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{job_id: int, pre_backup: array<string, mixed>|null}
	 * @throws BackupException|ValidationException
	 */
	public function start( string $uuid, array $input, int $user_id ): array {
		$in = $this->options( $input );
		if ( 'RESTORE' !== $in['confirm'] ) {
			throw new ValidationException( array( 'confirm' => __( 'Type RESTORE to confirm that the selected parts of this site will be replaced.', 'wp-nextgen-migration' ) ) );
		}
		$backup = $this->backup( $uuid );
		$res    = $this->preflight->run( $backup, $in );
		if ( ! $res['ok'] ) {
			$fails = array_column( array_filter( $res['checks'], static fn( $c ) => 'fail' === $c['status'] ), 'message' );
			throw new BackupException( implode( ' ', $fails ), 409, 'preflight' );
		}
		$plan = $res['plan'];
		$pre  = null;
		if ( $in['pre_backup'] ) {
			// Back up exactly what this restore overwrites.
			$pre = $this->backup_service->request(
				array(
					'type'       => 'custom',
					'components' => array_values( array_diff( $plan['components'], array( Components::CONFIG ) ) ),
					'label'      => sprintf( 'Before restoring %s', substr( (string) ( $backup['label'] ?: $backup['uuid'] ), 0, 60 ) ),
				),
				$user_id,
				'pre_restore'
			);
			$plan['after_job'] = $pre['job_id'];
		}
		$job = $this->jobs->create( MigrationHandler::TYPE, array( 'plan' => $plan ), $user_id, 5, 5 );
		Plugin::audit( 'restore.queue', 'success', 'backup', $uuid, array( 'components' => $plan['components'], 'paths' => $plan['paths'], 'tables' => $plan['all_tables'] ? 'all' : count( $plan['tables'] ), 'pre_backup' => (bool) $pre ) );
		$this->logger->info( 'restore', sprintf( 'Restore from backup %s queued (job %d)%s.', $uuid, $job->id, $pre ? sprintf( ' after safety backup job %d', $pre['job_id'] ) : '' ), array( 'job_id' => $job->id ) );
		$this->worker?->kick();
		return array(
			'job_id'     => $job->id,
			'pre_backup' => $pre ? array( 'job_id' => $pre['job_id'], 'uuid' => $pre['backup']['uuid'] ) : null,
		);
	}

	/** Browse a backup's files without extracting it. @throws BackupException */
	public function contents( string $uuid, string $prefix ): array {
		$row = $this->backup( $uuid );
		if ( BackupRepository::COMPLETED !== $row['status'] || ! $row['verified'] ) {
			throw new BackupException( __( 'Only verified backups can be browsed.', 'wp-nextgen-migration' ), 409 );
		}
		if ( '' !== $prefix && ( str_contains( $prefix, '..' ) || str_contains( $prefix, "\0" ) || str_starts_with( $prefix, '/' ) ) ) {
			throw new ValidationException( array( 'prefix' => 'Invalid path.' ) );
		}
		$dir = BackupHandler::backup_dir( $row['uuid'] );
		$m   = Manifest::read( $dir, $this->keys->signer_for( $row ) );
		$out = ( new BackupBrowser( $dir, $m, $this->keys->keyring_for( $row ) ) )->list( $prefix );
		if ( '' === $prefix ) {
			$out['tables'] = array_values( (array) ( $m['database']['tables'] ?? array() ) );
			$out['rows']   = (array) ( $m['database']['rows'] ?? array() );
		}
		return $out;
	}
}
