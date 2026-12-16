<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\HandlerRegistry;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\JobContext;
use WPNextGenMigration\Scheduler\JobRunner;
use WPNextGenMigration\Scheduler\StepResult;
use WPNextGenMigration\Security\Redactor;
use WPNextGenMigration\Tests\Support\MemoryJobRepository;
use WPNextGenMigration\Tests\Support\MemoryLockManager;
use WPNextGenMigration\Tests\Support\MemoryLogWriter;
use WPNextGenMigration\Tests\Support\ScriptedHandler;

function wp_json_encode_stub( array $v ): string {
	return (string) json_encode( $v );
}

final class JobRunnerTest extends TestCase {

	private Clock $clock;
	private float $time = 0.0;
	private MemoryJobRepository $jobs;
	private MemoryLockManager $locks;
	private MemoryLogWriter $log;
	private ScriptedHandler $handler;
	private JobRunner $runner;

	protected function setUp(): void {
		$this->clock   = Clock::frozen( 1700000000 );
		$this->jobs    = new MemoryJobRepository( $this->clock );
		$this->locks   = new MemoryLockManager( $this->clock );
		$this->log     = new MemoryLogWriter();
		$this->handler = new ScriptedHandler();
		$registry      = new HandlerRegistry();
		$registry->register( $this->handler );
		$this->runner = new JobRunner(
			$this->jobs,
			$registry,
			$this->locks,
			new Logger( $this->log, new Redactor(), $this->clock, 'debug' ),
			$this->clock,
			fn(): float => $this->time
		);
	}

	/** Step that advances the fake timer by $seconds and continues with a counter. */
	private function slow_step( float $seconds, int $n, float $progress ): callable {
		return function ( Job $job ) use ( $seconds, $n, $progress ): StepResult {
			$this->time += $seconds;
			return StepResult::continue( array( 'n' => $n ), $progress, "step $n" );
		};
	}

	public function test_completes_multi_step_job_within_budget(): void {
		$job                     = $this->jobs->create( 'test.job', array() );
		$this->handler->script   = array( $this->slow_step( 1, 1, 30 ), $this->slow_step( 1, 2, 60 ), fn() => StepResult::complete( 'all done' ) );

		$this->assertSame( 3, $this->runner->run( 20 ) );
		$saved = $this->jobs->find( $job->id );
		$this->assertSame( Job::COMPLETED, $saved->status );
		$this->assertSame( 100.0, $saved->progress );
		$this->assertSame( 'all done', $saved->message );
		$this->assertNull( $saved->locked_until );
		$this->assertNotNull( $saved->finished_at );
		$this->assertSame( array(), $this->locks->locks, 'Worker lock must be released.' );
	}

	public function test_yields_at_deadline_and_resumes_from_checkpoint(): void {
		$job                   = $this->jobs->create( 'test.job', array() );
		$seen                  = array();
		$this->handler->script = array(
			$this->slow_step( 6, 1, 25 ),
			$this->slow_step( 6, 2, 50 ),
			function ( Job $j ) use ( &$seen ): StepResult {
				$seen = $j->checkpoint;
				return StepResult::complete();
			},
		);

		$this->runner->run( 10 ); // two steps, then deadline passes
		$mid = $this->jobs->find( $job->id );
		$this->assertSame( Job::QUEUED, $mid->status, 'A yielded job is re-queued.' );
		$this->assertSame( array( 'n' => 2 ), $mid->checkpoint );
		$this->assertSame( 50.0, $mid->progress );
		$this->assertNull( $mid->locked_until, 'Yield releases the lease for immediate pickup.' );
		$this->assertSame( 0, $mid->attempts, 'A graceful yield is not a failed attempt.' );

		$this->runner->run( 10 );
		$this->assertSame( array( 'n' => 2 ), $seen, 'Handler resumes with the saved checkpoint.' );
		$this->assertSame( Job::COMPLETED, $this->jobs->find( $job->id )->status );
	}

