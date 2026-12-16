<?php
/**
 * Rewrites one line of a WP NextGEN Migration SQL dump for import into this site.
 *
 * Only the statement shapes the exporter produces are accepted:
 *   SET <whitelisted session variable> ...;
 *   DROP TABLE IF EXISTS `t`;
 *   CREATE TABLE `t` (...) ...;
 *   INSERT INTO `t` (`c`,...) VALUES (...),...;
 * Anything else is rejected, so even an authenticated package cannot run
 * arbitrary SQL. INSERT values are parsed literal by literal and re-quoted,
 * which is also where URL/path replacement happens (per column, so the
 * posts.guid column can be left untouched as WordPress recommends).
 *
 * Table names are mapped from the source prefix to a staging prefix;
 * foreign-key constraint names are made unique for the staging tables;
 * unsupported collations are mapped to available ones.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Migration;

use WPNextGenMigration\Backup\DatabaseExporter;
use WPNextGenMigration\Security\SecurityException;

final class SqlRewriter {

	private const SET_ALLOWED = '/^SET (?:NAMES utf8mb4|foreign_key_checks = [01]|unique_checks = [01]|sql_mode = \'[A-Z_,]*\'|time_zone = \'[+-]\d\d:\d\d\');$/';

	public int $statements = 0;
	public int $skipped    = 0;

	/** Number of values changed by search & replace so far. */
	public function replaced_values(): int {
		return $this->replace ? $this->replace->replaced_values : 0;
	}

	/**
	 * @param array<string, string>       $collations   unsupported => replacement
	 * @param array<string, list<string>> $skip_columns table suffix => columns never search-replaced
	 * @param list<string>|null           $only_tables  source table names to import (null = all)
	 */
	public function __construct(
		private string $src_prefix,
		private string $stage_prefix,
		private ?SearchReplace $replace = null,
		private array $collations = array(),
		private array $skip_columns = array( 'posts' => array( 'guid' ) ),
		private ?array $only_tables = null
	) {
	}

	/** Table suffix (name without the source prefix), or null if not a site table. */
	public function suffix( string $table ): ?string {
		return '' !== $this->src_prefix && str_starts_with( $table, $this->src_prefix ) && strlen( $table ) > strlen( $this->src_prefix )
			? substr( $table, strlen( $this->src_prefix ) )
			: null;
	}

	public function wanted( string $table ): bool {
		return null !== $this->suffix( $table ) && ( null === $this->only_tables || in_array( $table, $this->only_tables, true ) );
	}

	public function staged_name( string $table ): string {
		return $this->stage_prefix . (string) $this->suffix( $table );
	}

	/**
	 * @return string|null The statement to execute, or null to skip the line.
	 * @throws SecurityException On any statement the exporter never writes.
	 */
	public function rewrite( string $line ): ?string {
		if ( '' === $line || str_starts_with( $line, '-- ' ) || '--' === $line ) {
			return null;
		}
		if ( str_starts_with( $line, 'SET ' ) ) {
			if ( ! preg_match( self::SET_ALLOWED, $line ) ) {
				throw new SecurityException( 'The database dump contains a SET statement that is not allowed.' );
			}
			return $line;
		}
		if ( preg_match( '/^DROP TABLE IF EXISTS `((?:[^`]|``)+)`;$/', $line, $m ) ) {
			$table = str_replace( '``', '`', $m[1] );
			if ( ! $this->wanted( $table ) ) {
				++$this->skipped;
				return null;
			}
			return 'DROP TABLE IF EXISTS ' . DatabaseExporter::ident( $this->staged_name( $table ) ) . ';';
		}
		if ( preg_match( '/^CREATE TABLE `((?:[^`]|``)+)` \(/', $line, $m ) ) {
			return $this->rewrite_create( str_replace( '``', '`', $m[1] ), $line, strlen( $m[0] ) );
		}
		if ( preg_match( '/^INSERT INTO `((?:[^`]|``)+)` \(((?:`(?:[^`]|``)+`,?)+)\) VALUES /', $line, $m ) ) {
			$table = str_replace( '``', '`', $m[1] );
			if ( ! $this->wanted( $table ) ) {
				++$this->skipped;
				return null;
			}
			++$this->statements;
			preg_match_all( '/`((?:[^`]|``)+)`/', $m[2], $cols );
			$columns = array_map( static fn( $c ) => str_replace( '``', '`', $c ), $cols[1] );
			$head    = 'INSERT INTO ' . DatabaseExporter::ident( $this->staged_name( $table ) ) . ' (' . $m[2] . ') VALUES ';
			// Nothing to replace: every column passes through, but is still parsed and validated.
			$skip = null === $this->replace || $this->replace->is_noop()
				? array_flip( $columns )
				: array_flip( $this->skip_columns[ (string) $this->suffix( $table ) ] ?? array() );
			return $head . $this->rewrite_values( $line, strlen( $m[0] ), $columns, $skip );
		}
		throw new SecurityException( 'The database dump contains a statement that is not allowed: ' . substr( preg_replace( '/[^\x20-\x7E]/', '?', $line ) ?? '', 0, 60 ) );
	}

	private function rewrite_create( string $table, string $line, int $head_len ): ?string {
		if ( ! $this->wanted( $table ) ) {
			++$this->skipped;
			return null;
		}
		if ( ! str_ends_with( $line, ';' ) || preg_match( '#/\*[!M]|\bDATA\s+DIRECTORY\b|\bINDEX\s+DIRECTORY\b|\)\s*(?:AS\s+)?SELECT\b|\bLIKE\s+`#i', $line ) ) {
			throw new SecurityException( sprintf( 'The structure of table %s contains options that are not allowed.', $table ) );
		}
		$staged = $this->staged_name( $table );
		$sql    = 'CREATE TABLE ' . DatabaseExporter::ident( $staged ) . ' (' . substr( $line, $head_len );
		// References to other site tables follow them into staging.
		$sql = (string) preg_replace_callback(
			'/\bREFERENCES `((?:[^`]|``)+)`/',
			function ( array $r ): string {
				$ref = str_replace( '``', '`', $r[1] );
				return null !== $this->suffix( $ref ) ? 'REFERENCES ' . DatabaseExporter::ident( $this->staged_name( $ref ) ) : $r[0];
			},
			$sql
		);
		// Constraint names are unique per database: derive new ones from the staged table.
		$n   = 0;
		$sql = (string) preg_replace_callback(
			'/\bCONSTRAINT `(?:[^`]|``)+`/',
			static function () use ( $staged, &$n ): string {
				return 'CONSTRAINT `wpngm_fk_' . substr( md5( $staged . ':' . ( $n++ ) ), 0, 16 ) . '`';
			},
			$sql
		);
		if ( $this->collations ) {
			$sql = strtr( $sql, $this->collations );
		}
		return $sql;
	}

	/**
	 * Parse the VALUES list, replace in string literals and re-quote.
	 *
	 * @param list<string>       $columns
	 * @param array<string, int> $skip
	 */
	private function rewrite_values( string $line, int $pos, array $columns, array $skip ): string {
		$len   = strlen( $line );
		$out   = '';
		$ncols = count( $columns );
		while ( true ) {
			if ( '(' !== ( $line[ $pos ] ?? '' ) ) {
				throw new SecurityException( 'Malformed INSERT statement in the database dump.' );
			}
			++$pos;
			$vals = array();
			for ( $i = 0; $i < $ncols; $i++ ) {
				$vals[] = $this->literal( $line, $pos, $len, isset( $skip[ $columns[ $i ] ] ) );
				$sep    = $line[ $pos ] ?? '';
				if ( $i < $ncols - 1 ? ',' !== $sep : ')' !== $sep ) {
					throw new SecurityException( 'Malformed INSERT statement in the database dump (column count).' );
				}
				++$pos;
			}
			$out .= '(' . implode( ',', $vals ) . ')';
			$next = $line[ $pos ] ?? '';
			if ( ';' === $next && $pos === $len - 1 ) {
				return $out . ';';
			}
			if ( ',' !== $next ) {
				throw new SecurityException( 'Malformed INSERT statement in the database dump.' );
			}
			$out .= ',';
			++$pos;
		}
	}

	/** One literal at $pos, rewritten. */
	private function literal( string $line, int &$pos, int $len, bool $raw ): string {
		$c = $line[ $pos ] ?? '';
		if ( "'" === $c ) {
			$start = $pos;
			$value = '';
			++$pos;
			while ( true ) {
				$run    = strcspn( $line, "\\'", $pos );
				$value .= substr( $line, $pos, $run );
				$pos   += $run;
				if ( $pos >= $len ) {
					throw new SecurityException( 'Unterminated string in the database dump.' );
				}
				if ( "'" === $line[ $pos ] ) {
					++$pos;
					break;
				}
				$e      = $line[ $pos + 1 ] ?? '';
				$value .= match ( $e ) {
					'0'     => "\0",
					'n'     => "\n",
					'r'     => "\r",
					'Z'     => "\x1a",
					't'     => "\t",
					'b'     => "\x08",
					'%'     => '\\%',
					'_'     => '\\_',
					default => $e,
				};
				$pos += 2;
			}
			if ( $raw ) {
				return substr( $line, $start, $pos - $start );
			}
			return DatabaseExporter::quote( $this->replace ? $this->replace->replace( $value ) : $value );
		}
		// Hex first (else "0x00ff" would match as the number 0); a literal must end at "," or ")".
		if ( preg_match( '/\G(?:0x[0-9a-fA-F]+|NULL|-?\d+(?:\.\d+)?(?:[eE][-+]?\d+)?)(?=[,)])/', $line, $m, 0, $pos ) ) {
			$pos += strlen( $m[0] );
			return $m[0];
		}
		throw new SecurityException( 'Unsupported value in the database dump.' );
	}

}
