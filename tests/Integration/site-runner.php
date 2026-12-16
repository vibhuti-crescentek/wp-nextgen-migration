<?php
/**
 * Runs one migration-test step inside a SECOND disposable WordPress install
 * (separate process, database, prefix and URL). Used by MigrationTest.
 *
 *   WPNGM_WP_PATH=/path/to/site-b WPNGM_I_UNDERSTAND_THIS_DB_IS_DISPOSABLE=1 \
 *     php site-runner.php <command> [args...]
 *
 * Prints one line "WPNGM-RESULT: {json}". Never point this at a real site.
 */

declare(strict_types=1);

use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Import\ImportRepository;
use WPNextGenMigration\Migration\Db;
use WPNextGenMigration\Migration\MigrationState;
use WPNextGenMigration\Scheduler\Job;

$wpngm_wp_path = getenv( 'WPNGM_WP_PATH' );
if ( ! $wpngm_wp_path || ! is_file( $wpngm_wp_path . '/wp-config.php' ) || ! getenv( 'WPNGM_I_UNDERSTAND_THIS_DB_IS_DISPOSABLE' ) ) {
	fwrite( STDERR, "Refusing to run: disposable WordPress path and confirmation required.\n" );
	exit( 1 );
}
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once $wpngm_wp_path . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ( ! is_plugin_active( 'wp-nextgen-migration/wp-nextgen-migration.php' ) ) {
	$r = activate_plugin( 'wp-nextgen-migration/wp-nextgen-migration.php' );
	if ( is_wp_error( $r ) ) {
		fwrite( STDERR, $r->get_error_message() );
		exit( 1 );
	}
}
if ( ! did_action( 'wpngm_loaded' ) ) {
	Plugin::boot();
}
$c = Plugin::container();
$c->get( 'settings' )->update( array( 'loopback_enabled' => false ) );
$admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admin ? $admin[0]->ID : 0 );

/** Run queued jobs until $job_id and everything it queued are finished. */
function wpngm_run_jobs( int $job_id, ?callable $between = null ): Job {
	$c      = Plugin::container();
	$runner = $c->get( 'runner' );
	for ( $i = 0; $i < 50000; $i++ ) {
		$job = $c->get( 'jobs' )->find( $job_id );
		if ( $between ) {
			$between( $job );
		}
		$active = false;
		foreach ( $c->get( 'jobs' )->recent( 10 ) as $j ) {
			$active = $active || ! $j->is_terminal();
		}
		if ( $job->is_terminal() && ! $active ) {
			return $job;
		}
		$runner->run( 0.05 );
	}
	throw new RuntimeException( 'Jobs did not finish.' );
}

function wpngm_upload_dir(): string {
	return str_replace( '\\', '/', wp_get_upload_dir()['basedir'] );
}

function wpngm_hash( string $path ): ?string {
	return is_file( $path ) ? hash_file( 'sha256', $path ) : null;
}

$cmd    = $argv[1] ?? '';
$result = array();

