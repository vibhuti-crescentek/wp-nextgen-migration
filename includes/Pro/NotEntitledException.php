<?php
/**
 * A Pro feature was requested without a valid license entitlement.
 * Mapped to HTTP 403 "wpngm_not_entitled" by the REST layer.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Pro;

final class NotEntitledException extends \RuntimeException {

	public function __construct( private string $feature, string $message = '' ) {
		parent::__construct( '' !== $message ? $message : sprintf( 'The Pro feature "%s" requires an active WP NextGEN Migration Pro license.', $feature ), 403 );
	}

	public function feature(): string {
		return $this->feature;
	}
}
