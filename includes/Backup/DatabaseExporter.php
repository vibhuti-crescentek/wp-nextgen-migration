<?php
/**
 * Resumable, bounded-memory SQL export.
 *
 * Output format (one statement per line - string literals escape newlines,
 * so a line is always a complete statement):
 *
 *   -- WPMAI-SQL 1
 *   SET ...;                                   session settings
 *   -- WPMAI-TABLE `name`
 *   DROP TABLE IF EXISTS `name`;
 *   CREATE TABLE `name` (...);                 newlines collapsed
 *   INSERT INTO `name` (`a`,`b`) VALUES (...),(...);
 *   -- WPMAI-TABLE-END `name` rows=N
 *   -- WPMAI-END tables=T rows=R
 *
 * Rows are paged by primary key (keyset) when the key is a single integer
 * column, otherwise by ORDER BY key + OFFSET. Plugin-internal tables and
 * options (credentials, audit head) are never exported.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Archive\SegmentedWriter;

final class DatabaseExporter {

	public const FORMAT          = 1;
	public const MAX_STATEMENT   = 1048576;
	private const MIN_BATCH      = 50;
	private const MAX_BATCH      = 5000;
	private const BINARY_TYPES   = '/^(tiny|medium|long)?blob|^(var)?binary|^bit|^geometry|^point|^linestring|^polygon|^multi|^geometrycollection/i';
	private const INTEGER_TYPES  = '/^(tiny|small|medium|big)?int/i';

	/** @return list<string> Tables to export. */
	public static function tables(): array {
		global $wpdb;
		$like = $wpdb->esc_like( $wpdb->base_prefix ) . '%';
		// phpcs:ignore WordPress.DB
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL TABLES LIKE %s', $like ), ARRAY_N );
		$own    = $wpdb->base_prefix . 'wpngm_';
		$tables = array();
		foreach ( $rows ?: array() as $r ) {
			if ( 'BASE TABLE' === strtoupper( (string) $r[1] ) && ! str_starts_with( (string) $r[0], $own ) ) {
				$tables[] = (string) $r[0];
			}
		}
		sort( $tables, SORT_STRING );
		/** Filter the list of tables included in database backups. */
		return array_values( (array) apply_filters( 'wpngm_backup_tables', $tables ) );
	}

	/** Approximate size of the tables in bytes (for disk-space checks). */
	public static function estimate_bytes( array $tables ): int {
		global $wpdb;
		if ( ! $tables ) {
			return 0;
		}
		$in = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
		// phpcs:ignore WordPress.DB
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(data_length),0) FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name IN ($in)", $tables ) );
	}

	/** @return array<string, mixed> */
	public static function initial_state( array $tables ): array {
		return array(
			'tables' => $tables,
			'i'      => 0,
			'stage'  => 'header',
			'cursor' => null,
			'offset' => 0,
			'batch'  => 500,
			'rows'   => array(),
			'total'  => 0,
			'done'   => false,
		);
	}

	/**
	 * Export until done or yield. The caller opens/closes the writer around
	 * this call and persists both states together.
	 *
	 * @param array<string, mixed> $state
	 * @param callable(): bool     $should_yield
	 * @return array<string, mixed>
	 */
	public static function step( array $state, SegmentedWriter $w, callable $should_yield ): array {
		global $wpdb;
		$wpdb->query( "SET time_zone = '+00:00'" ); // phpcs:ignore WordPress.DB -- stable TIMESTAMP values.

		if ( 'header' === $state['stage'] ) {
			$w->write( self::header() );
			$state['stage'] = 'create';
		}

		while ( $state['i'] < count( $state['tables'] ) ) {
			$table = $state['tables'][ $state['i'] ];
			$meta  = self::table_meta( $table );

			if ( 'create' === $state['stage'] ) {
				if ( null === $meta ) {
					// Table dropped since the backup started: record and move on.
					$w->write( '-- WPMAI-TABLE-MISSING ' . self::ident( $table ) . "\n" );
					++$state['i'];
					continue;
				}
				$w->write( '-- WPMAI-TABLE ' . self::ident( $table ) . "\n" );
				$w->write( 'DROP TABLE IF EXISTS ' . self::ident( $table ) . ";\n" );
				$w->write( self::create_statement( $table ) . ";\n" );
				$state['stage']           = 'rows';
				$state['cursor']          = null;
				$state['offset']          = 0;
				$state['rows'][ $table ]  = 0;
			}

			if ( null === $meta ) {
				throw new \RuntimeException( sprintf( 'Table %s disappeared during the backup.', $table ) );
			}

			while ( true ) {
				$batch = self::fetch( $table, $meta, $state );
				if ( ! $batch['rows'] ) {
					break;
				}
				self::write_inserts( $w, $table, $meta, $batch['rows'] );
				$n                        = count( $batch['rows'] );
				$state['rows'][ $table ] += $n;
				$state['total']          += $n;
				$state['offset']         += $n;
				$state['cursor']          = $batch['cursor'];
				// Adapt batch size to row width so memory stays bounded.
				if ( $batch['bytes'] > 4 * 1048576 ) {
					$state['batch'] = max( self::MIN_BATCH, intdiv( $state['batch'], 2 ) );
				} elseif ( $batch['bytes'] < 524288 ) {
					$state['batch'] = min( self::MAX_BATCH, $state['batch'] * 2 );
				}
				if ( $n < $batch['limit'] ) {
					break;
				}
				if ( $should_yield() ) {
					return $state;
				}
			}

			$w->write( '-- WPMAI-TABLE-END ' . self::ident( $table ) . ' rows=' . $state['rows'][ $table ] . "\n" );
			++$state['i'];
			$state['stage'] = 'create';
			if ( $should_yield() ) {
				return $state;
			}
		}

		$w->write( sprintf( "-- WPMAI-END tables=%d rows=%d\n", count( $state['tables'] ), $state['total'] ) );
		$state['done'] = true;
		return $state;
	}

	public static function header(): string {
		global $wpdb;
		$server = (string) $wpdb->get_var( 'SELECT VERSION()' ); // phpcs:ignore WordPress.DB
		return '-- WPMAI-SQL ' . self::FORMAT . "\n"
			. '-- Server: ' . preg_replace( '/[^\w.\-]/', '', $server ) . "\n"
			. "SET NAMES utf8mb4;\n"
			. "SET foreign_key_checks = 0;\n"
			. "SET unique_checks = 0;\n"
			. "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n"
			. "SET time_zone = '+00:00';\n";
	}

	public static function ident( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/** MySQL string literal (backslash escaping; import runs without NO_BACKSLASH_ESCAPES). */
	public static function quote( ?string $value, bool $binary = false ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( $binary ) {
			return '' === $value ? "''" : '0x' . bin2hex( $value );
		}
		return "'" . strtr(
			$value,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				"\x1a" => '\\Z',
			)
		) . "'";
	}

	/** SHOW CREATE TABLE on a single line. */
	public static function create_statement( string $table ): string {
		global $wpdb;
		$row = $wpdb->get_row( 'SHOW CREATE TABLE ' . self::ident( $table ), ARRAY_N ); // phpcs:ignore WordPress.DB
		if ( ! $row || empty( $row[1] ) ) {
			throw new \RuntimeException( sprintf( 'Unable to read the structure of table %s.', $table ) );
		}
		return self::single_line( (string) $row[1] );
	}

	/** Collapse structural newlines (SHOW CREATE escapes newlines inside literals). */
	public static function single_line( string $sql ): string {
		return trim( (string) preg_replace( '/\s*[\r\n]+\s*/', ' ', $sql ) );
	}

	/**
	 * @return array{columns: list<string>, binary: list<bool>, key: list<string>, keyset: bool, where: string}|null
	 */
	private static function table_meta( string $table ): ?array {
		global $wpdb;
		$cols = $wpdb->get_results( 'SHOW COLUMNS FROM ' . self::ident( $table ), ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( ! $cols ) {
			return null;
		}
		$columns = array();
		$binary  = array();
		$key     = array();
		$types   = array();
		foreach ( $cols as $c ) {
			if ( stripos( (string) $c['Extra'], 'GENERATED' ) !== false ) {
				continue; // Generated columns cannot be inserted.
			}
			$columns[]               = (string) $c['Field'];
			$binary[]                = (bool) preg_match( self::BINARY_TYPES, (string) $c['Type'] );
			$types[ $c['Field'] ]    = (string) $c['Type'];
			if ( 'PRI' === $c['Key'] ) {
				$key[] = (string) $c['Field'];
			}
		}
		$keyset = 1 === count( $key ) && (bool) preg_match( self::INTEGER_TYPES, $types[ $key[0] ] ?? '' );

		$where = '';
		$names = array_flip( $columns );
		if ( str_ends_with( $table, 'options' ) && isset( $names['option_name'] ) ) {
			$where = "`option_name` NOT LIKE 'wpngm\\_%' AND `option_name` NOT LIKE '\\_transient\\_%wpngm\\_%' AND `option_name` NOT LIKE '\\_site\\_transient\\_%wpngm\\_%'";
		} elseif ( str_ends_with( $table, 'sitemeta' ) && isset( $names['meta_key'] ) ) {
			$where = "`meta_key` NOT LIKE 'wpngm\\_%' AND `meta_key` NOT LIKE '\\_site\\_transient\\_%wpngm\\_%'";
		}
		return compact( 'columns', 'binary', 'key', 'keyset', 'where' );
	}

	/**
	 * @param array<string, mixed> $meta
	 * @param array<string, mixed> $state
	 * @return array{rows: list<list<string|null>>, cursor: ?string, bytes: int, limit: int}
	 */
	private static function fetch( string $table, array $meta, array $state ): array {
		global $wpdb;
		$cols  = implode( ',', array_map( array( self::class, 'ident' ), $meta['columns'] ) );
		$limit = (int) $state['batch'];
		$conds = array();
		if ( '' !== $meta['where'] ) {
			$conds[] = $meta['where'];
		}
		if ( $meta['keyset'] ) {
			$pk = self::ident( $meta['key'][0] );
			if ( null !== $state['cursor'] ) {
				$conds[] = $wpdb->prepare( "{$pk} > %s", (string) $state['cursor'] ); // phpcs:ignore WordPress.DB
			}
			$sql = "SELECT {$cols} FROM " . self::ident( $table ) . ( $conds ? ' WHERE ' . implode( ' AND ', $conds ) : '' ) . " ORDER BY {$pk} ASC LIMIT {$limit}";
		} else {
			$order = $meta['key'] ? ' ORDER BY ' . implode( ',', array_map( array( self::class, 'ident' ), $meta['key'] ) ) : '';
			$sql   = "SELECT {$cols} FROM " . self::ident( $table ) . ( $conds ? ' WHERE ' . implode( ' AND ', $conds ) : '' ) . $order . " LIMIT {$limit} OFFSET " . (int) $state['offset'];
		}
		$rows = $wpdb->get_results( $sql, ARRAY_N ); // phpcs:ignore WordPress.DB
		if ( null === $rows && '' !== $wpdb->last_error ) {
			throw new \RuntimeException( sprintf( 'Reading table %s failed: %s', $table, $wpdb->last_error ) );
		}
		$rows   = $rows ?: array();
		$bytes  = 0;
		$cursor = $state['cursor'];
		if ( $rows && $meta['keyset'] ) {
			$idx    = array_search( $meta['key'][0], $meta['columns'], true );
			$cursor = (string) $rows[ count( $rows ) - 1 ][ $idx ];
		}
		foreach ( $rows as $r ) {
			foreach ( $r as $v ) {
				$bytes += null === $v ? 4 : strlen( (string) $v );
			}
		}
		return array(
			'rows'   => $rows,
			'cursor' => $cursor,
			'bytes'  => $bytes,
			'limit'  => $limit,
		);
	}

	/**
	 * @param array<string, mixed>     $meta
	 * @param list<list<string|null>>  $rows
	 */
	public static function write_inserts( SegmentedWriter $w, string $table, array $meta, array $rows ): void {
		$prefix = 'INSERT INTO ' . self::ident( $table ) . ' (' . implode( ',', array_map( array( self::class, 'ident' ), $meta['columns'] ) ) . ') VALUES ';
		$stmt   = '';
		foreach ( $rows as $row ) {
			$vals = array();
			foreach ( $row as $i => $v ) {
				$vals[] = self::quote( null === $v ? null : (string) $v, $meta['binary'][ $i ] );
			}
			$tuple = '(' . implode( ',', $vals ) . ')';
			if ( '' !== $stmt && strlen( $stmt ) + strlen( $tuple ) > self::MAX_STATEMENT ) {
				$w->write( $prefix . $stmt . ";\n" );
				$stmt = '';
			}
			$stmt .= ( '' === $stmt ? '' : ',' ) . $tuple;
		}
		if ( '' !== $stmt ) {
			$w->write( $prefix . $stmt . ";\n" );
		}
	}
}
