<?php
/**
 * Plugin capabilities. Granted to administrators on activation; on multisite
 * network-level operations additionally require super admin.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

final class Capabilities {

	public const MANAGE   = 'wpngm_manage';
	public const BACKUP   = 'wpngm_backup';
	public const RESTORE  = 'wpngm_restore';
	public const MIGRATE  = 'wpngm_migrate';
	public const SECURITY = 'wpngm_security';
	public const LOGS     = 'wpngm_view_logs';
	public const SETTINGS = 'wpngm_manage_settings';

	/** @return list<string> */
	public static function all(): array {
		return array( self::MANAGE, self::BACKUP, self::RESTORE, self::MIGRATE, self::SECURITY, self::LOGS, self::SETTINGS );
	}

	/** Capabilities that perform destructive operations. */
	public static function is_destructive( string $cap ): bool {
		return in_array( $cap, array( self::RESTORE, self::MIGRATE ), true );
	}

	public static function grant_defaults(): void {
		$role = get_role( 'administrator' );
		if ( $role ) {
			foreach ( self::all() as $cap ) {
				$role->add_cap( $cap );
			}
		}
	}

	public static function revoke_all(): void {
		global $wp_roles;
		if ( ! isset( $wp_roles ) ) {
			$wp_roles = wp_roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
		foreach ( array_keys( $wp_roles->roles ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				foreach ( self::all() as $cap ) {
					$role->remove_cap( $cap );
				}
			}
		}
	}

	/**
	 * Check a plugin capability for the current user. Restore and migrate
	 * operations on multisite require network super admin.
	 */
	public static function current_user_can( string $cap ): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		if ( is_multisite() && self::is_destructive( $cap ) && ! is_super_admin() ) {
			return false;
		}
		return current_user_can( $cap ) || current_user_can( self::MANAGE );
	}
}
