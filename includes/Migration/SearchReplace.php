<?php
/**
 * URL and path replacement that is safe for PHP-serialized data.
 *
 * Serialized values are rewritten by parsing the serialization grammar, not
 * by calling unserialize(): no object is ever instantiated (no object
 * injection), class names and array keys are left alone, string lengths are
 * recomputed, and serialized data nested inside strings is handled
 * recursively. Text that looks serialized but does not parse is left
 * unchanged (and counted) rather than corrupted.
 *
 * Plain text uses strtr(): a single pass, longest match first, so a
 * replacement is never replaced again (example.com → example.com/new is safe).
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Migration;

final class SearchReplace {

	private const MAX_DEPTH = 256;

	/** @var array<string, string> */
	private array $map;
	private string $needle_regex = '';
	private int $depth          = 0;

	public int $replaced_values = 0;
	public int $unparseable     = 0;

	/** @param array<string, string> $pairs from => to */
	public function __construct( array $pairs ) {
		$this->map = array();
		foreach ( $pairs as $from => $to ) {
			$from = (string) $from;
			if ( '' !== $from && $from !== $to ) {
				$this->map[ $from ] = (string) $to;
			}
		}
		if ( $this->map ) {
			$this->needle_regex = '/' . implode( '|', array_map( static fn( $n ) => preg_quote( (string) $n, '/' ), array_keys( $this->map ) ) ) . '/';
		}
	}

	public function is_noop(): bool {
		return ! $this->map;
	}

	/** @return array<string, string> */
	public function pairs(): array {
		return $this->map;
	}

	/**
	 * Replacement pairs for moving a site.
	 *
	 * @param array{home: string, siteurl: string, abspath?: string, content_dir?: string, uploads_dir?: string} $from
	 * @param array{home: string, siteurl: string, abspath?: string, content_dir?: string, uploads_dir?: string} $to
	 */
	public static function for_sites( array $from, array $to ): self {
		$pairs = array();
		foreach ( array( 'home', 'siteurl' ) as $k ) {
			$pairs += self::url_variants( (string) $from[ $k ], (string) $to[ $k ] );
		}
		foreach ( array( 'uploads_dir', 'content_dir', 'abspath' ) as $k ) {
			if ( ! empty( $from[ $k ] ) && ! empty( $to[ $k ] ) ) {
				$pairs += self::path_variants( (string) $from[ $k ], (string) $to[ $k ] );
			}
		}
		return new self( $pairs );
	}

	/** @return array<string, string> */
	public static function url_variants( string $old, string $new ): array {
		$old = rtrim( $old, '/' );
		$new = rtrim( $new, '/' );
		if ( '' === $old || $old === $new || ! preg_match( '#^(https?):(//.+)$#i', $old, $o ) || ! preg_match( '#^(https?):(//.+)$#i', $new, $n ) ) {
			return array();
		}
		$other = ( 'https' === strtolower( $o[1] ) ? 'http:' : 'https:' ) . $o[2];
		$base  = array(
			$old   => $new,
			$other => $new,   // Mixed http/https references to the old site.
		);
		if ( $o[2] !== $n[2] ) {
			$base[ $o[2] ] = $n[2]; // Protocol-relative //old.host/path.
		}
		$out = array();
		foreach ( $base as $f => $t ) {
			$out[ $f ]                                   = $t;
			$out[ str_replace( '/', '\\/', $f ) ]        = str_replace( '/', '\\/', $t ); // JSON-escaped.
			$out[ str_replace( array( ':', '/' ), array( '%3A', '%2F' ), $f ) ] = str_replace( array( ':', '/' ), array( '%3A', '%2F' ), $t ); // URL-encoded.
		}
		return $out;
	}

	/** @return array<string, string> */
	public static function path_variants( string $old, string $new ): array {
		$old = rtrim( str_replace( '\\', '/', $old ), '/' );
		$new = rtrim( str_replace( '\\', '/', $new ), '/' );
		if ( '' === $old || $old === $new || strlen( $old ) < 4 ) {
			return array();
		}
		$out = array(
			$old                            => $new,
			str_replace( '/', '\\/', $old ) => str_replace( '/', '\\/', $new ),
		);
		if ( preg_match( '#^[A-Za-z]:/#', $old ) ) {
			// Windows-style references (raw and escaped) become the destination path,
			// in the form PHP accepts on any OS.
			$out[ str_replace( '/', '\\', $old ) ]   = $new;
			$out[ str_replace( '/', '\\\\', $old ) ] = $new;
		}
		return $out;
	}

	/** Replace in one database value. */
	public function replace( string $value ): string {
		if ( ! $this->map || ! preg_match( $this->needle_regex, $value ) ) {
			return $value;
		}
		if ( self::looks_serialized( $value ) ) {
			$out = $this->replace_serialized( $value );
			if ( null === $out ) {
				++$this->unparseable;
				return $value;
			}
		} else {
			$out = strtr( $value, $this->map );
		}
		if ( $out !== $value ) {
			++$this->replaced_values;
		}
		return $out;
	}

	public static function looks_serialized( string $v ): bool {
		$v = rtrim( $v );
		if ( 'N;' === $v ) {
			return true;
		}
		return strlen( $v ) >= 4 && (bool) preg_match( '/^(?:[aOCEs]:\d+:|[bid]:[^;]*;$)/', $v ) && in_array( substr( $v, -1 ), array( ';', '}' ), true );
	}

	/** @return string|null Rewritten data, or null if it does not parse. */
	private function replace_serialized( string $data ): ?string {
		if ( $this->depth >= self::MAX_DEPTH ) {
			return null;
		}
		++$this->depth;
		try {
			$pos = 0;
			$out = $this->parse_value( $data, $pos, true );
			// The whole string must be exactly one serialized value.
			if ( null === $out || $pos !== strlen( rtrim( $data ) ) ) {
				return null;
			}
			return $out . substr( $data, $pos );
		} finally {
			--$this->depth;
		}
	}

	/** Parse one value at $pos; return its (rewritten) serialization or null. */
	private function parse_value( string $s, int &$pos, bool $replace ): ?string {
		$len = strlen( $s );
		if ( $pos + 1 >= $len ) {
			return null;
		}
		$type = $s[ $pos ];
		if ( 'N' === $type ) {
			if ( ';' !== $s[ $pos + 1 ] ) {
				return null;
			}
			$pos += 2;
			return 'N;';
		}
		if ( ':' !== $s[ $pos + 1 ] ) {
			return null;
		}
		switch ( $type ) {
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$end = strpos( $s, ';', $pos );
				if ( false === $end ) {
					return null;
				}
				$tok = substr( $s, $pos, $end - $pos + 1 );
				$ok  = 'd' === $type ? preg_match( '/^d:(?:-?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?|NAN|-?INF);$/', $tok ) : preg_match( '/^[biRr]:-?\d+;$/', $tok );
				if ( ! $ok ) {
					return null;
				}
				$pos = $end + 1;
				return $tok;

			case 's':
			case 'E':
				$str = self::read_quoted( $s, $pos );
				if ( null === $str || ';' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				if ( 'E' === $type || ! $replace ) {
					return $type . ':' . strlen( $str ) . ':"' . $str . '";';
				}
				$new = $this->replace( $str ); // Recurses into nested serialized strings.
				return 's:' . strlen( $new ) . ':"' . $new . '";';

			case 'a':
				$pos += 2;
				return $this->parse_container( $s, $pos, 'a:' );

			case 'O':
				$class = self::read_quoted( $s, $pos );
				if ( null === $class || ':' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				return $this->parse_container( $s, $pos, 'O:' . strlen( $class ) . ':"' . $class . '":' );

			case 'C':
				// Custom-serialized object: opaque payload, copied unchanged.
				$class = self::read_quoted( $s, $pos );
				if ( null === $class || ':' !== ( $s[ $pos ] ?? '' ) || ! preg_match( '/\G(\d+):\{/', $s, $m, 0, $pos + 1 ) ) {
					return null;
				}
				$n     = (int) $m[1];
				$start = $pos + 1 + strlen( $m[0] );
				if ( $start + $n >= strlen( $s ) || '}' !== $s[ $start + $n ] ) {
					return null;
				}
				$pos = $start + $n + 1;
				return 'C:' . strlen( $class ) . ':"' . $class . '":' . $n . ':{' . substr( $s, $start, $n ) . '}';
		}
		return null;
	}

	/** Reads <t>:<n>:"<n bytes>" at $pos (pos on the type letter); leaves $pos after the closing quote. */
	private static function read_quoted( string $s, int &$pos ): ?string {
		if ( ! preg_match( '/\G[a-zA-Z]:(\d+):"/', $s, $m, 0, $pos ) ) {
			return null;
		}
		$n     = (int) $m[1];
		$start = $pos + strlen( $m[0] );
		if ( $start + $n >= strlen( $s ) || '"' !== $s[ $start + $n ] ) {
			return null;
		}
		$pos = $start + $n + 1;
		return substr( $s, $start, $n );
	}

	/** Parses "<count>:{ key value ... }" at $pos. */
	private function parse_container( string $s, int &$pos, string $head ): ?string {
		if ( ! preg_match( '/\G(\d+):\{/', $s, $m, 0, $pos ) ) {
			return null;
		}
		$count = (int) $m[1];
		$pos  += strlen( $m[0] );
		$body  = '';
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! in_array( $s[ $pos ] ?? '', array( 'i', 's' ), true ) ) {
				return null;
			}
			$key = $this->parse_value( $s, $pos, false ); // Keys are never rewritten.
			if ( null === $key ) {
				return null;
			}
			$val = $this->parse_value( $s, $pos, true );
			if ( null === $val ) {
				return null;
			}
			$body .= $key . $val;
		}
		if ( '}' !== ( $s[ $pos ] ?? '' ) ) {
			return null;
		}
		++$pos;
		return $head . $count . ':{' . $body . '}';
	}
}
