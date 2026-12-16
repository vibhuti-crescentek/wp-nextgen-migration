<?php
/**
 * Lock rows keyed by primary key: INSERT IGNORE succeeds for exactly one
 * contender. Expired locks are reclaimed.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Database\Schema;

final class WpdbLockManager implements LockManager {

	public function __construct( private Clock $clock ) {
	}

	public function acquire( string $name, string $owner, int $ttl_seconds ): bool {
		global $wpdb;
		$table = Schema::table( 'locks' );
		$now   = $this->clock->mysql();
		// phpcs:disable WordPress.DB
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE name = %s AND expires_at < %s", $name, $now ) );
		$n = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (name, owner, expires_at, created_at) VALUES (%s, %s, %s, %s)",
				$name,
				$owner,
				$this->clock->mysql( $this->clock->now() + $ttl_seconds ),
				$now
			)
		);
		// phpcs:enable
		return 1 === $n;
	}

	public function refresh( string $name, string $owner, int $ttl_seconds ): bool {
		global $wpdb;
		$table = Schema::table( 'locks' );
		// phpcs:ignore WordPress.DB
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET expires_at = %s WHERE name = %s AND owner = %s", $this->clock->mysql( $this->clock->now() + $ttl_seconds ), $name, $owner ) );
		if ( 0 === $n ) {
			// Same-second refresh changes nothing; confirm ownership explicitly.
			$holder = $this->holder( $name );
			return null !== $holder && $holder['owner'] === $owner;
		}
		return 1 === $n;
	}

	public function release( string $name, string $owner ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table( 'locks' ) . ' WHERE name = %s AND owner = %s', $name, $owner ) );
	}

	public function holder( string $name ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT owner, expires_at FROM ' . Schema::table( 'locks' ) . ' WHERE name = %s', $name ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$expires = (int) strtotime( $row['expires_at'] . ' UTC' );
		if ( $expires < $this->clock->now() ) {
			return null;
		}
		return array(
			'owner'      => (string) $row['owner'],
			'expires_at' => $expires,
		);
	}

	/** Remove all expired lock rows. */
	public function purge_expired(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table( 'locks' ) . ' WHERE expires_at < %s', $this->clock->mysql() ) );
	}
}
