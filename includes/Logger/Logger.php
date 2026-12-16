<?php
/**
 * Operational logger. Every message and context passes through the Redactor
 * before it is persisted, so secrets never reach the log table.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Logger;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Security\Redactor;

final class Logger {

	public const LEVELS = array(
		'debug'    => 100,
		'info'     => 200,
		'notice'   => 250,
		'warning'  => 300,
		'error'    => 400,
		'critical' => 500,
	);

	public function __construct(
		private LogWriter $writer,
		private Redactor $redactor,
		private Clock $clock,
		private string $min_level = 'info'
	) {
		if ( ! isset( self::LEVELS[ $this->min_level ] ) ) {
			$this->min_level = 'info';
		}
	}

	/**
	 * @param array<string, mixed> $context Use the "job_id" key to associate the entry with a job.
	 */
	public function log( string $level, string $channel, string $message, array $context = array() ): void {
		if ( ! isset( self::LEVELS[ $level ] ) ) {
			$level = 'info';
		}
		if ( self::LEVELS[ $level ] < self::LEVELS[ $this->min_level ] ) {
			return;
		}
		$job_id = isset( $context['job_id'] ) && is_numeric( $context['job_id'] ) ? (int) $context['job_id'] : null;
		unset( $context['job_id'] );

		$entry = array(
			'job_id'     => $job_id,
			'level'      => $level,
			'channel'    => substr( preg_replace( '/[^a-z0-9_.\-]/i', '', $channel ) ?? 'core', 0, 32 ),
			'message'    => mb_substr( $this->redactor->redact_string( $message ), 0, 5000 ),
			'context'    => $context ? (string) json_encode( $this->redactor->redact( $context ), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) : null,
			'created_at' => $this->clock->mysql(),
		);
		try {
			$this->writer->write( $entry );
		} catch ( \Throwable $e ) {
			// Logging must never break the operation being logged.
			error_log( 'WP NextGEN Migration: unable to write log entry: ' . $this->redactor->redact_string( $e->getMessage() ) ); // phpcs:ignore
		}
	}

	public function debug( string $channel, string $message, array $context = array() ): void {
		$this->log( 'debug', $channel, $message, $context );
	}

	public function info( string $channel, string $message, array $context = array() ): void {
		$this->log( 'info', $channel, $message, $context );
	}

	public function warning( string $channel, string $message, array $context = array() ): void {
		$this->log( 'warning', $channel, $message, $context );
	}

	public function error( string $channel, string $message, array $context = array() ): void {
		$this->log( 'error', $channel, $message, $context );
	}

	public function critical( string $channel, string $message, array $context = array() ): void {
		$this->log( 'critical', $channel, $message, $context );
	}
}
