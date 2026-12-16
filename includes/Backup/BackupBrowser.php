<?php
/**
 * Lists what a backup contains, from its signed per-file index, without
 * extracting anything. Streams the index segment by segment (bounded memory)
 * and aggregates one directory level at a time.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Archive\PartReader;
use WPNextGenMigration\Security\Keyring;

final class BackupBrowser {

	public const MAX_ENTRIES = 2000;

	public function __construct( private string $dir, private array $manifest, private Keyring $keyring ) {
	}

	/** Stream every index row (name, size). @param callable(string, int): void $fn */
	public function each( callable $fn ): void {
		$index = null;
		foreach ( (array) $this->manifest['parts'] as $name => $p ) {
			if ( 'index' === $p['role'] ) {
				$index = array(
					'name'      => (string) $name,
					'file'      => $this->dir . '/' . $name,
					'segments'  => $p['segments'],
					'encrypted' => (bool) $p['encrypted'],
				);
			}
		}
		if ( ! $index ) {
			return;
		}
		$aad = Manifest::part_aad( (string) $this->manifest['uuid'], $index['name'] );
		foreach ( array_keys( $index['segments'] ) as $seg ) {
			$buffer = '';
			PartReader::decode_segment(
				$index,
				$seg,
				$index['encrypted'] ? $this->keyring : null,
				static function ( string $chunk ) use ( &$buffer, $fn ): void {
					$buffer .= $chunk;
					while ( false !== ( $nl = strpos( $buffer, "\n" ) ) ) {
						$row    = json_decode( substr( $buffer, 0, $nl ), true );
						$buffer = substr( $buffer, $nl + 1 );
						if ( is_array( $row ) ) {
							$fn( isset( $row['p64'] ) ? (string) base64_decode( (string) $row['p64'], true ) : (string) $row['p'], (int) $row['s'] );
						}
					}
				},
				$aad
			);
		}
	}

	/**
	 * Immediate children of $prefix ("" = top level, otherwise ends with "/").
	 *
	 * @return array{prefix: string, entries: list<array{name: string, path: string, type: string, files: int, bytes: int}>, truncated: bool, total_files: int}
	 */
	public function list( string $prefix ): array {
		$prefix  = '' === $prefix ? '' : rtrim( $prefix, '/' ) . '/';
		$entries = array();
		$total   = 0;
		$this->each(
			static function ( string $name, int $size ) use ( $prefix, &$entries, &$total ): void {
				if ( '' !== $prefix && ! str_starts_with( $name, $prefix ) ) {
					return;
				}
				++$total;
				$rest  = substr( $name, strlen( $prefix ) );
				$slash = strpos( $rest, '/' );
				$child = false === $slash ? $rest : substr( $rest, 0, $slash );
				$key   = $child . ( false === $slash ? '' : '/' );
				if ( ! isset( $entries[ $key ] ) ) {
					$entries[ $key ] = array(
						'name'  => $child,
						'path'  => $prefix . $key,
						'type'  => false === $slash ? 'file' : 'dir',
						'files' => 0,
						'bytes' => 0,
					);
				}
				++$entries[ $key ]['files'];
				$entries[ $key ]['bytes'] += $size;
			}
		);
		uasort( $entries, static fn( $a, $b ) => array( $a['type'] === 'file', $a['name'] ) <=> array( $b['type'] === 'file', $b['name'] ) );
		return array(
			'prefix'      => $prefix,
			'entries'     => array_values( array_slice( $entries, 0, self::MAX_ENTRIES ) ),
			'truncated'   => count( $entries ) > self::MAX_ENTRIES,
			'total_files' => $total,
		);
	}

	/**
	 * How many archived files each selection path matches.
	 *
	 * @param list<string> $paths
	 * @return array<string, int>
	 */
	public function count_matches( array $paths ): array {
		$counts = array_fill_keys( $paths, 0 );
		$this->each(
			static function ( string $name ) use ( &$counts ): void {
				foreach ( $counts as $p => $n ) {
					if ( $name === $p || ( str_ends_with( (string) $p, '/' ) && str_starts_with( $name, (string) $p ) ) ) {
						++$counts[ $p ];
					}
				}
			}
		);
		return $counts;
	}
}
