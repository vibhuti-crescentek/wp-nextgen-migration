<?php
/**
 * Pre-migration compatibility checks and the migration plan.
 *
 * Every check reports pass / warn / fail with a plain-language message. A
 * migration can only start when nothing fails. Checks measure this server;
 * nothing is assumed.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Migration;

use WPNextGenMigration\Backup\BackupBrowser;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\Components;
use WPNextGenMigration\Backup\KeyResolver;
use WPNextGenMigration\Backup\Manifest;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Scheduler\JobRepository;

final class Preflight {

	public const RESERVE = 209715200;

	/** Collations that only exist on newer servers, with portable fallbacks (in order). */
	private const COLLATION_FALLBACKS = array(
		'utf8mb4_0900_ai_ci'    => array( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci' ),
		'utf8mb4_0900_as_ci'    => array( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci' ),
		'utf8mb4_0900_as_cs'    => array( 'utf8mb4_bin' ),
		'utf8mb4_0900_bin'      => array( 'utf8mb4_bin' ),
		'utf8mb4_uca1400_ai_ci' => array( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci' ),
		'utf8mb4_uca1400_as_ci' => array( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci' ),
		'utf8mb4_uca1400_as_cs' => array( 'utf8mb4_bin' ),
		'utf8mb4_uca1400_ai_cs' => array( 'utf8mb4_bin' ),
	);

	public function __construct( private BackupRepository $backups, private KeyResolver $keys, private JobRepository $jobs ) {
	}

	/** This site, as a migration destination. @return array<string, string> */
	public static function destination(): array {
		global $wpdb;
		return array(
			'home'        => home_url(),
			'siteurl'     => site_url(),
			'abspath'     => str_replace( '\\', '/', ABSPATH ),
			'content_dir' => str_replace( '\\', '/', WP_CONTENT_DIR ),
			'uploads_dir' => str_replace( '\\', '/', wp_get_upload_dir()['basedir'] ),
			'prefix'      => (string) $wpdb->prefix,
		);
	}

	/**
	 * @param array<string, mixed> $backup
	 * @param array{components?: list<string>, tables?: list<string>|null, paths?: list<string>, mode?: string, pre_backup?: bool, acknowledge_no_recent_backup?: bool} $opts
	 * @return array{ok: bool, checks: list<array{id: string, status: string, message: string}>, plan: array<string, mixed>|null}
	 */
	public function run( array $backup, array $opts ): array {
		global $wpdb;
		$restore = 'restore' === ( $opts['mode'] ?? 'migrate' );
		$checks  = array();
		$add    = static function ( string $id, string $status, string $message ) use ( &$checks ): void {
			$checks[] = compact( 'id', 'status', 'message' );
		};

		// 1. The package itself.
		$m = null;
		if ( BackupRepository::COMPLETED !== $backup['status'] || ! $backup['verified'] ) {
			$add( 'package', 'fail', __( 'The backup is not complete and verified. Verify it first; an unverified backup is never applied.', 'wp-nextgen-migration' ) );
		} else {
			try {
				$m = Manifest::read( BackupHandler::backup_dir( $backup['uuid'] ), $this->keys->signer_for( $backup ) );
				$add( 'package', 'pass', sprintf( /* translators: %s: site URL */ __( 'Package verified, created on %s.', 'wp-nextgen-migration' ), (string) ( $m['site']['home'] ?? '?' ) ) );
			} catch ( \Throwable $e ) {
				$add( 'package', 'fail', __( 'The backup cannot be authenticated: ', 'wp-nextgen-migration' ) . $e->getMessage() );
			}
		}
		// Incremental/differential: every backup of the chain must be present, verified and readable.
		$chain = $m ? $this->backups->chain( $backup ) : array();
		if ( $m && count( $chain ) > 1 ) {
			$broken = null;
			if ( 'full' !== ( $chain[0]['mode'] ?? 'full' ) ) {
				$broken = __( 'its full base backup is missing', 'wp-nextgen-migration' );
			}
			foreach ( array_slice( $chain, 0, -1 ) as $member ) {
				if ( null !== $broken ) {
					break;
				}
				if ( BackupRepository::COMPLETED !== $member['status'] || ! $member['verified'] ) {
					$broken = sprintf( /* translators: %s: date */ __( 'the backup of %s it builds on is not verified', 'wp-nextgen-migration' ), $member['created_at'] );
					continue;
				}
				try {
					Manifest::read( BackupHandler::backup_dir( $member['uuid'] ), $this->keys->signer_for( $member ) );
				} catch ( \Throwable $e ) {
					$broken = sprintf( /* translators: %s: date */ __( 'the backup of %s it builds on cannot be read', 'wp-nextgen-migration' ), $member['created_at'] );
				}
			}
			if ( null !== $broken ) {
				$add( 'chain', 'fail', sprintf( /* translators: %s: reason */ __( 'This is an incremental backup, but %s.', 'wp-nextgen-migration' ), $broken ) );
				$m = null;
			} else {
				$add( 'chain', 'pass', sprintf( /* translators: %d: number of backups */ __( 'Incremental chain of %d backups is complete; files are applied in order.', 'wp-nextgen-migration' ), count( $chain ) ) );
			}
		}
		if ( ! $m ) {
			return array( 'ok' => false, 'checks' => $checks, 'plan' => null );
		}
		$src  = (array) $m['site'];
		$dest = self::destination();

		// 2. What will be migrated.
		$available  = array_values( array_intersect( (array) $m['components'], Components::ALL ) );
		$requested  = isset( $opts['components'] ) ? (array) $opts['components'] : $available;
		$components = array_values( array_diff( array_intersect( $requested, $available ), array( Components::CONFIG ) ) );
		$missing    = array_diff( $requested, $available, array( Components::CONFIG ) );
		if ( $missing ) {
			$add( 'components', 'fail', sprintf( /* translators: %s: list */ __( 'The package does not contain: %s.', 'wp-nextgen-migration' ), implode( ', ', $missing ) ) );
		} elseif ( ! $components ) {
			$add( 'components', 'fail', __( 'Nothing selected to migrate.', 'wp-nextgen-migration' ) );
		} else {
			$add(
				'components',
				'pass',
				sprintf(
					/* translators: %s: list */
					$restore ? __( 'Will restore: %s. This site\'s wp-config.php is never changed.', 'wp-nextgen-migration' ) : __( 'Will migrate: %s. This site\'s wp-config.php is never changed.', 'wp-nextgen-migration' ),
					implode( ', ', $components )
				)
			);
		}
		$with_db   = in_array( Components::DATABASE, $components, true ) && ! empty( $m['database'] );
		$src_tables = $with_db ? array_values( (array) $m['database']['tables'] ) : array();
		if ( $with_db && isset( $opts['tables'] ) && null !== $opts['tables'] ) {
			$unknown = array_diff( (array) $opts['tables'], $src_tables );
			if ( $unknown ) {
				$add( 'tables', 'fail', sprintf( /* translators: %s: list */ __( 'Tables not in the package: %s.', 'wp-nextgen-migration' ), implode( ', ', $unknown ) ) );
			}
			$src_tables = array_values( array_intersect( $src_tables, (array) $opts['tables'] ) );
		}

		$paths = array();
		if ( ! empty( $opts['paths'] ) ) {
			$file_aliases = array_keys( Components::roots( array_values( array_intersect( $components, Components::FILE_COMPONENTS ) ) ) );
			foreach ( (array) $opts['paths'] as $p ) {
				$alias = strstr( (string) $p, '/', true );
				try {
					$clean = \WPNextGenMigration\Security\PathGuard::sanitize_relative( (string) $p ) . ( str_ends_with( (string) $p, '/' ) ? '/' : '' );
				} catch ( \Throwable $e ) {
					$clean = null;
				}
				if ( null === $clean || false === $alias || ! in_array( $alias, $file_aliases, true ) ) {
					$add( 'paths', 'fail', sprintf( /* translators: %s: path */ __( 'Not a restorable path of the selected components: %s', 'wp-nextgen-migration' ), (string) $p ) );
					continue;
				}
				$paths[] = $clean;
			}
			if ( $paths ) {
				$counts = array_fill_keys( $paths, 0 );
				foreach ( $chain as $member ) {
					$mdir = BackupHandler::backup_dir( $member['uuid'] );
					foreach ( ( new BackupBrowser( $mdir, Manifest::read( $mdir, $this->keys->signer_for( $member ) ), $this->keys->keyring_for( $member ) ) )->count_matches( $paths ) as $p => $c ) {
						$counts[ $p ] += $c;
					}
				}
				$empty  = array_keys( array_filter( $counts, static fn( $c ) => 0 === $c ) );
				if ( $empty ) {
					$add( 'paths', 'fail', sprintf( /* translators: %s: list */ __( 'Nothing in the backup matches: %s', 'wp-nextgen-migration' ), implode( ', ', $empty ) ) );
				} else {
					$add( 'paths', 'pass', sprintf( /* translators: %d: files */ __( 'Only the selected paths are restored (%d files); other files are not touched.', 'wp-nextgen-migration' ), array_sum( $counts ) ) );
				}
			}
		}

		// 3. Environment.
		if ( ! empty( $src['multisite'] ) || is_multisite() ) {
			$add( 'multisite', 'fail', __( 'Multisite migrations are not supported yet.', 'wp-nextgen-migration' ) );
		}
		if ( version_compare( PHP_VERSION, (string) $src['php_version'], '<' ) && version_compare( (string) preg_replace( '/^(\d+\.\d+).*/', '$1', PHP_VERSION ), (string) preg_replace( '/^(\d+\.\d+).*/', '$1', (string) $src['php_version'] ), '<' ) ) {
			$add( 'php', 'warn', sprintf( /* translators: 1: source, 2: this */ __( 'The source ran PHP %1$s; this server runs %2$s. Some plugins or themes may need a newer PHP.', 'wp-nextgen-migration' ), $src['php_version'], PHP_VERSION ) );
		} else {
			$add( 'php', 'pass', sprintf( /* translators: %s: version */ __( 'PHP %s is compatible.', 'wp-nextgen-migration' ), PHP_VERSION ) );
		}
		global $wp_version;
		if ( $with_db && version_compare( (string) $wp_version, (string) $src['wp_version'], '<' ) ) {
			$add( 'wordpress', 'warn', sprintf( /* translators: 1: source, 2: this */ __( 'The source database is from WordPress %1$s, newer than this site\'s %2$s. Update WordPress here first (or migrate the core files too).', 'wp-nextgen-migration' ), $src['wp_version'], $wp_version ) );
		} else {
			$add( 'wordpress', 'pass', __( 'WordPress versions are compatible.', 'wp-nextgen-migration' ) );
		}

		$collations = array();
		if ( $with_db ) {
			$packet = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' ); // phpcs:ignore WordPress.DB
			if ( $packet < 4194304 ) {
				$add( 'packet', 'fail', sprintf( /* translators: %s: size */ __( 'The database server\'s max_allowed_packet is %s; at least 4 MB is needed. Ask your host to raise it.', 'wp-nextgen-migration' ), size_format( $packet ) ) );
			}
			$have = array_map( 'strtolower', (array) $wpdb->get_col( 'SHOW COLLATION', 0 ) ); // phpcs:ignore WordPress.DB
			if ( ! in_array( 'utf8mb4_general_ci', $have, true ) ) {
				$add( 'charset', 'fail', __( 'The database server does not support utf8mb4.', 'wp-nextgen-migration' ) );
			}
			foreach ( self::COLLATION_FALLBACKS as $c => $fallbacks ) {
				if ( ! in_array( $c, $have, true ) ) {
					foreach ( $fallbacks as $f ) {
						if ( in_array( $f, $have, true ) ) {
							$collations[ $c ] = $f;
							break;
						}
					}
				}
			}
			$add( 'collation', 'pass', $collations ? __( 'Collations this server lacks will be converted to compatible ones.', 'wp-nextgen-migration' ) : __( 'Collations are compatible.', 'wp-nextgen-migration' ) );

			$too_long = array();
			foreach ( $src_tables as $t ) {
				$suffix = str_starts_with( $t, (string) $src['table_prefix'] ) ? substr( $t, strlen( (string) $src['table_prefix'] ) ) : null;
				if ( null === $suffix || strlen( $dest['prefix'] . $suffix ) > 64 || strlen( Db::UNDO . $suffix ) > 64 ) {
					$too_long[] = $t;
				}
			}
			if ( $too_long ) {
				$add( 'tables', 'fail', sprintf( /* translators: %s: list */ __( 'These table names cannot be migrated (prefix mismatch or name too long): %s.', 'wp-nextgen-migration' ), implode( ', ', array_slice( $too_long, 0, 10 ) ) ) );
			}
			if ( $src['table_prefix'] !== $dest['prefix'] ) {
				$add( 'prefix', 'pass', sprintf( /* translators: 1: old, 2: new */ __( 'Table prefix will be converted from %1$s to %2$s.', 'wp-nextgen-migration' ), $src['table_prefix'], $dest['prefix'] ) );
			}
			if ( $restore ) {
				$add( 'data_loss', 'warn', sprintf( /* translators: %s: date */ __( 'The restored tables return to their state of %s UTC: posts, comments, orders, users and settings changed since then will be lost (they are kept in the undo data until you finalize).', 'wp-nextgen-migration' ), (string) $backup['created_at'] ) );
			} else {
				$add( 'users', 'warn', __( 'The database (including users) will be replaced. Afterwards, log in with an administrator account from the source site.', 'wp-nextgen-migration' ) );
			}
		}

		// 4. Space and permissions.
		$need = self::RESERVE;
		foreach ( (array) $m['parts'] as $p ) {
			if ( 'files' === $p['role'] || ( $with_db && 'database' === $p['role'] ) ) {
				$need += (int) ( $p['plain_bytes'] ?? 0 );
			}
		}
		$free = @disk_free_space( WP_CONTENT_DIR ); // phpcs:ignore
		if ( false !== $free && $free < $need ) {
			$add( 'disk', 'fail', sprintf( /* translators: 1: needed, 2: free */ __( 'About %1$s of free disk space is needed; %2$s is free.', 'wp-nextgen-migration' ), size_format( $need ), size_format( (int) $free ) ) );
		} else {
			$add( 'disk', 'pass', __( 'Enough disk space.', 'wp-nextgen-migration' ) );
		}
		$roots    = Components::roots( array_values( array_intersect( $components, Components::FILE_COMPONENTS ) ) );
		$readonly = array_keys( array_filter( $roots, static fn( $dir ) => ! wp_is_writable( $dir ) ) );
		if ( $readonly ) {
			$add( 'writable', 'fail', sprintf( /* translators: %s: list */ __( 'These folders are not writable: %s.', 'wp-nextgen-migration' ), implode( ', ', $readonly ) ) );
		}

		// 5. Safety state.
		if ( $this->backups->has_active() || $this->jobs->has_active( MigrationHandler::TYPE ) || $this->jobs->has_active( RollbackHandler::TYPE ) ) {
			$add( 'busy', 'fail', __( 'A backup, migration or undo is running. Wait for it to finish.', 'wp-nextgen-migration' ) );
		}
		if ( MigrationState::has_undo_data() ) {
			$add( 'previous', 'fail', __( 'The previous migration can still be undone. Keep it (finalize) or undo it before starting another migration.', 'wp-nextgen-migration' ) );
		}
		$recent = $this->recent_local_backup();
		if ( $restore && ! empty( $opts['pre_backup'] ) ) {
			$add( 'safety_backup', 'pass', __( 'A verified backup of the current site will be created first; the restore only starts if it succeeds.', 'wp-nextgen-migration' ) );
		} elseif ( $recent ) {
			$add( 'safety_backup', 'pass', sprintf( /* translators: %s: date */ __( 'A verified backup of this site exists (%s UTC).', 'wp-nextgen-migration' ), $recent ) );
		} elseif ( ! empty( $opts['acknowledge_no_recent_backup'] ) ) {
			$add( 'safety_backup', 'warn', __( 'No verified backup of this site from the last 24 hours. You chose to continue; the built-in undo is your only way back.', 'wp-nextgen-migration' ) );
		} else {
			$add( 'safety_backup', 'fail', __( 'Create a verified backup of this site first (or explicitly accept the risk). The migration replaces this site\'s content.', 'wp-nextgen-migration' ) );
		}

		$plan = array(
			'backup_id'   => (int) $backup['id'],
			'components'  => $components,
			'tables'      => $with_db ? $src_tables : array(),
			'all_tables'  => $with_db && count( $src_tables ) === count( (array) $m['database']['tables'] ),
			'rows'        => $with_db ? array_intersect_key( (array) $m['database']['rows'], array_flip( $src_tables ) ) : array(),
			'source'      => array(
				'home'        => (string) $src['home'],
				'siteurl'     => (string) $src['siteurl'],
				'abspath'     => (string) ( $src['abspath'] ?? '' ),
				'content_dir' => (string) ( $src['content_dir'] ?? '' ),
				'uploads_dir' => (string) ( $src['uploads_dir'] ?? '' ),
				'prefix'      => (string) $src['table_prefix'],
			),
			'destination' => $dest,
			'collations'  => $collations,
			'mode'        => $restore ? 'restore' : 'migrate',
			'paths'       => $paths,
			// Backups whose files are applied in order (the chain of an incremental backup).
			'file_sources' => array_map( static fn( $b ) => (int) $b['id'], $chain ),
		);
		$replacements = count( SearchReplace::for_sites( $plan['source'], $dest )->pairs() );
		$add( 'replace', 'pass', $replacements ? sprintf( /* translators: 1: old URL, 2: new URL */ __( 'URLs and paths will be rewritten from %1$s to %2$s (serialized data is handled safely).', 'wp-nextgen-migration' ), $src['home'], $dest['home'] ) : __( 'Same URLs and paths: no replacement needed.', 'wp-nextgen-migration' ) );

		$ok = ! array_filter( $checks, static fn( $c ) => 'fail' === $c['status'] );
		return array( 'ok' => $ok, 'checks' => $checks, 'plan' => $plan );
	}

	private function recent_local_backup(): ?string {
		global $wpdb;
		$t = \WPNextGenMigration\Database\Schema::table( 'backups' );
		// phpcs:ignore WordPress.DB
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM {$t} WHERE status = 'completed' AND verified = 1 AND portable = 0 AND trigger_source <> 'import' AND components LIKE %s AND created_at >= %s ORDER BY created_at DESC LIMIT 1", '%"database"%', gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		return $v ? (string) $v : null;
	}
}
