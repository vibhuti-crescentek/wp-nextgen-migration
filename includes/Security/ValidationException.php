<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class ValidationException extends \InvalidArgumentException {

	/** @param array<string, string> $errors field => message */
	public function __construct( private array $errors ) {
		parent::__construct( 'Invalid input: ' . implode( ' ', $errors ) );
	}

	/** @return array<string, string> */
	public function errors(): array {
		return $this->errors;
	}
}
