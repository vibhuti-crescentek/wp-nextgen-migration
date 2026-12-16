<?php
/**
 * In-memory test doubles for storage interfaces.
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Support;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Logger\AuditStore;
use WPNextGenMigration\Logger\LogWriter;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\JobContext;
use WPNextGenMigration\Scheduler\JobHandler;
use WPNextGenMigration\Scheduler\JobRepository;
use WPNextGenMigration\Scheduler\LockManager;
use WPNextGenMigration\Scheduler\StepResult;
use WPNextGenMigration\Security\KeyStore;

final class MemoryKeyStore implements KeyStore {
	public ?array $data = null;
	public bool $writable = true;
	public function load(): ?array { return $this->data; }
	public function save( array $data ): void { $this->data = $data; }
	public function is_writable(): bool { return $this->writable; }
	public function describe(): string { return 'memory'; }
}

final class MemoryLogWriter implements LogWriter {
	/** @var list<array<string, mixed>> */
	public array $entries = array();
	public function write( array $entry ): void { $this->entries[] = $entry; }
}

final class MemoryAuditStore implements AuditStore {
	/** @var array<int, array<string, mixed>> */
	public array $rows = array();
	public ?string $head = null;
	private int $next = 1;
	public function with_lock( callable $fn ): mixed { return $fn(); }
	public function last_hash(): ?string {
		return $this->rows ? (string) end( $this->rows )['hash'] : null;
	}
	public function append( array $row ): int {
		$row['id']               = $this->next;
		$this->rows[ $this->next ] = $row;
		return $this->next++;
	}
	public function each( callable $fn, int $batch = 500 ): void {
		ksort( $this->rows );
		foreach ( $this->rows as $row ) {
			if ( false === $fn( $row ) ) {
				return;
			}
		}
	}
	public function head_pointer(): ?string { return $this->head; }
	public function set_head_pointer( string $hash ): void { $this->head = $hash; }
}

final class MemoryLockManager implements LockManager {
	/** @var array<string, array{owner: string, expires_at: int}> */
	public array $locks = array();
	public function __construct( private Clock $clock ) {}
	public function acquire( string $name, string $owner, int $ttl_seconds ): bool {
		if ( isset( $this->locks[ $name ] ) && $this->locks[ $name ]['expires_at'] >= $this->clock->now() ) {
			return false;
		}
		$this->locks[ $name ] = array( 'owner' => $owner, 'expires_at' => $this->clock->now() + $ttl_seconds );
		return true;
	}
	public function refresh( string $name, string $owner, int $ttl_seconds ): bool {
		if ( ( $this->locks[ $name ]['owner'] ?? null ) !== $owner ) {
			return false;
		}
		$this->locks[ $name ]['expires_at'] = $this->clock->now() + $ttl_seconds;
		return true;
	}
	public function release( string $name, string $owner ): void {
		if ( ( $this->locks[ $name ]['owner'] ?? null ) === $owner ) {
			unset( $this->locks[ $name ] );
		}
	}
	public function holder( string $name ): ?array {
		$l = $this->locks[ $name ] ?? null;
		return ( $l && $l['expires_at'] >= $this->clock->now() ) ? $l : null;
	}
}

final class MemoryJobRepository implements JobRepository {
	/** @var array<int, Job> */
	public array $jobs = array();
	private int $next = 1;
	public function __construct( private Clock $clock ) {}

	public function create( string $type, array $payload, int $created_by = 0, int $priority = 10, int $max_attempts = 3, int $delay_seconds = 0 ): Job {
		$job               = new Job();
		$job->id           = $this->next++;
		$job->uuid         = 'uuid-' . $job->id;
		$job->type         = $type;
		$job->payload      = $payload;
		$job->priority     = $priority;
		$job->max_attempts = $max_attempts;
		$job->created_by   = $created_by;
		$job->created_at   = $this->clock->now();
		$job->updated_at   = $this->clock->now();
		$job->available_at = $this->clock->now() + $delay_seconds;
		$this->jobs[ $job->id ] = $job;
		return clone $job;
	}
	public function find( int $id ): ?Job {
		return isset( $this->jobs[ $id ] ) ? clone $this->jobs[ $id ] : null;
	}
	public function claim_next( string $worker_id, int $lease_seconds ): ?Job {
		$now = $this->clock->now();
		$candidates = array_filter(
			$this->jobs,
			static fn( Job $j ) => in_array( $j->status, array( Job::QUEUED, Job::RUNNING ), true )
				&& $j->available_at <= $now
				&& ( null === $j->locked_until || $j->locked_until < $now )
		);
		usort( $candidates, static fn( Job $a, Job $b ) => array( $a->priority, $a->id ) <=> array( $b->priority, $b->id ) );
		if ( ! $candidates ) {
			return null;
		}
		$job               = $this->jobs[ $candidates[0]->id ];
		$job->locked_by    = $worker_id;
		$job->locked_until = $now + $lease_seconds;
		return clone $job;
	}
	public function claim( int $id, string $worker_id, int $lease_seconds ): ?Job {
		$now = $this->clock->now();
		$j   = $this->jobs[ $id ] ?? null;
		if ( ! $j || ! in_array( $j->status, array( Job::QUEUED, Job::RUNNING ), true ) || $j->available_at > $now || ( null !== $j->locked_until && $j->locked_until >= $now ) ) {
			return null;
		}
		$j->locked_by    = $worker_id;
		$j->locked_until = $now + $lease_seconds;
		return clone $j;
	}
	public function save( Job $job ): void {
		$cancel                  = $this->jobs[ $job->id ]->cancel_requested;
		$copy                    = clone $job;
		$copy->cancel_requested  = $cancel; // save() never overwrites a cancel request.
		$copy->updated_at        = $this->clock->now();
		$this->jobs[ $job->id ]  = $copy;
	}
	public function request_cancel( int $id ): bool {
		if ( ! isset( $this->jobs[ $id ] ) || $this->jobs[ $id ]->is_terminal() ) {
			return false;
		}
		$this->jobs[ $id ]->cancel_requested = true;
		return true;
	}
	public function has_active( string $type ): bool {
		foreach ( $this->jobs as $j ) {
			if ( $j->type === $type && ! $j->is_terminal() ) {
				return true;
			}
		}
		return false;
	}
	public function recent( int $limit = 20 ): array {
		return array_slice( array_reverse( array_values( $this->jobs ) ), 0, $limit );
	}
}

/**
 * Scriptable handler: each call to step() pops the next behavior.
 */
final class ScriptedHandler implements JobHandler {
	/** @var list<callable(Job, JobContext): StepResult> */
	public array $script = array();
	public int $calls = 0;
	/** @var list<string> */
	public array $cleanups = array();
	public function __construct( private string $type = 'test.job' ) {}
	public function type(): string { return $this->type; }
	public function step( Job $job, JobContext $context ): StepResult {
		$fn = $this->script[ $this->calls ] ?? static fn() => StepResult::complete( 'done' );
		++$this->calls;
		return $fn( $job, $context );
	}
	public function cleanup( Job $job, string $final_status ): void {
		$this->cleanups[] = $final_status;
	}
}
