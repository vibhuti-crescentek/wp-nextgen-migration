<?php
/**
 * Plugin settings with a strict schema. Only settings that are actually
 * wired to behavior are defined here; later phases add their own.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Security\Validator;

final class Settings {

	public const OPTION = 'wpngm_settings';

	/** @return array<string, array<string, mixed>> */
	public static function schema(): array {
		return array(
			'log_level'                   => array(
				'type'    => 'enum',
				'values'  => array_keys( Logger::LEVELS ),
				'default' => 'info',
			),
			'log_retention_days'          => array(
				'type'    => 'int',
				'min'     => 1,
				'max'     => 3650,
				'default' => 30,
			),
			'worker_budget_seconds'       => array(
				'type'    => 'int',
				'min'     => 5,
				'max'     => 300,
				'default' => 20,
			),
			'memory_limit_mb'             => array(
				'type'    => 'int',
				'min'     => 0,
				'max'     => 8192,
				'default' => 0,
			),
			'chunk_size_mb'               => array(
				'type'    => 'int',
				'min'     => 1,
				'max'     => 16,
				'default' => 1,
			),
			'backup_encrypt_default'      => array(
				'type'    => 'bool',
				'default' => true,
			),
			'backup_compression_level'    => array(
				'type'    => 'int',
				'min'     => 1,
				'max'     => 9,
				'default' => 6,
			),
			'backup_exclusions'           => array(
				'type'    => 'string',
				'max'     => 20000,
				'default' => '',
			),
			'notify_failures'             => array(
				'type'    => 'bool',
				'default' => true,
			),
			'notify_email'                => array(
				'type'    => 'string',
				'max'     => 254,
				'pattern' => '/^$|^[^@\s]+@[^@\s]+\.[^@\s]+$/',
				'default' => '',
			),
			'health_max_age_hours'        => array(
				'type'    => 'int',
				'min'     => 1,
				'max'     => 8760,
				'default' => 72,
			),
			'pre_update_backup'           => array(
				'type'    => 'bool',
				'default' => true,
			),
			'loopback_enabled'            => array(
				'type'    => 'bool',
				'default' => true,
			),
			'delete_data_on_uninstall'    => array(
				'type'    => 'bool',
				'default' => false,
			),
			'delete_backups_on_uninstall' => array(
				'type'    => 'bool',
				'default' => false,
			),
		);
	}

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array_map( static fn( array $rule ) => $rule['default'], self::schema() );
	}

	/** @var array<string, mixed>|null */
	private ?array $cache = null;

	/** @return array<string, mixed> */
	public function all(): array {
		if ( null === $this->cache ) {
			$stored      = get_site_option( self::OPTION, array() );
			$this->cache = array_merge( self::defaults(), array_intersect_key( is_array( $stored ) ? $stored : array(), self::schema() ) );
		}
		return $this->cache;
	}

	public function get( string $key ): mixed {
		return $this->all()[ $key ] ?? null;
	}

	/**
	 * Validate and persist. Booleans missing from the input are treated as
	 * false (HTML checkbox semantics) when $form is true.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed> Saved settings.
	 * @throws \WPNextGenMigration\Security\ValidationException
	 */
	public function update( array $input, bool $form = false ): array {
		$schema = self::schema();
		if ( $form ) {
			foreach ( $schema as $key => $rule ) {
				if ( 'bool' === $rule['type'] && ! isset( $input[ $key ] ) ) {
					$input[ $key ] = false;
				}
			}
		}
		$input = array_intersect_key( $input, $schema );
		$clean = Validator::validate( $input, $schema );
		$saved = array_merge( $this->all(), array_intersect_key( $clean, $input ) );
		update_site_option( self::OPTION, $saved );
		$this->cache = $saved;
		return $saved;
	}

	/** Effective memory limit in bytes for job yielding (0 = unknown/unlimited). */
	public function memory_limit_bytes(): int {
		$mb = (int) $this->get( 'memory_limit_mb' );
		if ( $mb > 0 ) {
			return $mb * 1024 * 1024;
		}
		$ini = function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : 0;
		return $ini > 0 ? $ini : 0;
	}

	/** Worker time budget, kept safely below max_execution_time. */
	public function worker_budget(): float {
		$budget = (float) $this->get( 'worker_budget_seconds' );
		$max    = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$budget = min( $budget, max( 5.0, $max - 10.0 ) );
		}
		return $budget;
	}
}
