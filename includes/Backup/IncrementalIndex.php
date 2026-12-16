<?php
/**
 * The effective file state of an incremental chain, kept in a temporary
 * database table instead of PHP memory (bounded memory for any file count).
 *
 * Loading applies each chain member oldest → newest: its index rows are
 * upserted (latest version wins) and its deleted-file list removes rows.
 * All writes are idempotent, so an interrupted load is simply replayed.
 * Unchanged = same archive path, size and modification time.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Archive\PartReader;
use WPNextGenMigration\Migration\Db;
use WPNextGenMigration\Security\Keyring;

final class IncrementalIndex {

	private const BATCH = 500;

	public function __construct( private string $table ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', $table ) ) {
			throw new \InvalidArgumentException( 'Invalid work table name.' );
		}
	}

	public static function for_job( int $job_id ): self {
		global $wpdb;
		return new self( $wpdb->base_prefix . 'wpngm_inc_' . $job_id );
	}

	public function create(): void {
		Db::exec( 'CREATE TABLE IF NOT EXISTS `' . $this->table . '` ( h binary(16) NOT NULL, s bigint unsigned NOT NULL, m bigint NOT NULL, seen tinyint(1) NOT NULL DEFAULT 0, p mediumblob NOT NULL, PRIMARY KEY (h) ) ENGINE=InnoDB' );
	}

	public function drop(): void {
		Db::exec( 'DROP TABLE IF EXISTS `' . $this->table . '`' );
	}

	private static function key( string $name ): string {
		return '0x' . md5( $name );
	}

	/**
	 * Apply one segment of a member's index (role "index") or deleted list (role "deleted").
	 *
	 * @param array<string, mixed> $part PartReader descriptor
	 */
	public function apply_segment( array $part, int $seg, string $role, ?Keyring $keyring, string $aad ): void {
		$rows   = array();
		$buffer = '';
		/** @param list<array{0: string, 1: int, 2: int}> $batch */
		$flush  = function ( array $batch ) use ( $role ): void {
			if ( ! $batch ) {
				return;
			}
			if ( 'deleted' === $role ) {
				Db::exec( 'DELETE FROM `' . $this->table . '` WHERE h IN (' . implode( ',', array_map( static fn( $r ) => self::key( $r[0] ), $batch ) ) . ')' );
			} else {
				$values = array_map( static fn( $r ) => '(' . self::key( $r[0] ) . ',' . (int) $r[1] . ',' . (int) $r[2] . ',0,0x' . bin2hex( $r[0] ) . ')', $batch );
				Db::exec( 'INSERT INTO `' . $this->table . '` (h,s,m,seen,p) VALUES ' . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE s = VALUES(s), m = VALUES(m), seen = 0' );
			}
		};
		PartReader::decode_segment(
			$part,
			$seg,
			$keyring,
			static function ( string $chunk ) use ( &$buffer, &$rows, $flush ): void {
				$buffer .= $chunk;
				while ( false !== ( $nl = strpos( $buffer, "\n" ) ) ) {
					$row    = json_decode( substr( $buffer, 0, $nl ), true );
					$buffer = substr( $buffer, $nl + 1 );
					if ( is_array( $row ) ) {
						$rows[] = array( self::name( $row ), (int) ( $row['s'] ?? 0 ), (int) ( $row['m'] ?? 0 ) );
						if ( count( $rows ) >= self::BATCH ) {
							$flush( $rows );
							$rows = array();
						}
					}
				}
			},
			$aad
		);
		$flush( $rows );
	}

	/** @param array<string, mixed> $row */
	public static function name( array $row ): string {
		return isset( $row['p64'] ) ? (string) base64_decode( (string) $row['p64'], true ) : (string) ( $row['p'] ?? '' );
	}

	/** @return array{s: int, m: int}|null */
	public function lookup( string $name ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( 'SELECT s, m FROM `' . $this->table . '` WHERE h = ' . self::key( $name ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return $r ? array( 's' => (int) $r['s'], 'm' => (int) $r['m'] ) : null;
	}

	/** @param list<string> $names */
	public function mark_seen( array $names ): void {
		foreach ( array_chunk( $names, self::BATCH ) as $chunk ) {
			Db::exec( 'UPDATE `' . $this->table . '` SET seen = 1 WHERE h IN (' . implode( ',', array_map( array( self::class, 'key' ), $chunk ) ) . ')' );
		}
	}

	/**
	 * Paths of the base state not seen in the current scan, keyset-paged.
	 *
	 * @return array{names: list<string>, cursor: string}
	 */
	public function unseen( string $after_hex, int $limit = 500 ): array {
		global $wpdb;
		$rows  = $wpdb->get_results( 'SELECT HEX(h) AS k, p FROM `' . $this->table . '` WHERE seen = 0' . ( preg_match( '/^[0-9A-Fa-f]{32}$/', $after_hex ) ? ' AND h > 0x' . $after_hex : '' ) . ' ORDER BY h LIMIT ' . (int) $limit, ARRAY_A ); // phpcs:ignore WordPress.DB
		$names = array();
		$last  = $after_hex;
		foreach ( (array) $rows as $r ) {
			$names[] = (string) $r['p'];
			$last    = (string) $r['k'];
		}
		return array( 'names' => $names, 'cursor' => $last );
	}

	public function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $this->table . '`' ); // phpcs:ignore WordPress.DB
	}
}
