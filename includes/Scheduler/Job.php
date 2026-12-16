<?php
/**
 * A persisted background job.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

final class Job {

	public const QUEUED    = 'queued';
	public const RUNNING   = 'running';
	public const COMPLETED = 'completed';
	public const FAILED    = 'failed';
	public const CANCELLED = 'cancelled';

	public const TERMINAL = array( self::COMPLETED, self::FAILED, self::CANCELLED );

	public int $id = 0;
	public string $uuid = '';
	public string $type = '';
	public string $status = self::QUEUED;
	public int $priority = 10;
	/** @var array<string, mixed> */
	public array $payload = array();
	/** @var array<string, mixed> */
	public array $checkpoint = array();
	public float $progress = 0.0;
	public string $message = '';
	public int $attempts = 0;
	public int $max_attempts = 3;
	public int $available_at = 0;
	public ?string $locked_by = null;
	public ?int $locked_until = null;
	public bool $cancel_requested = false;
	public ?string $error = null;
	public int $created_by = 0;
	public int $created_at = 0;
	public ?int $started_at = null;
	public int $updated_at = 0;
	public ?int $finished_at = null;

	public function is_terminal(): bool {
		return in_array( $this->status, self::TERMINAL, true );
	}

	/** @return array<string, mixed> Safe public representation (payload omitted). */
	public function to_public_array(): array {
		return array(
			'id'          => $this->id,
			'uuid'        => $this->uuid,
			'type'        => $this->type,
			'status'      => $this->status,
			'progress'    => round( $this->progress, 2 ),
			'message'     => $this->message,
			'attempts'    => $this->attempts,
			'error'       => $this->error,
			'created_at'  => $this->created_at,
			'started_at'  => $this->started_at,
			'updated_at'  => $this->updated_at,
			'finished_at' => $this->finished_at,
		);
	}
}
