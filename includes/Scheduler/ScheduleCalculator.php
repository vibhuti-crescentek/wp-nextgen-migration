<?php
/**
 * Computes the next run time of a backup schedule, in the site's timezone
 * (DST-safe: wall-clock times are resolved by PHP's timezone database; a
 * time that does not exist on a spring-forward day runs at the next valid
 * moment, an ambiguous one on the fall-back day runs once).
 *
 * Frequencies:
 *   every_15_minutes  aligned to :00 :15 :30 :45
 *   hourly            every hour at minute MM of "time"
 *   daily             every day at "time"
 *   weekly            on "weekday" (0 = Sunday … 6) at "time"
 *   monthly           on "monthday" (1–31; clamped to the month's last day) at "time"
 *   custom            every "interval_hours" (1–168), anchored at "time" (local)
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

final class ScheduleCalculator {

	public const FREQUENCIES = array( 'every_15_minutes', 'hourly', 'daily', 'weekly', 'monthly', 'custom' );

	/** Nominal interval in seconds (used for health: "overdue" detection). */
	public static function interval( array $s ): int {
		switch ( $s['frequency'] ) {
			case 'every_15_minutes':
				return 900;
			case 'hourly':
				return 3600;
			case 'daily':
				return 86400;
			case 'weekly':
				return 7 * 86400;
			case 'monthly':
				return 31 * 86400;
			default:
				return max( 1, (int) ( $s['interval_hours'] ?? 24 ) ) * 3600;
		}
	}

	/**
	 * First run time strictly after $after (UTC timestamp).
	 *
	 * @param array{frequency: string, time?: string, weekday?: int, monthday?: int, interval_hours?: int} $s
	 */
	public static function next( array $s, int $after, \DateTimeZone $tz ): int {
		[ $hh, $mm ] = self::time( (string) ( $s['time'] ?? '03:00' ) );
		$local       = ( new \DateTimeImmutable( '@' . $after ) )->setTimezone( $tz );

		switch ( $s['frequency'] ) {
			case 'every_15_minutes':
				return ( intdiv( $after, 900 ) + 1 ) * 900;

			case 'hourly':
				$c = $local->setTime( (int) $local->format( 'H' ), $mm );
				for ( $i = 0; $i < 3 && $c->getTimestamp() <= $after; $i++ ) {
					$c = $c->modify( '+1 hour' );
				}
				return $c->getTimestamp();

			case 'daily':
				return self::first_after( $after, static fn( int $d ) => $local->modify( "+$d day" )->setTime( $hh, $mm ) );

			case 'weekly':
				$wd = max( 0, min( 6, (int) ( $s['weekday'] ?? 0 ) ) );
				return self::first_after(
					$after,
					static function ( int $d ) use ( $local, $wd, $hh, $mm ) {
						$day = $local->modify( "+$d day" );
						return (int) $day->format( 'w' ) === $wd ? $day->setTime( $hh, $mm ) : null;
					},
					8
				);

			case 'monthly':
				$md = max( 1, min( 31, (int) ( $s['monthday'] ?? 1 ) ) );
				return self::first_after(
					$after,
					static function ( int $m ) use ( $local, $md, $hh, $mm ) {
						$first = $local->modify( 'first day of this month' )->modify( "+$m month" );
						$day   = min( $md, (int) $first->format( 't' ) );
						return $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $day )->setTime( $hh, $mm );
					},
					3
				);

			case 'custom':
				$every  = max( 1, min( 168, (int) ( $s['interval_hours'] ?? 24 ) ) ) * 3600;
				$anchor = $local->setTime( $hh, $mm )->getTimestamp();
				if ( $anchor > $after ) {
					$anchor -= (int) ( ceil( ( $anchor - $after ) / $every ) ) * $every;
				}
				return $anchor + ( intdiv( $after - $anchor, $every ) + 1 ) * $every;
		}
		throw new \InvalidArgumentException( 'Unknown schedule frequency.' );
	}

	/** @param callable(int): ?\DateTimeImmutable $candidate */
	private static function first_after( int $after, callable $candidate, int $tries = 3 ): int {
		for ( $i = 0; $i < $tries; $i++ ) {
			$c = $candidate( $i );
			if ( $c && $c->getTimestamp() > $after ) {
				return $c->getTimestamp();
			}
		}
		throw new \RuntimeException( 'No next run found.' );
	}

	/** @return array{0: int, 1: int} */
	public static function time( string $hhmm ): array {
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $hhmm, $m ) ) {
			throw new \InvalidArgumentException( 'Time must be HH:MM.' );
		}
		return array( (int) $m[1], (int) $m[2] );
	}
}
