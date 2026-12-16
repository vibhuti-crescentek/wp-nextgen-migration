<?php
/**
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Logger;

interface LogWriter {

	/** @param array{job_id: ?int, level: string, channel: string, message: string, context: ?string, created_at: string} $entry */
	public function write( array $entry ): void;
}
