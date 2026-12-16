<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

/** A backup failed integrity verification. The message is safe to show users. */
final class VerificationException extends \RuntimeException {
}
