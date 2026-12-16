<?php
/**
 * Resumable, deterministic directory walk that writes the backup file list
 * (one JSON object per line) to disk. Directories are visited depth-first in
 * sorted order; the pending-directory stack and the list file offset are the
 * whole resume state, so a crash mid-scan loses at most one directory.
 *
 * Symlinks are never followed (recorded as skipped). Unreadable entries are
 * recorded as skipped with a reason; nothing is silently dropped.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

final class FileScanner {

	public const MAX_SKIPPED_DETAIL = 500;

	/**
	 * @param array<string, array{0: string, 1: ExclusionRules}> $roots alias => [abs dir, rules]
	 * @param array<string, string>                              $files alias => abs file (single-file components)
	 * @param list<string>                                       $excluded_files realpaths never included via a root
	 */
	public function __construct( private array $roots, private array $files, private array $excluded_files, private string $list_file ) {
	}

	/** @return array<string, mixed> */
	public function initial_state(): array {
		$aliases = array_keys( $this->roots );
		sort( $aliases, SORT_STRING );
		$stack = array();
		foreach ( array_reverse( $aliases ) as $alias ) {
			$stack[] = array( $alias, '' );
		}
		return array(
			'stack'          => $stack,
			'files_pending'  => array_keys( $this->files ),
			'offset'         => 0,
			'count'          => 0,
			'bytes'          => 0,
			'excluded_count' => 0,
			'skipped'        => array(),
			'skipped_count'  => 0,
			'done'           => false,
		);
	}

	/**
	 * Scan until done or $should_yield() returns true.
	 *
	 * @param array<string, mixed> $state
	 * @param callable(): bool     $should_yield
	 * @return array<string, mixed>
	 */
	public function step( array $state, callable $should_yield ): array {
		$fh = @fopen( $this->list_file, 'c+b' ); // phpcs:ignore
		if ( ! $fh || ! ftruncate( $fh, (int) $state['offset'] ) || 0 !== fseek( $fh, (int) $state['offset'] ) ) {
			throw new \RuntimeException( 'Unable to open the backup file list.' );
		}
		try {
			while ( $state['files_pending'] ) {
				$alias = array_shift( $state['files_pending'] );
				$path  = $this->files[ $alias ];
				if ( is_file( $path ) && is_readable( $path ) ) {
					$this->emit( $fh, $state, $alias, basename( $path ), (int) filesize( $path ), (int) filemtime( $path ) );
				} else {
					$this->skip( $state, $alias . '/' . basename( $path ), 'unreadable' );
				}
			}
			fflush( $fh );
			$state['offset'] = ftell( $fh );

			while ( $state['stack'] ) {
				list( $alias, $rel ) = array_pop( $state['stack'] );
				$this->scan_dir( $fh, $state, $alias, $rel );
				if ( ! fflush( $fh ) ) {
					throw new \RuntimeException( 'Unable to write the backup file list (disk full?).' );
				}
				$state['offset'] = ftell( $fh );
				if ( $should_yield() ) {
					return $state;
				}
			}
			$state['done'] = true;
			return $state;
		} finally {
			fclose( $fh ); // phpcs:ignore
		}
	}

	/**
	 * @param resource             $fh
	 * @param array<string, mixed> $state
	 */
	private function scan_dir( $fh, array &$state, string $alias, string $rel ): void {
		list( $root, $rules ) = $this->roots[ $alias ];
		$dir                  = '' === $rel ? $root : $root . '/' . $rel;
		$names                = @scandir( $dir ); // phpcs:ignore
		if ( false === $names ) {
			$this->skip( $state, $alias . '/' . $rel, 'directory not readable' );
			return;
		}
		$subdirs = array();
		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$child_rel = '' === $rel ? $name : $rel . '/' . $name;
			$abs       = $dir . '/' . $name;
			$archive   = $alias . '/' . $child_rel;

			if ( is_link( $abs ) || ! $this->inside_root( $alias, $abs ) ) {
				// is_link() misses NTFS junctions (PHP 8.0 even reports them as
				// directories), so containment is checked on the resolved path too.
				$this->skip( $state, $archive, 'symbolic link or junction (not followed)' );
				continue;
			}
			$is_dir = is_dir( $abs );
			if ( null !== $rules->match( $archive, $abs, $is_dir ) ) {
				++$state['excluded_count'];
				continue;
			}
			if ( $is_dir ) {
				$subdirs[] = $child_rel;
				continue;
			}
			if ( ! is_file( $abs ) ) {
				$this->skip( $state, $archive, 'not a regular file' );
				continue;
			}
			if ( $this->excluded_files && in_array( str_replace( '\\', '/', (string) realpath( $abs ) ), $this->excluded_files, true ) ) {
				++$state['excluded_count'];
				continue;
			}
			if ( ! is_readable( $abs ) ) {
				$this->skip( $state, $archive, 'not readable' );
				continue;
			}
			$size = @filesize( $abs ); // phpcs:ignore
			$this->emit( $fh, $state, $alias, $child_rel, false === $size ? 0 : (int) $size, (int) @filemtime( $abs ) ); // phpcs:ignore
		}
		// Push in reverse so pops come out in sorted order.
		foreach ( array_reverse( $subdirs ) as $sub ) {
			$state['stack'][] = array( $alias, $sub );
		}
	}

	/** @var array<string, string> alias => resolved root */
	private array $real_roots = array();

	/** True if $abs resolves to a path strictly inside its root (no link/junction escape). */
	private function inside_root( string $alias, string $abs ): bool {
		if ( ! isset( $this->real_roots[ $alias ] ) ) {
			$this->real_roots[ $alias ] = rtrim( str_replace( '\\', '/', (string) realpath( $this->roots[ $alias ][0] ) ), '/' );
		}
		$real = realpath( $abs );
		if ( false === $real || '' === $this->real_roots[ $alias ] ) {
			return false;
		}
		$real   = str_replace( '\\', '/', $real );
		$prefix = $this->real_roots[ $alias ] . '/';
		// Case-insensitive on Windows/macOS filesystems; exact elsewhere.
		return '\\' === DIRECTORY_SEPARATOR
			? 0 === strncasecmp( $real, $prefix, strlen( $prefix ) )
			: str_starts_with( $real, $prefix );
	}

	/**
	 * @param resource             $fh
	 * @param array<string, mixed> $state
	 */
	private function emit( $fh, array &$state, string $alias, string $rel, int $size, int $mtime ): void {
		$row = array(
			'a' => $alias,
			's' => $size,
			'm' => $mtime,
		);
		if ( mb_check_encoding( $rel, 'UTF-8' ) ) {
			$row['r'] = $rel;
		} else {
			$row['r64'] = base64_encode( $rel );
		}
		$line = json_encode( $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		if ( false === fwrite( $fh, $line ) ) { // phpcs:ignore
			throw new \RuntimeException( 'Unable to write the backup file list.' );
		}
		++$state['count'];
		$state['bytes'] += $size;
	}

	/** @param array<string, mixed> $state */
	private function skip( array &$state, string $path, string $reason ): void {
		++$state['skipped_count'];
		if ( count( $state['skipped'] ) < self::MAX_SKIPPED_DETAIL ) {
			$state['skipped'][] = array(
				'path'   => mb_check_encoding( $path, 'UTF-8' ) ? $path : base64_encode( $path ),
				'reason' => $reason,
			);
		}
	}

	/** Decode one list line. @return array{alias: string, rel: string, size: int, mtime: int} */
	public static function decode_line( string $line ): array {
		$row = json_decode( $line, true );
		if ( ! is_array( $row ) || ! isset( $row['a'], $row['s'] ) ) {
			throw new \RuntimeException( 'Corrupt backup file list.' );
		}
		return array(
			'alias' => (string) $row['a'],
			'rel'   => isset( $row['r'] ) ? (string) $row['r'] : (string) base64_decode( (string) $row['r64'], true ),
			'size'  => (int) $row['s'],
			'mtime' => (int) $row['m'],
		);
	}
}
