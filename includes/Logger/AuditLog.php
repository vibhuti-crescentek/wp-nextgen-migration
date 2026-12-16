<?php
/**
 * Append-only, tamper-evident audit trail.
 *
 * Each entry's hash is HMAC-SHA256(prev_hash || canonical entry) keyed by a
 * subkey of the master keyring, which lives outside the database. Anyone who
 * can write to the database but not read the key file cannot forge a
 * consistent chain. The latest hash is also kept as a head pointer so tail
 * deletion is detected.
 *
 * Stored hash format: "<key id>:<64 hex>".
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Logger;

use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\ManifestSigner;
use WPNextGenMigration\Security\Redactor;

final class AuditLog {

	public const GENESIS = 'genesis';

	public function __construct(
		private AuditStore $store,
		private Keyring $keyring,
		private Redactor $redactor,
		private Clock $clock
	) {
	}

	/**
	 * @param array<string, mixed> $details
	 */
	public function record( string $action, string $result, string $object_type = '', string $object_id = '', array $details = array(), int $user_id = 0, string $ip = '' ): int {
		$entry = array(
			'created_at'  => $this->clock->mysql(),
			'user_id'     => $user_id,
			'ip'          => substr( $ip, 0, 45 ),
			'action'      => substr( $action, 0, 64 ),
			'object_type' => substr( $object_type, 0, 32 ),
			'object_id'   => substr( $object_id, 0, 64 ),
			'result'      => substr( $result, 0, 16 ),
			'details'     => $details ? (string) json_encode( $this->redactor->redact( $details ), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ) : '',
		);

		return $this->store->with_lock(
			function () use ( $entry ): int {
				$prev               = $this->store->last_hash() ?? self::GENESIS;
				$entry['prev_hash'] = $prev;
				$entry['hash']      = $this->hash( $prev, $entry, $this->keyring->active_id() );
				$id                 = $this->store->append( $entry );
				$this->store->set_head_pointer( $entry['hash'] );
				return $id;
			}
		);
	}

	/**
	 * Verify the whole chain.
	 *
	 * @return array{valid: bool, checked: int, first_invalid_id: ?int, reason: string}
	 */
	public function verify(): array {
		$prev    = self::GENESIS;
		$checked = 0;
		$bad_id  = null;
		$reason  = '';

		$this->store->each(
			function ( array $row ) use ( &$prev, &$checked, &$bad_id, &$reason ): bool {
				++$checked;
				if ( (string) $row['prev_hash'] !== $prev ) {
					$bad_id = (int) $row['id'];
					$reason = 'Chain link broken: an entry before this one was removed, inserted or altered.';
					return false;
				}
				$key_id = strstr( (string) $row['hash'], ':', true );
				if ( false === $key_id || ! $this->keyring->has( $key_id ) ) {
					$bad_id = (int) $row['id'];
					$reason = 'Entry was signed with a key that is not available on this site.';
					return false;
				}
				if ( ! hash_equals( $this->hash( $prev, $row, $key_id ), (string) $row['hash'] ) ) {
					$bad_id = (int) $row['id'];
					$reason = 'Entry content does not match its signature (modified).';
					return false;
				}
				$prev = (string) $row['hash'];
				return true;
			}
		);

		if ( null === $bad_id ) {
			$head = $this->store->head_pointer();
			if ( null !== $head && $head !== $prev ) {
				$reason = 'The most recent audit entries are missing (log was truncated).';
				return array( 'valid' => false, 'checked' => $checked, 'first_invalid_id' => null, 'reason' => $reason );
			}
		}

		return array(
			'valid'            => null === $bad_id,
			'checked'          => $checked,
			'first_invalid_id' => $bad_id,
			'reason'           => $reason,
		);
	}

	/** @param array<string, mixed> $row */
	private function hash( string $prev, array $row, string $key_id ): string {
		$payload = ManifestSigner::canonicalize(
			array(
				'created_at'  => (string) $row['created_at'],
				'user_id'     => (int) $row['user_id'],
				'ip'          => (string) $row['ip'],
				'action'      => (string) $row['action'],
				'object_type' => (string) $row['object_type'],
				'object_id'   => (string) $row['object_id'],
				'result'      => (string) $row['result'],
				'details'     => (string) $row['details'],
			)
		);
		return $key_id . ':' . hash_hmac( 'sha256', $prev . "\n" . $payload, $this->keyring->subkey( 'audit', $key_id ) );
	}
}
