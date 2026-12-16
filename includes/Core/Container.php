<?php
/**
 * Minimal dependency-injection container with lazy shared services.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

use RuntimeException;

final class Container {

	/** @var array<string, callable(Container): mixed> */
	private array $factories = array();

	/** @var array<string, mixed> */
	private array $instances = array();

	/** @var array<string, bool> */
	private array $resolving = array();

	/**
	 * Register a shared (singleton) service factory.
	 *
	 * @param callable(Container): mixed $factory
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/** Register an already-built instance. */
	public function instance( string $id, mixed $value ): void {
		$this->instances[ $id ] = $value;
	}

	public function has( string $id ): bool {
		return isset( $this->instances[ $id ] ) || isset( $this->factories[ $id ] );
	}

	public function get( string $id ): mixed {
		if ( array_key_exists( $id, $this->instances ) ) {
			return $this->instances[ $id ];
		}
		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new RuntimeException( sprintf( 'Service "%s" is not registered.', $id ) );
		}
		if ( isset( $this->resolving[ $id ] ) ) {
			throw new RuntimeException( sprintf( 'Circular dependency while resolving "%s".', $id ) );
		}
		$this->resolving[ $id ] = true;
		try {
			$this->instances[ $id ] = ( $this->factories[ $id ] )( $this );
		} finally {
			unset( $this->resolving[ $id ] );
		}
		return $this->instances[ $id ];
	}
}
