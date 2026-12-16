<?php
/**
 * Amazon S3 and S3-compatible storage (Cloudflare R2, Backblaze B2,
 * Wasabi, MinIO, …) with SigV4, resumable multipart uploads, ranged
 * downloads and optional S3 Object Lock retention (immutable copies).
 *
 * Config: provider, endpoint, region, bucket, path_style, root, storage_class,
 *         lock_mode (GOVERNANCE|COMPLIANCE|''), lock_days.
 * Secrets: access_key, secret_key.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class S3Adapter extends AbstractAdapter {

	/** Endpoint templates for presets ({region}, {account}). */
	public const PRESETS = array(
		'aws'    => array( 'endpoint' => 'https://s3.{region}.amazonaws.com', 'path_style' => false ),
		'r2'     => array( 'endpoint' => 'https://{account}.r2.cloudflarestorage.com', 'path_style' => true, 'region' => 'auto' ),
		'b2'     => array( 'endpoint' => 'https://s3.{region}.backblazeb2.com', 'path_style' => true ),
		'wasabi' => array( 'endpoint' => 'https://s3.{region}.wasabisys.com', 'path_style' => true ),
		'custom' => array( 'endpoint' => '', 'path_style' => true ),
	);

	private function region(): string {
		return (string) ( $this->config['region'] ?? '' ) ?: (string) ( self::PRESETS[ $this->config['provider'] ?? 'custom' ]['region'] ?? 'us-east-1' );
	}

	private function endpoint(): string {
		$preset = self::PRESETS[ $this->config['provider'] ?? 'custom' ] ?? self::PRESETS['custom'];
		$ep     = (string) ( $this->config['endpoint'] ?? '' ) ?: strtr( $preset['endpoint'], array( '{region}' => $this->region(), '{account}' => (string) ( $this->config['account'] ?? '' ) ) );
		if ( ! preg_match( '#^https?://[A-Za-z0-9.\-]+(:\d+)?/?$#', $ep ) ) {
			throw new RemoteException( 'The storage endpoint is not a valid URL.' );
		}
		return rtrim( $ep, '/' );
	}

	private function bucket(): string {
		$b = (string) ( $this->config['bucket'] ?? '' );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $b ) ) {
			throw new RemoteException( 'The bucket name is not valid.' );
		}
		return $b;
	}

	/**
	 * @param array<string, string|null> $query
	 * @param array<string, string>      $headers
	 * @param array<string, mixed>       $opt
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	private function call( string $method, string $key, array $query = array(), array $headers = array(), array $opt = array(), string $payload_hash = S3Signer::EMPTY_HASH ): array {
		$ep   = $this->endpoint();
		$host = (string) parse_url( $ep, PHP_URL_HOST ) . ( parse_url( $ep, PHP_URL_PORT ) ? ':' . parse_url( $ep, PHP_URL_PORT ) : '' );
		$path = '/' . ltrim( $key, '/' );
		$preset     = self::PRESETS[ $this->config['provider'] ?? 'custom' ] ?? self::PRESETS['custom'];
		$path_style = array_key_exists( 'path_style', $this->config ) ? (bool) $this->config['path_style'] : (bool) $preset['path_style'];
		if ( $path_style || str_contains( $this->bucket(), '.' ) ) { // Dotted buckets break TLS host matching.
			$path = '/' . $this->bucket() . ( '' === $key ? '/' : $path );
		} else {
			$host = $this->bucket() . '.' . $host;
		}
		$headers['Host'] = $host;
		$signer          = new S3Signer( (string) ( $this->secrets['access_key'] ?? '' ), (string) ( $this->secrets['secret_key'] ?? '' ), $this->region() );
		$signed          = $signer->sign( $method, $path, $query, $headers, $payload_hash );
		unset( $signed['Host'] );
		$scheme = (string) parse_url( $ep, PHP_URL_SCHEME );
		$url    = $scheme . '://' . $host . S3Signer::encode_path( $path ) . ( $query ? '?' . S3Signer::canonical_query( $query ) : '' );
		return Http::request( $method, $url, $signed, $opt );
	}

	private static function range_hash( string $file, int $offset, int $length, string $algo = 'sha256', bool $raw = false ): string {
		$fh = fopen( $file, 'rb' ); // phpcs:ignore
		fseek( $fh, $offset );
		$ctx = hash_init( $algo );
		hash_update_stream( $ctx, $fh, $length );
		fclose( $fh ); // phpcs:ignore
		return hash_final( $ctx, $raw );
	}

	/** Object Lock headers for new objects (immutable for N days). @return array<string, string> */
	private function lock_headers(): array {
		$mode = strtoupper( (string) ( $this->config['lock_mode'] ?? '' ) );
		$days = (int) ( $this->config['lock_days'] ?? 0 );
		if ( ! in_array( $mode, array( 'GOVERNANCE', 'COMPLIANCE' ), true ) || $days < 1 ) {
			return array();
		}
		return array(
			'x-amz-object-lock-mode'              => $mode,
			'x-amz-object-lock-retain-until-date' => gmdate( 'Y-m-d\TH:i:s\Z', time() + $days * 86400 ),
		);
	}

	private function key( string $remote ): string {
		return $this->full( $remote );
	}

	public function upload_start( string $local, string $remote ): array {
		$s = self::local_state( $local, $remote, array( 'parts' => array(), 'upload_id' => null, 'part_size' => $this->chunk() ) );
		if ( $s['size'] > $s['part_size'] ) {
			$h   = array( 'Content-Type' => 'application/octet-stream' ) + $this->lock_headers();
			if ( ! empty( $this->config['storage_class'] ) ) {
				$h['x-amz-storage-class'] = (string) $this->config['storage_class'];
			}
			$res = $this->call( 'POST', $this->key( $remote ), array( 'uploads' => '' ), $h );
			if ( 200 !== $res['status'] || ! preg_match( '#<UploadId>(.+?)</UploadId>#', $res['body'], $m ) ) {
				throw RemoteException::from_http( 'Starting the multipart upload', $res );
			}
			$s['upload_id'] = html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1 );
		}
		return $s;
	}

	public function upload_step( array $s ): array {
		$len  = (int) min( $s['part_size'], $s['size'] - $s['offset'] );
		$hash = self::range_hash( $s['local'], (int) $s['offset'], $len );
		$h    = array( 'Content-Length' => (string) $len );
		if ( $this->lock_headers() ) {
			$h['Content-MD5'] = base64_encode( self::range_hash( $s['local'], (int) $s['offset'], $len, 'md5', true ) ); // Required by Object Lock.
		}
		$opt = array( 'file' => $s['local'], 'offset' => (int) $s['offset'], 'length' => $len );

		if ( null === $s['upload_id'] ) {
			$h += $this->lock_headers() + array( 'Content-Type' => 'application/octet-stream' );
			if ( ! empty( $this->config['storage_class'] ) ) {
				$h['x-amz-storage-class'] = (string) $this->config['storage_class'];
			}
			$res = $this->call( 'PUT', $this->key( $s['remote'] ), array(), $h, $opt, $hash );
			if ( 200 !== $res['status'] ) {
				throw RemoteException::from_http( 'Uploading', $res );
			}
			$s['offset'] = $s['size'];
			$s['done']   = true;
			return $s;
		}

		$n   = count( $s['parts'] ) + 1;
		$res = $this->call( 'PUT', $this->key( $s['remote'] ), array( 'partNumber' => (string) $n, 'uploadId' => $s['upload_id'] ), $h, $opt, $hash );
		if ( 200 !== $res['status'] || empty( $res['headers']['etag'] ) ) {
			throw RemoteException::from_http( sprintf( 'Uploading part %d', $n ), $res );
		}
		$s['parts'][] = $res['headers']['etag'];
		$s['offset'] += $len;
		if ( $s['offset'] >= $s['size'] ) {
			$xml = '<CompleteMultipartUpload>';
			foreach ( $s['parts'] as $i => $etag ) {
				$xml .= '<Part><PartNumber>' . ( $i + 1 ) . '</PartNumber><ETag>' . htmlspecialchars( $etag, ENT_XML1 ) . '</ETag></Part>';
			}
			$xml .= '</CompleteMultipartUpload>';
			$res  = $this->call( 'POST', $this->key( $s['remote'] ), array( 'uploadId' => $s['upload_id'] ), array( 'Content-Type' => 'application/xml' ), array( 'body' => $xml ), hash( 'sha256', $xml ) );
			// S3 can return 200 with an <Error> body for CompleteMultipartUpload.
			if ( 200 !== $res['status'] || str_contains( $res['body'], '<Error>' ) ) {
				throw RemoteException::from_http( 'Completing the multipart upload', $res );
			}
			$s['done'] = true;
		}
		return $s;
	}

	public function upload_abort( array $s ): void {
		if ( ! empty( $s['upload_id'] ) ) {
			try {
				$this->call( 'DELETE', $this->key( $s['remote'] ), array( 'uploadId' => $s['upload_id'] ) );
			} catch ( \Throwable $e ) {
				// Best effort; a lifecycle rule should also clean incomplete uploads.
				unset( $e );
			}
		}
	}

	public function download_start( string $remote, string $local ): array {
		$size = $this->size( $remote );
		if ( null === $size ) {
			throw new RemoteException( 'The file is missing at the destination.' );
		}
		file_put_contents( $local, '' ); // phpcs:ignore
		return array( 'remote' => $remote, 'local' => $local, 'size' => $size, 'offset' => 0, 'done' => 0 === $size );
	}

	public function download_step( array $s ): array {
		$end = (int) min( $s['size'], $s['offset'] + $this->chunk() ) - 1;
		$fh  = fopen( $s['local'], 'c+b' ); // phpcs:ignore
		ftruncate( $fh, (int) $s['offset'] ); // Drop bytes of an interrupted attempt.
		fclose( $fh ); // phpcs:ignore
		$res = $this->call( 'GET', $this->key( $s['remote'] ), array(), array( 'Range' => 'bytes=' . $s['offset'] . '-' . $end ), array( 'sink' => $s['local'], 'sink_offset' => (int) $s['offset'] ) );
		if ( 206 !== $res['status'] && 200 !== $res['status'] ) {
			throw RemoteException::from_http( 'Downloading', $res );
		}
		clearstatcache( true, $s['local'] );
		$got = (int) filesize( $s['local'] );
		if ( $got !== $end + 1 ) {
			throw new RemoteException( 'Incomplete download chunk.', 0, true );
		}
		$s['offset'] = $got;
		$s['done']   = $got >= $s['size'];
		return $s;
	}

	public function list( string $prefix ): array {
		$out   = array();
		$token = null;
		$root  = trim( (string) ( $this->config['root'] ?? 'wpngm-backups' ), '/' );
		$full  = '' === $prefix ? ( '' === $root ? '' : $root . '/' ) : $this->full( $prefix ) . '/';
		for ( $page = 0; $page < 1000; $page++ ) {
			$q = array( 'list-type' => '2', 'prefix' => $full );
			if ( $token ) {
				$q['continuation-token'] = $token;
			}
			$res = $this->call( 'GET', '', $q );
			if ( 200 !== $res['status'] ) {
				throw RemoteException::from_http( 'Listing', $res );
			}
			preg_match_all( '#<Contents>.*?<Key>(.*?)</Key>.*?<Size>(\d+)</Size>.*?</Contents>#s', $res['body'], $mm, PREG_SET_ORDER );
			foreach ( $mm as $m ) {
				$key   = html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1 );
				$out[] = array( 'path' => '' === $root ? $key : substr( $key, strlen( $root ) + 1 ), 'size' => (int) $m[2] );
			}
			if ( ! preg_match( '#<NextContinuationToken>(.*?)</NextContinuationToken>#', $res['body'], $t ) ) {
				break;
			}
			$token = html_entity_decode( $t[1], ENT_QUOTES | ENT_XML1 );
		}
		return $out;
	}

	public function delete( string $remote ): void {
		$res = $this->call( 'DELETE', $this->key( $remote ) );
		if ( 204 !== $res['status'] && 200 !== $res['status'] ) {
			throw RemoteException::from_http( 'Deleting', $res );
		}
	}

	public function size( string $remote ): ?int {
		$res = $this->call( 'HEAD', $this->key( $remote ) );
		if ( 404 === $res['status'] ) {
			return null;
		}
		if ( 200 !== $res['status'] ) {
			throw RemoteException::from_http( 'Reading file details', $res );
		}
		return (int) ( $res['headers']['content-length'] ?? 0 );
	}

	public function capabilities(): array {
		return array( 'resume' => true, 'immutable' => (bool) $this->lock_headers(), 'usage' => false );
	}
}
