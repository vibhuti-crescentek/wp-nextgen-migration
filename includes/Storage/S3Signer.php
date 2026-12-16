<?php
/**
 * AWS Signature Version 4 for S3 and S3-compatible services.
 * Verified against the examples in the Amazon S3 API documentation.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class S3Signer {

	public const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	public function __construct( private string $access_key, private string $secret_key, private string $region, private string $service = 's3' ) {
	}

	/** URI-encode each path segment (RFC 3986), keeping "/" separators. */
	public static function encode_path( string $path ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/** @param array<string, string|null> $query */
	public static function canonical_query( array $query ): string {
		ksort( $query, SORT_STRING );
		$parts = array();
		foreach ( $query as $k => $v ) {
			$parts[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
		}
		return implode( '&', $parts );
	}

	/**
	 * Add Authorization (and x-amz-date / x-amz-content-sha256) headers.
	 *
	 * @param array<string, string>      $headers Must include Host.
	 * @param array<string, string|null> $query
	 * @return array<string, string>
	 */
	public function sign( string $method, string $path, array $query, array $headers, string $payload_hash, ?int $time = null ): array {
		$time                            = $time ?? time();
		$amz_date                        = gmdate( 'Ymd\THis\Z', $time );
		$date                            = substr( $amz_date, 0, 8 );
		$headers['x-amz-date']           = $headers['x-amz-date'] ?? $amz_date;
		$headers['x-amz-content-sha256'] = $headers['x-amz-content-sha256'] ?? $payload_hash;

		$canon = array();
		foreach ( $headers as $k => $v ) {
			$canon[ strtolower( trim( $k ) ) ] = trim( (string) preg_replace( '/\s+/', ' ', (string) $v ) );
		}
		ksort( $canon, SORT_STRING );
		$signed  = implode( ';', array_keys( $canon ) );
		$lines   = '';
		foreach ( $canon as $k => $v ) {
			$lines .= $k . ':' . $v . "\n";
		}
		$request = implode( "\n", array( $method, self::encode_path( '/' . ltrim( $path, '/' ) ), self::canonical_query( $query ), $lines, $signed, $payload_hash ) );
		$scope   = $date . '/' . $this->region . '/' . $this->service . '/aws4_request';
		$to_sign = "AWS4-HMAC-SHA256\n" . $headers['x-amz-date'] . "\n" . $scope . "\n" . hash( 'sha256', $request );

		$key = hash_hmac( 'sha256', $date, 'AWS4' . $this->secret_key, true );
		$key = hash_hmac( 'sha256', $this->region, $key, true );
		$key = hash_hmac( 'sha256', $this->service, $key, true );
		$key = hash_hmac( 'sha256', 'aws4_request', $key, true );

		$headers['Authorization'] = sprintf(
			'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
			$this->access_key,
			$scope,
			$signed,
			hash_hmac( 'sha256', $to_sign, $key )
		);
		return $headers;
	}
}
