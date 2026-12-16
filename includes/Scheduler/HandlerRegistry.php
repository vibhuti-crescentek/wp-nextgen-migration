<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Scheduler;

final class HandlerRegistry {

	/** @var array<string, JobHandler> */
	private array $handlers = array();

	public function register( JobHandler $handler ): void {
		$type = $handler->type();
		if ( isset( $this->handlers[ $type ] ) ) {
			throw new \LogicException( sprintf( 'A handler for job type "%s" is already registered.', $type ) );
		}
		$this->handlers[ $type ] = $handler;
	}

	public function get( string $type ): ?JobHandler {
		return $this->handlers[ $type ] ?? null;
	}

	/** @return list<string> */
	public function types(): array {
		return array_keys( $this->handlers );
	}
}
