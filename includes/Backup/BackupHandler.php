<?php
/**
 * Job handler for "backup.create".
 *
 * Phases (each resumable, all state in the job checkpoint):
 *   prepare  → lock, directory, disk-space precheck, part creation
 *   database → DatabaseExporter into database.sql.gz[.enc]
 *   scan     → FileScanner builds the file list
 *   files    → tar entries into files.tar.gz[.enc] + per-file SHA-256 index
 *   finalize → seal parts, write signed manifest
 *   verify   → BackupVerifier; only then is the backup marked completed
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Archive\PartReader;
use WPNextGenMigration\Archive\SegmentedWriter;
use WPNextGenMigration\Archive\Tar;
use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Core\Settings;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\JobContext;
use WPNextGenMigration\Scheduler\JobHandler;
use WPNextGenMigration\Scheduler\LockManager;
use WPNextGenMigration\Scheduler\StepResult;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\ManifestSigner;

final class BackupHandler implements JobHandler {

	public const TYPE      = 'backup.create';
	public const LOCK      = 'backup';
	public const LOCK_TTL  = 900;
	public const READ_SIZE = 1048576;
	public const RESERVE   = 104857600;

	public const PART_DATABASE = 'database.sql.gz';
	public const PART_FILES    = 'files.tar.gz';
	public const PART_INDEX    = 'files.index.jsonl.gz';
	public const PART_DELETED  = 'files.deleted.jsonl.gz';

	/** Keys for the backup being processed (site or passphrase-derived). */
	private Keyring $keyring;
	private ManifestSigner $signer;

	public function __construct(
		private BackupRepository $backups,
		private LockManager $locks,
		private KeyResolver $keys,
		private Settings $settings,
		private Logger $logger,
		private Clock $clock,
		private ?ChangeTracker $tracker = null
	) {
	}

	public function type(): string {
		return self::TYPE;
	}

	public static function backup_dir( string $uuid ): string {
		if ( ! preg_match( '/^[0-9a-f\-]{36}$/', $uuid ) ) {
			throw new \InvalidArgumentException( 'Invalid backup id.' );
		}
		return Paths::dir( 'backups' ) . '/' . $uuid;
	}

	private static function work_dir( string $uuid ): string {
		return Paths::dir( 'tmp' ) . '/backup-' . $uuid;
	}

	public function step( Job $job, JobContext $ctx ): StepResult {
		$p      = $job->payload;
		$backup = $this->backups->find( (int) $p['backup_id'] );
		if ( ! $backup ) {
			return StepResult::fail( 'The backup record no longer exists.' );
		}
		$this->keyring = $this->keys->keyring_for( $backup );
		$this->signer  = new ManifestSigner( $this->keyring );
		$cp    = $job->checkpoint + array( 'phase' => 'prepare' );
		$owner = 'job-' . $job->id;
		$yield = static fn(): bool => $ctx->should_yield();

		if ( 'prepare' !== $cp['phase'] && ! $this->locks->refresh( self::LOCK, $owner, self::LOCK_TTL ) ) {
			if ( ! $this->locks->acquire( self::LOCK, $owner, self::LOCK_TTL ) ) {
				return StepResult::fail( 'Another backup or restore took over while this backup was paused.' );
			}
		}

		switch ( $cp['phase'] ) {
			case 'prepare':
				return $this->prepare( $job, $backup, $cp, $owner );

			case 'database':
				$w                  = SegmentedWriter::open( $cp['parts']['database'], $cp['encrypt'] ? $this->keyring : null );
				try {
					$cp['db'] = DatabaseExporter::step( $cp['db'], $w, $yield );
				} catch ( \Throwable $e ) {
					$w->abort();
					throw $e;
				}
				$cp['parts']['database'] = $w->close();
				if ( $cp['db']['done'] ) {
					$cp['parts']['database'] = SegmentedWriter::finalize( $cp['parts']['database'], $cp['encrypt'] ? $this->keyring : null );
					$cp['phase']             = $cp['file_components'] ? 'scan' : 'finalize';
					$this->logger->info( 'backup', sprintf( 'Database exported: %d tables, %d rows.', count( $cp['db']['tables'] ), $cp['db']['total'] ), array( 'job_id' => $job->id ) );
				}
				$done = $cp['db']['i'] / max( 1, count( $cp['db']['tables'] ) );
				return StepResult::continue( $cp, 5 + 25 * $done, sprintf( 'Exporting database (%d of %d tables).', $cp['db']['i'], count( $cp['db']['tables'] ) ) );

			case 'scan':
				$cp['scan'] = $this->scanner( $backup['uuid'], $cp )->step( $cp['scan'], $yield );
				if ( $cp['scan']['done'] ) {
					$free = @disk_free_space( Paths::dir( 'backups' ) ); // phpcs:ignore
					if ( false !== $free && $free < $cp['scan']['bytes'] + self::RESERVE ) {
						return StepResult::fail(
							sprintf(
								'Not enough disk space: the selected files total %s, but only %s is free. Exclude large folders, free up space, or use a files-only backup to a larger disk.',
								size_format( $cp['scan']['bytes'] ),
								size_format( (int) $free )
							)
						);
					}
					$cp['phase'] = ! empty( $cp['inc'] ) ? 'baseindex' : 'files';
					$cp['files'] = array(
						'unchanged' => 0,
						'offset'  => 0,
						'cur'     => null,
						'count'   => 0,
						'bytes'   => 0,
						'changed' => array(),
						'vanished'=> array(),
						'ended'   => false,
					);
					$this->logger->info( 'backup', sprintf( 'Scan complete: %d files (%s), %d excluded, %d skipped.', $cp['scan']['count'], size_format( $cp['scan']['bytes'] ), $cp['scan']['excluded_count'], $cp['scan']['skipped_count'] ), array( 'job_id' => $job->id ) );
				}
				return StepResult::continue( $cp, 32, sprintf( 'Scanning files (%d found).', $cp['scan']['count'] ) );

			case 'files':
				$cp = $this->archive_files( $backup['uuid'], $cp, $yield );
				if ( $cp['files']['ended'] ) {
					$cp['phase'] = ! empty( $cp['inc'] ) ? 'deleted' : 'finalize';
				}
				$pct = $cp['scan']['bytes'] > 0 ? $cp['files']['bytes'] / $cp['scan']['bytes'] : 1;
				return StepResult::continue( $cp, 35 + 45 * min( 1, $pct ), sprintf( 'Archiving files (%d of %d).', $cp['files']['count'], $cp['scan']['count'] ) );

			case 'baseindex':
				$cp = $this->load_base_index( $job, $cp, $yield );
				return StepResult::continue( $cp, 34, 'Comparing with the previous backup.' );

			case 'deleted':
				$cp = $this->record_deleted( $job, $backup['uuid'], $cp, $yield );
				return StepResult::continue( $cp, 81, 'Recording deleted files.' );

			case 'finalize':
				$cp = $this->finalize( $backup, $cp );
				return StepResult::continue( $cp, 82, 'Verifying backup integrity.' );

			case 'verify':
				$verifier = new BackupVerifier( self::backup_dir( $backup['uuid'] ), $this->keyring, $this->signer );
				try {
					$cp['verify'] = $verifier->step( $cp['verify'], $yield );
				} catch ( VerificationException $e ) {
					// Deterministic: re-running would read the same bytes. Never report success.
					return StepResult::fail( 'The backup was written but failed verification, so it was discarded: ' . $e->getMessage() );
				}
				if ( ! $cp['verify']['done'] ) {
					return StepResult::continue( $cp, 85, 'Verifying backup integrity.' );
				}
				return $this->complete( $job, $backup, $cp, $owner );
		}
		return StepResult::fail( 'Unknown backup phase.' );
	}

	/** @param array<string, mixed> $cp */
	private function prepare( Job $job, array $backup, array $cp, string $owner ): StepResult {
		$p = $job->payload;
		if ( ! $this->locks->acquire( self::LOCK, $owner, self::LOCK_TTL ) ) {
			return StepResult::fail( 'Another backup or restore is in progress. Try again when it finishes.' );
		}
		$encrypt = ! empty( $p['encrypt'] );
		if ( $encrypt ) {
			$this->keyring->active_id(); // Fails clearly if no key is available.
		}
		$dir = self::backup_dir( $backup['uuid'] );
		if ( is_dir( $dir ) ) {
			self::remove_dir( $dir ); // Leftover from an attempt that crashed during prepare.
		}
		if ( ! wp_mkdir_p( $dir ) || ! wp_mkdir_p( self::work_dir( $backup['uuid'] ) ) ) {
			return StepResult::fail( 'Unable to create the backup directory. Check that wp-content is writable.' );
		}
		Paths::protect( $dir );

		$components = array_values( array_intersect( Components::ALL, (array) $p['components'] ) );
		$file_comps = array_values( array_intersect( Components::FILE_COMPONENTS, $components ) );
		$chunk      = (int) $this->settings->get( 'chunk_size_mb' ) * 1048576;
		$level      = (int) ( $p['level'] ?? 6 );
		$tables     = in_array( Components::DATABASE, $components, true ) ? DatabaseExporter::tables() : array();

		if ( $tables ) {
			$need = (int) ( DatabaseExporter::estimate_bytes( $tables ) * 0.5 ) + self::RESERVE;
			$free = @disk_free_space( $dir ); // phpcs:ignore
			if ( false !== $free && $free < $need ) {
				return StepResult::fail( sprintf( 'Not enough disk space for the database export: about %s needed, %s free.', size_format( $need ), size_format( (int) $free ) ) );
			}
		}

		$parts = array( 'database' => null, 'files' => null, 'index' => null, 'deleted' => null );
		$key   = $encrypt ? $this->keyring : null;

		// Incremental / differential: only files changed since the base chain.
		$mode  = in_array( $p['mode'] ?? 'full', array( 'incremental', 'differential' ), true ) && $file_comps && ! empty( $p['chain'] ) && null !== $this->tracker ? (string) $p['mode'] : 'full';
		$inc   = null;
		if ( 'full' !== $mode ) {
			$inc = array(
				'chain'  => array_values( array_map( 'intval', (array) $p['chain'] ) ),
				'member' => 0,
				'role'   => 'index',
				'seg'    => 0,
				'stage'  => 'seen',
				'offset' => 0,
				'cursor' => '',
				'count'  => 0,
			);
			IncrementalIndex::for_job( $job->id )->drop();
			$this->tracker->begin( $job->id );
			$parts['deleted'] = SegmentedWriter::create( $dir . '/' . self::part_name( self::PART_DELETED, $encrypt ), $key, $chunk, $level, Manifest::part_aad( $backup['uuid'], self::part_name( self::PART_DELETED, $encrypt ) ) );
		}
		if ( $tables ) {
			$parts['database'] = SegmentedWriter::create( $dir . '/' . self::part_name( self::PART_DATABASE, $encrypt ), $key, $chunk, $level, Manifest::part_aad( $backup['uuid'], self::part_name( self::PART_DATABASE, $encrypt ) ) );
		}
		if ( $file_comps ) {
			$parts['files'] = SegmentedWriter::create( $dir . '/' . self::part_name( self::PART_FILES, $encrypt ), $key, $chunk, $level, Manifest::part_aad( $backup['uuid'], self::part_name( self::PART_FILES, $encrypt ) ) );
			$parts['index'] = SegmentedWriter::create( $dir . '/' . self::part_name( self::PART_INDEX, $encrypt ), $key, $chunk, $level, Manifest::part_aad( $backup['uuid'], self::part_name( self::PART_INDEX, $encrypt ) ) );
		}

		$cp = array(
			'phase'           => $tables ? 'database' : ( $file_comps ? 'scan' : 'finalize' ),
			'encrypt'         => $encrypt,
			'components'      => $components,
			'file_components' => $file_comps,
			'parts'           => $parts,
			'db'              => DatabaseExporter::initial_state( $tables ),
			'scan'            => $file_comps ? $this->scanner( $backup['uuid'], array( 'file_components' => $file_comps, 'exclusions' => (array) ( $p['exclusions'] ?? array() ), 'include' => (array) ( $p['include'] ?? array() ) ) )->initial_state() : null,
			'exclusions'      => (array) ( $p['exclusions'] ?? array() ),
			'started_at'      => $this->clock->now(),
			'mode'            => $mode,
			'inc'             => $inc,
			'include'         => array_values( (array) ( $p['include'] ?? array() ) ),
			'job_id'          => $job->id,
		);
		$this->backups->update(
			(int) $backup['id'],
			array(
				'status'       => BackupRepository::RUNNING,
				'archive_path' => $backup['uuid'],
				'encrypted'    => $encrypt ? 1 : 0,
				'key_id'       => $encrypt ? $this->keyring->active_id() : '',
				'job_id'       => $job->id,
			)
		);
		$this->logger->info( 'backup', sprintf( 'Backup %s started (%s, %s).', $backup['uuid'], implode( ', ', $components ), $encrypt ? 'encrypted' : 'not encrypted' ), array( 'job_id' => $job->id ) );
		return StepResult::continue( $cp, 2, 'Preparing backup.' );
	}

	/**
	 * Load the base chain's file state (oldest → newest; index then deleted
	 * list per member) into the work table. Idempotent per segment.
	 *
	 * @param array<string, mixed> $cp
	 * @return array<string, mixed>
	 */
	private function load_base_index( Job $job, array $cp, callable $yield ): array {
		$cp['inc'] = $this->tracker()->load_base( $job->id, (array) $cp['inc'], $yield );
		if ( ! empty( $cp['inc']['done'] ) ) {
			$this->logger->info( 'backup', sprintf( 'Base chain loaded: %d backup(s).', count( (array) $cp['inc']['chain'] ) ), array( 'job_id' => $job->id ) );
			$cp['phase'] = 'files';
		}
		return $cp;
	}

	/** The change tracker of a running incremental backup (Pro add-on). */
	private function tracker(): ChangeTracker {
		if ( null === $this->tracker ) {
			throw new \RuntimeException( 'This incremental backup needs WP NextGEN Migration Pro, which is no longer active. Run a full backup.' );
		}
		return $this->tracker;
	}

	/**
	 * Find files of the base state that no longer exist and write them to the
	 * deleted list. A path that still exists (e.g. excluded now) is never
	 * recorded as deleted, so a restore can never remove it.
	 *
	 * @param array<string, mixed> $cp
	 * @return array<string, mixed>
	 */
	private function record_deleted( Job $job, string $uuid, array $cp, callable $yield ): array {
		$inc = &$cp['inc'];
		$idx = $this->tracker();

		if ( 'seen' === $inc['stage'] ) {
			$list = fopen( self::work_dir( $uuid ) . '/files.list', 'rb' ); // phpcs:ignore
			if ( ! $list ) {
				throw new \RuntimeException( 'The backup file list is missing.' );
			}
			fseek( $list, (int) $inc['offset'] );
			$names = array();
			while ( true ) {
				$line = fgets( $list );
				if ( false !== $line && '' !== trim( $line ) ) {
					$item    = FileScanner::decode_line( $line );
					$names[] = 'config' === $item['alias'] ? 'config/wp-config.php' : $item['alias'] . '/' . $item['rel'];
				}
				if ( count( $names ) >= 500 || false === $line || '' === trim( $line ) ) {
					$idx->mark_seen( $job->id, $names );
					$names         = array();
					$inc['offset'] = (int) ftell( $list );
					if ( false === $line || '' === trim( $line ) ) {
						$inc['stage'] = 'collect';
						break;
					}
					if ( $yield() ) {
						fclose( $list ); // phpcs:ignore
						return $cp;
					}
				}
			}
			fclose( $list ); // phpcs:ignore
		}

		$w = SegmentedWriter::open( $cp['parts']['deleted'], $cp['encrypt'] ? $this->keyring : null );
		try {
			while ( true ) {
				$page = $idx->unseen( $job->id, (string) $inc['cursor'] );
				if ( ! $page['names'] ) {
					$cp['phase'] = 'finalize';
					break;
				}
				foreach ( $page['names'] as $name ) {
					$alias = 'config/wp-config.php' === $name ? 'config' : (string) strstr( $name, '/', true );
					$src   = $this->source_path( $cp, $alias, substr( $name, strlen( $alias ) + 1 ) );
					if ( null !== $src && file_exists( $src ) ) {
						continue; // Still present (now excluded, or unreadable): not deleted.
					}
					$row = mb_check_encoding( $name, 'UTF-8' ) ? array( 'p' => $name ) : array( 'p64' => base64_encode( $name ) );
					$w->write( (string) wp_json_encode( $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
					++$inc['count'];
				}
				$inc['cursor'] = $page['cursor'];
				if ( $yield() ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			$w->abort();
			throw $e;
		}
		$cp['parts']['deleted'] = $w->close();
		return $cp;
	}

	/**
	 * Archive alias => absolute path for "include" entries ("plugins/akismet").
	 *
	 * @param list<string> $include
	 * @return array<string, string>
	 */
	public static function include_roots( array $include ): array {
		$out = array();
		foreach ( $include as $inc ) {
			$alias = (string) strstr( $inc, '/', true );
			$roots = Components::roots( array( \WPNextGenMigration\Restore\RestoreService::ALIAS_COMPONENTS[ $alias ] ?? '' ) );
			if ( isset( $roots[ $alias ] ) ) {
				$out[ $inc ] = $roots[ $alias ] . substr( $inc, strlen( $alias ) );
			}
		}
		return $out;
	}

	public static function part_name( string $base, bool $encrypted ): string {
		return $encrypted ? $base . '.enc' : $base;
	}

	/** @param array<string, mixed> $cp */
	private function scanner( string $uuid, array $cp ): FileScanner {
		$patterns = array_merge( ExclusionRules::DEFAULT_PATTERNS, (array) ( $cp['exclusions'] ?? array() ) );
		$roots    = array();
		$files    = array();
		if ( ! empty( $cp['include'] ) ) {
			// Partial backup: only the listed plugin/theme folders (or single-file plugins).
			foreach ( self::include_roots( (array) $cp['include'] ) as $alias => $path ) {
				if ( is_dir( $path ) ) {
					$roots[ $alias ] = array( $path, new ExclusionRules( $patterns, Paths::backup_exclusions() ) );
				} else {
					$files[ (string) strstr( $alias, '/', true ) ] = $path;
				}
			}
			return new FileScanner( $roots, $files, Components::excluded_files(), self::work_dir( $uuid ) . '/files.list' );
		}
		foreach ( Components::roots( $cp['file_components'] ) as $alias => $dir ) {
			$roots[ $alias ] = array( $dir, new ExclusionRules( $patterns, Components::absolute_exclusions( $alias, $dir ) ) );
		}
		if ( in_array( Components::CONFIG, $cp['file_components'], true ) && Components::wp_config_path() ) {
			$files['config'] = str_replace( '\\', '/', (string) Components::wp_config_path() );
		}
		return new FileScanner( $roots, $files, Components::excluded_files(), self::work_dir( $uuid ) . '/files.list' );
	}

	/** Absolute source path for a list entry. */
	private function source_path( array $cp, string $alias, string $rel ): ?string {
		if ( ! empty( $cp['include'] ) ) {
			$map = self::include_roots( (array) $cp['include'] );
			if ( isset( $map[ $alias ] ) ) {
				return is_dir( $map[ $alias ] ) ? $map[ $alias ] . '/' . $rel : $map[ $alias ];
			}
			if ( isset( $map[ $alias . '/' . $rel ] ) ) {
				return $map[ $alias . '/' . $rel ]; // Single-file plugin.
			}
			return null;
		}
		if ( 'config' === $alias ) {
			$cfg = Components::wp_config_path();
			return $cfg ? str_replace( '\\', '/', $cfg ) : null;
		}
		$roots = Components::roots( $cp['file_components'] );
		return isset( $roots[ $alias ] ) ? $roots[ $alias ] . '/' . $rel : null;
	}

	/**
	 * @param array<string, mixed> $cp
	 * @param callable(): bool     $yield
	 * @return array<string, mixed>
	 */
	private function archive_files( string $uuid, array $cp, callable $yield ): array {
		$key   = $cp['encrypt'] ? $this->keyring : null;
		$tar   = SegmentedWriter::open( $cp['parts']['files'], $key );
		$index = SegmentedWriter::open( $cp['parts']['index'], $key );
		$list  = fopen( self::work_dir( $uuid ) . '/files.list', 'rb' ); // phpcs:ignore
		$base  = ! empty( $cp['inc'] ) ? $this->tracker() : null;
		$f     = $cp['files'];

		try {
			if ( ! $list ) {
				throw new \RuntimeException( 'The backup file list is missing.' );
			}
			fseek( $list, (int) $f['offset'] );
			while ( true ) {
				if ( null === $f['cur'] ) {
					$line = fgets( $list );
					if ( false === $line || '' === trim( $line ) ) {
						$tar->write( Tar::end() );
						$f['ended'] = true;
						break;
					}
					$f['offset'] = ftell( $list );
					$item        = FileScanner::decode_line( $line );
					$src         = $this->source_path( $cp, $item['alias'], $item['rel'] );
					clearstatcache( true, (string) $src );
					if ( null === $src || ! is_file( $src ) || ! is_readable( $src ) ) {
						self::note( $f['vanished'], $item['alias'] . '/' . $item['rel'] );
						continue;
					}
					$size = (int) filesize( $src );
					$name = 'config' === $item['alias'] ? 'config/wp-config.php' : $item['alias'] . '/' . $item['rel'];
					if ( $base ) {
						if ( $base->is_unchanged( (int) $cp['job_id'], $name, $size, (int) filemtime( $src ) ) ) {
							++$f['unchanged']; // Same size and modification time as in the base chain.
							if ( 0 === $f['unchanged'] % 200 && $yield() ) {
								break; // Long runs of unchanged files must still respect the time budget.
							}
							continue;
						}
					}
					$tar->write( Tar::file_header( $name, $size, (int) filemtime( $src ), fileperms( $src ) & 0777 ) );
					$f['cur'] = array(
						'name'    => $name,
						'src'     => $src,
						'size'    => $size,
						'mtime'   => (int) filemtime( $src ),
						'written' => 0,
						'hash'    => base64_encode( serialize( hash_init( 'sha256' ) ) ),
						'changed' => false,
					);
				}

				$f['cur'] = $this->copy_entry( $f['cur'], $tar, $yield );
				if ( $f['cur']['written'] < $f['cur']['size'] ) {
					break; // Yielded mid-file.
				}
				$cur = $f['cur'];
				$tar->write( Tar::padding( $cur['size'] ) );
				$sha = hash_final( unserialize( base64_decode( $cur['hash'], true ), array( 'allowed_classes' => array( \HashContext::class ) ) ) );
				$row = array( 's' => $cur['size'], 'm' => $cur['mtime'], 'h' => $sha );
				if ( mb_check_encoding( $cur['name'], 'UTF-8' ) ) {
					$row = array( 'p' => $cur['name'] ) + $row;
				} else {
					$row = array( 'p64' => base64_encode( $cur['name'] ) ) + $row;
				}
				$index->write( json_encode( $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
				if ( $cur['changed'] ) {
					self::note( $f['changed'], $cur['name'] );
				}
				++$f['count'];
				$f['bytes'] += $cur['size'];
				$f['cur']    = null;
				if ( $yield() ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			$tar->abort();
			$index->abort();
			throw $e;
		} finally {
			if ( $list ) {
				fclose( $list ); // phpcs:ignore
			}
		}
		$cp['parts']['files'] = $tar->close();
		$cp['parts']['index'] = $index->close();
		$cp['files']          = $f;
		return $cp;
	}

	/**
	 * Copy file bytes into the tar stream. If the file shrank, pad with zeros;
	 * if it grew, stop at the declared size. Either way the file is flagged as
	 * changed during backup.
	 *
	 * @param array<string, mixed> $cur
	 * @return array<string, mixed>
	 */
	private function copy_entry( array $cur, SegmentedWriter $tar, callable $yield ): array {
		if ( $cur['written'] >= $cur['size'] ) {
			return $cur;
		}
		$hash = unserialize( base64_decode( $cur['hash'], true ), array( 'allowed_classes' => array( \HashContext::class ) ) );
		$fh   = @fopen( $cur['src'], 'rb' ); // phpcs:ignore
		if ( $fh && $cur['written'] > 0 ) {
			if ( 0 !== fseek( $fh, $cur['written'] ) || (int) @filemtime( $cur['src'] ) !== $cur['mtime'] ) { // phpcs:ignore
				$cur['changed'] = true;
			}
		}
		if ( ! $fh ) {
			$cur['changed'] = true;
		}
		while ( $cur['written'] < $cur['size'] ) {
			$want = min( self::READ_SIZE, $cur['size'] - $cur['written'] );
			$data = $fh ? (string) fread( $fh, $want ) : ''; // phpcs:ignore
			if ( '' === $data ) {
				$data           = str_repeat( "\0", $want );
				$cur['changed'] = true;
			}
			$tar->write( $data );
			hash_update( $hash, $data );
			$cur['written'] += strlen( $data );
			if ( $cur['written'] < $cur['size'] && $yield() ) {
				break;
			}
		}
		if ( $fh ) {
			if ( $cur['written'] >= $cur['size'] && '' !== (string) fread( $fh, 1 ) ) { // phpcs:ignore
				$cur['changed'] = true; // Grew during backup; captured up to the original size.
			}
			fclose( $fh ); // phpcs:ignore
		}
		$cur['hash'] = base64_encode( serialize( $hash ) );
		return $cur;
	}

	/** @param array<string, mixed> $cp */
	private function finalize( array $backup, array $cp ): array {
		$key = $cp['encrypt'] ? $this->keyring : null;
		$dir = self::backup_dir( $backup['uuid'] );
		foreach ( array( 'files', 'index', 'deleted' ) as $role ) {
			if ( $cp['parts'][ $role ] && empty( $cp['parts'][ $role ]['finalized'] ) ) {
				$cp['parts'][ $role ] = SegmentedWriter::finalize( $cp['parts'][ $role ], $key );
			}
		}

		$parts = array();
		$size  = 0;
		foreach ( $cp['parts'] as $role => $state ) {
			if ( ! $state ) {
				continue;
			}
			$d                                  = PartReader::descriptor( $state );
			$parts[ basename( $state['file'] ) ] = array(
				'role'        => $role,
				'compression' => Manifest::COMPRESSION,
				'encrypted'   => $d['encrypted'],
				'encryption'  => $d['encrypted'] ? Manifest::ENCRYPTION : null,
				'key_id'      => $d['encrypted'] ? (string) $state['enc']['key_id'] : null,
				'size'        => $d['size'],
				'sha256'      => $d['sha256'],
				'plain_bytes' => $d['plain'],
				'records'     => $d['records'],
				'segments'    => $d['segments'],
			);
			$size += $d['size'];
		}

		$warnings = array_filter(
			array(
				'skipped'          => $cp['scan']['skipped'] ?? array(),
				'skipped_count'    => $cp['scan']['skipped_count'] ?? 0,
				'changed'          => $cp['files']['changed']['items'] ?? array(),
				'changed_count'    => $cp['files']['changed']['count'] ?? 0,
				'vanished'         => $cp['files']['vanished']['items'] ?? array(),
				'vanished_count'   => $cp['files']['vanished']['count'] ?? 0,
			)
		);

		$manifest = array(
			'uuid'       => $backup['uuid'],
			'type'       => $backup['type'],
			'trigger'    => $backup['trigger_source'],
			'label'      => $backup['label'],
			'components' => $cp['components'],
			'created_at' => gmdate( 'c', (int) $cp['started_at'] ),
			'finished_at'=> gmdate( 'c', $this->clock->now() ),
			'generator'  => array(
				'plugin'  => 'wp-nextgen-migration',
				'version' => WPNGM_VERSION,
			),
			'site'       => Manifest::site_info(),
			'parts'      => $parts,
			'database'   => $cp['parts']['database'] ? array(
				'format'     => DatabaseExporter::FORMAT,
				'tables'     => $cp['db']['tables'],
				'rows'       => $cp['db']['rows'],
				'total_rows' => $cp['db']['total'],
			) : null,
			'files'      => $cp['parts']['files'] ? array(
				'count'    => $cp['files']['count'],
				'bytes'    => $cp['files']['bytes'],
				'roots'    => Components::roots( $cp['file_components'] ),
				'excluded_patterns' => array_merge( ExclusionRules::DEFAULT_PATTERNS, $cp['exclusions'] ),
				'excluded_count'    => $cp['scan']['excluded_count'],
				'unchanged'         => (int) ( $cp['files']['unchanged'] ?? 0 ),
				'deleted'           => (int) ( $cp['inc']['count'] ?? 0 ),
			) : null,
			'mode'       => $cp['mode'] ?? 'full',
			// Older backups this one builds on, oldest first (empty for a full backup).
			'chain'      => ! empty( $cp['inc'] ) ? array_map( fn( $id ) => (string) ( $this->backups->find( (int) $id )['uuid'] ?? '' ), $cp['inc']['chain'] ) : array(),
			'warnings'   => $warnings,
			'portable'   => (bool) $backup['portable'],
		);
		$hash = Manifest::write( $dir, $manifest, $this->signer, $backup['portable'] ? (array) json_decode( (string) $backup['kdf'], true ) : null );

		$this->backups->update(
			(int) $backup['id'],
			array(
				'status'         => BackupRepository::VERIFYING,
				'size_bytes'     => $size + (int) filesize( $dir . '/' . Manifest::FILE ),
				'file_count'     => (int) ( $cp['files']['count'] ?? 0 ),
				'manifest_hash'  => $hash,
				'format_version' => Manifest::FORMAT_VERSION,
				'warnings'       => $warnings ? wp_json_encode( $warnings ) : null,
				'mode'           => $cp['mode'] ?? 'full',
				'parent_id'      => ! empty( $cp['inc'] ) ? (int) end( $cp['inc']['chain'] ) : null,
			)
		);
		$cp['phase']  = 'verify';
		$cp['verify'] = BackupVerifier::initial_state();
		return $cp;
	}

	/** @param array<string, mixed> $cp */
	private function complete( Job $job, array $backup, array $cp, string $owner ): StepResult {
		$now = $this->clock->mysql();
		$this->backups->update(
			(int) $backup['id'],
			array(
				'status'       => BackupRepository::COMPLETED,
				'verified'     => 1,
				'verified_at'  => $now,
				'completed_at' => $now,
				'error'        => null,
			)
		);
		self::remove_dir( self::work_dir( $backup['uuid'] ) );
		IncrementalIndex::for_job( $job->id )->drop();
		$this->locks->release( self::LOCK, $owner );

		$v       = $cp['verify']['checked'];
		$fresh   = (array) $this->backups->find( (int) $backup['id'] );
		$warn    = (int) ( $fresh['warnings']['skipped_count'] ?? 0 ) + (int) ( $fresh['warnings']['changed_count'] ?? 0 ) + (int) ( $fresh['warnings']['vanished_count'] ?? 0 );
		$mode    = (string) ( $cp['mode'] ?? 'full' );
		$message = sprintf(
			'%s completed and verified: %d files and %d SQL statements checked, %s.%s%s',
			'full' === $mode ? 'Backup' : ucfirst( $mode ) . ' backup',
			$v['files'],
			$v['statements'],
			size_format( (int) $fresh['size_bytes'] ),
			'full' !== $mode ? sprintf( ' %d unchanged files skipped, %d deletions recorded.', (int) ( $cp['files']['unchanged'] ?? 0 ), (int) ( $cp['inc']['count'] ?? 0 ) ) : '',
			$warn ? sprintf( ' %d warning(s) - see backup details.', $warn ) : ''
		);
		Plugin::audit( 'backup.create', 'success', 'backup', $backup['uuid'], array( 'size' => $fresh['size_bytes'], 'files' => $v['files'], 'encrypted' => $cp['encrypt'], 'warnings' => $warn, 'mode' => $mode ) );
		$this->logger->info( 'backup', $message, array( 'job_id' => $job->id ) );
		/**
		 * A backup completed and passed verification (schedules, retention, notifications).
		 *
		 * @param array $backup Registry row.
		 */
		do_action( 'wpngm_backup_completed', $fresh );
		return StepResult::complete( $message, $cp );
	}

	public function cleanup( Job $job, string $final_status ): void {
		$backup = $this->backups->find( (int) ( $job->payload['backup_id'] ?? 0 ) );
		$this->locks->release( self::LOCK, 'job-' . $job->id );
		if ( ! $backup ) {
			return;
		}
		// The output never reached "completed", so it is not a valid backup: remove it.
		if ( BackupRepository::COMPLETED !== $backup['status'] ) {
			self::remove_dir( self::backup_dir( $backup['uuid'] ) );
			$this->backups->update(
				(int) $backup['id'],
				array(
					'status'   => Job::CANCELLED === $final_status ? BackupRepository::CANCELLED : BackupRepository::FAILED,
					'verified' => 0,
					'error'    => Job::CANCELLED === $final_status ? 'Cancelled by user.' : ( $job->error ?: 'The backup failed.' ),
				)
			);
			Plugin::audit( 'backup.create', Job::CANCELLED === $final_status ? 'cancelled' : 'failure', 'backup', $backup['uuid'], array( 'error' => $job->error ) );
			/**
			 * A backup failed or was cancelled (notifications, schedules).
			 *
			 * @param array  $backup Registry row.
			 * @param string $status "failed" or "cancelled".
			 * @param string $error
			 */
			do_action( 'wpngm_backup_failed', (array) $this->backups->find( (int) $backup['id'] ), $final_status, (string) $job->error );
		}
		self::remove_dir( self::work_dir( $backup['uuid'] ) );
		IncrementalIndex::for_job( $job->id )->drop();
	}

	/** @param array<string, mixed> $bucket */
	private static function note( array &$bucket, string $path ): void {
		$bucket['count'] = (int) ( $bucket['count'] ?? 0 ) + 1;
		if ( count( $bucket['items'] ?? array() ) < 200 ) {
			$bucket['items'][] = mb_check_encoding( $path, 'UTF-8' ) ? $path : base64_encode( $path );
		}
	}

	/** Recursively delete a directory inside plugin storage (never follows links). */
	public static function remove_dir( string $dir ): void {
		$root = realpath( Paths::storage_root() );
		$real = realpath( $dir );
		if ( false === $root || false === $real || ! str_starts_with( str_replace( '\\', '/', $real ), str_replace( '\\', '/', $root ) . '/' ) ) {
			return;
		}
		self::delete_tree( str_replace( '\\', '/', $real ) );
	}

	/**
	 * Delete $dir's contents without ever descending into a link or NTFS
	 * junction (PHP 8.0 reports junctions as plain directories): an entry is
	 * only recursed into when its resolved path is its own path inside $dir.
	 */
	public static function delete_tree( string $dir ): void {
		$names = @scandir( $dir ); // phpcs:ignore
		foreach ( $names ?: array() as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$path = $dir . '/' . $name;
			$res  = realpath( $path );
			$own  = false !== $res && 0 === strcasecmp( str_replace( '\\', '/', $res ), $path );
			if ( ! is_link( $path ) && $own && is_dir( $path ) ) {
				self::delete_tree( $path );
				continue;
			}
			// Files, links and junctions: remove the entry itself, never the target.
			if ( ! @unlink( $path ) ) { // phpcs:ignore
				@rmdir( $path ); // phpcs:ignore -- junctions/directory links on Windows.
			}
		}
		@rmdir( $dir ); // phpcs:ignore
	}
}
