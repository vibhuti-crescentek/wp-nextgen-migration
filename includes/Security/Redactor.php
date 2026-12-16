<?php
/**
 * Removes secrets from anything headed to logs, reports, or AI providers.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class Redactor {

	public const MASK = '[REDACTED]';

	private const SENSITIVE_KEY = '/(pass(word|wd|phrase)?|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|authorization|auth[_-](key|token|salt|header)|credential|cookie|session[_-]?(id|token)|salt|nonce|signature|bearer|client[_-]?secret|encryption[_-]?key|master[_-]?key|db_password)/i';

	/** @var array<string, string> pattern => replacement */
	private const VALUE_PATTERNS = array(
		'/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s' => self::MASK,
		'/\b(AKIA|ASIA)[A-Z0-9]{16}\b/'                                           => self::MASK,
		'/\b(sk|rk|pk)-(ant-|proj-|live_|test_)?[A-Za-z0-9_\-]{16,}\b/'           => self::MASK,
		'/\bgh[pousr]_[A-Za-z0-9]{30,}\b/'                                         => self::MASK,
		'/\bxox[abprs]-[A-Za-z0-9-]{10,}\b/'                                       => self::MASK,
		'/\bya29\.[A-Za-z0-9_\-]{20,}\b/'                                          => self::MASK,
		'/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}\b/'      => self::MASK,
		'/(Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]{8,}/i'                             => '$1 ' . self::MASK,
		'#([a-z][a-z0-9+.\-]*://)[^/\s:@]+:[^/\s@]+@#i'                            => '$1' . self::MASK . '@',
		'/((?:password|passwd|pwd|secret|token|api_key|apikey|key)\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s&,;]+)/i' => '$1' . self::MASK,
		"/(define\(\s*['\"](?:DB_PASSWORD|AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT|WPNGM_MASTER_KEY)['\"]\s*,\s*)(['\"]).*?\\2/i" => '$1$2' . self::MASK . '$2',
	);

	/** @var list<string> */
	private array $known_secrets = array();

	/** Register exact secret values (e.g. DB password) that must be masked anywhere. */
	public function add_secret( string $secret ): void {
		if ( strlen( $secret ) >= 4 ) {
			$this->known_secrets[] = $secret;
		}
	}

	public function redact( mixed $value, int $depth = 0 ): mixed {
		if ( $depth > 20 ) {
			return '[DEPTH LIMIT]';
		}
		if ( is_string( $value ) ) {
			return $this->redact_string( $value );
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$out[ $k ] = ( is_string( $k ) && preg_match( self::SENSITIVE_KEY, $k ) && ! is_array( $v ) && null !== $v && '' !== $v && ! is_bool( $v ) )
					? self::MASK
					: $this->redact( $v, $depth + 1 );
			}
			return $out;
		}
		if ( is_object( $value ) ) {
			if ( $value instanceof \Throwable ) {
				return array(
					'class'   => get_class( $value ),
					'message' => $this->redact_string( $value->getMessage() ),
					'code'    => $value->getCode(),
				);
			}
			if ( $value instanceof \JsonSerializable ) {
				return $this->redact( $value->jsonSerialize(), $depth + 1 );
			}
			return $this->redact( get_object_vars( $value ), $depth + 1 );
		}
		return $value;
	}

	public function redact_string( string $text ): string {
		foreach ( $this->known_secrets as $secret ) {
			$text = str_replace( $secret, self::MASK, $text );
		}
		foreach ( self::VALUE_PATTERNS as $pattern => $replacement ) {
			$text = preg_replace( $pattern, $replacement, $text ) ?? $text;
		}
		return $text;
	}
}
