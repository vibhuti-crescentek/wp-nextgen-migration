<?php
/**
 * A remote storage operation failed. The message is safe to show users
 * (never contains credentials). $transient marks errors worth retrying.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class RemoteException extends \RuntimeException {

	public function __construct( string $message, int $code = 0, public bool $transient = false ) {
		parent::__construct( $message, $code );
	}

	/** Build from an HTTP response: 408/429/5xx are transient. */
	public static function from_http( string $what, array $res ): self {
		$status = (int) $res['status'];
		$detail = '';
		if ( preg_match( '#<Message>(.*?)</Message>#s', (string) $res['body'], $m ) ) {
			$detail = $m[1];
		} elseif ( is_array( $j = json_decode( (string) $res['body'], true ) ) ) {
			$detail = (string) ( $j['error_summary'] ?? $j['error']['message'] ?? $j['error_description'] ?? ( is_string( $j['error'] ?? null ) ? $j['error'] : '' ) );
		}
		$hint = array(
			401 => 'Check the credentials.',
			403 => 'The credentials do not allow this operation.',
			404 => 'Not found (check the bucket/folder name).',
		)[ $status ] ?? '';
		return new self( trim( sprintf( '%s failed (HTTP %d). %s %s', $what, $status, substr( wp_strip_all_tags_safe( $detail ), 0, 300 ), $hint ) ), $status, 408 === $status || 429 === $status || $status >= 500 || 0 === $status );
	}
}

/** strip_tags that works without WordPress loaded (unit tests). */
function wp_strip_all_tags_safe( string $s ): string {
	return trim( (string) preg_replace( '/\s+/', ' ', strip_tags( $s ) ) );
}