try {
	switch ( $cmd ) {
		case 'baseline':
			$c->get( 'settings' )->update( array( 'log_retention_days' => 77 ) );
			update_option( 'blogname', 'Site B' );
			wp_insert_post( array( 'post_title' => 'B ONLY POST', 'post_status' => 'publish', 'post_content' => 'only on site B' ) );
			wp_mkdir_p( wpngm_upload_dir() . '/mig' );
			file_put_contents( wpngm_upload_dir() . '/b-only.txt', 'B only' );
			file_put_contents( wpngm_upload_dir() . '/mig/overwrite.txt', 'B version' );
			$res               = $c->get( 'backup_service' )->request( array( 'type' => 'database', 'encrypt' => true ), get_current_user_id() );
			$job               = wpngm_run_jobs( $res['job_id'] );
			$result['backup']  = $job->status;
			$result['message'] = $job->message;
			break;

		case 'import':
			list( , , $tar, $wrong, $right ) = $argv;
			$svc  = $c->get( 'import_service' );
			$size = (int) filesize( $tar );
			$row  = $svc->start_upload( basename( $tar ), $size, get_current_user_id() );
			$fh   = fopen( $tar, 'rb' );
			$csz  = 1048576;
			$read = static function ( int $off, int $len ) use ( $fh ): string {
				fseek( $fh, $off );
				return (string) fread( $fh, $len );
			};
			$events = array();
			// Out-of-order chunk: refused with the offset to resume from.
			try {
				$d = $read( $csz, $csz );
				$svc->put_chunk( $row['uuid'], $csz, $d, hash( 'sha256', $d ) );
			} catch ( BackupException $e ) {
				$events[] = 'out_of_order:' . $e->reason;
			}
			// Corrupted in transit: refused.
			try {
				$d = $read( 0, $csz );
				$svc->put_chunk( $row['uuid'], 0, $d . 'x', hash( 'sha256', $d ) );
			} catch ( BackupException $e ) {
				$events[] = 'bad_checksum:' . $e->reason;
			}
			for ( $off = 0; $off < $size; $off += $csz ) {
				$d = $read( $off, $csz );
				$svc->put_chunk( $row['uuid'], $off, $d, hash( 'sha256', $d ) );
				if ( 0 === $off ) {
					$svc->put_chunk( $row['uuid'], 0, $d, hash( 'sha256', $d ) ); // Duplicate retry: accepted, no effect.
					$events[] = 'duplicate_ok';
				}
			}
			fclose( $fh );
			$row = $svc->get( $row['uuid'] );
			wpngm_run_jobs( (int) $row['job_id'] );
			$row                = $svc->get( $row['uuid'] );
			$result['extracted'] = $row['status'];
			try {
				$svc->unlock( $row['uuid'], $wrong, get_current_user_id() );
			} catch ( BackupException $e ) {
				$events[] = 'wrong_passphrase:' . $e->reason;
			}
			$row = $svc->unlock( $row['uuid'], $right, get_current_user_id() );
			$job = wpngm_run_jobs( (int) $row['job_id'] );
			$row = $svc->get( $row['uuid'] );
			$result += array(
				'status'      => $row['status'],
				'error'       => $row['error'],
				'backup_uuid' => $row['backup_uuid'],
				'job'         => $job->message,
				'events'      => $events,
				'upload_gone' => ! file_exists( \WPNextGenMigration\Core\Paths::dir( 'imports' ) . '/upload-' . $row['uuid'] . '.tar' ),
			);
			$b = $c->get( 'backups' )->find_by_uuid( (string) $row['backup_uuid'] );
			$result['backup'] = $b ? array( 'verified' => $b['verified'], 'portable' => $b['portable'], 'source' => $b['source_site'], 'has_key_material' => '' !== (string) $b['key_material'] ) : null;
			break;

		case 'preflight':
			$res = $c->get( 'migration_service' )->preflight( $argv[2], array() );
			$result = array( 'ok' => $res['ok'], 'checks' => $res['checks'] );
			break;

		case 'migrate':
			$mode = $argv[3] ?? 'normal';
			$svc  = $c->get( 'migration_service' );
			try {
				$svc->start( $argv[2], array(), get_current_user_id() );
			} catch ( \WPNextGenMigration\Security\ValidationException $e ) {
				$result['unconfirmed'] = array_keys( $e->errors() );
			}
			$id      = $svc->start( $argv[2], array( 'confirm' => 'MIGRATE' ), get_current_user_id() );
			$did     = false;
			$between = static function ( Job $job ) use ( $mode, &$did, $c ): void {
				if ( $did || $job->is_terminal() ) {
					return;
				}
				$phase = $job->checkpoint['phase'] ?? '';
				if ( 'tamper' === $mode && 'finalize' === $phase ) {
					global $wpdb;
					$wpdb->query( "DELETE FROM {$wpdb->prefix}fixture_custom ORDER BY id LIMIT 1" );
					$did = true;
				}
				if ( 'cancel' === $mode && 'files' === $phase && ( $job->checkpoint['files']['count'] ?? 0 ) > 0 ) {
					$c->get( 'jobs' )->request_cancel( $job->id );
					$did = true;
				}
			};
			$job = wpngm_run_jobs( $id, $between );
			$result += array(
				'status'  => $job->status,
				'message' => $job->message,
				'error'   => $job->error,
				'state'   => MigrationState::get()['status'] ?? null,
			);
			break;

		case 'undo':
			$job    = wpngm_run_jobs( $c->get( 'migration_service' )->undo( get_current_user_id() ) );
			$result = array( 'status' => $job->status, 'message' => $job->message, 'state' => MigrationState::get()['status'] ?? null );
			break;

		case 'finalize':
			$c->get( 'migration_service' )->finalize();
			$result = array( 'state' => MigrationState::get()['status'] ?? null );
			break;

		case 'inspect':
			global $wpdb;
			wp_cache_flush();
			$opt = static fn( string $n ) => $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $n ) );
			$roles  = @unserialize( (string) $opt( $wpdb->prefix . 'user_roles' ), array( 'allowed_classes' => false ) );
			$meta   = $wpdb->get_var( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'migfix_meta' LIMIT 1" );
			$up     = wpngm_upload_dir();
			$result = array(
				'home'             => $opt( 'home' ),
				'siteurl'          => $opt( 'siteurl' ),
				'blogname'         => $opt( 'blogname' ),
				'active_plugins'   => @unserialize( (string) $opt( 'active_plugins' ) ),
				'roles_key'        => is_array( $roles ),
				'admin_has_caps'   => is_array( $roles ) && ! empty( $roles['administrator']['capabilities']['wpngm_migrate'] ),
				'old_roles_key'    => null !== $opt( 'wp_user_roles' ),
				'cap_meta'         => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = '{$wpdb->prefix}capabilities'" ),
				'old_cap_meta'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = 'wp_capabilities'" ),
				'content'          => $wpdb->get_var( "SELECT post_content FROM {$wpdb->posts} WHERE post_title = 'MIGFIX POST'" ),
				'guid'             => $wpdb->get_var( "SELECT guid FROM {$wpdb->posts} WHERE post_title = 'MIGFIX POST'" ),
				'meta'             => false === @unserialize( (string) $meta ) ? 'UNSERIALIZABLE' : unserialize( (string) $meta, array( 'allowed_classes' => false ) ),
				'option'           => @unserialize( (string) $opt( 'migfix_option' ) ),
				'json'             => $opt( 'migfix_json' ),
				'b_only_post'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = 'B ONLY POST'" ),
				'custom_count'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}fixture_custom" ),
				'custom_checksum'  => (string) ( $wpdb->get_row( "CHECKSUM TABLE {$wpdb->prefix}fixture_custom", ARRAY_N )[1] ?? '' ),
				'retention'        => $c->get( 'settings' )->get( 'log_retention_days' ),
				'leftover_tables'  => array_merge( Db::tables_like( Db::STAGE ), Db::tables_like( Db::OLD ), Db::tables_like( Db::UNDO ) ),
				'old_tables'       => Db::tables_like( Db::OLD ),
				'files'            => array(
					'overwrite' => @file_get_contents( $up . '/mig/overwrite.txt' ),
					'a_only'    => wpngm_hash( $up . '/mig/a-only.bin' ),
					'b_only'    => @file_get_contents( $up . '/b-only.txt' ),
					'tmp_left'  => count( glob( $up . '/mig/*.wpngm-tmp' ) ?: array() ),
				),
				'state'            => MigrationState::get()['status'] ?? null,
				'rollback_dirs'    => count( glob( \WPNextGenMigration\Core\Paths::dir( 'rollback' ) . '/migration-*' ) ?: array() ),
				'jobs_table'       => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'jobs' ) ),
			);
			break;

		default:
			throw new InvalidArgumentException( 'Unknown command ' . $cmd );
	}
} catch ( \Throwable $e ) {
	$result['exception'] = get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine();
}
echo "\nWPNGM-RESULT: " . wp_json_encode( $result ) . "\n";
