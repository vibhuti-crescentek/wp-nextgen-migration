<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Backup\RetentionPolicy;
use WPNextGenMigration\Scheduler\ScheduleCalculator;

final class SchedulingRetentionTest extends TestCase {

	private \DateTimeZone $ny;

	protected function setUp(): void {
		$this->ny = new \DateTimeZone( 'America/New_York' );
	}

	private function ts( string $local, ?\DateTimeZone $tz = null ): int {
		return ( new \DateTimeImmutable( $local, $tz ?? $this->ny ) )->getTimestamp();
	}

	private function local( int $ts ): string {
		return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $this->ny )->format( 'Y-m-d H:i T' );
	}

	/** @return iterable<string, array{array<string, mixed>, string, string}> */
	public function next_cases(): iterable {
		yield '15 min aligned' => array( array( 'frequency' => 'every_15_minutes' ), '2026-03-10 10:07', '2026-03-10 10:15 EDT' );
		yield '15 min on boundary goes to next' => array( array( 'frequency' => 'every_15_minutes' ), '2026-03-10 10:15', '2026-03-10 10:30 EDT' );
		yield 'hourly at :20' => array( array( 'frequency' => 'hourly', 'time' => '00:20' ), '2026-03-10 10:25', '2026-03-10 11:20 EDT' );
		yield 'daily later today' => array( array( 'frequency' => 'daily', 'time' => '23:30' ), '2026-03-10 10:00', '2026-03-10 23:30 EDT' );
		yield 'daily tomorrow' => array( array( 'frequency' => 'daily', 'time' => '03:00' ), '2026-03-10 10:00', '2026-03-11 03:00 EDT' );
		yield 'daily exactly now is not "after"' => array( array( 'frequency' => 'daily', 'time' => '03:00' ), '2026-03-10 03:00', '2026-03-11 03:00 EDT' );
		yield 'DST spring forward: 02:30 does not exist' => array( array( 'frequency' => 'daily', 'time' => '02:30' ), '2026-03-07 12:00', '2026-03-08 03:30 EDT' );
		yield 'weekly on Sunday' => array( array( 'frequency' => 'weekly', 'weekday' => 0, 'time' => '04:00' ), '2026-03-10 10:00', '2026-03-15 04:00 EDT' );
		yield 'weekly same day later' => array( array( 'frequency' => 'weekly', 'weekday' => 2, 'time' => '22:00' ), '2026-03-10 10:00', '2026-03-10 22:00 EDT' );
		yield 'weekly same day passed' => array( array( 'frequency' => 'weekly', 'weekday' => 2, 'time' => '09:00' ), '2026-03-10 10:00', '2026-03-17 09:00 EDT' );
		yield 'monthly 31st clamps to Feb 28' => array( array( 'frequency' => 'monthly', 'monthday' => 31, 'time' => '05:00' ), '2026-02-01 00:00', '2026-02-28 05:00 EST' );
		yield 'monthly next month' => array( array( 'frequency' => 'monthly', 'monthday' => 1, 'time' => '05:00' ), '2026-03-10 10:00', '2026-04-01 05:00 EDT' );
		yield 'monthly 31st in April clamps to 30' => array( array( 'frequency' => 'monthly', 'monthday' => 31, 'time' => '05:00' ), '2026-03-31 06:00', '2026-04-30 05:00 EDT' );
		yield 'custom every 6h anchored 02:00' => array( array( 'frequency' => 'custom', 'interval_hours' => 6, 'time' => '02:00' ), '2026-03-10 09:00', '2026-03-10 14:00 EDT' );
		yield 'custom anchor later today' => array( array( 'frequency' => 'custom', 'interval_hours' => 6, 'time' => '20:00' ), '2026-03-10 09:00', '2026-03-10 14:00 EDT' );
	}

	/** @dataProvider next_cases */
	public function test_next_run( array $schedule, string $after_local, string $expected_local ): void {
		self::assertSame( $expected_local, $this->local( ScheduleCalculator::next( $schedule, $this->ts( $after_local ), $this->ny ) ) );
	}

	public function test_ambiguous_fall_back_time_runs_exactly_once(): void {
		$s    = array( 'frequency' => 'daily', 'time' => '01:30' );
		$runs = array();
		$t    = $this->ts( '2026-11-01 00:59 EDT' ); // Before the first 01:30 (EDT).
		for ( $i = 0; $i < 3; $i++ ) {
			$t      = ScheduleCalculator::next( $s, $t, $this->ny );
			$runs[] = $this->local( $t );
		}
		self::assertCount( 1, array_filter( $runs, static fn( $r ) => str_starts_with( $r, '2026-11-01' ) ), implode( ', ', $runs ) );
		self::assertSame( '2026-11-02 01:30 EST', $runs[1] );
	}

	public function test_successive_runs_never_repeat_or_go_backwards(): void {
		foreach ( ScheduleCalculator::FREQUENCIES as $f ) {
			$s   = array( 'frequency' => $f, 'time' => '01:30', 'weekday' => 0, 'monthday' => 31, 'interval_hours' => 7 );
			// Frequent schedules: a window around the March DST change; others: a full year.
			$fast = in_array( $f, array( 'every_15_minutes', 'hourly' ), true );
			$t    = $this->ts( $fast ? '2026-03-05 00:00' : '2026-01-01 00:00' );
			$end  = $this->ts( $fast ? '2026-03-12 00:00' : '2027-01-01 00:00' );
			$n   = 0;
			while ( $t < $end && $n < 40000 ) {
				$next = ScheduleCalculator::next( $s, $t, $this->ny );
				self::assertGreaterThan( $t, $next, $f );
				self::assertLessThanOrEqual( ScheduleCalculator::interval( $s ) + 3600 + 3 * 86400, $next - $t, "$f gap" );
				$t = $next;
				++$n;
			}
		}
	}

	public function test_invalid_time_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		ScheduleCalculator::next( array( 'frequency' => 'daily', 'time' => '25:00' ), 0, $this->ny );
	}

	// --- retention -----------------------------------------------------------

	/** One verified backup per day at 03:00 for $days days ending at $now. */
	private function daily( int $days, int $now ): array {
		$out = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$out[] = array( 'id' => $i + 1, 'created' => $now - $i * 86400, 'verified' => true, 'protected' => false, 'parent_id' => null );
		}
		return $out;
	}

	public function test_no_policy_keeps_everything(): void {
		$now = $this->ts( '2026-03-10 03:00' );
		self::assertSame( array(), RetentionPolicy::select( $this->daily( 10, $now ), array(), $now, $this->ny )['delete'] );
	}

	public function test_keep_last_and_protected(): void {
		$now          = $this->ts( '2026-03-10 03:00' );
		$b            = $this->daily( 10, $now );
		$b[9]['protected'] = true; // Oldest.
		$r = RetentionPolicy::select( $b, array( 'keep_last' => 3 ), $now, $this->ny );
		self::assertSame( array( 4, 5, 6, 7, 8, 9 ), $r['delete'] );
		self::assertSame( 'protected', $r['reasons'][10] );
	}

	public function test_keep_last_zero_still_keeps_the_newest_verified(): void {
		$now = $this->ts( '2026-03-10 03:00' );
		$r   = RetentionPolicy::select( $this->daily( 5, $now ), array( 'keep_days' => 1 ), $now, $this->ny );
		self::assertNotContains( 1, $r['delete'] );
	}

	public function test_gfs_daily_weekly_monthly(): void {
		$now = $this->ts( '2026-03-31 03:00' );
		$r   = RetentionPolicy::select( $this->daily( 90, $now ), array( 'daily' => 7, 'weekly' => 4, 'monthly' => 3 ), $now, $this->ny );
		$kept = array_map( fn( $id ) => ( new \DateTimeImmutable( '@' . ( $now - ( $id - 1 ) * 86400 ) ) )->setTimezone( $this->ny )->format( 'm-d' ), $r['keep'] );
		sort( $kept );
		// 7 dailies (03-25..03-31), the newest of 4 ISO weeks (Sundays 03-29, 03-22, 03-15 + this week's newest), 3 months (03-31, 02-28, 01-31).
		self::assertSame( array( '01-31', '02-28', '03-15', '03-22', '03-25', '03-26', '03-27', '03-28', '03-29', '03-30', '03-31' ), $kept );
	}

	public function test_unverified_backups_go_and_chains_are_kept_whole(): void {
		$now = $this->ts( '2026-03-10 03:00' );
		$b   = array(
			array( 'id' => 1, 'created' => $now - 5 * 86400, 'verified' => true, 'protected' => false, 'parent_id' => null ), // full
			array( 'id' => 2, 'created' => $now - 4 * 86400, 'verified' => true, 'protected' => false, 'parent_id' => 1 ),    // incr
			array( 'id' => 3, 'created' => $now - 3 * 86400, 'verified' => true, 'protected' => false, 'parent_id' => 2 ),    // incr
			array( 'id' => 4, 'created' => $now - 2 * 86400, 'verified' => false, 'protected' => false, 'parent_id' => 3 ),   // failed verification
			array( 'id' => 5, 'created' => $now - 1 * 86400, 'verified' => true, 'protected' => false, 'parent_id' => 3 ),    // incr (newest)
			array( 'id' => 6, 'created' => $now - 9 * 86400, 'verified' => true, 'protected' => false, 'parent_id' => null ), // old full, other chain
		);
		$r = RetentionPolicy::select( $b, array( 'keep_last' => 1 ), $now, $this->ny );
		sort( $r['delete'] );
		self::assertSame( array( 4, 6 ), $r['delete'], 'The newest incremental keeps its whole chain (1,2,3).' );
		self::assertSame( 'base of a kept backup', $r['reasons'][1] );
	}

	public function test_site_wide_newest_verified_is_never_deleted(): void {
		$now = $this->ts( '2026-03-10 03:00' );
		$r   = RetentionPolicy::select( $this->daily( 3, $now ), array( 'keep_last' => 1 ), $now, $this->ny, array(), 3 );
		self::assertSame( array( 2 ), $r['delete'] );
	}
}