	public function test_exception_retries_with_backoff_then_fails(): void {
		$job                   = $this->jobs->create( 'test.job', array(), 0, 10, 2 );
		$this->handler->script = array(
			static function (): StepResult {
				throw new \RuntimeException( 'Disk write failed' );
			},
			static function (): StepResult {
				throw new \RuntimeException( 'Disk write failed again' );
			},
		);

		$this->runner->run( 10 );
		$after1 = $this->jobs->find( $job->id );
		$this->assertSame( Job::QUEUED, $after1->status );
		$this->assertSame( 1, $after1->attempts );
		$this->assertSame( $this->clock->now() + JobRunner::BASE_BACKOFF, $after1->available_at );
		$this->assertStringContainsString( 'Disk write failed', (string) $after1->error );

		$this->assertSame( 0, $this->runner->run( 10 ), 'Job is not runnable before its backoff elapses.' );

		$this->clock->advance( JobRunner::BASE_BACKOFF );
		$this->runner->run( 10 );
		$final = $this->jobs->find( $job->id );
		$this->assertSame( Job::FAILED, $final->status );
		$this->assertSame( 2, $final->attempts );
		$this->assertSame( array( Job::FAILED ), $this->handler->cleanups, 'Cleanup runs exactly once on final failure.' );
	}

	public function test_non_retryable_failure_is_final_and_errors_are_not_silent(): void {
		$job                   = $this->jobs->create( 'test.job', array() );
		$this->handler->script = array( static fn() => StepResult::fail( 'Backup checksum mismatch', false ) );
		$this->runner->run( 10 );
		$this->assertSame( Job::FAILED, $this->jobs->find( $job->id )->status );
		$this->assertSame( 'Backup checksum mismatch', $this->jobs->find( $job->id )->error );
		$levels = array_column( $this->log->entries, 'level' );
		$this->assertContains( 'error', $levels );
	}

	public function test_crashed_worker_job_is_recovered_and_counted(): void {
		$job = $this->jobs->create( 'test.job', array(), 0, 10, 3 );
		// Simulate a worker that died mid-step: status running with a lease that expires.
		$stored               = $this->jobs->jobs[ $job->id ];
		$stored->status       = Job::RUNNING;
		$stored->started_at   = $this->clock->now();
		$stored->locked_until = $this->clock->now() + 120;
		$stored->checkpoint   = array( 'n' => 5 );

		$this->assertSame( 0, $this->runner->run( 10 ), 'Leased job is not stolen before expiry.' );

		$this->clock->advance( 121 );
		$this->handler->script = array( static fn( Job $j ) => StepResult::complete( 'resumed at ' . $j->checkpoint['n'] ) );
		$this->runner->run( 10 );
		$final = $this->jobs->find( $job->id );
		$this->assertSame( Job::COMPLETED, $final->status );
		$this->assertSame( 'resumed at 5', $final->message );
		$this->assertSame( 1, $final->attempts );
	}

	public function test_repeatedly_crashing_job_is_stopped(): void {
		$job                  = $this->jobs->create( 'test.job', array(), 0, 10, 2 );
		$stored               = $this->jobs->jobs[ $job->id ];
		$stored->status       = Job::RUNNING;
		$stored->started_at   = $this->clock->now();
		$stored->attempts     = 1;
		$stored->locked_until = $this->clock->now() - 1;
		$this->runner->run( 10 );
		$this->assertSame( Job::FAILED, $this->jobs->find( $job->id )->status );
		$this->assertSame( 0, $this->handler->calls );
	}

	public function test_cancellation_is_honored_between_steps(): void {
		$job                   = $this->jobs->create( 'test.job', array() );
		$this->handler->script = array(
			function ( Job $j ): StepResult {
				$this->jobs->request_cancel( $j->id );
				return StepResult::continue( array( 'n' => 1 ), 10 );
			},
			static fn() => StepResult::complete(),
		);
		$this->runner->run( 10 );
		$final = $this->jobs->find( $job->id );
		$this->assertSame( Job::CANCELLED, $final->status );
		$this->assertSame( 1, $this->handler->calls );
		$this->assertSame( array( Job::CANCELLED ), $this->handler->cleanups );
	}

	public function test_unknown_job_type_fails_clearly(): void {
		$job = $this->jobs->create( 'nonexistent.type', array() );
		$this->runner->run( 10 );
		$this->assertSame( Job::FAILED, $this->jobs->find( $job->id )->status );
		$this->assertStringContainsString( 'No handler', (string) $this->jobs->find( $job->id )->error );
	}

	public function test_only_one_worker_runs_at_a_time(): void {
		$this->jobs->create( 'test.job', array() );
		$this->locks->acquire( JobRunner::WORKER_LOCK, 'other-worker', 60 );
		$this->assertSame( 0, $this->runner->run( 10 ) );
		$this->assertSame( 0, $this->handler->calls );
	}

