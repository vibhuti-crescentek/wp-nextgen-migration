<?php
/**
 * Fixed-window rate limiter. The counter store is pluggable; production uses
 * WordPress transients (object-cache aware), tests use an in-memory array.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

use WPNextGenMigration\Core\Clock;

final class RateLimiter {

	/** @var callable(string): mixed */
	private $get;

	/** @var callable(string, mixed, int): void */
	private $set;

	/**
	 * @param callable(string): mixed              $get Read counter state by key.
	 * @param callable(string, mixed, int): void   $set Write counter state with TTL seconds.
	 */
	public function __construct( callable $get, callable $set, private Clock $clock ) {
		$this->get = $get;
		$this->set = $set;
	}

	public static function with_transients( Clock $clock ): self {
		return new self(
			static fn( string $key ) => get_transient( $key ),
			static function ( string $key, $value, int $ttl ): void {
				set_transient( $key, $value, $ttl );
			},
			$clock
		);
	}

	/**
	 * Record a hit. Returns true if allowed, false if the limit is exceeded.
	 *
	 * @param string $bucket  Action name, e.g. "rest:backup.create".
	 * @param string $subject User id or IP address.
	 */
	public function hit( string $bucket, string $subject, int $limit, int $window_seconds ): bool {
		$key   = 'wpngm_rl_' . substr( hash( 'sha256', $bucket . '|' . $subject ), 0, 32 );
		$now   = $this->clock->now();
		$state = ( $this->get )( $key );

		if ( ! is_array( $state ) || ! isset( $state['start'], $state['count'] ) || $now - (int) $state['start'] >= $window_seconds ) {
			$state = array(
				'start' => $now,
				'count' => 0,
			);
		}
		++$state['count'];
		( $this->set )( $key, $state, max( 1, $window_seconds - ( $now - (int) $state['start'] ) ) );

		return $state['count'] <= $limit;
	}

	/** Seconds until the current window for this bucket resets. */
	public function retry_after( string $bucket, string $subject, int $window_seconds ): int {
		$key   = 'wpngm_rl_' . substr( hash( 'sha256', $bucket . '|' . $subject ), 0, 32 );
		$state = ( $this->get )( $key );
		if ( ! is_array( $state ) || ! isset( $state['start'] ) ) {
			return 0;
		}
		return max( 0, $window_seconds - ( $this->clock->now() - (int) $state['start'] ) );
	}
}
