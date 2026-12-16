<?php
/**
 * Composition root: builds the service container and wires WordPress hooks.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

use WPNextGenMigration\Admin\Admin;
use WPNextGenMigration\API\RestRouter;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\BackupService;
use WPNextGenMigration\Backup\KeyResolver;
use WPNextGenMigration\Backup\VerifyHandler;
use WPNextGenMigration\Import\ImportHandler;
use WPNextGenMigration\Import\ImportRepository;
use WPNextGenMigration\Import\ImportService;
use WPNextGenMigration\Migration\MigrationHandler;
use WPNextGenMigration\Migration\MigrationService;
use WPNextGenMigration\Migration\Preflight;
use WPNextGenMigration\Migration\RollbackHandler;
use WPNextGenMigration\Restore\RestoreService;
use WPNextGenMigration\Scheduler\ScheduleService;
use WPNextGenMigration\Backup\BackupHealth;
use WPNextGenMigration\Backup\ChangeTracker;
use WPNextGenMigration\Pro\NullProBridge;
use WPNextGenMigration\Pro\ProBridge;
use WPNextGenMigration\Database\Migrator;
use WPNextGenMigration\Logger\AuditLog;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Logger\WpdbAuditStore;
use WPNextGenMigration\Logger\WpdbLogWriter;
use WPNextGenMigration\Scheduler\HandlerRegistry;
use WPNextGenMigration\Scheduler\JobRunner;
use WPNextGenMigration\Scheduler\MaintenanceHandler;
use WPNextGenMigration\Scheduler\WpdbJobRepository;
use WPNextGenMigration\Scheduler\WpdbLockManager;
use WPNextGenMigration\Scheduler\Worker;
use WPNextGenMigration\Security\ConstantKeyStore;
use WPNextGenMigration\Security\CredentialVault;
use WPNextGenMigration\Security\Crypto;
use WPNextGenMigration\Security\FileKeyStore;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\ManifestSigner;
use WPNextGenMigration\Security\RateLimiter;
use WPNextGenMigration\Security\Redactor;
use WPNextGenMigration\Security\RequestGuard;
use WPNextGenMigration\Security\StreamCipher;
use WPNextGenMigration\Storage\DestinationRepository;
use WPNextGenMigration\Storage\DownloadHandler;
use WPNextGenMigration\Storage\StorageService;
use WPNextGenMigration\Storage\UploadHandler;

final class Plugin {

	private static ?Container $container = null;

	public static function container(): Container {
		if ( null === self::$container ) {
			self::$container = self::build();
		}
		return self::$container;
	}

	public static function boot(): void {
		load_plugin_textdomain( 'wp-nextgen-migration', false, dirname( plugin_basename( WPNGM_FILE ) ) . '/languages' );

		// Plugin updates do not fire the activation hook.
		if ( Migrator::needs_migration() ) {
			try {
				Migrator::migrate();
				Paths::ensure();
			} catch ( \Throwable $e ) {
				add_action(
					'admin_notices',
					static function () use ( $e ): void {
						echo '<div class="notice notice-error"><p>' . esc_html( 'WP NextGEN Migration: database upgrade failed. ' . $e->getMessage() ) . '</p></div>';
					}
				);
				return; // Do not run against a half-migrated schema.
			}
		}

		$c = self::container();

		/**
		 * The Pro add-on boots here: before any service is resolved, so it can
		 * register its services, the "wpngm_pro_bridge" and
		 * "wpngm_change_tracker" filters, job handlers, pages and routes.
		 *
		 * @param Container $container
		 */
		do_action( 'wpngm_pro_boot', $c );

		$c->get( 'worker' )->register();
		$c->get( 'schedules' )->register();
		$c->get( 'notifier' )->register();
		$c->get( 'storage' )->register();
		add_action( 'wpngm_daily_maintenance', array( self::class, 'daily' ) );
		( new RestRouter( $c ) )->register();

		add_action( 'wp_ajax_wpngm_loopback_probe', array( self::class, 'loopback_probe' ) );
		add_action( 'wp_ajax_nopriv_wpngm_loopback_probe', array( self::class, 'loopback_probe' ) );

		if ( is_admin() ) {
			( new Admin( $c ) )->register();
		}

		/**
		 * Fires after core services are ready. Modules and extensions register here.
		 *
		 * @param Container $container
		 */
		do_action( 'wpngm_loaded', $c );
	}

	/** Daily housekeeping: retention for every schedule, health notification, registry cleanup. */
	public static function daily(): void {
		$c = self::container();
		foreach ( $c->get( 'schedules' )->all() as $s ) {
			$c->get( 'schedules' )->apply_retention( $s );
		}
		$health = $c->get( 'health' )->evaluate();
		if ( 'pass' !== $health['status'] ) {
			$c->get( 'notifier' )->send( 'health', 'fail' === $health['status'] ? __( 'Backups need attention', 'wp-nextgen-migration' ) : __( 'Backup health warning', 'wp-nextgen-migration' ), array_column( $health['issues'], 'message' ) );
		}
		$c->get( 'backups' )->purge_failed( time() - 30 * DAY_IN_SECONDS );
	}

	public static function loopback_probe(): void {
		wp_send_json_success( array( 'ok' => true ) );
	}

	private static function build(): Container {
		$c = new Container();

		$c->set( 'clock', static fn() => new Clock() );
		$c->set( 'settings', static fn() => new Settings() );

		$c->set(
			'redactor',
			static function (): Redactor {
				$r = new Redactor();
				if ( defined( 'DB_PASSWORD' ) ) {
					$r->add_secret( (string) DB_PASSWORD );
				}
				foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT', 'WPNGM_MASTER_KEY' ) as $const ) {
					if ( defined( $const ) ) {
						$r->add_secret( (string) constant( $const ) );
					}
				}
				return $r;
			}
		);

		$c->set(
			'keyring',
			static function (): Keyring {
				$store = defined( 'WPNGM_MASTER_KEY' )
					? new ConstantKeyStore( (string) WPNGM_MASTER_KEY, defined( 'WPNGM_PREVIOUS_KEYS' ) ? (string) WPNGM_PREVIOUS_KEYS : '' )
					: new FileKeyStore( Paths::key_file() );
				return new Keyring( $store );
			}
		);
		$c->set( 'crypto', static fn( Container $c ) => new Crypto( $c->get( 'keyring' ) ) );
		$c->set( 'stream_cipher', static fn( Container $c ) => new StreamCipher( $c->get( 'keyring' ), (int) $c->get( 'settings' )->get( 'chunk_size_mb' ) * 1024 * 1024 ) );
		$c->set( 'signer', static fn( Container $c ) => new ManifestSigner( $c->get( 'keyring' ) ) );
		$c->set( 'vault', static fn( Container $c ) => CredentialVault::with_options( $c->get( 'crypto' ) ) );
		$c->set( 'rate_limiter', static fn( Container $c ) => RateLimiter::with_transients( $c->get( 'clock' ) ) );

		$c->set( 'logger', static fn( Container $c ) => new Logger( new WpdbLogWriter(), $c->get( 'redactor' ), $c->get( 'clock' ), (string) $c->get( 'settings' )->get( 'log_level' ) ) );
		$c->set( 'audit', static fn( Container $c ) => new AuditLog( new WpdbAuditStore(), $c->get( 'keyring' ), $c->get( 'redactor' ), $c->get( 'clock' ) ) );

		$c->set( 'jobs', static fn( Container $c ) => new WpdbJobRepository( $c->get( 'clock' ) ) );
		$c->set( 'locks', static fn( Container $c ) => new WpdbLockManager( $c->get( 'clock' ) ) );
		$c->set(
			'handlers',
			static function ( Container $c ): HandlerRegistry {
				$registry = new HandlerRegistry();
				$registry->register( new MaintenanceHandler( $c->get( 'settings' ), $c->get( 'locks' ) ) );
				$registry->register( new BackupHandler( $c->get( 'backups' ), $c->get( 'locks' ), $c->get( 'key_resolver' ), $c->get( 'settings' ), $c->get( 'logger' ), $c->get( 'clock' ), $c->get( 'change_tracker' ) ) );
				$registry->register( new ImportHandler( $c->get( 'imports' ), $c->get( 'backups' ), $c->get( 'key_resolver' ), $c->get( 'logger' ), $c->get( 'clock' ) ) );
				$registry->register( new MigrationHandler( $c->get( 'backups' ), $c->get( 'key_resolver' ), $c->get( 'locks' ), $c->get( 'jobs' ), $c->get( 'logger' ) ) );
				$registry->register( new RollbackHandler( $c->get( 'locks' ), $c->get( 'logger' ) ) );
				$registry->register( new UploadHandler( $c->get( 'storage' ), $c->get( 'destinations' ), $c->get( 'backups' ), $c->get( 'key_resolver' ), $c->get( 'logger' ), $c->get( 'clock' ) ) );
				$registry->register( new DownloadHandler( $c->get( 'storage' ), $c->get( 'destinations' ), $c->get( 'imports' ), $c->get( 'logger' ) ) );
				$registry->register( new VerifyHandler( $c->get( 'backups' ), $c->get( 'locks' ), $c->get( 'key_resolver' ), $c->get( 'logger' ), $c->get( 'clock' ) ) );
				/**
				 * Register additional job handlers.
				 *
				 * @param HandlerRegistry $registry
				 * @param Container       $c
				 */
				do_action( 'wpngm_register_job_handlers', $registry, $c );
				return $registry;
			}
		);
		$c->set(
			'runner',
			static fn( Container $c ) => new JobRunner(
				$c->get( 'jobs' ),
				$c->get( 'handlers' ),
				$c->get( 'locks' ),
				$c->get( 'logger' ),
				$c->get( 'clock' ),
				null,
				$c->get( 'settings' )->memory_limit_bytes()
			)
		);
		$c->set( 'worker', static fn( Container $c ) => new Worker( $c->get( 'runner' ), $c->get( 'settings' ), $c->get( 'keyring' ), $c->get( 'vault' ), $c->get( 'jobs' ) ) );
		$c->set( 'system_status', static fn( Container $c ) => new SystemStatus( $c->get( 'keyring' ) ) );

		$c->set( 'backups', static fn( Container $c ) => new BackupRepository( $c->get( 'clock' ) ) );
		$c->set( 'imports', static fn( Container $c ) => new ImportRepository( $c->get( 'clock' ) ) );
		$c->set( 'import_service', static fn( Container $c ) => new ImportService( $c->get( 'imports' ), $c->get( 'backups' ), $c->get( 'jobs' ), $c->get( 'locks' ), $c->get( 'key_resolver' ), $c->get( 'logger' ), $c->get( 'worker' ) ) );
		$c->set( 'preflight', static fn( Container $c ) => new Preflight( $c->get( 'backups' ), $c->get( 'key_resolver' ), $c->get( 'jobs' ) ) );
		$c->set( 'schedules', static fn( Container $c ) => new ScheduleService( $c->get( 'backup_service' ), $c->get( 'backups' ), $c->get( 'clock' ), $c->get( 'logger' ), $c->get( 'pro' ) ) );
		$c->set( 'notifier', static fn( Container $c ) => new Notifier( $c->get( 'settings' ), $c->get( 'redactor' ), $c->get( 'logger' ), $c->get( 'clock' ) ) );
		$c->set( 'health', static fn( Container $c ) => new BackupHealth( $c->get( 'schedules' ), $c->get( 'settings' ), $c->get( 'clock' ), $c->get( 'storage' ) ) );
		$c->set( 'restore_service', static fn( Container $c ) => new RestoreService( $c->get( 'backups' ), $c->get( 'preflight' ), $c->get( 'backup_service' ), $c->get( 'jobs' ), $c->get( 'key_resolver' ), $c->get( 'logger' ), $c->get( 'worker' ), $c->get( 'pro' ) ) );
		$c->set( 'migration_service', static fn( Container $c ) => new MigrationService( $c->get( 'backups' ), $c->get( 'preflight' ), $c->get( 'jobs' ), $c->get( 'locks' ), $c->get( 'logger' ), $c->get( 'worker' ) ) );
		$c->set( 'destinations', static fn( Container $c ) => new DestinationRepository( $c->get( 'clock' ) ) );
		$c->set( 'storage', static fn( Container $c ) => new StorageService( $c->get( 'destinations' ), $c->get( 'backups' ), $c->get( 'imports' ), $c->get( 'jobs' ), $c->get( 'vault' ), $c->get( 'logger' ), $c->get( 'clock' ), static fn() => $c->get( 'worker' ) ) );
		$c->set( 'key_resolver', static fn( Container $c ) => new KeyResolver( $c->get( 'keyring' ), $c->get( 'crypto' ) ) );
		$c->set(
			'backup_service',
			static fn( Container $c ) => new BackupService( $c->get( 'backups' ), $c->get( 'jobs' ), $c->get( 'locks' ), $c->get( 'keyring' ), $c->get( 'key_resolver' ), $c->get( 'settings' ), $c->get( 'logger' ), $c->get( 'worker' ), $c->get( 'change_tracker' ), $c->get( 'pro' ) )
		);

		// Pro seams. Lite ships only the locked defaults; the Pro add-on hooks these filters.
		$c->set(
			'pro',
			static function ( Container $c ): ProBridge {
				$bridge = apply_filters( 'wpngm_pro_bridge', null, $c );
				return $bridge instanceof ProBridge ? $bridge : new NullProBridge();
			}
		);
		$c->set(
			'change_tracker',
			static function ( Container $c ): ?ChangeTracker {
				$tracker = apply_filters( 'wpngm_change_tracker', null, $c );
				return $tracker instanceof ChangeTracker ? $tracker : null;
			}
		);

		return $c;
	}

	/** Convenience: record an audit entry for the current user/request. */
	public static function audit( string $action, string $result, string $object_type = '', string $object_id = '', array $details = array() ): void {
		try {
			self::container()->get( 'audit' )->record( $action, $result, $object_type, $object_id, $details, get_current_user_id(), RequestGuard::client_ip() );
		} catch ( \Throwable $e ) {
			self::container()->get( 'logger' )->error( 'audit', 'Failed to write audit entry: ' . $e->getMessage(), array( 'action' => $action ) );
		}
	}
}