	public function test_priority_order(): void {
		$low  = $this->jobs->create( 'test.job', array( 'name' => 'low' ), 0, 50 );
		$high = $this->jobs->create( 'test.job', array( 'name' => 'high' ), 0, 1 );
		$order                 = array();
		$this->handler->script = array(
			static function ( Job $j ) use ( &$order ) {
				$order[] = $j->payload['name'];
				return StepResult::complete();
			},
			static function ( Job $j ) use ( &$order ) {
				$order[] = $j->payload['name'];
				return StepResult::complete();
			},
		);
		$this->runner->run( 10 );
		$this->assertSame( array( 'high', 'low' ), $order );
	}

	public function test_context_should_yield_on_deadline_and_memory(): void {
		$t   = 0.0;
		$log = new Logger( new MemoryLogWriter(), new Redactor(), $this->clock );
		$ctx = new JobContext( 5.0, $log, 0, static function () use ( &$t ): float {
			return $t;
		} );
		$this->assertFalse( $ctx->should_yield() );
		$t = 5.0;
		$this->assertTrue( $ctx->should_yield() );

		$mem = new JobContext( PHP_FLOAT_MAX, $log, 1, static fn(): float => 0.0 );
		$this->assertTrue( $mem->should_yield(), 'Yields when memory exceeds 80% of the limit.' );
	}
	public function test_wait_requeues_later_without_using_an_attempt_and_frees_the_worker(): void {
		$waiter                = $this->jobs->create( 'test.job', array(), 0, 1 );
		$other                 = $this->jobs->create( 'test.job', array(), 0, 10 );
		$this->handler->script = array(
			fn() => StepResult::wait( 30, array( 'waiting' => true ), 'Waiting for the pre-restore backup.' ),
			fn() => StepResult::complete( 'other done' ),
			fn( Job $j ) => StepResult::complete( 'resumed with ' . wp_json_encode_stub( $j->checkpoint ) ),
		);

		$this->runner->run( 20 );
		$w = $this->jobs->find( $waiter->id );
		$this->assertSame( Job::QUEUED, $w->status );
		$this->assertSame( 0, $w->attempts, 'Waiting is not a failure.' );
		$this->assertSame( 1700000000 + 30, $w->available_at );
		$this->assertSame( array( 'waiting' => true ), $w->checkpoint );
		$this->assertSame( 'Waiting for the pre-restore backup.', $w->message );
		$this->assertNull( $w->locked_until );
		$this->assertSame( Job::COMPLETED, $this->jobs->find( $other->id )->status, 'The worker moved on to the other job.' );

		$this->runner->run( 20 );
		$this->assertSame( Job::QUEUED, $this->jobs->find( $waiter->id )->status, 'Not before its time.' );

		$this->clock->advance( 31 );
		$this->runner->run( 20 );
		$this->assertSame( 'resumed with {"waiting":true}', $this->jobs->find( $waiter->id )->message );
	}
	public function test_run_one_runs_only_the_requested_job(): void {
		$urgent                = $this->jobs->create( 'test.job', array(), 0, 1 );
		$mine                  = $this->jobs->create( 'test.job', array(), 0, 50 );
		$this->handler->script = array(
			$this->slow_step( 1, 1, 50 ),
			fn( Job $j ) => StepResult::complete( 'mine done ' . $j->id ),
		);
		$this->assertTrue( $this->runner->run_one( $mine->id, 20 ) );
		$this->assertSame( 'mine done ' . $mine->id, $this->jobs->find( $mine->id )->message );
		$this->assertSame( Job::QUEUED, $this->jobs->find( $urgent->id )->status, 'Other jobs are left for the regular worker.' );
		$this->assertSame( array(), $this->locks->locks );
	}

	public function test_run_one_gives_up_when_the_worker_stays_busy(): void {
		$job = $this->jobs->create( 'test.job', array() );
		$this->locks->acquire( JobRunner::WORKER_LOCK, 'other', 600 );
		$clock_driven = $this->time;
		$runner       = new JobRunner(
			$this->jobs,
			( function () { $r = new HandlerRegistry(); $r->register( $this->handler ); return $r; } )(),
			$this->locks,
			new Logger( $this->log, new Redactor(), $this->clock, 'debug' ),
			$this->clock,
			function (): float { return $this->time += 0.5; }
		);
		$this->assertFalse( $runner->run_one( $job->id, 1 ) );
		$this->assertSame( Job::QUEUED, $this->jobs->find( $job->id )->status );
		unset( $clock_driven );
	}
}
