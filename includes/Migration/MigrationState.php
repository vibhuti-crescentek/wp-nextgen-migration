<?php
/**
 * The last migration's state and undo data (site option).
 *
 * The options table itself is replaced by a migration, so the state is
 * written again right after every table swap (and plugin options are copied
 * across the swap).
 *
 * status: running → applied → finalized
 *                 ↘ rolling_back → rolled_back
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Migration;

final class MigrationState {

	public const OPTION = 'wpngm_migration_state';

	/** @return array<string, mixed>|null */
	public static function get(): ?array {
		wp_cache_delete( self::OPTION, 'site-options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$s = get_site_option( self::OPTION, null );
		return is_array( $s ) ? $s : null;
	}

	/** @param array<string, mixed> $state */
	public static function put( array $state ): void {
		$state['updated_at'] = time();
		update_site_option( self::OPTION, $state );
	}

	/** True if undo data from a previous migration still exists. */
	public static function has_undo_data(): bool {
		$s = self::get();
		return ( $s && in_array( $s['status'] ?? '', array( 'applied', 'rolling_back' ), true ) ) || (bool) Db::tables_like( Db::OLD );
	}
}
