<?php
/**
 * Migration operations for REST, admin and (Phase 11) WP-CLI.
 *
 * A migration always targets THIS site: the chosen package's content is
 * moved to this site's URLs, paths and table prefix. Starting one requires
 * every preflight check to pass and the administrator to type "MIGRATE".
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Migration;

use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\Components;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\JobRepository;
use WPNextGenMigration\Scheduler\LockManager;
use WPNextGenMigration\Scheduler\Worker;
use WPNextGenMigration\Security\ValidationException;
use WPNextGenMigration\Security\Validator;

final class MigrationService {

	public function __construct(
		private BackupRepository $backups,
		private Preflight $preflight,
		private JobRepository $jobs,
		private LockManager $locks,
		private Logger $logger,
		private ?Worker $worker = null
	) {
	}

	/** @return array<string, array<string, mixed>> */
	public static function options_schema(): array {
		return array(
			'components'                   => array( 'type' => 'list', 'max' => 8, 'items' => array( 'type' => 'enum', 'values' => Components::ALL ) ),
			'tables'                       => array( 'type' => 'list', 'max' => 5000, 'items' => array( 'type' => 'string', 'max' => 64, 'pattern' => '/^[A-Za-z0-9_$]+$/' ) ),
			'acknowledge_no_recent_backup' => array( 'type' => 'bool', 'default' => false ),
			'confirm'                      => array( 'type' => 'string', 'max' => 20, 'default' => '' ),
		);
	}

	/** @throws BackupException */
	private function package( string $uuid ): array {
		$row = preg_match( '/^[0-9a-f\-]{36}$/', $uuid ) ? $this->backups->find_by_uuid( $uuid ) : null;
		if ( ! $row ) {
			throw new BackupException( __( 'Backup not found.', 'wp-nextgen-migration' ), 404 );
		}
		return $row;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{ok: bool, checks: list<array<string, string>>, plan: array<string, mixed>|null}
	 */
	public function preflight( string $uuid, array $input ): array {
		$in = Validator::validate( $input, self::options_schema() );
		return $this->preflight->run( $this->package( $uuid ), $in );
	}

	/**
	 * @param array<string, mixed> $input
	 * @throws BackupException|ValidationException
	 */
	public function start( string $uuid, array $input, int $user_id ): int {
		$in = Validator::validate( $input, self::options_schema() );
		if ( 'MIGRATE' !== $in['confirm'] ) {
			throw new ValidationException( array( 'confirm' => __( 'Type MIGRATE to confirm that this site\'s content will be replaced.', 'wp-nextgen-migration' ) ) );
		}
		$res = $this->preflight->run( $this->package( $uuid ), $in );
		if ( ! $res['ok'] ) {
			$fails = array_column( array_filter( $res['checks'], static fn( $c ) => 'fail' === $c['status'] ), 'message' );
			throw new BackupException( implode( ' ', $fails ), 409, 'preflight' );
		}
		$job = $this->jobs->create( MigrationHandler::TYPE, array( 'plan' => $res['plan'] ), $user_id, 5, 5 );
		Plugin::audit( 'migration.queue', 'success', 'backup', $uuid, array( 'components' => $res['plan']['components'], 'from' => $res['plan']['source']['home'] ) );
		$this->logger->info( 'migration', sprintf( 'Migration from %s queued (job %d).', $res['plan']['source']['home'], $job->id ), array( 'job_id' => $job->id ) );
		$this->worker?->kick();
		return $job->id;
	}

	/** @return array<string, mixed>|null */
	public function state(): ?array {
		$s = MigrationState::get();
		if ( ! $s ) {
			return null;
		}
		unset( $s['renames'], $s['rollback_dir'] );
		return $s;
	}

	/** Queue an undo of the last migration. @throws BackupException */
	public function undo( int $user_id ): int {
		$s = MigrationState::get();
		if ( ! $s || 'applied' !== ( $s['status'] ?? '' ) ) {
			throw new BackupException( __( 'There is no completed migration to undo.', 'wp-nextgen-migration' ), 409 );
		}
		if ( $this->jobs->has_active( RollbackHandler::TYPE ) || $this->jobs->has_active( MigrationHandler::TYPE ) ) {
			throw new BackupException( __( 'A migration or undo is already running.', 'wp-nextgen-migration' ), 409 );
		}
		$job = $this->jobs->create( RollbackHandler::TYPE, array( 'reason' => 'undo' ), $user_id, 1, 5 );
		Plugin::audit( 'migration.undo_queue', 'success', 'job', (string) $job->id );
		$this->worker?->kick();
		return $job->id;
	}

	/** Keep the migrated site: discard the previous tables and files. @throws BackupException */
	public function finalize(): void {
		$s = MigrationState::get();
		if ( ! $s || 'applied' !== ( $s['status'] ?? '' ) ) {
			throw new BackupException( __( 'There is no completed migration to finalize.', 'wp-nextgen-migration' ), 409 );
		}
		$owner = 'finalize-' . wp_generate_uuid4();
		if ( ! $this->locks->acquire( BackupHandler::LOCK, $owner, 600 ) ) {
			throw new BackupException( __( 'Another backup operation is running. Try again when it finishes.', 'wp-nextgen-migration' ), 409 );
		}
		try {
			foreach ( Db::tables_like( Db::OLD ) as $t ) {
				Db::drop( $t );
			}
			BackupHandler::remove_dir( (string) ( $s['rollback_dir'] ?? '' ) );
			$s['status']       = 'finalized';
			$s['finalized_at'] = time();
			$s['renames']      = array();
			MigrationState::put( $s );
		} finally {
			$this->locks->release( BackupHandler::LOCK, $owner );
		}
		Plugin::audit( 'migration.finalize', 'success', 'job', (string) ( $s['job_id'] ?? '' ) );
	}
}
