<?php
/**
 * Bridge used when the Pro add-on is not installed: every Pro feature is locked.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Pro;

final class NullProBridge implements ProBridge {

	public function is_active(): bool {
		return false;
	}

	public function allows( string $feature ): bool {
		return false;
	}

	public function state( string $feature ): string {
		return self::LOCKED;
	}

	public function message( string $feature ): string {
		return __( 'This is a Pro feature. Install WP NextGEN Migration Pro and activate a license to use it.', 'wp-nextgen-migration' );
	}
}
