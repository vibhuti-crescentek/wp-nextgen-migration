<?php
/**
 * Deactivation stops background work but keeps all data and backups.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Core;

use WPNextGenMigration\Scheduler\Worker;

final class Deactivator {

	public static function deactivate(): void {
		Worker::unschedule();
		Plugin::audit( 'plugin.deactivate', 'success', 'plugin', WPNGM_VERSION );
	}
}
