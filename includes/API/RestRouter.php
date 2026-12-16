<?php
/**
 * REST API: namespace wp-nextgen-migration/v1.
 *
 * Authentication: WordPress cookie auth (requires X-WP-Nonce) or Application
 * Passwords. Every route has a capability-based permission callback and a
 * per-user rate limit. The worker route uses a separate secret key for
 * server cron and is rate limited per IP.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\API;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Pro\NotEntitledException;
use WPNextGenMigration\Pro\ProLinks;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Core\Capabilities;
use WPNextGenMigration\Import\ImportRepository;
use WPNextGenMigration\Import\ImportService;
use WPNextGenMigration\Core\Container;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Core\SystemStatus;
use WPNextGenMigration\Logger\WpdbAuditStore;
use WPNextGenMigration\Logger\WpdbLogWriter;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\MaintenanceHandler;
use WPNextGenMigration\Security\RequestGuard;
use WPNextGenMigration\Security\ValidationException;
use WPNextGenMigration\Security\Validator;
use WPNextGenMigration\Storage\SftpAdapter;
use WPNextGenMigration\Storage\StorageService;

final class RestRouter {

	public const NS = 'wp-nextgen-migration/v1';

	public function __construct( private Container $c ) {
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		$this->route( '/status', 'GET', Capabilities::SETTINGS, 'status', 30 );
		$this->route( '/jobs', 'GET', Capabilities::MANAGE, 'jobs', 120 );
		$this->route( '/jobs/(?P<id>\d+)', 'GET', Capabilities::MANAGE, 'job', 240 );
		$this->route( '/jobs/(?P<id>\d+)/cancel', 'POST', Capabilities::MANAGE, 'cancel_job', 20 );
		$this->route( '/maintenance', 'POST', Capabilities::MANAGE, 'run_maintenance', 5 );
		$this->route( '/logs', 'GET', Capabilities::LOGS, 'logs', 120 );
		$this->route( '/audit', 'GET', Capabilities::LOGS, 'audit', 120 );
		$this->route( '/audit/verify', 'POST', Capabilities::LOGS, 'verify_audit', 5 );

		$uuid = '/backups/(?P<uuid>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';
		$this->route( '/backups', 'GET', Capabilities::BACKUP, 'backups', 120 );
		$this->route( '/backups', 'POST', Capabilities::BACKUP, 'create_backup', 10 );
		$this->route( $uuid, 'GET', Capabilities::BACKUP, 'backup', 240 );
		$this->route( $uuid . '/verify', 'POST', Capabilities::BACKUP, 'verify_backup', 10 );
		$this->route( $uuid . '/protect', 'POST', Capabilities::BACKUP, 'protect_backup', 30 );
		// Removing a recovery point needs full plugin management rights.
		$this->route( $uuid . '/unprotect', 'POST', Capabilities::MANAGE, 'unprotect_backup', 30 );
		$this->route( $uuid, 'DELETE', Capabilities::MANAGE, 'delete_backup', 30 );

		// Import and migration (destructive capability; super admin on multisite).
		$imp = '/imports/(?P<uuid>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';
		$this->route( '/imports', 'GET', Capabilities::MIGRATE, 'imports', 120 );
		$this->route( '/imports', 'POST', Capabilities::MIGRATE, 'start_import', 20 );
		$this->route( '/imports/server-files', 'GET', Capabilities::MIGRATE, 'server_files', 60 );
		$this->route( '/imports/server-files', 'POST', Capabilities::MIGRATE, 'import_server_file', 20 );
		$this->route( $imp, 'GET', Capabilities::MIGRATE, 'import', 600 );
		$this->route( $imp, 'DELETE', Capabilities::MIGRATE, 'discard_import', 30 );
		$this->route( $imp . '/chunk', 'PUT, POST', Capabilities::MIGRATE, 'import_chunk', 600 );
		$this->route( $imp . '/unlock', 'POST', Capabilities::MIGRATE, 'unlock_import', 20 );
		$this->route( $uuid . '/migration/preflight', 'POST', Capabilities::MIGRATE, 'migration_preflight', 30 );
		$this->route( $uuid . '/migration', 'POST', Capabilities::MIGRATE, 'start_migration', 5 );
		$this->route( '/migration', 'GET', Capabilities::MIGRATE, 'migration_state', 240 );
		$this->route( '/migration/undo', 'POST', Capabilities::MIGRATE, 'undo_migration', 5 );
		$this->route( '/migration/finalize', 'POST', Capabilities::MIGRATE, 'finalize_migration', 5 );

		// Schedules and health. Changing schedules needs full management rights (retention deletes backups).
		$sid = '/schedules/(?P<id>\d+)';
		$this->route( '/schedules', 'GET', Capabilities::BACKUP, 'schedules', 120 );
		$this->route( '/schedules', 'POST', Capabilities::MANAGE, 'create_schedule', 20 );
		$this->route( $sid, 'PUT, POST', Capabilities::MANAGE, 'update_schedule', 30 );
		$this->route( $sid, 'DELETE', Capabilities::MANAGE, 'delete_schedule', 30 );
		$this->route( $sid . '/run', 'POST', Capabilities::BACKUP, 'run_schedule', 10 );
		$this->route( '/health', 'GET', Capabilities::BACKUP, 'health', 60 );

		// Restore (destructive capability; super admin on multisite).
		$this->route( $uuid . '/contents', 'GET', Capabilities::BACKUP, 'backup_contents', 120 );
		$this->route( $uuid . '/restore/preflight', 'POST', Capabilities::RESTORE, 'restore_preflight', 30 );
		$this->route( $uuid . '/restore', 'POST', Capabilities::RESTORE, 'start_restore', 5 );
		$this->route( '/restore', 'GET', Capabilities::RESTORE, 'migration_state', 240 );
		$this->route( '/restore/undo', 'POST', Capabilities::RESTORE, 'undo_migration', 5 );
		$this->route( '/restore/finalize', 'POST', Capabilities::RESTORE, 'finalize_migration', 5 );

		// Remote storage. Configuring destinations holds credentials: settings capability.
		$did  = '/storage/(?P<id>\d+)';
		$rbak = $did . '/backups/(?P<site>[a-z0-9][a-z0-9\-]{0,190})/(?P<buuid>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';
		$this->route( '/storage', 'GET', Capabilities::BACKUP, 'destinations', 120 );
		$this->route( '/storage', 'POST', Capabilities::SETTINGS, 'create_destination', 20 );
		$this->route( $did, 'PUT, POST', Capabilities::SETTINGS, 'update_destination', 30 );
		$this->route( $did, 'DELETE', Capabilities::SETTINGS, 'delete_destination', 20 );
		$this->route( $did . '/test', 'POST', Capabilities::SETTINGS, 'test_destination', 10 );
		$this->route( $did . '/connect', 'POST', Capabilities::SETTINGS, 'connect_destination', 10 );
		$this->route( $did . '/backups', 'GET', Capabilities::BACKUP, 'remote_backups', 30 );
		$this->route( $rbak . '/download', 'POST', Capabilities::MIGRATE, 'download_remote', 10 );
		$this->route( $rbak, 'DELETE', Capabilities::MANAGE, 'delete_remote', 30 );
		$this->route( $uuid . '/copies', 'GET', Capabilities::BACKUP, 'backup_copies', 120 );
		$this->route( $uuid . '/copies', 'POST', Capabilities::BACKUP, 'copy_backup', 20 );

		register_rest_route(
			self::NS,
			'/worker/run',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'worker_run' ),
				'permission_callback' => array( $this, 'worker_permission' ),
			)
		);
	}

	private function route( string $path, string $method, string $cap, string $callback, int $per_minute ): void {
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $method,
				'callback'            => function ( WP_REST_Request $request ) use ( $callback ) {
					try {
						return $this->{$callback}( $request );
					} catch ( ValidationException $e ) {
						return new WP_Error( 'wpngm_invalid', implode( ' ', $e->errors() ) ?: $e->getMessage(), array( 'status' => 400, 'errors' => $e->errors() ) );
					} catch ( NotEntitledException $e ) {
						return new WP_Error(
							'wpngm_not_entitled',
							$e->getMessage(),
							array(
								'status'      => 403,
								'feature'     => $e->feature(),
								'upgrade_url' => ProLinks::purchase_url( $e->feature() ),
							)
						);
					} catch ( BackupException $e ) {
						return new WP_Error( 'wpngm_backup_' . ( $e->reason ?: 'refused' ), $e->getMessage(), array( 'status' => $e->status() ) );
					} catch ( \Throwable $e ) {
						$this->c->get( 'logger' )->error( 'api', sprintf( 'REST %s failed: %s', $callback, $e->getMessage() ) );
						return new WP_Error( 'wpngm_error', __( 'The request failed. See Activity Logs for details.', 'wp-nextgen-migration' ), array( 'status' => 500 ) );
					}
				},
				'permission_callback' => function () use ( $cap, $path, $method, $per_minute ) {
					if ( ! Capabilities::current_user_can( $cap ) ) {
						return new WP_Error( 'rest_forbidden', __( 'You do not have permission to do that.', 'wp-nextgen-migration' ), array( 'status' => is_user_logged_in() ? 403 : 401 ) );
					}
					$limiter = $this->c->get( 'rate_limiter' );
					$bucket  = 'rest:' . $method . ':' . $path;
					if ( ! $limiter->hit( $bucket, 'u' . get_current_user_id(), $per_minute, 60 ) ) {
						return new WP_Error( 'wpngm_rate_limited', __( 'Too many requests. Please wait a moment.', 'wp-nextgen-migration' ), array( 'status' => 429, 'retry_after' => $limiter->retry_after( $bucket, 'u' . get_current_user_id(), 60 ) ) );
					}
					return true;
				},
			)
		);
	}

	public function status( WP_REST_Request $request ): WP_REST_Response {
		$q      = Validator::validate( $request->get_query_params(), array( 'network' => array( 'type' => 'bool', 'default' => false ) ), true );
		$checks = $this->c->get( 'system_status' )->run( (bool) $q['network'] );
		return new WP_REST_Response(
			array(
				'summary' => SystemStatus::summarize( $checks ),
				'checks'  => $checks,
			)
		);
	}

	public function jobs( WP_REST_Request $request ): WP_REST_Response {
		$q = Validator::validate( $request->get_query_params(), array( 'limit' => array( 'type' => 'int', 'min' => 1, 'max' => 100, 'default' => 20 ) ), true );
		return new WP_REST_Response( array_map( static fn( Job $j ) => $j->to_public_array(), $this->c->get( 'jobs' )->recent( $q['limit'] ) ) );
	}

	public function job( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$job = $this->c->get( 'jobs' )->find( (int) $request['id'] );
		if ( ! $job ) {
			return new WP_Error( 'wpngm_not_found', __( 'Job not found.', 'wp-nextgen-migration' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( $job->to_public_array() );
	}

	public function cancel_job( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request['id'];
		$ok = $this->c->get( 'jobs' )->request_cancel( $id );
		Plugin::audit( 'job.cancel', $ok ? 'success' : 'rejected', 'job', (string) $id );
		if ( ! $ok ) {
			return new WP_Error( 'wpngm_not_cancellable', __( 'The job is not running or queued.', 'wp-nextgen-migration' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response( array( 'cancel_requested' => true ) );
	}

	public function run_maintenance(): WP_REST_Response {
		$jobs = $this->c->get( 'jobs' );
		if ( $jobs->has_active( MaintenanceHandler::TYPE ) ) {
			return new WP_REST_Response( array( 'queued' => false, 'message' => __( 'Maintenance is already queued or running.', 'wp-nextgen-migration' ) ), 409 );
		}
		$job = $jobs->create( MaintenanceHandler::TYPE, array(), get_current_user_id(), 50, 2 );
		Plugin::audit( 'maintenance.queue', 'success', 'job', (string) $job->id );
		$this->c->get( 'worker' )->kick();
		return new WP_REST_Response( array( 'queued' => true, 'job' => $job->to_public_array() ), 202 );
	}

	public function logs( WP_REST_Request $request ): WP_REST_Response {
		$q = Validator::validate(
			$request->get_query_params(),
			array(
				'level'    => array( 'type' => 'enum', 'values' => array( 'debug', 'info', 'notice', 'warning', 'error', 'critical' ) ),
				'channel'  => array( 'type' => 'slug' ),
				'job_id'   => array( 'type' => 'int', 'min' => 1 ),
				'search'   => array( 'type' => 'string', 'max' => 200 ),
				'page'     => array( 'type' => 'int', 'min' => 1, 'default' => 1 ),
				'per_page' => array( 'type' => 'int', 'min' => 1, 'max' => 200, 'default' => 50 ),
			),
			true
		);
		$res = WpdbLogWriter::query( $q, $q['page'], $q['per_page'] );
		$out = new WP_REST_Response( $res['rows'] );
		$out->header( 'X-WP-Total', (string) $res['total'] );
		return $out;
	}

	public function audit( WP_REST_Request $request ): WP_REST_Response {
		$q   = Validator::validate(
			$request->get_query_params(),
			array(
				'search'   => array( 'type' => 'string', 'max' => 200, 'default' => '' ),
				'page'     => array( 'type' => 'int', 'min' => 1, 'default' => 1 ),
				'per_page' => array( 'type' => 'int', 'min' => 1, 'max' => 200, 'default' => 50 ),
			),
			true
		);
		$res = WpdbAuditStore::query( $q['search'], $q['page'], $q['per_page'] );
		$out = new WP_REST_Response( $res['rows'] );
		$out->header( 'X-WP-Total', (string) $res['total'] );
		return $out;
	}

	public function verify_audit(): WP_REST_Response {
		$result = $this->c->get( 'audit' )->verify();
		Plugin::audit( 'audit.verify', $result['valid'] ? 'success' : 'tampered', 'audit_log', '', array( 'checked' => $result['checked'] ) );
		return new WP_REST_Response( $result );
	}

	public function backups( WP_REST_Request $request ): WP_REST_Response {
		$q   = Validator::validate(
			$request->get_query_params(),
			array(
				'status'   => array( 'type' => 'enum', 'values' => array( 'pending', 'running', 'verifying', 'completed', 'failed', 'cancelled' ) ),
				'search'   => array( 'type' => 'string', 'max' => 100 ),
				'page'     => array( 'type' => 'int', 'min' => 1, 'default' => 1 ),
				'per_page' => array( 'type' => 'int', 'min' => 1, 'max' => 100, 'default' => 25 ),
			),
			true
		);
		$res = $this->c->get( 'backups' )->list( $q, $q['page'], $q['per_page'] );
		$out = new WP_REST_Response( array_map( array( BackupRepository::class, 'to_public' ), $res['rows'] ) );
		$out->header( 'X-WP-Total', (string) $res['total'] );
		return $out;
	}

	public function create_backup( WP_REST_Request $request ): WP_REST_Response {
		$res = $this->c->get( 'backup_service' )->request( (array) $request->get_json_params(), get_current_user_id(), 'api' );
		return new WP_REST_Response(
			array(
				'backup' => BackupRepository::to_public( $res['backup'] ),
				'job_id' => $res['job_id'],
			),
			202
		);
	}

	public function backup( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( BackupRepository::to_public( $this->c->get( 'backup_service' )->get( (string) $request['uuid'] ) ) );
	}

	public function verify_backup( WP_REST_Request $request ): WP_REST_Response {
		$job_id = $this->c->get( 'backup_service' )->request_verify( (string) $request['uuid'], get_current_user_id() );
		return new WP_REST_Response( array( 'job_id' => $job_id ), 202 );
	}

	public function protect_backup( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( BackupRepository::to_public( $this->c->get( 'backup_service' )->set_protected( (string) $request['uuid'], true ) ) );
	}

	public function unprotect_backup( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( BackupRepository::to_public( $this->c->get( 'backup_service' )->set_protected( (string) $request['uuid'], false ) ) );
	}

	public function delete_backup( WP_REST_Request $request ): WP_REST_Response {
		$q = Validator::validate( $request->get_query_params(), array( 'confirm_last' => array( 'type' => 'bool', 'default' => false ) ), true );
		$this->c->get( 'backup_service' )->delete( (string) $request['uuid'], (bool) $q['confirm_last'] );
		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	public function imports(): WP_REST_Response {
		return new WP_REST_Response( array_map( array( ImportRepository::class, 'to_public' ), $this->c->get( 'imports' )->recent( 20 ) ) );
	}

	public function start_import( WP_REST_Request $request ): WP_REST_Response {
		$in  = Validator::validate(
			(array) $request->get_json_params(),
			array(
				'filename' => array( 'type' => 'string', 'min' => 1, 'max' => 255, 'required' => true ),
				'size'     => array( 'type' => 'int', 'min' => 1, 'required' => true ),
			)
		);
		$row = $this->c->get( 'import_service' )->start_upload( (string) $in['filename'], (int) $in['size'], get_current_user_id() );
		return new WP_REST_Response( array_merge( ImportRepository::to_public( $row ), array( 'max_chunk' => ImportService::MAX_CHUNK ) ), 201 );
	}

	public function import( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( ImportRepository::to_public( $this->c->get( 'import_service' )->get( (string) $request['uuid'] ) ) );
	}

	/** Raw chunk body; headers X-WPNGM-Offset and X-WPNGM-Chunk-SHA256. */
	public function import_chunk( WP_REST_Request $request ): WP_REST_Response {
		$offset = (string) $request->get_header( 'x_wpngm_offset' );
		$sha    = (string) $request->get_header( 'x_wpngm_chunk_sha256' );
		if ( ! preg_match( '/^\d{1,18}$/', $offset ) || ! preg_match( '/^[0-9a-f]{64}$/i', $sha ) ) {
			throw new ValidationException( array( 'headers' => 'X-WPNGM-Offset and X-WPNGM-Chunk-SHA256 headers are required.' ) );
		}
		$row = $this->c->get( 'import_service' )->put_chunk( (string) $request['uuid'], (int) $offset, (string) $request->get_body(), $sha );
		return new WP_REST_Response( ImportRepository::to_public( $row ) );
	}

	public function server_files(): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'import_service' )->server_files() );
	}

	public function import_server_file( WP_REST_Request $request ): WP_REST_Response {
		$in = Validator::validate( (array) $request->get_json_params(), array( 'name' => array( 'type' => 'string', 'min' => 1, 'max' => 255, 'required' => true ) ) );
		return new WP_REST_Response( ImportRepository::to_public( $this->c->get( 'import_service' )->start_server_file( (string) $in['name'], get_current_user_id() ) ), 201 );
	}

	public function unlock_import( WP_REST_Request $request ): WP_REST_Response {
		$in = Validator::validate( (array) $request->get_json_params(), array( 'passphrase' => array( 'type' => 'string', 'max' => 1024, 'default' => '' ) ) );
		return new WP_REST_Response( ImportRepository::to_public( $this->c->get( 'import_service' )->unlock( (string) $request['uuid'], (string) $in['passphrase'], get_current_user_id() ) ), 202 );
	}

	public function discard_import( WP_REST_Request $request ): WP_REST_Response {
		$this->c->get( 'import_service' )->discard( (string) $request['uuid'] );
		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	public function migration_preflight( WP_REST_Request $request ): WP_REST_Response {
		$res = $this->c->get( 'migration_service' )->preflight( (string) $request['uuid'], (array) $request->get_json_params() );
		return new WP_REST_Response(
			array(
				'ok'     => $res['ok'],
				'checks' => $res['checks'],
				'tables' => $res['plan']['tables'] ?? array(),
			)
		);
	}

	public function start_migration( WP_REST_Request $request ): WP_REST_Response {
		$job_id = $this->c->get( 'migration_service' )->start( (string) $request['uuid'], (array) $request->get_json_params(), get_current_user_id() );
		return new WP_REST_Response( array( 'job_id' => $job_id ), 202 );
	}

	public function backup_contents( WP_REST_Request $request ): WP_REST_Response {
		$q = Validator::validate( $request->get_query_params(), array( 'prefix' => array( 'type' => 'string', 'max' => 1024, 'default' => '' ) ), true );
		return new WP_REST_Response( $this->c->get( 'restore_service' )->contents( (string) $request['uuid'], (string) $q['prefix'] ) );
	}

	public function restore_preflight( WP_REST_Request $request ): WP_REST_Response {
		$res = $this->c->get( 'restore_service' )->preflight( (string) $request['uuid'], (array) $request->get_json_params() );
		return new WP_REST_Response(
			array(
				'ok'     => $res['ok'],
				'checks' => $res['checks'],
				'tables' => $res['plan']['tables'] ?? array(),
			)
		);
	}

	public function start_restore( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'restore_service' )->start( (string) $request['uuid'], (array) $request->get_json_params(), get_current_user_id() ), 202 );
	}

	public function schedules(): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'schedules' )->all() );
	}

	public function create_schedule( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'schedules' )->create( (array) $request->get_json_params() ), 201 );
	}

	public function update_schedule( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'schedules' )->update( (int) $request['id'], (array) $request->get_json_params() ) );
	}

	public function delete_schedule( WP_REST_Request $request ): WP_REST_Response {
		$this->c->get( 'schedules' )->delete( (int) $request['id'] );
		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	public function run_schedule( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( array( 'job_id' => $this->c->get( 'schedules' )->run_now( (int) $request['id'] ) ), 202 );
	}

	public function health(): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'health' )->evaluate() );
	}

	public function destinations(): WP_REST_Response {
		$s     = $this->c->get( 'storage' );
		$types = array();
		foreach ( StorageService::TYPES as $k => $t ) {
			$types[ $k ] = array(
				'label'     => $t['label'],
				'config'    => array_keys( $t['config'] ),
				'secrets'   => array_keys( $t['secrets'] ),
				'available' => 'sftp' !== $k || SftpAdapter::available(),
			);
		}
		$can = Capabilities::current_user_can( Capabilities::SETTINGS );
		return new WP_REST_Response(
			array(
				// Users who may only run backups see names and status, not configuration.
				'destinations' => $can ? $s->all() : array_map( static fn( $d ) => array_intersect_key( $d, array_flip( array( 'id', 'name', 'type', 'enabled', 'label', 'last_status' ) ) ), $s->all() ),
				'types'        => $types,
				'redirect_uri' => StorageService::oauth_redirect_uri(),
				'site'         => StorageService::site_slug(),
			)
		);
	}

	public function create_destination( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'storage' )->save( null, (array) $request->get_json_params() ), 201 );
	}

	public function update_destination( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'storage' )->save( (int) $request['id'], (array) $request->get_json_params() ) );
	}

	public function delete_destination( WP_REST_Request $request ): WP_REST_Response {
		$this->c->get( 'storage' )->delete( (int) $request['id'] );
		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	public function test_destination( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'storage' )->test( (int) $request['id'] ) );
	}

	public function connect_destination( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( array( 'url' => $this->c->get( 'storage' )->oauth_start( (int) $request['id'], get_current_user_id() ) ) );
	}

	public function remote_backups( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'storage' )->remote_backups( (int) $request['id'] ) );
	}

	public function download_remote( WP_REST_Request $request ): WP_REST_Response {
		$row = $this->c->get( 'storage' )->queue_download( (int) $request['id'], (string) $request['site'], (string) $request['buuid'], get_current_user_id() );
		return new WP_REST_Response( ImportRepository::to_public( $row ), 202 );
	}

	public function delete_remote( WP_REST_Request $request ): WP_REST_Response {
		$this->c->get( 'storage' )->delete_remote( (int) $request['id'], (string) $request['site'], (string) $request['buuid'] );
		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	public function backup_copies( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'storage' )->copies( (string) $request['uuid'] ) );
	}

	public function copy_backup( WP_REST_Request $request ): WP_REST_Response {
		$in = Validator::validate( (array) $request->get_json_params(), array( 'destination_id' => array( 'type' => 'int', 'min' => 1, 'required' => true ) ) );
		return new WP_REST_Response( $this->c->get( 'storage' )->queue_upload( (string) $request['uuid'], (int) $in['destination_id'], get_current_user_id() ), 202 );
	}

	public function migration_state(): WP_REST_Response {
		return new WP_REST_Response( $this->c->get( 'migration_service' )->state() );
	}

	public function undo_migration(): WP_REST_Response {
		return new WP_REST_Response( array( 'job_id' => $this->c->get( 'migration_service' )->undo( get_current_user_id() ) ), 202 );
	}

	public function finalize_migration(): WP_REST_Response {
		$this->c->get( 'migration_service' )->finalize();
		return new WP_REST_Response( array( 'finalized' => true ) );
	}

	/** Server cron: curl -X POST -H "X-WPNGM-Worker-Key: <secret>" https://site/wp-json/wp-nextgen-migration/v1/worker/run */
	public function worker_permission( WP_REST_Request $request ): bool|WP_Error {
		$ip = RequestGuard::client_ip();
		if ( ! $this->c->get( 'rate_limiter' )->hit( 'rest:worker', $ip, 30, 60 ) ) {
			return new WP_Error( 'wpngm_rate_limited', 'Too many requests.', array( 'status' => 429 ) );
		}
		$key = (string) $request->get_header( 'x_wpngm_worker_key' );
		if ( ! $this->c->get( 'worker' )->verify_cron_secret( $key ) ) {
			$this->c->get( 'logger' )->warning( 'api', 'Rejected worker request with an invalid key.', array( 'ip' => $ip ) );
			return new WP_Error( 'rest_forbidden', 'Invalid worker key.', array( 'status' => 403 ) );
		}
		return true;
	}

	public function worker_run(): WP_REST_Response {
		$steps = $this->c->get( 'worker' )->run( 'server-cron' );
		return new WP_REST_Response( array( 'steps' => $steps ) );
	}
}
