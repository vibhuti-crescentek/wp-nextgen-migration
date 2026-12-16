<?php
/**
 * Backup schedules: storage, validation, firing and retention.
 *
 * Due schedules are fired on every worker tick (WP-Cron, server cron,
 * loopback): each due schedule is claimed with a compare-and-set on its
 * next run time, so two concurrent ticks can never start the same run twice.
 * A site that was idle for days runs a missed schedule once (no catch-up
 * storm) and continues from "now".
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Backup\BackupService;
use WPNextGenMigration\Backup\Components;
use WPNextGenMigration\Backup\RetentionPolicy;
use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Pro\NotEntitledException;
use WPNextGenMigration\Pro\NullProBridge;
use WPNextGenMigration\Pro\ProBridge;
use WPNextGenMigration\Security\ValidationException;
use WPNextGenMigration\Security\Validator;

final class ScheduleService {

	public const POSTPONE = 300;

	public function __construct(
		private BackupService $backup_service,
		private BackupRepository $backups,
		private Clock $clock,
		private Logger $logger,
		private ?ProBridge $pro = null
	) {
		$this->pro = $pro ?? new NullProBridge();
	}

	/**
	 * Incremental/differential schedules are a Pro feature. Saving one needs the
	 * entitlement, except when an existing schedule keeps the mode it already
	 * had (so an expired license never blocks editing a name or time).
	 *
	 * @param array<string, mixed> $data
	 */
	private function assert_mode_allowed( array $data, ?array $existing ): void {
		$mode = (string) ( json_decode( (string) $data['backup'], true )['mode'] ?? 'full' );
		if ( 'full' === $mode || $this->pro->allows( 'incremental_backup' ) ) {
			return;
		}
		if ( null !== $existing && $mode === (string) ( $existing['backup']['mode'] ?? 'full' ) ) {
			return;
		}
		throw new NotEntitledException( 'incremental_backup', $this->pro->message( 'incremental_backup' ) );
	}

	public function register(): void {
		add_action( 'wpngm_before_worker_run', array( $this, 'on_tick' ) );
		add_action( 'wpngm_backup_completed', array( $this, 'on_completed' ) );
		add_action( 'wpngm_backup_failed', array( $this, 'on_failed' ), 10, 3 );
	}

	private function table(): string {
		return Schema::table( 'schedules' );
	}

	/** @return array<string, array<string, mixed>> */
	public static function schema(): array {
		return array(
			'name'           => array( 'type' => 'string', 'min' => 1, 'max' => 191, 'required' => true ),
			'enabled'        => array( 'type' => 'bool', 'default' => true ),
			'frequency'      => array( 'type' => 'enum', 'values' => ScheduleCalculator::FREQUENCIES, 'required' => true ),
			'time'           => array( 'type' => 'string', 'pattern' => '/^([01]\d|2[0-3]):[0-5]\d$/', 'default' => '03:00' ),
			'weekday'        => array( 'type' => 'int', 'min' => 0, 'max' => 6, 'default' => 0 ),
			'monthday'       => array( 'type' => 'int', 'min' => 1, 'max' => 31, 'default' => 1 ),
			'interval_hours' => array( 'type' => 'int', 'min' => 1, 'max' => 168, 'default' => 24 ),
			'backup'         => array(
				'type'    => 'array',
				'default' => array(),
				'schema'  => array(
					'components' => array( 'type' => 'list', 'max' => 8, 'items' => array( 'type' => 'enum', 'values' => Components::ALL ), 'default' => Components::TYPE_DEFAULTS['full'] ),
					'encrypt'    => array( 'type' => 'bool', 'default' => true ),
					'mode'       => array( 'type' => 'enum', 'values' => array( 'full', 'incremental', 'differential' ), 'default' => 'full' ),
					'full_every' => array( 'type' => 'int', 'min' => 1, 'max' => 365, 'default' => 7 ),
					'exclusions' => array( 'type' => 'list', 'max' => 500, 'items' => array( 'type' => 'string', 'max' => 255 ), 'default' => array() ),
				),
			),
			'retention'      => array(
				'type'    => 'array',
				'default' => array(),
				'schema'  => array(
					'keep_last' => array( 'type' => 'int', 'min' => 0, 'max' => 1000, 'default' => 7 ),
					'keep_days' => array( 'type' => 'int', 'min' => 0, 'max' => 3650, 'default' => 0 ),
					'daily'     => array( 'type' => 'int', 'min' => 0, 'max' => 366, 'default' => 0 ),
					'weekly'    => array( 'type' => 'int', 'min' => 0, 'max' => 520, 'default' => 0 ),
					'monthly'   => array( 'type' => 'int', 'min' => 0, 'max' => 120, 'default' => 0 ),
				),
			),
		);
	}

	/** @return list<array<string, mixed>> */
	public function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT * FROM {$this->table()} ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB
		return array_map( array( self::class, 'normalize' ), $rows ?: array() );
	}

	public function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ), ARRAY_A );
		return $row ? self::normalize( $row ) : null;
	}

	/** @param array<string, mixed> $row */
	public static function normalize( array $row ): array {
		foreach ( array( 'id', 'weekday', 'monthday', 'interval_hours', 'failures', 'since_full', 'last_backup_id', 'last_job_id' ) as $k ) {
			$row[ $k ] = null === $row[ $k ] ? null : (int) $row[ $k ];
		}
		$row['enabled']   = (bool) (int) $row['enabled'];
		$row['time']      = $row['time_of_day'];
		$row['backup']    = json_decode( (string) $row['backup'], true ) ?: array();
		$row['retention'] = json_decode( (string) $row['retention'], true ) ?: array();
		return $row;
	}

	/**
	 * Validate input and return the stored row data (next run computed).
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function data( array $input ): array {
		$schema          = self::schema();
		$in              = Validator::validate( $input, $schema );
		// Nested defaults apply even when the whole object was omitted.
		$in['backup']    = Validator::validate( (array) $in['backup'], $schema['backup']['schema'] );
		$in['retention'] = Validator::validate( (array) $in['retention'], $schema['retention']['schema'] );
		if ( in_array( Components::CONFIG, (array) $in['backup']['components'], true ) && ! $in['backup']['encrypt'] ) {
			throw new ValidationException( array( 'backup' => __( 'wp-config.php can only be included in encrypted backups.', 'wp-nextgen-migration' ) ) );
		}
		if ( ! $in['backup']['components'] ) {
			throw new ValidationException( array( 'backup' => __( 'Select at least one component.', 'wp-nextgen-migration' ) ) );
		}
		$s    = array(
			'frequency'      => $in['frequency'],
			'time'           => $in['time'],
			'weekday'        => $in['weekday'],
			'monthday'       => $in['monthday'],
			'interval_hours' => $in['interval_hours'],
		);
		$next = ScheduleCalculator::next( $s, $this->clock->now(), wp_timezone() );
		return array(
			'name'           => sanitize_text_field( (string) $in['name'] ),
			'enabled'        => $in['enabled'] ? 1 : 0,
			'frequency'      => $in['frequency'],
			'time_of_day'    => $in['time'],
			'weekday'        => $in['weekday'],
			'monthday'       => $in['monthday'],
			'interval_hours' => $in['interval_hours'],
			'backup'         => wp_json_encode( $in['backup'] ),
			'retention'      => wp_json_encode( $in['retention'] ),
			'next_run_at'    => $in['enabled'] ? $this->clock->mysql( $next ) : null,
			'updated_at'     => $this->clock->mysql(),
		);
	}

	/** @param array<string, mixed> $input */
	public function create( array $input ): array {
		global $wpdb;
		$data               = $this->data( $input );
		$this->assert_mode_allowed( $data, null );
		$data['created_at'] = $this->clock->mysql();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->insert( $this->table(), $data ) ) {
			throw new \RuntimeException( 'Unable to save the schedule: ' . $wpdb->last_error );
		}
		$row = (array) $this->find( (int) $wpdb->insert_id );
		Plugin::audit( 'schedule.create', 'success', 'schedule', (string) $row['id'], array( 'frequency' => $row['frequency'], 'mode' => $row['backup']['mode'] ?? 'full' ) );
		return $row;
	}

	/** @param array<string, mixed> $input */
	public function update( int $id, array $input ): array {
		global $wpdb;
		$existing = $this->find( $id );
		if ( ! $existing ) {
			throw new BackupException( __( 'Schedule not found.', 'wp-nextgen-migration' ), 404 );
		}
		$data = $this->data( $input );
		$this->assert_mode_allowed( $data, $existing );
		$wpdb->update( $this->table(), $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB
		Plugin::audit( 'schedule.update', 'success', 'schedule', (string) $id );
		return (array) $this->find( $id );
	}

	public function delete( int $id ): void {
		global $wpdb;
		if ( ! $this->find( $id ) ) {
			throw new BackupException( __( 'Schedule not found.', 'wp-nextgen-migration' ), 404 );
		}
		$wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
		Plugin::audit( 'schedule.delete', 'success', 'schedule', (string) $id ); // Its backups are kept.
	}

	/** Worker-tick hook (actions must not return values). */
	public function on_tick(): void {
		try {
			$this->tick();
		} catch ( \Throwable $e ) {
			$this->logger->error( 'schedule', 'Checking schedules failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Fire due schedules. Safe to call from concurrent ticks.
	 *
	 * @return list<int> Ids of schedules whose backup was queued.
	 */
	public function tick(): array {
		global $wpdb;
		$now   = $this->clock->now();
		$fired = array();
		// phpcs:ignore WordPress.DB
		$due = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE enabled = 1 AND next_run_at IS NOT NULL AND next_run_at <= %s ORDER BY next_run_at ASC LIMIT 10", $this->clock->mysql( $now ) ), ARRAY_A );
		foreach ( (array) $due as $raw ) {
			$s = self::normalize( $raw );
			if ( $this->backups->has_active() ) {
				// Another backup is running: try again shortly (not a failure, never skipped silently).
				$this->claim( $s, $now + self::POSTPONE );
				$this->logger->info( 'schedule', sprintf( 'Schedule "%s" is due but another backup is running; retrying in %d minutes.', $s['name'], self::POSTPONE / 60 ) );
				continue;
			}
			$next = ScheduleCalculator::next( $s, $now, wp_timezone() );
			if ( ! $this->claim( $s, $next ) ) {
				continue; // Another tick fired it.
			}
			if ( null !== $this->fire( $s, $now, $next ) ) {
				$fired[] = (int) $s['id'];
			}
		}
		return $fired;
	}

	/** Compare-and-set the next run time; false if another tick already moved it. */
	private function claim( array $s, int $next ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$this->table()} SET next_run_at = %s WHERE id = %d AND next_run_at = %s", $this->clock->mysql( $next ), $s['id'], $s['next_run_at'] ) );
	}

	/**
	 * Start a schedule's backup now. Returns the job id, or null if it could not start.
	 *
	 * @param array<string, mixed> $s
	 */
	private function fire( array $s, int $now, ?int $next ): ?int {
		global $wpdb;
		$b    = $s['backup'];
		$mode = (string) ( $b['mode'] ?? 'full' );
		if ( 'full' !== $mode && (int) $s['since_full'] >= max( 1, (int) ( $b['full_every'] ?? 7 ) ) - 1 ) {
			$mode = 'full'; // Start a new chain every N backups.
		}
		try {
			$res = $this->backup_service->request(
				array(
					'type'       => 'custom',
					'components' => (array) ( $b['components'] ?? Components::TYPE_DEFAULTS['full'] ),
					'encrypt'    => (bool) ( $b['encrypt'] ?? true ),
					'mode'       => $mode,
					'exclusions' => (array) ( $b['exclusions'] ?? array() ),
					'label'      => substr( (string) $s['name'], 0, 191 ),
				),
				0,
				'scheduled',
				(int) $s['id']
			);
			$wpdb->update( $this->table(), array( 'last_run_at' => $this->clock->mysql( $now ), 'last_status' => 'running', 'last_job_id' => $res['job_id'], 'last_backup_id' => (int) $res['backup']['id'] ), array( 'id' => $s['id'] ) ); // phpcs:ignore WordPress.DB
			$this->logger->info( 'schedule', sprintf( 'Schedule "%s" started a %s backup (job %d).%s', $s['name'], $res['backup']['mode'], $res['job_id'], null !== $next ? ' Next run: ' . gmdate( 'Y-m-d H:i', $next ) . ' UTC.' : '' ), array( 'job_id' => $res['job_id'] ) );
			return (int) $res['job_id'];
		} catch ( \Throwable $e ) {
			$wpdb->update( $this->table(), array( 'last_run_at' => $this->clock->mysql( $now ), 'last_status' => 'failed', 'failures' => (int) $s['failures'] + 1 ), array( 'id' => $s['id'] ) ); // phpcs:ignore WordPress.DB
			$this->logger->error( 'schedule', sprintf( 'Schedule "%s" could not start its backup: %s', $s['name'], $e->getMessage() ) );
			/**
			 * A scheduled backup could not even start.
			 *
			 * @param array  $schedule
			 * @param string $error
			 */
			do_action( 'wpngm_schedule_failed', $s, $e->getMessage() );
			return null;
		}
	}

	/** Run a schedule now (manual trigger); its regular next run is unchanged. */
	public function run_now( int $id ): int {
		$s = $this->find( $id );
		if ( ! $s ) {
			throw new BackupException( __( 'Schedule not found.', 'wp-nextgen-migration' ), 404 );
		}
		if ( $this->backups->has_active() ) {
			throw new BackupException( __( 'A backup is already queued or running. Wait for it to finish.', 'wp-nextgen-migration' ), 409 );
		}
		$job = $this->fire( $s, $this->clock->now(), null );
		if ( null === $job ) {
			throw new BackupException( __( 'The backup could not be started. See Activity Logs.', 'wp-nextgen-migration' ), 409 );
		}
		Plugin::audit( 'schedule.run_now', 'success', 'schedule', (string) $id, array( 'job_id' => $job ) );
		return $job;
	}

	/** @param array<string, mixed> $backup */
	public function on_completed( array $backup ): void {
		if ( empty( $backup['schedule_id'] ) ) {
			return;
		}
		global $wpdb;
		$s = $this->find( (int) $backup['schedule_id'] );
		if ( ! $s ) {
			return;
		}
		$wpdb->update( // phpcs:ignore WordPress.DB
			$this->table(),
			array(
				'last_status' => 'completed',
				'failures'    => 0,
				'since_full'  => 'full' === ( $backup['mode'] ?? 'full' ) ? 0 : (int) $s['since_full'] + 1,
			),
			array( 'id' => $s['id'] )
		);
		$this->apply_retention( $s );
	}

	/** @param array<string, mixed> $backup */
	public function on_failed( array $backup, string $status, string $error ): void {
		if ( empty( $backup['schedule_id'] ) || 'cancelled' === $status ) {
			return;
		}
		global $wpdb;
		$s = $this->find( (int) $backup['schedule_id'] );
		if ( $s ) {
			$wpdb->update( $this->table(), array( 'last_status' => 'failed', 'failures' => (int) $s['failures'] + 1 ), array( 'id' => $s['id'] ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Delete this schedule's backups that its retention policy no longer keeps.
	 *
	 * @return list<string> Deleted backup UUIDs.
	 */
	public function apply_retention( array $s ): array {
		global $wpdb;
		$t        = Schema::table( 'backups' );
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT id, uuid, created_at, verified, protected, parent_id FROM {$t} WHERE schedule_id = %d AND status = 'completed'", $s['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$parents  = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, parent_id FROM {$t} WHERE status NOT IN ('failed','cancelled')", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$parents[ (int) $r['id'] ] = null === $r['parent_id'] ? null : (int) $r['parent_id'];
		}
		$newest   = $wpdb->get_var( "SELECT id FROM {$t} WHERE status = 'completed' AND verified = 1 AND portable = 0 ORDER BY created_at DESC, id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB
		$list     = array_map(
			static fn( $r ) => array(
				'id'        => (int) $r['id'],
				'created'   => (int) strtotime( $r['created_at'] . ' UTC' ),
				'verified'  => (bool) (int) $r['verified'],
				'protected' => (bool) (int) $r['protected'],
				'parent_id' => null === $r['parent_id'] ? null : (int) $r['parent_id'],
			),
			(array) $rows
		);
		$decision = RetentionPolicy::select( $list, (array) $s['retention'], $this->clock->now(), wp_timezone(), $parents, null === $newest ? null : (int) $newest );
		$uuids    = array_column( (array) $rows, 'uuid', 'id' );
		$deleted  = array();
		foreach ( $decision['delete'] as $id ) {
			try {
				$this->backup_service->delete( (string) $uuids[ $id ], true );
				$deleted[] = (string) $uuids[ $id ];
			} catch ( \Throwable $e ) {
				$this->logger->warning( 'schedule', sprintf( 'Retention kept backup %s: %s', $uuids[ $id ], $e->getMessage() ) );
			}
		}
		if ( $deleted ) {
			Plugin::audit( 'retention.delete', 'success', 'schedule', (string) $s['id'], array( 'deleted' => count( $deleted ) ) );
			$this->logger->info( 'schedule', sprintf( 'Retention for "%s" removed %d old backup(s).', $s['name'], count( $deleted ) ) );
		}
		return $deleted;
	}
}
