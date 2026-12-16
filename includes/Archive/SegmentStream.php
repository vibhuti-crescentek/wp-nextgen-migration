<?php
/**
 * Streams the plaintext of one archive part from a resumable position
 * (segment index + plaintext offset inside that segment), stopping cleanly
 * between chunks when asked. Used by migration and restore to process
 * arbitrarily large parts across many requests.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Archive;

use WPNextGenMigration\Security\Keyring;

final class SegmentStream {

	/**
	 * @param array<string, mixed>       $part   PartReader descriptor
	 * @param callable(string): void     $sink   receives plaintext after $skip
	 * @param callable(): bool           $stop   checked after every chunk
	 * @return bool True when the segment was fully consumed; false when stopped early.
	 */
	public static function segment( array $part, int $seg, int $skip, ?Keyring $keyring, string $aad, callable $sink, callable $stop ): bool {
		try {
			PartReader::decode_segment(
				$part,
				$seg,
				$keyring,
				static function ( string $chunk ) use ( &$skip, $sink, $stop ): void {
					if ( $skip > 0 ) {
						if ( strlen( $chunk ) <= $skip ) {
							$skip -= strlen( $chunk );
							return;
						}
						$chunk = substr( $chunk, $skip );
						$skip  = 0;
					}
					$sink( $chunk );
					if ( $stop() ) {
						throw new StopStream();
					}
				},
				$aad
			);
		} catch ( StopStream $e ) {
			return false;
		}
		return true;
	}
}

/** Internal control-flow signal. */
final class StopStream extends \RuntimeException {
}
