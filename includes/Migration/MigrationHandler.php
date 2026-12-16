<?php
/**
 * Job handler for "migration.apply": applies a verified backup package to
 * this site, moving it to this site's URLs, paths and table prefix.
 *
 * Phases (all resumable; checkpoint in the job):
 *   verify     full BackupVerifier pass (an unverified package is never applied)
 *   database   SQL → staging tables (wpngmstg_*), URLs/paths rewritten, prefix mapped
 *   transform  prefix-dependent keys, site URLs, keep this plugin active and usable
 *   files      files written via temp file + rename; every overwritten file is moved
 *              to the rollback folder first and journaled
 *   swap       row counts checked, plugin settings carried over, then ONE atomic
 *              RENAME TABLE: live → wpngmold_*, staging → live
 *   finalize   caches/rewrite rules flushed, post-migration checks, report
 *
 * Until "swap" the live site's database is untouched. A failure at any point
 * queues an automatic rollback (see RollbackHandler); after success the
 * previous tables and files are kept so the migration can be undone until
 * the administrator finalizes it.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Migration;

use WPNextGenMigration\Archive\SegmentStream;
use WPNextGenMigration\Archive\TarReader;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\BackupVerifier;
use WPNextGenMigration\Backup\Components;
use WPNextGenMigration\Backup\IncrementalIndex;
use WPNextGenMigration\Backup\DatabaseExporter;
use WPNextGenMigration\Backup\KeyResolver;
use WPNextGenMigration\Backup\Manifest;
use WPNextGenMigration\Backup\VerificationException;
use WPNextGenMigration\Core\Capabilities;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\JobContext;
use WPNextGenMigration\Scheduler\JobHandler;
use WPNextGenMigration\Scheduler\JobRepository;
use WPNextGenMigration\Scheduler\LockManager;
use WPNextGenMigration\Scheduler\StepResult;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\PathGuard;
use WPNextGenMigration\Security\SecurityException;

final class MigrationHandler implements JobHandler {

	public const TYPE = 'migration.apply';

	public function __construct(
		private BackupRepository $backups,
		private KeyResolver $keys,
		private LockManager $locks,
		private JobRepository $jobs,
		private Logger $logger
	) {
	}

	public function type(): string {
		return self::TYPE;
	}

	public static function rollback_dir( int $job_id ): string {
		return Paths::dir( 'rollback' ) . '/migration-' . $job_id;
	}

	public function step( Job $job, JobContext $ctx ): StepResult {
		$plan   = (array) $job->payload['plan'];
		$backup = $this->backups->find( (int) $plan['backup_id'] );
		if ( ! $backup ) {
			return StepResult::fail( 'The package no longer exists.' );
		}
		$restore = 'restore' === ( $plan['mode'] ?? 'migrate' );
		// Rehearsal (dry run): the real verify + database import into staging,
		// a read-only check of every file, then everything is discarded. The live
		// site, the migration state and the undo data are never touched.
		$dry = ! empty( $plan['dry_run'] );

		// A pre-restore backup of the current site must finish (and pass) first.
		// Checked before taking the backup lock, which that backup job needs.
		if ( ! empty( $plan['after_job'] ) && ! isset( $job->checkpoint['phase'] ) ) {
			$pre = $this->jobs->find( (int) $plan['after_job'] );
			if ( $pre && ! $pre->is_terminal() ) {
				return StepResult::wait( 10, array(), 'Waiting for the safety backup of the current site to finish.' );
			}
			if ( ! $pre || Job::COMPLETED !== $pre->status ) {
				return StepResult::fail( 'The safety backup of the current site did not complete, so nothing was changed: ' . (string) ( $pre->error ?? 'job missing' ) );
			}
		}
		$owner = 'job-' . $job->id;
		if ( ! $this->locks->refresh( BackupHandler::LOCK, $owner, BackupHandler::LOCK_TTL ) && ! $this->locks->acquire( BackupHandler::LOCK, $owner, BackupHandler::LOCK_TTL ) ) {
			return StepResult::fail( 'Another backup or migration operation is running.', true, $job->checkpoint );
		}

		$cp = $job->checkpoint + array(
			'phase'   => 'verify',
			'attempt' => $job->attempts,
			'db'      => array( 'seg' => 0, 'off' => 0, 'table_start' => null, 'created' => array(), 'statements' => 0, 'done' => false, 'replaced' => 0 ),
			'files'   => null,
			'swapped' => false,
			'renames' => array(),
		);
		$crashed       = $cp['attempt'] !== $job->attempts;
		$cp['attempt'] = $job->attempts;
		$keyring       = $this->keys->keyring_for( $backup );
		$dir           = BackupHandler::backup_dir( $backup['uuid'] );
		$m             = Manifest::read( $dir, $this->keys->signer_for( $backup ) );
		$yield         = static fn(): bool => $ctx->should_yield();

		if ( empty( $cp['started'] ) && $dry ) {
			$cp['started'] = true;
			$cp['dry']     = array( 'started_at' => microtime( true ), 'marks' => array(), 'peak' => 0 );
			Plugin::audit( 'rehearsal.start', 'success', 'backup', $backup['uuid'], array( 'from' => $plan['source']['home'], 'components' => $plan['components'] ) );
		}
		if ( $dry ) {
			// Steps written for a real migration hand over to the dry-run steps.
			if ( 'files' === $cp['phase'] ) {
				$cp['phase'] = 'dry_files';
			} elseif ( in_array( $cp['phase'], array( 'swap', 'finalize' ), true ) ) {
				$cp['phase'] = 'dry_finish';
			}
			if ( ! isset( $cp['dry']['marks'][ $cp['phase'] ] ) ) {
				$cp['dry']['marks'][ $cp['phase'] ] = microtime( true );
			}
			$cp['dry']['peak'] = max( (int) $cp['dry']['peak'], memory_get_peak_usage( true ) );
		}

		if ( empty( $cp['started'] ) ) {
			$cp['started'] = true;
			MigrationState::put(
				array(
					'status'       => 'running',
					'mode'         => $restore ? 'restore' : 'migrate',
					'job_id'       => $job->id,
					'backup_uuid'  => $backup['uuid'],
					'backup_label' => $backup['label'],
					'backup_date'  => $backup['created_at'],
					'source'       => $plan['source']['home'],
					'destination'  => $plan['destination']['home'],
					'components'   => $plan['components'],
					'rollback_dir' => self::rollback_dir( $job->id ),
					'started_at'   => time(),
				)
			);
			Plugin::audit( $restore ? 'restore.start' : 'migration.start', 'success', 'backup', $backup['uuid'], array( 'from' => $plan['source']['home'], 'components' => $plan['components'], 'paths' => $plan['paths'] ?? array() ) );
		}

		switch ( $cp['phase'] ) {
			case 'verify':
				// Every backup of an incremental chain is fully verified before anything is applied.
				$ids = array_values( array_map( 'intval', (array) ( $plan['file_sources'] ?? array() ) ) ) ?: array( (int) $backup['id'] );
				$vi  = (int) ( $cp['verify_i'] ?? 0 );
				$vb  = $this->backups->find( $ids[ $vi ] ?? 0 );
				if ( ! $vb ) {
					return StepResult::fail( 'A backup of the chain is missing; nothing was applied.' );
				}
				try {
					$cp['verify'] = ( new BackupVerifier( BackupHandler::backup_dir( $vb['uuid'] ), $this->keys->keyring_for( $vb ), $this->keys->signer_for( $vb ) ) )->step( $cp['verify'] ?? BackupVerifier::initial_state(), $yield );
				} catch ( VerificationException $e ) {
					return StepResult::fail( 'The package failed verification and was not applied: ' . $e->getMessage() );
				}
				if ( $cp['verify']['done'] ) {
					unset( $cp['verify'] );
					$cp['verify_i'] = $vi + 1;
					if ( $vi + 1 >= count( $ids ) ) {
						$cp['phase'] = $plan['tables'] ? 'database' : ( self::file_components( $plan ) ? 'files' : 'finalize' );
					}
				}
				return StepResult::continue( $cp, 5, 'Verifying the package before applying it.' );

			case 'database':
				if ( $crashed && null !== $cp['db']['table_start'] ) {
					// Statements after the last checkpoint may have run: restart the current table.
					list( $cp['db']['seg'], $cp['db']['off'] ) = $cp['db']['table_start'];
					$this->logger->warning( 'migration', 'Resuming the database import after an interruption: the current table is re-imported.', array( 'job_id' => $job->id ) );
				}
				Db::import_session();
				try {
					$cp = $this->import_database( $cp, $plan, $m, $backup['uuid'], $keyring, $yield );
				} finally {
					Db::normal_session();
				}
				if ( $cp['db']['done'] ) {
					$cp['phase'] = 'transform';
					$this->logger->info( 'migration', sprintf( 'Database imported into staging: %d tables, %d statements, %d values rewritten.', count( $cp['db']['created'] ), $cp['db']['statements'], $cp['db']['replaced'] ), array( 'job_id' => $job->id ) );
				}
				$segs = count( (array) ( $this->part( $m, 'database', $dir )['segments'] ?? array() ) );
				return StepResult::continue( $cp, 10 + 40 * min( 1, $cp['db']['seg'] / max( 1, $segs ) ), sprintf( 'Importing database (%d tables so far).', count( $cp['db']['created'] ) ) );

			case 'transform':
				$this->transform( $cp, $plan );
				$cp['phase'] = self::file_components( $plan ) ? 'files' : 'swap';
				return StepResult::continue( $cp, 52, 'Adapting the database to this site.' );

			case 'files':
				$cp = $this->restore_files( $cp, $plan, $m, $backup['uuid'], $dir, $keyring, $job, $crashed, $yield );
				if ( $cp['files']['done'] ) {
					$cp['phase'] = $plan['tables'] ? 'swap' : 'finalize';
				}
				$total = (int) ( $m['files']['count'] ?? 0 );
				return StepResult::continue( $cp, 55 + 30 * min( 1, $cp['files']['count'] / max( 1, $total ) ), sprintf( 'Writing files (%d of %d).', $cp['files']['count'], $total ) );

			case 'swap':
				$cp          = $this->swap( $cp, $plan, $job );
				$cp['phase'] = 'finalize';
				return StepResult::continue( $cp, 90, 'Database switched to the migrated content.' );

			case 'finalize':
				return $this->finalize( $cp, $plan, $backup, $job, $owner );

			case 'dry_files':
				$cp = $this->check_files( $cp, $plan, $yield );
				if ( $cp['check']['done'] ) {
					$cp['phase'] = 'dry_finish';
				}
				$total = (int) ( $m['files']['count'] ?? 0 );
				return StepResult::continue( $cp, 55 + 30 * min( 1, $cp['check']['count'] / max( 1, $total ) ), sprintf( 'Checking files (%d of %d).', $cp['check']['count'], $total ) );

			case 'dry_finish':
				return $this->finish_rehearsal( $cp, $plan, $backup, $job, $owner );
		}
		return StepResult::fail( 'Unknown migration phase.' );
	}

	/** @param array<string, mixed> $plan @return list<string> */
	private static function file_components( array $plan ): array {
		return array_values( array_intersect( (array) $plan['components'], array_diff( Components::FILE_COMPONENTS, array( Components::CONFIG ) ) ) );
	}

	/** @return array<string, mixed>|null */
	private function part( array $m, string $role, string $dir ): ?array {
		foreach ( (array) $m['parts'] as $name => $p ) {
			if ( $role === $p['role'] ) {
				return array(
					'name'      => $name,
					'file'      => $dir . '/' . $name,
					'segments'  => $p['segments'],
					'encrypted' => (bool) $p['encrypted'],
				);
			}
		}
		return null;
	}

	private function rewriter( array $plan ): SqlRewriter {
		return new SqlRewriter(
			(string) $plan['source']['prefix'],
			Db::STAGE,
			SearchReplace::for_sites( $plan['source'], $plan['destination'] ),
			(array) $plan['collations'],
			array( 'posts' => array( 'guid' ) ),
			$plan['all_tables'] ? null : (array) $plan['tables']
		);
	}

	/** @param array<string, mixed> $cp */
	private function import_database( array $cp, array $plan, array $m, string $uuid, Keyring $keyring, callable $yield ): array {
		$part = $this->part( $m, 'database', BackupHandler::backup_dir( $uuid ) );
		if ( ! $part ) {
			throw new \RuntimeException( 'The package has no database.' );
		}
		$rw  = $this->rewriter( $plan );
		$db  = &$cp['db'];
		$aad = Manifest::part_aad( $uuid, $part['name'] );

		while ( $db['seg'] < count( $part['segments'] ) && ! $db['done'] ) {
			$buffer   = '';
			$before   = $rw->replaced_values();
			$consumed = (int) $db['off']; // Plaintext offset of $buffer's first byte.
			$complete = SegmentStream::segment(
				$part,
				(int) $db['seg'],
				(int) $db['off'],
				$part['encrypted'] ? $keyring : null,
				$aad,
				function ( string $chunk ) use ( &$buffer, &$consumed, &$db, $rw ): void {
					$buffer .= $chunk;
					while ( false !== ( $nl = strpos( $buffer, "\n" ) ) ) {
						$line      = substr( $buffer, 0, $nl );
						$buffer    = substr( $buffer, $nl + 1 );
						$start     = $consumed;
						$consumed += $nl + 1;
						if ( str_starts_with( $line, '-- WPMAI-TABLE `' ) ) {
							$db['table_start'] = array( $db['seg'], $start );
						} elseif ( str_starts_with( $line, '-- WPMAI-END ' ) ) {
							$db['done'] = true;
						}
						$sql = $rw->rewrite( $line );
						if ( null === $sql ) {
							continue;
						}
						if ( preg_match( '/^CREATE TABLE `' . preg_quote( Db::STAGE, '/' ) . '((?:[^`]|``)+)`/', $sql, $mm ) ) {
							$db['created'][] = str_replace( '``', '`', $mm[1] );
							$db['created']   = array_values( array_unique( $db['created'] ) );
						}
						Db::exec( $sql );
						++$db['statements'];
					}
					$db['off'] = $consumed;
				},
				$yield
			);
			$db['replaced'] += $rw->replaced_values() - $before;
			if ( ! $complete ) {
				return $cp; // Yielded at a statement boundary.
			}
			if ( '' !== $buffer ) {
				throw new \RuntimeException( 'A database segment ends in the middle of a statement.' );
			}
			++$db['seg'];
			$db['off'] = 0;
			if ( $yield() ) {
				return $cp;
			}
		}
		if ( ! $db['done'] ) {
			throw new \RuntimeException( 'The database dump ended without its end marker.' );
		}
		return $cp;
	}

	/** Fix prefix-bound keys and site settings in the staged tables (idempotent). */
	private function transform( array $cp, array $plan ): void {
		$created = (array) $cp['db']['created'];
		$src     = (string) $plan['source']['prefix'];
		$dst     = (string) $plan['destination']['prefix'];
		$opt     = DatabaseExporter::ident( Db::STAGE . 'options' );

		if ( in_array( 'options', $created, true ) ) {
			if ( $src !== $dst ) {
				Db::exec( "UPDATE {$opt} SET option_name = " . DatabaseExporter::quote( $dst . 'user_roles' ) . ' WHERE option_name = ' . DatabaseExporter::quote( $src . 'user_roles' ) );
			}
			foreach ( array( 'siteurl' => 'siteurl', 'home' => 'home' ) as $name => $key ) {
				Db::exec( "UPDATE {$opt} SET option_value = " . DatabaseExporter::quote( (string) $plan['destination'][ $key ] ) . ' WHERE option_name = ' . DatabaseExporter::quote( $name ) );
			}
			// Keep this plugin active and its administrators able to reach it.
			$active = self::staged_option( 'active_plugins' );
			$active = is_array( $active ) ? $active : array();
			$self   = plugin_basename( WPNGM_FILE );
			if ( ! in_array( $self, $active, true ) ) {
				$active[] = $self;
				self::set_staged_option( 'active_plugins', array_values( $active ) );
			}
			$roles = self::staged_option( $dst . 'user_roles' );
			if ( is_array( $roles ) && isset( $roles['administrator']['capabilities'] ) && is_array( $roles['administrator']['capabilities'] ) ) {
				foreach ( Capabilities::all() as $cap ) {
					$roles['administrator']['capabilities'][ $cap ] = true;
				}
				self::set_staged_option( $dst . 'user_roles', $roles );
			}
		}
		if ( in_array( 'usermeta', $created, true ) && $src !== $dst ) {
			global $wpdb;
			Db::exec(
				'UPDATE ' . DatabaseExporter::ident( Db::STAGE . 'usermeta' ) . ' SET meta_key = CONCAT(' . DatabaseExporter::quote( $dst ) . ', SUBSTRING(meta_key, ' . ( strlen( $src ) + 1 ) . '))'
				. ' WHERE meta_key LIKE ' . DatabaseExporter::quote( $wpdb->esc_like( $src ) . '%' )
			);
		}
	}

	private static function staged_option( string $name ): mixed {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM ' . DatabaseExporter::ident( Db::STAGE . 'options' ) . ' WHERE option_name = %s', $name ) );
		if ( null === $raw ) {
			return null;
		}
		// Never instantiate objects from imported data.
		$v = @unserialize( (string) $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore
		return false === $v && 'b:0;' !== $raw ? $raw : $v;
	}

	private static function set_staged_option( string $name, mixed $value ): void {
		Db::exec( 'UPDATE ' . DatabaseExporter::ident( Db::STAGE . 'options' ) . ' SET option_value = ' . DatabaseExporter::quote( serialize( $value ) ) . ' WHERE option_name = ' . DatabaseExporter::quote( $name ) );
	}

	/** @param array<string, mixed> $cp */
	private function restore_files( array $cp, array $plan, array $m, string $uuid, string $dir, Keyring $keyring, Job $job, bool $crashed, callable $yield ): array {
		// An incremental backup is applied as its chain: each member's files, then its deletions, oldest first.
		$sources = array_values( array_map( 'intval', (array) ( $plan['file_sources'] ?? array() ) ) ) ?: array( (int) $plan['backup_id'] );
		$src_i   = (int) ( $cp['files']['src'] ?? 0 );
		$member  = $this->backups->find( $sources[ $src_i ] ?? 0 );
		if ( ! $member ) {
			throw new \RuntimeException( 'A backup of the chain disappeared during the restore.' );
		}
		$uuid    = (string) $member['uuid'];
		$dir     = BackupHandler::backup_dir( $uuid );
		$m       = Manifest::read( $dir, $this->keys->signer_for( $member ) );
		$keyring = $this->keys->keyring_for( $member );
		$part    = $this->part( $m, 'files', $dir );
		$rb      = self::rollback_dir( $job->id );
		if ( null === $cp['files'] ) {
			if ( ! wp_mkdir_p( $rb . '/orig' ) ) {
				throw new \RuntimeException( 'Unable to create the rollback folder.' );
			}
			Paths::protect( $rb );
			$cp['files'] = array(
				'seg'         => 0,
				'off'         => 0,
				'reader'      => null,
				'cur'         => null,
				'count'       => 0,
				'skipped'     => 0,
				'bytes'       => 0,
				'journal_off' => 0,
				'roots'       => Components::roots( self::file_components( $plan ) ),
				'unreadable'  => array(),
				'paths'       => array_values( (array) ( $plan['paths'] ?? array() ) ),
				'src'         => 0,
				'stage'       => 'tar',
				'dseg'        => 0,
				'doff'        => 0,
				'deleted'     => 0,
				'done'        => false,
			);
		}
		$f       = &$cp['files'];
		$journal = $rb . '/journal.jsonl';

		// After a crash, files created in the lost window already exist: they must
		// not be mistaken for originals.
		$recent_created = array();
		if ( $crashed && is_file( $journal ) ) {
			$jh = fopen( $journal, 'rb' ); // phpcs:ignore
			fseek( $jh, (int) $f['journal_off'] );
			while ( false !== ( $line = fgets( $jh ) ) ) {
				$j = json_decode( $line, true );
				if ( is_array( $j ) && 'c' === ( $j['t'] ?? '' ) ) {
					$recent_created[ (string) $j['d'] ] = true;
				}
			}
			fclose( $jh ); // phpcs:ignore
		}

		$jh = fopen( $journal, 'ab' ); // phpcs:ignore
		if ( ! $jh ) {
			throw new \RuntimeException( 'Unable to open the rollback journal.' );
		}
		$out = null;
		if ( $f['cur'] && ! $f['cur']['skip'] ) {
			$out = fopen( $f['cur']['tmp'], 'c+b' ); // phpcs:ignore
			if ( ! $out || ! ftruncate( $out, (int) $f['cur']['written'] ) || 0 !== fseek( $out, (int) $f['cur']['written'] ) ) {
				throw new \RuntimeException( 'Unable to resume writing a file.' );
			}
		}
		$guards = array();
		$own    = 'plugins/' . basename( dirname( WPNGM_FILE ) ) . '/';

		// Where an archived path goes on this site, or null if it is not restored.
		$select = static function ( string $name ) use ( &$f, &$guards, $own ): ?string {
			$slash = strpos( $name, '/' );
			$alias = false === $slash ? '' : substr( $name, 0, $slash );
			$rel   = false === $slash ? '' : substr( $name, $slash + 1 );
			$wanted = ! $f['paths'];
			foreach ( $f['paths'] as $p ) {
				if ( $name === $p || ( str_ends_with( $p, '/' ) && str_starts_with( $name, $p ) ) ) {
					$wanted = true;
					break;
				}
			}
			if ( ! $wanted || ! isset( $f['roots'][ $alias ] ) || str_starts_with( $name, $own ) || '' === $rel ) {
				return null;
			}
			if ( ! isset( $guards[ $alias ] ) ) {
				$guards[ $alias ] = new PathGuard( $f['roots'][ $alias ] );
			}
			try {
				return $guards[ $alias ]->resolve( $rel );
			} catch ( SecurityException $ex ) {
				throw new SecurityException( sprintf( 'Unsafe path in the package (%s): %s', substr( $name, 0, 120 ), $ex->getMessage() ) );
			}
		};

		$reader           = new TarReader( $f['reader'] );
		$reader->on_start = function ( array $e ) use ( &$f, &$out, $select ): void {
			$name  = $e['name'];
			$dest = $select( $name );
			if ( null === $dest ) {
				$f['cur'] = array( 'skip' => true );
				++$f['skipped'];
				return;
			}
			if ( is_dir( $dest ) ) {
				$f['cur'] = array( 'skip' => true );
				++$f['skipped'];
				return;
			}
			if ( ! is_dir( dirname( $dest ) ) && ! wp_mkdir_p( dirname( $dest ) ) ) {
				throw new \RuntimeException( sprintf( 'Unable to create folder for %s.', substr( $name, 0, 120 ) ) );
			}
			$tmp = $dest . '.wpngm-tmp';
			$out = fopen( $tmp, 'wb' ); // phpcs:ignore
			if ( ! $out ) {
				throw new \RuntimeException( sprintf( 'Unable to write %s (permissions?).', substr( $name, 0, 120 ) ) );
			}
			$f['cur'] = array(
				'skip'    => false,
				'name'    => $name,
				'dest'    => $dest,
				'tmp'     => $tmp,
				'mode'    => $e['mode'],
				'written' => 0,
			);
		};
		$reader->on_data  = function ( array $e, string $chunk ) use ( &$f, &$out ): void {
			if ( $f['cur']['skip'] ) {
				return;
			}
			if ( false === fwrite( $out, $chunk ) ) { // phpcs:ignore
				throw new \RuntimeException( 'Writing a file failed (disk full?).' );
			}
			$f['cur']['written'] += strlen( $chunk );
		};
		$reader->on_end   = function ( array $e ) use ( &$f, &$out, $jh, $rb, &$recent_created ): void {
			if ( $f['cur']['skip'] ) {
				$f['cur'] = null;
				return;
			}
			fflush( $out );
			fclose( $out ); // phpcs:ignore
			$out  = null;
			$cur  = $f['cur'];
			$dest = $cur['dest'];
			$orig = $rb . '/orig/' . $cur['name'];
			if ( file_exists( $dest ) && ! isset( $recent_created[ $dest ] ) ) {
				// Journal first, then move the original away (only the first time).
				self::journal( $jh, array( 't' => 'r', 'd' => $dest, 'o' => $orig ) );
				if ( ! file_exists( $orig ) ) {
					if ( ! is_dir( dirname( $orig ) ) ) {
						wp_mkdir_p( dirname( $orig ) );
					}
					if ( ! @rename( $dest, $orig ) && ! ( @copy( $dest, $orig ) && @unlink( $dest ) ) ) { // phpcs:ignore
						throw new \RuntimeException( sprintf( 'Unable to set aside the existing %s for rollback.', substr( $cur['name'], 0, 120 ) ) );
					}
				}
			} else {
				self::journal( $jh, array( 't' => 'c', 'd' => $dest ) );
			}
			if ( ! @rename( $cur['tmp'], $dest ) ) { // phpcs:ignore
				throw new \RuntimeException( sprintf( 'Unable to put %s in place.', substr( $cur['name'], 0, 120 ) ) );
			}
			@chmod( $dest, ( $cur['mode'] & 0777 ) ?: 0644 ); // phpcs:ignore
			clearstatcache( true, $dest );
			if ( ! is_readable( $dest ) && count( $f['unreadable'] ) < 100 ) {
				$f['unreadable'][] = $cur['name']; // Post-restore permission check.
			}
			++$f['count'];
			$f['bytes'] += $e['size'];
			$f['cur']    = null;
		};

		$aad = $part ? Manifest::part_aad( $uuid, $part['name'] ) : '';
		try {
			while ( $part && 'tar' === $f['stage'] && $f['seg'] < count( $part['segments'] ) ) {
				$fed      = 0;
				$complete = SegmentStream::segment(
					$part,
					(int) $f['seg'],
					(int) $f['off'],
					$part['encrypted'] ? $keyring : null,
					$aad,
					static function ( string $chunk ) use ( $reader, &$fed ): void {
						$reader->feed( $chunk );
						$fed += strlen( $chunk );
					},
					$yield
				);
				$f['off'] += $fed;
				if ( ! $complete ) {
					break;
				}
				++$f['seg'];
				$f['off'] = 0;
				if ( $yield() ) {
					break;
				}
			}
			if ( 'tar' === $f['stage'] && ( ! $part || $f['seg'] >= count( $part['segments'] ) ) ) {
				if ( $part && ! $reader->finished() ) {
					throw new \RuntimeException( 'The file archive ended unexpectedly.' );
				}
				$f['stage'] = 'deleted';
			}
			if ( 'deleted' === $f['stage'] ) {
				$dpart = $this->part( $m, 'deleted', $dir );
				if ( ! $dpart || $this->apply_deletions( $f, $dpart, $keyring, Manifest::part_aad( $uuid, $dpart['name'] ), $jh, $rb, $select, $yield ) ) {
					$f['stage'] = 'next';
				}
			}
		} finally {
			if ( $out ) {
				fflush( $out );
				fclose( $out ); // phpcs:ignore
			}
			fflush( $jh );
			$f['journal_off'] = (int) ftell( $jh );
			fclose( $jh ); // phpcs:ignore
		}
		$f['reader'] = $reader->state();
		if ( 'next' === $f['stage'] && $src_i + 1 < count( $sources ) ) {
			// Next backup of the chain.
			$f['src']    = $src_i + 1;
			$f['seg']    = 0;
			$f['off']    = 0;
			$f['reader'] = null;
			$f['stage']  = 'tar';
			$f['dseg']   = 0;
			$f['doff']   = 0;
		} elseif ( 'next' === $f['stage'] ) {
			$f['done'] = true;
			$this->logger->info( 'migration', sprintf( 'Files written: %d (%s), %d removed (deleted in the backup chain), %d skipped (this plugin, unselected or conflicting).', $f['count'], size_format( (int) $f['bytes'] ), (int) $f['deleted'], $f['skipped'] ), array( 'job_id' => $job->id ) );
		}
		return $cp;
	}

	/**
	 * Remove files a chain member recorded as deleted (journaled: undo puts them back).
	 *
	 * @param array<string, mixed> $f
	 * @param array<string, mixed> $dpart
	 * @param resource             $jh
	 * @return bool True when the whole list was applied.
	 */
	private function apply_deletions( array &$f, array $dpart, Keyring $keyring, string $aad, $jh, string $rb, callable $select, callable $yield ): bool {
		while ( $f['dseg'] < count( $dpart['segments'] ) ) {
			$buffer   = '';
			$consumed = (int) $f['doff'];
			$complete = SegmentStream::segment(
				$dpart,
				(int) $f['dseg'],
				(int) $f['doff'],
				$dpart['encrypted'] ? $keyring : null,
				$aad,
				static function ( string $chunk ) use ( &$buffer, &$consumed, &$f, $jh, $rb, $select ): void {
					$buffer .= $chunk;
					while ( false !== ( $nl = strpos( $buffer, "
" ) ) ) {
						$row       = json_decode( substr( $buffer, 0, $nl ), true );
						$buffer    = substr( $buffer, $nl + 1 );
						$consumed += $nl + 1;
						if ( ! is_array( $row ) ) {
							continue;
						}
						$name = IncrementalIndex::name( $row );
						$dest = $select( $name );
						if ( null === $dest || ! is_file( $dest ) || is_link( $dest ) ) {
							continue;
						}
						$orig = $rb . '/orig/' . $name;
						self::journal( $jh, array( 't' => 'r', 'd' => $dest, 'o' => $orig ) );
						if ( ! file_exists( $orig ) ) {
							if ( ! is_dir( dirname( $orig ) ) ) {
								wp_mkdir_p( dirname( $orig ) );
							}
							if ( ! @rename( $dest, $orig ) ) { // phpcs:ignore
								throw new \RuntimeException( sprintf( 'Unable to remove %s.', substr( $name, 0, 120 ) ) );
							}
						} elseif ( ! @unlink( $dest ) ) { // phpcs:ignore -- The original is already set aside.
							throw new \RuntimeException( sprintf( 'Unable to remove %s.', substr( $name, 0, 120 ) ) );
						}
						++$f['deleted'];
					}
					$f['doff'] = $consumed;
				},
				$yield
			);
			if ( ! $complete ) {
				return false;
			}
			if ( '' !== $buffer ) {
				throw new \RuntimeException( 'A deleted-files list segment is truncated.' );
			}
			++$f['dseg'];
			$f['doff'] = 0;
		}
		return true;
	}

	/** @param resource $jh */
	private static function journal( $jh, array $entry ): void {
		if ( false === fwrite( $jh, (string) wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" ) || ! fflush( $jh ) ) { // phpcs:ignore
			throw new \RuntimeException( 'Unable to write the rollback journal (disk full?).' );
		}
	}

	/** @param array<string, mixed> $cp */
	private function swap( array $cp, array $plan, Job $job ): array {
		$created = (array) $cp['db']['created'];
		$dst     = (string) $plan['destination']['prefix'];
		$src     = (string) $plan['source']['prefix'];

		$all_live = static function () use ( $created, $dst ): bool {
			foreach ( $created as $suffix ) {
				if ( ! Db::table_exists( $dst . $suffix ) ) {
					return false;
				}
			}
			return true;
		};
		// Staging tables only disappear through the RENAME itself.
		if ( ! $cp['swapped'] && $created && ! Db::tables_like( Db::STAGE ) && $all_live() ) {
			// The RENAME ran but the checkpoint was lost: rebuild the undo map from
			// the database (a table had a live predecessor iff its wpngmold_ copy exists).
			$cp['swapped'] = true;
			$cp['renames'] = array();
			foreach ( $created as $suffix ) {
				$cp['renames'][] = array( 'suffix' => $suffix, 'live' => $dst . $suffix, 'old' => Db::table_exists( Db::OLD . $suffix ) );
			}
			$this->logger->warning( 'migration', 'Resumed after an interruption during the table switch; the switch had completed.', array( 'job_id' => $job->id ) );
		}
		if ( ! $cp['swapped'] ) {
			foreach ( $created as $suffix ) {
				$expected = (int) ( $plan['rows'][ $src . $suffix ] ?? -1 );
				$actual   = Db::count( Db::STAGE . $suffix );
				if ( $actual !== $expected ) {
					throw new \RuntimeException( sprintf( 'Staged table %s has %d rows; the package has %d. The site was not changed.', $suffix, $actual, $expected ) );
				}
			}
			if ( Db::tables_like( Db::OLD ) ) {
				throw new \RuntimeException( 'Undo data of a previous migration still exists. The site was not changed.' );
			}
			if ( in_array( 'options', $created, true ) ) {
				// Carry this plugin's settings, state and history over.
				Db::exec(
					'INSERT INTO ' . DatabaseExporter::ident( Db::STAGE . 'options' ) . ' (option_name, option_value, autoload)'
					. ' SELECT option_name, option_value, autoload FROM ' . DatabaseExporter::ident( $dst . 'options' )
					. " WHERE option_name LIKE 'wpngm\\_%'"
					. ' ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)'
				);
			}
			$parts   = array();
			$renames = array();
			foreach ( $created as $suffix ) {
				$live   = $dst . $suffix;
				$exists = Db::table_exists( $live );
				if ( $exists ) {
					$parts[] = DatabaseExporter::ident( $live ) . ' TO ' . DatabaseExporter::ident( Db::OLD . $suffix );
				}
				$parts[]   = DatabaseExporter::ident( Db::STAGE . $suffix ) . ' TO ' . DatabaseExporter::ident( $live );
				$renames[] = array( 'suffix' => $suffix, 'live' => $live, 'old' => $exists );
			}
			$cp['renames'] = $renames;
			Db::exec( 'RENAME TABLE ' . implode( ', ', $parts ) ); // Atomic.
			$cp['swapped'] = true;
		}
		wp_cache_flush();
		$state            = MigrationState::get() ?? array();
		$state['status']  = 'running';
		$state['job_id']  = $job->id;
		$state['swapped'] = true;
		$state['renames'] = $cp['renames'];
		MigrationState::put( $state );
		$this->logger->info( 'migration', sprintf( 'Switched %d tables to the migrated content (previous tables kept for undo).', count( $cp['renames'] ) ), array( 'job_id' => $job->id ) );
		return $cp;
	}

	/** @param array<string, mixed> $cp */
	private function finalize( array $cp, array $plan, array $backup, Job $job, string $owner ): StepResult {
		global $wpdb;
		$dst      = (string) $plan['destination']['prefix'];
		$created  = (array) ( $cp['db']['created'] ?? array() );
		$problems = array();
		$notes    = array();

		if ( in_array( 'options', $created, true ) ) {
			Db::exec( 'DELETE FROM ' . DatabaseExporter::ident( $dst . 'options' ) . " WHERE option_name IN ('rewrite_rules')" );
		}
		wp_cache_flush();

		if ( in_array( 'options', $created, true ) ) {
			foreach ( array( 'siteurl', 'home' ) as $k ) {
				// phpcs:ignore WordPress.DB
				$v = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM ' . DatabaseExporter::ident( $dst . 'options' ) . ' WHERE option_name = %s', $k ) );
				if ( $v !== $plan['destination'][ $k ] ) {
					$problems[] = sprintf( '%s is "%s", expected "%s".', $k, $v, $plan['destination'][ $k ] );
				}
			}
			// phpcs:ignore WordPress.DB
			$active = @unserialize( (string) $wpdb->get_var( 'SELECT option_value FROM ' . DatabaseExporter::ident( $dst . 'options' ) . " WHERE option_name = 'active_plugins'" ), array( 'allowed_classes' => false ) );
			if ( ! is_array( $active ) || ! in_array( plugin_basename( WPNGM_FILE ), $active, true ) ) {
				$problems[] = 'WP NextGEN Migration is not in the active plugins list.';
			}
		}
		foreach ( $created as $suffix ) {
			if ( 'options' === $suffix ) {
				continue;
			}
			$expected = (int) ( $plan['rows'][ $plan['source']['prefix'] . $suffix ] ?? -1 );
			if ( Db::count( $dst . $suffix ) !== $expected ) {
				$problems[] = sprintf( 'Table %s does not have the expected %d rows.', $dst . $suffix, $expected );
			}
		}
		// Database consistency: every restored table must pass CHECK TABLE.
		foreach ( $created as $suffix ) {
			foreach ( (array) $wpdb->get_results( 'CHECK TABLE ' . DatabaseExporter::ident( $dst . $suffix ) . ' QUICK', ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
				if ( 'error' === strtolower( (string) ( $r['Msg_type'] ?? '' ) ) ) {
					$problems[] = sprintf( 'Table %s failed its consistency check: %s', $dst . $suffix, (string) ( $r['Msg_text'] ?? '' ) );
				}
			}
		}
		$restore = 'restore' === ( $plan['mode'] ?? 'migrate' );
		if ( $problems ) {
			// Fails the job; cleanup() queues the automatic rollback.
			return StepResult::fail( ( $restore ? 'Post-restore' : 'Post-migration' ) . ' checks failed, rolling back: ' . implode( ' ', $problems ) );
		}
		$unreadable = (array) ( $cp['files']['unreadable'] ?? array() );
		if ( $unreadable ) {
			$notes[] = sprintf( '%d restored file(s) are not readable by the web server (check permissions), e.g. %s.', count( $unreadable ), $unreadable[0] );
		}

		$http        = wp_remote_get( $plan['destination']['home'] . '/', array( 'timeout' => 10, 'redirection' => 3 ) );
		$http_status = is_wp_error( $http ) ? 'unreachable from the server' : 'HTTP ' . (int) wp_remote_retrieve_response_code( $http );
		if ( is_wp_error( $http ) ) {
			$notes[] = 'Could not load the home page from the server (' . $http->get_error_message() . '); check the site in a browser.';
		} elseif ( (int) wp_remote_retrieve_response_code( $http ) >= 500 ) {
			$notes[] = sprintf( 'The home page returned HTTP %d; check the site in a browser.', wp_remote_retrieve_response_code( $http ) );
		}

		$report = array(
			'mode'         => $restore ? 'restore' : 'migrate',
			'backup'       => array( 'uuid' => $backup['uuid'], 'label' => $backup['label'], 'created_at' => $backup['created_at'], 'source' => $plan['source']['home'] ),
			'components'   => $plan['components'],
			'paths'        => $plan['paths'] ?? array(),
			'table_names'  => array_map( static fn( $s ) => $dst . $s, $created ),
			'checks'       => array( 'row_counts' => 'passed', 'check_table' => 'passed', 'site_urls' => 'passed', 'plugin_active' => 'passed', 'unreadable_files' => count( $unreadable ), 'home_page' => $http_status ),
			'unreadable'   => $unreadable,
			'tables'       => count( $created ),
			'statements'   => (int) ( $cp['db']['statements'] ?? 0 ),
			'values'       => (int) ( $cp['db']['replaced'] ?? 0 ),
			'files'        => (int) ( $cp['files']['count'] ?? 0 ),
			'files_bytes'  => (int) ( $cp['files']['bytes'] ?? 0 ),
			'skipped'      => (int) ( $cp['files']['skipped'] ?? 0 ),
			'notes'        => $notes,
			'finished_at'  => time(),
		);
		$state           = MigrationState::get() ?? array();
		$state['status'] = 'applied';
		$state['job_id'] = $job->id;
		$state['report'] = $report;
		$state['swapped'] = (bool) $cp['swapped'];
		$state['renames'] = $cp['renames'];
		$state['rollback_dir'] = self::rollback_dir( $job->id );
		MigrationState::put( $state );
		$this->locks->release( BackupHandler::LOCK, $owner );
		Plugin::audit( $restore ? 'restore.apply' : 'migration.apply', 'success', 'backup', $backup['uuid'], array_diff_key( $report, array_flip( array( 'table_names', 'unreadable' ) ) ) );

		$msg = sprintf(
			( $restore ? 'Restore complete' : 'Migration complete' ) . ': %d tables, %d files, %d values rewritten for %s. The previous content is kept so you can undo until you finalize.%s',
			$report['tables'],
			$report['files'],
			$report['values'],
			$plan['destination']['home'],
			$notes ? ' Note: ' . implode( ' ', $notes ) : ''
		);
		$this->logger->info( 'migration', $msg, array( 'job_id' => $job->id ) );
		/**
		 * A restore or migration was applied to this site (still undoable until finalized).
		 *
		 * @param array $report Includes 'mode' (restore|migrate), backup, components, paths, table_names.
		 * @param Job   $job
		 */
		do_action( 'wpngm_operation_applied', $report, $job );
		return StepResult::complete( $msg, $cp );
	}

	/**
	 * Rehearsal: read every file entry of the package (decrypting and
	 * authenticating it, exactly as a migration would) and check where it
	 * would go — without writing anything. Unsafe paths are recorded as
	 * findings instead of stopping the run.
	 *
	 * @param array<string, mixed> $cp
	 * @param array<string, mixed> $plan
	 * @return array<string, mixed>
	 */
	private function check_files( array $cp, array $plan, callable $yield ): array {
		$sources = array_values( array_map( 'intval', (array) ( $plan['file_sources'] ?? array() ) ) ) ?: array( (int) $plan['backup_id'] );
		if ( empty( $cp['check'] ) ) {
			$cp['check'] = array(
				'src'         => 0,
				'seg'         => 0,
				'off'         => 0,
				'reader'      => null,
				'roots'       => Components::roots( self::file_components( $plan ) ),
				'paths'       => array_values( (array) ( $plan['paths'] ?? array() ) ),
				'count'       => 0,
				'bytes'       => 0,
				'create'      => 0,
				'overwrite'   => 0,
				'overwrite_bytes' => 0,
				'skipped'     => 0,
				'by_alias'    => array(),
				'unwritable'  => array(),
				'unwritable_count' => 0,
				'unsafe'      => array(),
				'conflicts'   => array(),
				'done'        => false,
			);
		}
		$f      = &$cp['check'];
		$member = $this->backups->find( $sources[ $f['src'] ] ?? 0 );
		if ( ! $member ) {
			throw new \RuntimeException( 'A backup of the chain disappeared during the rehearsal.' );
		}
		$dir     = BackupHandler::backup_dir( (string) $member['uuid'] );
		$m       = Manifest::read( $dir, $this->keys->signer_for( $member ) );
		$keyring = $this->keys->keyring_for( $member );
		$part    = $this->part( $m, 'files', $dir );
		$own     = 'plugins/' . basename( dirname( WPNGM_FILE ) ) . '/';
		$guards  = array();
		$note    = static function ( array &$list, string $item ): void {
			if ( count( $list ) < 50 ) {
				$list[] = substr( $item, 0, 200 );
			}
		};

		$reader           = new TarReader( $f['reader'] );
		$reader->on_start = function ( array $e ) use ( &$f, &$guards, $own, $note ): void {
			$name  = (string) $e['name'];
			$slash = strpos( $name, '/' );
			$alias = false === $slash ? '' : substr( $name, 0, $slash );
			$rel   = false === $slash ? '' : substr( $name, $slash + 1 );
			$wanted = ! $f['paths'];
			foreach ( $f['paths'] as $p ) {
				if ( $name === $p || ( str_ends_with( $p, '/' ) && str_starts_with( $name, $p ) ) ) {
					$wanted = true;
					break;
				}
			}
			if ( ! $wanted || ! isset( $f['roots'][ $alias ] ) || str_starts_with( $name, $own ) || '' === $rel ) {
				++$f['skipped'];
				return;
			}
			if ( ! isset( $guards[ $alias ] ) ) {
				$guards[ $alias ] = new PathGuard( $f['roots'][ $alias ] );
			}
			try {
				$dest = $guards[ $alias ]->resolve( $rel );
			} catch ( SecurityException $ex ) {
				$note( $f['unsafe'], $name . ': ' . $ex->getMessage() );
				return;
			}
			$size                    = (int) $e['size'];
			$a                       = &$f['by_alias'][ $alias ];
			$a                       = ( $a ?? array( 'count' => 0, 'bytes' => 0, 'overwrite' => 0, 'unwritable' => 0 ) );
			++$a['count'];
			$a['bytes']             += $size;
			++$f['count'];
			$f['bytes']             += $size;
			if ( is_dir( $dest ) ) {
				$note( $f['conflicts'], $name );
				return;
			}
			$exists = is_file( $dest );
			if ( $exists ) {
				++$f['overwrite'];
				++$a['overwrite'];
				$f['overwrite_bytes'] += (int) @filesize( $dest ); // phpcs:ignore
			} else {
				++$f['create'];
			}
			// The nearest existing folder must accept new files.
			$probe = dirname( $dest );
			while ( ! is_dir( $probe ) && dirname( $probe ) !== $probe ) {
				$probe = dirname( $probe );
			}
			if ( ( $exists && ! wp_is_writable( $dest ) ) || ! wp_is_writable( $probe ) ) {
				++$f['unwritable_count'];
				++$a['unwritable'];
				$note( $f['unwritable'], $name );
			}
		};

		$aad = $part ? Manifest::part_aad( (string) $member['uuid'], $part['name'] ) : '';
		while ( $part && $f['seg'] < count( $part['segments'] ) ) {
			$fed      = 0;
			$complete = SegmentStream::segment(
				$part,
				(int) $f['seg'],
				(int) $f['off'],
				$part['encrypted'] ? $keyring : null,
				$aad,
				static function ( string $chunk ) use ( $reader, &$fed ): void {
					$reader->feed( $chunk );
					$fed += strlen( $chunk );
				},
				$yield
			);
			$f['off'] += $fed;
			if ( ! $complete ) {
				break;
			}
			++$f['seg'];
			$f['off'] = 0;
			if ( $yield() ) {
				break;
			}
		}
		$f['reader'] = $reader->state();
		if ( ! $part || $f['seg'] >= count( $part['segments'] ) ) {
			if ( $part && ! $reader->finished() ) {
				throw new \RuntimeException( 'The file archive ended unexpectedly.' );
			}
			if ( $f['src'] + 1 < count( $sources ) ) {
				$f['src']    = $f['src'] + 1;
				$f['seg']    = 0;
				$f['off']    = 0;
				$f['reader'] = null;
			} else {
				$f['done'] = true;
			}
		}
		return $cp;
	}

	/**
	 * Rehearsal: compare staged row counts with the package, measure, then
	 * discard the staging tables. The report goes to listeners (Pro) through
	 * the "wpngm_rehearsal_completed" action and into the job checkpoint.
	 *
	 * @param array<string, mixed> $cp
	 * @param array<string, mixed> $plan
	 * @param array<string, mixed> $backup
	 */
	private function finish_rehearsal( array $cp, array $plan, array $backup, Job $job, string $owner ): StepResult {
		global $wpdb;
		$created    = (array) ( $cp['db']['created'] ?? array() );
		$src        = (string) $plan['source']['prefix'];
		$mismatches = array();
		foreach ( $created as $suffix ) {
			$expected = (int) ( $plan['rows'][ $src . $suffix ] ?? -1 );
			$actual   = Db::count( Db::STAGE . $suffix );
			if ( $actual !== $expected ) {
				$mismatches[] = array( 'table' => $suffix, 'expected' => $expected, 'staged' => $actual );
			}
		}
		$staged_bytes = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				'SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s',
				DB_NAME,
				$wpdb->esc_like( Db::STAGE ) . '%'
			)
		);
		foreach ( Db::tables_like( Db::STAGE ) as $t ) {
			Db::drop( $t );
		}
		$this->locks->release( BackupHandler::LOCK, $owner );

		$marks = (array) ( $cp['dry']['marks'] ?? array() );
		$marks['end'] = microtime( true );
		asort( $marks );
		$names    = array_keys( $marks );
		$timings  = array();
		foreach ( $names as $i => $name ) {
			if ( isset( $names[ $i + 1 ] ) ) {
				$timings[ $name ] = round( $marks[ $names[ $i + 1 ] ] - $marks[ $name ], 2 );
			}
		}
		$free   = @disk_free_space( ABSPATH ); // phpcs:ignore
		$report = array(
			'backup_uuid'   => (string) $backup['uuid'],
			'source'        => array( 'home' => (string) $plan['source']['home'], 'prefix' => $src ),
			'destination'   => array( 'home' => (string) $plan['destination']['home'], 'prefix' => (string) $plan['destination']['prefix'] ),
			'components'    => (array) $plan['components'],
			'database'      => array(
				'tables'       => count( $created ),
				'statements'   => (int) ( $cp['db']['statements'] ?? 0 ),
				'replaced'     => (int) ( $cp['db']['replaced'] ?? 0 ),
				'mismatches'   => $mismatches,
				'staged_bytes' => $staged_bytes,
				'collations'   => (array) ( $plan['collations'] ?? array() ),
			),
			'files'         => isset( $cp['check'] ) ? array_diff_key( (array) $cp['check'], array_flip( array( 'reader', 'roots', 'paths', 'src', 'seg', 'off', 'done' ) ) ) : null,
			'timings'       => $timings,
			'elapsed'       => round( $marks['end'] - (float) ( $cp['dry']['started_at'] ?? $marks['end'] ), 2 ),
			'peak_memory'   => max( (int) ( $cp['dry']['peak'] ?? 0 ), memory_get_peak_usage( true ) ),
			'memory_limit'  => (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ),
			'disk_free'     => false === $free ? null : (int) $free,
			'job_id'        => $job->id,
		);
		Plugin::audit( 'rehearsal.complete', 'success', 'backup', (string) $backup['uuid'], array( 'tables' => count( $created ), 'mismatches' => count( $mismatches ), 'files' => $report['files']['count'] ?? 0 ) );
		$this->logger->info( 'migration', sprintf( 'Rehearsal finished: %d tables staged and discarded, %d files checked. The site was not changed.', count( $created ), (int) ( $report['files']['count'] ?? 0 ) ), array( 'job_id' => $job->id ) );
		/**
		 * A rehearsal (dry run) finished. Nothing on the site was changed.
		 *
		 * @param array $report
		 * @param Job   $job
		 */
		do_action( 'wpngm_rehearsal_completed', $report, $job );
		return StepResult::complete( __( 'Rehearsal finished. The site was not changed.', 'wp-nextgen-migration' ), array( 'report' => $report ) );
	}

	public function cleanup( Job $job, string $final_status ): void {
		$cp      = $job->checkpoint;
		if ( ! empty( $job->payload['plan']['dry_run'] ) ) {
			// A rehearsal never changes the live site: discard staging data only.
			$this->locks->release( BackupHandler::LOCK, 'job-' . $job->id );
			foreach ( Db::tables_like( Db::STAGE ) as $t ) {
				Db::drop( $t );
			}
			if ( Job::COMPLETED !== $final_status ) {
				Plugin::audit( 'rehearsal.complete', Job::CANCELLED === $final_status ? 'cancelled' : 'failure', 'job', (string) $job->id, array( 'error' => $job->error ) );
				/**
				 * A rehearsal (dry run) stopped with an error. The error itself is a finding.
				 *
				 * @param Job    $job
				 * @param string $final_status
				 */
				do_action( 'wpngm_rehearsal_failed', $job, $final_status );
			}
			return;
		}
		$journal = self::rollback_dir( $job->id ) . '/journal.jsonl';
		$this->locks->release( BackupHandler::LOCK, 'job-' . $job->id );
		$state   = MigrationState::get() ?? array();
		$created = (array) ( $cp['db']['created'] ?? array() );
		// A failure during the swap phase after the RENAME ran (staging tables gone).
		$swapped = ! empty( $cp['swapped'] ) || ( 'swap' === ( $cp['phase'] ?? '' ) && $created && ! Db::tables_like( Db::STAGE ) );
		$renames = (array) ( $cp['renames'] ?? array() );
		if ( $swapped && ! $renames ) {
			$dst = (string) ( $job->payload['plan']['destination']['prefix'] ?? '' );
			foreach ( $created as $suffix ) {
				$renames[] = array( 'suffix' => $suffix, 'live' => $dst . $suffix, 'old' => Db::table_exists( Db::OLD . $suffix ) );
			}
		}
		$changed = $swapped || ( is_file( $journal ) && filesize( $journal ) > 0 );

		if ( $changed ) {
			// The live site was modified: undo it in a resumable job.
			$state['status']       = 'rolling_back';
			$state['job_id']       = $job->id;
			$state['swapped']      = $swapped;
			$state['renames']      = $renames;
			$state['rollback_dir'] = self::rollback_dir( $job->id );
			$state['error']        = Job::CANCELLED === $final_status ? 'Cancelled.' : (string) $job->error;
			MigrationState::put( $state );
			$rb = $this->jobs->create( RollbackHandler::TYPE, array( 'reason' => 'failure' ), $job->created_by, 1, 5 );
			if ( Job::CANCELLED !== $final_status ) {
				/** A restore or migration failed after changing the site; it is being rolled back. */
				do_action( 'wpngm_operation_rolled_back', (string) ( $job->payload['plan']['mode'] ?? 'migrate' ), (string) $job->error );
			}
			$this->logger->error( 'migration', sprintf( 'Migration %s: automatic rollback queued (job %d).', $final_status, $rb->id ), array( 'job_id' => $job->id ) );
			Plugin::audit( 'migration.apply', Job::CANCELLED === $final_status ? 'cancelled' : 'failure', 'job', (string) $job->id, array( 'error' => $job->error, 'rollback_job' => $rb->id ) );
			return;
		}

		// Nothing on the live site changed: only staging data to remove.
		foreach ( Db::tables_like( Db::STAGE ) as $t ) {
			Db::drop( $t );
		}
		BackupHandler::remove_dir( self::rollback_dir( $job->id ) );
		$state['status'] = 'failed';
		$state['error']  = Job::CANCELLED === $final_status ? 'Cancelled.' : (string) $job->error;
		MigrationState::put( $state );
		Plugin::audit( 'migration.apply', Job::CANCELLED === $final_status ? 'cancelled' : 'failure', 'job', (string) $job->id, array( 'error' => $job->error, 'site_changed' => false ) );
	}
}
