<?php
/**
 * Strict schema-based input validation. Unknown fields are rejected, every
 * field is type-coerced explicitly, and nothing is trusted by default.
 *
 * Rule keys:
 *   type      : int|bool|string|enum|slug|path|email|url|array|list
 *   required  : bool
 *   default   : mixed
 *   min / max : bounds for int, length bounds for string/list
 *   values    : allowed values (enum)
 *   pattern   : regex for string
 *   items     : rule for list items
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class Validator {

	/**
	 * @param array<string, mixed>                $input
	 * @param array<string, array<string, mixed>> $schema
	 * @return array<string, mixed>
	 */
	public static function validate( array $input, array $schema, bool $allow_unknown = false ): array {
		$errors = array();
		$out    = array();

		if ( ! $allow_unknown ) {
			foreach ( array_keys( $input ) as $key ) {
				if ( ! isset( $schema[ $key ] ) ) {
					$errors[ (string) $key ] = sprintf( 'Unknown field "%s".', self::label( (string) $key ) );
				}
			}
		}

		foreach ( $schema as $field => $rule ) {
			if ( ! array_key_exists( $field, $input ) || null === $input[ $field ] || '' === $input[ $field ] ) {
				if ( ! empty( $rule['required'] ) ) {
					$errors[ $field ] = sprintf( '"%s" is required.', $field );
				} elseif ( array_key_exists( 'default', $rule ) ) {
					$out[ $field ] = $rule['default'];
				}
				continue;
			}
			try {
				$out[ $field ] = self::coerce( $input[ $field ], $rule, $field );
			} catch ( ValidationException $e ) {
				$errors += $e->errors();
			}
		}

		if ( $errors ) {
			throw new ValidationException( $errors );
		}
		return $out;
	}

	/** @param array<string, mixed> $rule */
	public static function coerce( mixed $value, array $rule, string $field ): mixed {
		$type = $rule['type'] ?? 'string';
		// Always throws (return type "never" requires PHP 8.1).
		$fail = static function ( string $msg ) use ( $field ): void {
			throw new ValidationException( array( $field => sprintf( '"%s" %s', $field, $msg ) ) );
		};

		switch ( $type ) {
			case 'int':
				if ( is_int( $value ) ) {
					$int = $value;
				} elseif ( is_string( $value ) && preg_match( '/^-?\d{1,18}$/', $value ) ) {
					$int = (int) $value;
				} else {
					$fail( 'must be an integer.' );
				}
				if ( isset( $rule['min'] ) && $int < $rule['min'] ) {
					$fail( sprintf( 'must be at least %d.', $rule['min'] ) );
				}
				if ( isset( $rule['max'] ) && $int > $rule['max'] ) {
					$fail( sprintf( 'must be at most %d.', $rule['max'] ) );
				}
				return $int;

			case 'bool':
				if ( is_bool( $value ) ) {
					return $value;
				}
				if ( in_array( $value, array( 1, '1', 'true', 'on', 'yes' ), true ) ) {
					return true;
				}
				if ( in_array( $value, array( 0, '0', 'false', 'off', 'no' ), true ) ) {
					return false;
				}
				$fail( 'must be a boolean.' );

			case 'enum':
				if ( ! is_scalar( $value ) || ! in_array( (string) $value, array_map( 'strval', $rule['values'] ?? array() ), true ) ) {
					$fail( 'has an unsupported value.' );
				}
				return (string) $value;

			case 'slug':
				if ( ! is_string( $value ) || ! preg_match( '/^[a-z0-9][a-z0-9_\-.]{0,190}$/i', $value ) ) {
					$fail( 'must contain only letters, numbers, dashes, dots and underscores.' );
				}
				return $value;

			case 'path':
				if ( ! is_string( $value ) ) {
					$fail( 'must be a path.' );
				}
				try {
					return PathGuard::sanitize_relative( $value );
				} catch ( SecurityException $e ) {
					$fail( 'is not a safe relative path: ' . $e->getMessage() );
				}

			case 'email':
				if ( ! is_string( $value ) || false === filter_var( $value, FILTER_VALIDATE_EMAIL ) ) {
					$fail( 'must be a valid email address.' );
				}
				return $value;

			case 'url':
				if ( ! is_string( $value ) || false === filter_var( $value, FILTER_VALIDATE_URL ) || ! preg_match( '#^https?://#i', $value ) ) {
					$fail( 'must be a valid http(s) URL.' );
				}
				return $value;

			case 'list':
				// range( 0, -1 ) is [0, -1], so an empty array needs its own case.
				if ( ! is_array( $value ) || ( array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) ) {
					$fail( 'must be a list.' );
				}
				if ( isset( $rule['max'] ) && count( $value ) > $rule['max'] ) {
					$fail( sprintf( 'may contain at most %d items.', $rule['max'] ) );
				}
				$item_rule = $rule['items'] ?? array( 'type' => 'string' );
				$out       = array();
				foreach ( $value as $i => $item ) {
					$out[] = self::coerce( $item, $item_rule, $field . '[' . $i . ']' );
				}
				return $out;

			case 'array':
				if ( ! is_array( $value ) ) {
					$fail( 'must be an object.' );
				}
				return isset( $rule['schema'] ) ? self::validate( $value, $rule['schema'] ) : $value;

			case 'string':
			default:
				if ( ! is_string( $value ) && ! is_int( $value ) ) {
					$fail( 'must be text.' );
				}
				$str = (string) $value;
				if ( ! mb_check_encoding( $str, 'UTF-8' ) || preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $str ) ) {
					$fail( 'contains invalid characters.' );
				}
				$len = mb_strlen( $str );
				if ( isset( $rule['min'] ) && $len < $rule['min'] ) {
					$fail( sprintf( 'must be at least %d characters.', $rule['min'] ) );
				}
				if ( $len > ( $rule['max'] ?? 10000 ) ) {
					$fail( sprintf( 'must be at most %d characters.', $rule['max'] ?? 10000 ) );
				}
				if ( isset( $rule['pattern'] ) && ! preg_match( $rule['pattern'], $str ) ) {
					$fail( 'has an invalid format.' );
				}
				return $str;
		}
	}

	private static function label( string $key ): string {
		return substr( preg_replace( '/[^A-Za-z0-9_\-]/', '?', $key ) ?? '', 0, 64 );
	}
}
