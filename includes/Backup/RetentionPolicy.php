<?php
/**
 * Decides which backups a schedule may delete. Pure logic, no I/O.
 *
 * Kept (never deleted):
 *  - protected backups;
 *  - the newest `keep_last` verified backups (at least 1);
 *  - verified backups younger than `keep_days`;
 *  - GFS: the newest verified backup of each of the last `daily` days,
 *    `weekly` ISO weeks and `monthly` months (site timezone);
 *  - every base an otherwise-kept incremental/differential backup needs;
 *  - the newest verified backup of the whole site ($newest_site_verified).
 * Candidates are only this schedule's completed backups. Completed backups
 * that failed verification are deleted once a newer verified one exists.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

final class RetentionPolicy {

	/**
	 * @param list<array{id: int, created: int, verified: bool, protected: bool, parent_id: ?int}> $backups this schedule's completed backups
	 * @param array{keep_last?: int, keep_days?: int, daily?: int, weekly?: int, monthly?: int} $policy
	 * @param array<int, ?int> $all_parents id => parent_id for ALL backups (dependency closure across schedules)
	 * @return array{delete: list<int>, keep: list<int>, reasons: array<int, string>}
	 */
	public static function select( array $backups, array $policy, int $now, \DateTimeZone $tz, array $all_parents = array(), ?int $newest_site_verified = null ): array {
		$keep_last = (int) ( $policy['keep_last'] ?? 0 );
		$keep_days = (int) ( $policy['keep_days'] ?? 0 );
		$gfs       = array( 'daily' => (int) ( $policy['daily'] ?? 0 ), 'weekly' => (int) ( $policy['weekly'] ?? 0 ), 'monthly' => (int) ( $policy['monthly'] ?? 0 ) );
		if ( ! $keep_last && ! $keep_days && ! array_filter( $gfs ) ) {
			return array( 'delete' => array(), 'keep' => array_column( $backups, 'id' ), 'reasons' => array() ); // No policy: keep everything.
		}
		usort( $backups, static fn( $a, $b ) => array( $b['created'], $b['id'] ) <=> array( $a['created'], $a['id'] ) ); // Newest first.

		$keep    = array();
		$reasons = array();
		$mark    = static function ( int $id, string $why ) use ( &$keep, &$reasons ): void {
			$keep[ $id ] = true;
			$reasons[ $id ] = $reasons[ $id ] ?? $why;
		};

		$verified = array_values( array_filter( $backups, static fn( $b ) => $b['verified'] ) );
		foreach ( $backups as $b ) {
			if ( $b['protected'] ) {
				$mark( $b['id'], 'protected' );
			}
		}
		foreach ( array_slice( $verified, 0, max( 1, $keep_last ) ) as $b ) {
			$mark( $b['id'], 'newest' );
		}
		if ( $keep_days ) {
			foreach ( $verified as $b ) {
				if ( $b['created'] >= $now - $keep_days * 86400 ) {
					$mark( $b['id'], 'age' );
				}
			}
		}
		foreach ( array( 'daily' => 'Y-m-d', 'weekly' => 'o-\WW', 'monthly' => 'Y-m' ) as $kind => $fmt ) {
			if ( ! $gfs[ $kind ] ) {
				continue;
			}
			$buckets = array();
			foreach ( $verified as $b ) { // Newest first: the first in each bucket is kept.
				$key = ( new \DateTimeImmutable( '@' . $b['created'] ) )->setTimezone( $tz )->format( $fmt );
				if ( ! isset( $buckets[ $key ] ) && count( $buckets ) < $gfs[ $kind ] ) {
					$buckets[ $key ] = true;
					$mark( $b['id'], $kind );
				}
			}
		}
		if ( null !== $newest_site_verified ) {
			$mark( $newest_site_verified, 'newest verified backup of the site' );
		}

		// Dependency closure: a kept incremental needs its whole chain.
		$parents = $all_parents + array_column( $backups, 'parent_id', 'id' );
		foreach ( array_keys( $keep ) as $id ) {
			$p     = $parents[ $id ] ?? null;
			$guard = 0;
			while ( null !== $p && $guard++ < 10000 ) {
				$mark( (int) $p, 'base of a kept backup' );
				$p = $parents[ $p ] ?? null;
			}
		}

		$delete = array();
		foreach ( $backups as $b ) {
			if ( ! isset( $keep[ $b['id'] ] ) ) {
				$delete[] = $b['id'];
			}
		}
		// Delete dependents before their bases (newest first already holds within a chain).
		return array( 'delete' => $delete, 'keep' => array_keys( $keep ), 'reasons' => $reasons );
	}
}
