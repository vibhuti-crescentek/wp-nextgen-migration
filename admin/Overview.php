<?php
/**
 * Data for the Overview page. Only measured state; nothing is inferred.
 * Pro adds scores, alerts and recommendations through "wpngm_overview".
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Admin;

use WPNextGenMigration\Core\Container;
use WPNextGenMigration\Core\SystemStatus;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Migration\MigrationState;
use WPNextGenMigration\Scheduler\Job;

final class Overview {

	public const DAYS = 30;

	public function __construct( private Container $c ) {
	}

	/**
	 * @return array{
	 *   points: list<array{ts: int, state: string, offsite: bool, label: string, uuid: string}>,
	 *   last_good: int, next_run: int, storage_bytes: int, backups: int, destinations: int,
	 *   migration: array{status: string, text: string, url: string},
	 *   scores: list<array{id: string, label: string, value: ?int, text: string, url: string, locked?: bool}>,
	 *   alerts: list<array{severity: string, text: string, url: string}>,
	 *   recommendations: list<array{text: string, url: string, source?: string}>,
	 *   activity: list<array{action: string, result: string, at: int, user: string}>
	 * }
	 */
	public function collect(): array {
		global $wpdb;
		$t     = Schema::table( 'backups' );
		$since = gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( "SELECT uuid, created_at, status, verified, label, type FROM {$t} WHERE created_at >= %s AND status IN ('completed','failed') AND source_site = '' ORDER BY created_at ASC LIMIT 500", $since ), ARRAY_A );
		$last    = $wpdb->get_var( "SELECT MAX(created_at) FROM {$t} WHERE status = 'completed' AND verified = 1 AND source_site = ''" );
		$storage = (int) $wpdb->get_var( "SELECT COALESCE(SUM(size_bytes),0) FROM {$t} WHERE status = 'completed'" );
		$count   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'completed'" );
		// phpcs:enable
		$offsite = $this->c->get( 'destinations' )->offsite_index();
		$points  = array_map(
			static fn( $r ) => array(
				'ts'      => (int) strtotime( $r['created_at'] . ' UTC' ),
				'state'   => 'failed' === $r['status'] ? 'failed' : ( (int) $r['verified'] ? 'verified' : 'unverified' ),
				'offsite' => isset( $offsite[ $r['uuid'] ] ),
				'label'   => (string) ( $r['label'] ?: ucfirst( (string) $r['type'] ) ),
				'uuid'    => (string) $r['uuid'],
			),
			$rows
		);
		$next = array_filter( array_column( array_filter( $this->c->get( 'schedules' )->all(), static fn( $s ) => $s['enabled'] ), 'next_run_at' ) );
		sort( $next );
		$dests = count( array_filter( $this->c->get( 'destinations' )->all(), static fn( $d ) => $d['enabled'] ) );

		$data = array(
			'points'          => $points,
			'last_good'       => $last ? (int) strtotime( $last . ' UTC' ) : 0,
			'next_run'        => $next ? (int) strtotime( reset( $next ) . ' UTC' ) : 0,
			'storage_bytes'   => $storage,
			'backups'         => $count,
			'destinations'    => $dests,
			'migration'       => $this->migration(),
			'scores'          => array( $this->readiness( $last ? (int) strtotime( $last . ' UTC' ) : 0, $points, (bool) $next ) ),
			'alerts'          => $this->alerts(),
			'recommendations' => $this->recommendations( (bool) $last, (bool) $next, $dests ),
			'activity'        => $this->activity(),
		);
		/**
		 * Overview data. Pro adds scores (health, security, …), alerts and recommendations.
		 *
		 * @param array     $data
		 * @param Container $c
		 */
		return (array) apply_filters( 'wpngm_overview', $data, $this->c );
	}

	/** @return array{status: string, text: string, url: string} */
	private function migration(): array {
		$s   = MigrationState::get();
		$url = Admin::page_url( Admin::SLUG . '-migration' );
		if ( $this->c->get( 'jobs' )->has_active( \WPNextGenMigration\Migration\MigrationHandler::TYPE ) ) {
			return array( 'status' => 'running', 'text' => __( 'A migration or restore is running.', 'wp-nextgen-migration' ), 'url' => Admin::page_url( Admin::SLUG . '-restore' ) );
		}
		switch ( $s['status'] ?? '' ) {
			case 'applied':
				return array( 'status' => 'applied', 'text' => __( 'The last migration or restore can still be undone. Check the site, then keep it.', 'wp-nextgen-migration' ), 'url' => Admin::page_url( Admin::SLUG . '-restore' ) );
			case 'failed':
			case 'rolled_back':
				return array( 'status' => 'failed', 'text' => __( 'The last migration or restore failed and was undone.', 'wp-nextgen-migration' ), 'url' => $url );
			case 'finalized':
				return array( 'status' => 'done', 'text' => __( 'The last migration or restore was completed and kept.', 'wp-nextgen-migration' ), 'url' => $url );
		}
		return array( 'status' => 'none', 'text' => __( 'No migration yet.', 'wp-nextgen-migration' ), 'url' => $url );
	}

	/**
	 * Basic recovery readiness (Pro replaces it with the full reliability score).
	 *
	 * @param list<array<string, mixed>> $points
	 * @return array{id: string, label: string, value: ?int, text: string, url: string}
	 */
	private function readiness( int $last, array $points, bool $scheduled ): array {
		$fresh   = $last && time() - $last <= 26 * HOUR_IN_SECONDS;
		$offsite = (bool) array_filter( $points, static fn( $p ) => 'verified' === $p['state'] && $p['offsite'] );
		$value   = ( $fresh ? 40 : ( $last ? 15 : 0 ) ) + ( $offsite ? 30 : 0 ) + ( $scheduled ? 30 : 0 );
		$missing = array();
		if ( ! $fresh ) {
			$missing[] = __( 'a verified backup from the last day', 'wp-nextgen-migration' );
		}
		if ( ! $offsite ) {
			$missing[] = __( 'a remote copy', 'wp-nextgen-migration' );
		}
		if ( ! $scheduled ) {
			$missing[] = __( 'a backup schedule', 'wp-nextgen-migration' );
		}
		return array(
			'id'    => 'readiness',
			'label' => __( 'Recovery readiness', 'wp-nextgen-migration' ),
			'value' => $value,
			/* translators: %s: list */
			'text'  => $missing ? sprintf( __( 'Missing: %s.', 'wp-nextgen-migration' ), implode( ', ', $missing ) ) : __( 'Recent verified backup, remote copy and schedule in place.', 'wp-nextgen-migration' ),
			'url'   => Admin::page_url( Admin::SLUG . '-backups' ),
		);
	}

	/** @return list<array{severity: string, text: string, url: string}> */
	private function alerts(): array {
		$out    = array();
		$health = $this->c->get( 'health' )->evaluate();
		foreach ( (array) $health['issues'] as $i ) {
			if ( in_array( $i['level'], array( 'fail', 'warn' ), true ) ) {
				$out[] = array( 'severity' => 'fail' === $i['level'] ? 'critical' : 'warning', 'text' => (string) $i['message'], 'url' => Admin::page_url( Admin::SLUG . '-backups' ) );
			}
		}
		$checks = get_site_transient( 'wpngm_status_cache' );
		if ( ! is_array( $checks ) ) {
			$checks = $this->c->get( 'system_status' )->run( false );
			set_site_transient( 'wpngm_status_cache', $checks, 10 * MINUTE_IN_SECONDS );
		}
		$fails = SystemStatus::summarize( $checks )['fail'];
		if ( $fails ) {
			/* translators: %d: count */
			$out[] = array( 'severity' => 'critical', 'text' => sprintf( _n( '%d server check fails.', '%d server checks fail.', $fails, 'wp-nextgen-migration' ), $fails ), 'url' => Admin::page_url( Admin::SLUG . '-status' ) );
		}
		$failed = array_filter( $this->c->get( 'jobs' )->recent( 30 ), static fn( Job $j ) => Job::FAILED === $j->status && $j->created_at >= time() - DAY_IN_SECONDS );
		if ( $failed ) {
			/* translators: %d: count */
			$out[] = array( 'severity' => 'warning', 'text' => sprintf( _n( '%d background task failed in the last 24 hours.', '%d background tasks failed in the last 24 hours.', count( $failed ), 'wp-nextgen-migration' ), count( $failed ) ), 'url' => Admin::page_url( Admin::SLUG . '-logs' ) );
		}
		$m = $this->migration();
		if ( 'applied' === $m['status'] ) {
			$out[] = array( 'severity' => 'info', 'text' => $m['text'], 'url' => $m['url'] );
		}
		return $out;
	}

	/** @return list<array{text: string, url: string, source?: string}> */
	private function recommendations( bool $has_backup, bool $scheduled, int $dests ): array {
		$out = array();
		if ( ! $has_backup ) {
			$out[] = array( 'text' => __( 'Make your first backup: it takes a few minutes and is verified automatically.', 'wp-nextgen-migration' ), 'url' => Admin::page_url( Admin::SLUG . '-backups' ) );
		}
		if ( ! $scheduled ) {
			$out[] = array( 'text' => __( 'Schedule automatic backups so a recent restore point always exists.', 'wp-nextgen-migration' ), 'url' => Admin::page_url( Admin::SLUG . '-schedules' ) );
		}
		if ( ! $dests ) {
			$out[] = array( 'text' => __( 'Add remote storage so a server failure or attack cannot take your backups with it.', 'wp-nextgen-migration' ), 'url' => Admin::page_url( Admin::SLUG . '-storage' ) );
		}
		return $out;
	}

	/** @return list<array{action: string, result: string, at: int, user: string}> */
	private function activity(): array {
		global $wpdb;
		$t    = Schema::table( 'audit_log' );
		$rows = (array) $wpdb->get_results( "SELECT action, result, created_at, user_id FROM {$t} ORDER BY id DESC LIMIT 8", ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map(
			static function ( $r ) {
				$u = (int) $r['user_id'] ? get_userdata( (int) $r['user_id'] ) : false;
				return array(
					'action' => (string) $r['action'],
					'result' => (string) $r['result'],
					'at'     => (int) strtotime( $r['created_at'] . ' UTC' ),
					'user'   => $u ? (string) $u->display_name : __( 'Automatic', 'wp-nextgen-migration' ),
				);
			},
			$rows
		);
	}

	/** "backup.create" → "Backup create" (fallback label for audit actions). */
	public static function action_label( string $action ): string {
		$map = array(
			'backup.create'   => __( 'Backup started', 'wp-nextgen-migration' ),
			'backup.complete' => __( 'Backup finished', 'wp-nextgen-migration' ),
			'backup.delete'   => __( 'Backup deleted', 'wp-nextgen-migration' ),
			'backup.verify'   => __( 'Backup verified', 'wp-nextgen-migration' ),
			'restore.queue'   => __( 'Restore started', 'wp-nextgen-migration' ),
			'restore.apply'   => __( 'Restore applied', 'wp-nextgen-migration' ),
			'migration.apply' => __( 'Migration applied', 'wp-nextgen-migration' ),
			'settings.update' => __( 'Settings changed', 'wp-nextgen-migration' ),
			'schedule.create' => __( 'Schedule added', 'wp-nextgen-migration' ),
		);
		return $map[ $action ] ?? ucfirst( str_replace( array( '.', '_' ), ' ', $action ) );
	}
}
