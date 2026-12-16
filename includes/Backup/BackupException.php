<?php
/**
 * A backup operation was refused or failed. The message is safe to show users;
 * the code is the HTTP status to use and $reason a machine-readable key.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

final class BackupException extends \RuntimeException {

	public function __construct( string $message, int $status = 400, public string $reason = '' ) {
		parent::__construct( $message, $status );
	}

	public function status(): int {
		return $this->getCode() >= 400 && $this->getCode() < 600 ? $this->getCode() : 400;
	}
}
