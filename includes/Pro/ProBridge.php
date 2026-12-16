<?php
/**
 * What Lite knows about Pro. Lite ships only the NullProBridge (everything
 * locked); the Pro add-on supplies the real implementation through the
 * "wpngm_pro_bridge" filter. Lite contains no paid logic: it only asks.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Pro;

interface ProBridge {

	public const AVAILABLE = 'available';
	public const LOCKED    = 'locked';
	public const EXPIRED   = 'expired';
	public const GRACE     = 'grace';

	/** The Pro add-on is installed and booted (says nothing about the license). */
	public function is_active(): bool;

	/** The feature may be used now. */
	public function allows( string $feature ): bool;

	/** One of the state constants. */
	public function state( string $feature ): string;

	/** Short user-facing explanation of the state (no secrets). */
	public function message( string $feature ): string;
}
