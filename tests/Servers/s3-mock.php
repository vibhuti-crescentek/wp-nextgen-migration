<?php
/**
 * Minimal S3-compatible server for tests (router for `php -S`).
 *
 * Path-style only. Every request must carry a valid AWS SigV4 signature for
 * the test credentials, and the x-amz-content-sha256 header must match the
 * body actually received (so streaming uploads are checked byte for byte).
 *
 * Supports: PUT/GET(Range)/HEAD/DELETE object, multipart uploads
 * (initiate/part/complete/abort), ListObjectsV2 with paging (3 keys per
 * page, to exercise continuation), Object Lock retention (DELETE of a
 * locked object is refused) and Content-MD5 checks.
 *
 * Env: WPNGM_S3_DATA (storage dir), WPNGM_S3_FAIL (file: if it exists and
 * contains "N", the next N part uploads fail with 500, for retry tests).
 *
 * Usage: php -S 127.0.0.1:9100 tests/Servers/s3-mock.php
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage {
	if ( ! class_exists( RemoteException::class ) ) {
		class RemoteException extends \RuntimeException {
		}
	}
}

namespace {
	require_once __DIR__ . '/../../includes/Storage/S3Signer.php';

	const ACCESS = 'AKIDTESTMOCK';
	const SECRET = 'mock-secret-key/With+Chars';
	const REGION = 'us-east-1';
	const BUCKET = 'wpngm-test';
	const PAGE   = 3;

	$data = getenv( 'WPNGM_S3_DATA' ) ?: sys_get_temp_dir() . '/wpngm-s3';
	@mkdir( $data . '/objects', 0777, true );
	@mkdir( $data . '/uploads', 0777, true );

	function s3_out( int $status, string $body = '', array $headers = array() ): void {
		http_response_code( $status );
		foreach ( $headers as $k => $v ) {
			header( $k . ': ' . $v );
		}
		if ( '' !== $body ) {
			header( 'Content-Type: application/xml' );
		}
		echo $body;
		exit;
	}

	function s3_err( int $status, string $code, string $msg ): void {
		s3_out( $status, '<?xml version="1.0" encoding="UTF-8"?><Error><Code>' . $code . '</Code><Message>' . htmlspecialchars( $msg, ENT_XML1 ) . '</Message></Error>' );
	}

	function obj_path( string $data, string $key ): string {
		return $data . '/objects/' . rawurlencode( $key );
	}

	$method = $_SERVER['REQUEST_METHOD'];
	$uri    = (string) $_SERVER['REQUEST_URI'];
	$qpos   = strpos( $uri, '?' );
	$rawp   = false === $qpos ? $uri : substr( $uri, 0, $qpos );
	$rawq   = false === $qpos ? '' : substr( $uri, $qpos + 1 );
	$path   = rawurldecode( $rawp );
	$query  = array();
	foreach ( '' === $rawq ? array() : explode( '&', $rawq ) as $pair ) {
		$kv                             = explode( '=', $pair, 2 );
		$query[ rawurldecode( $kv[0] ) ] = rawurldecode( $kv[1] ?? '' );
	}
	$headers = array();
	foreach ( getallheaders() as $k => $v ) {
		$headers[ strtolower( $k ) ] = $v;
	}
	$body = (string) file_get_contents( 'php://input' );

	// ---- authenticate (SigV4) ----------------------------------------------
	$auth = $headers['authorization'] ?? '';
	if ( ! preg_match( '#^AWS4-HMAC-SHA256 Credential=([^/]+)/(\d{8})/([^/]+)/s3/aws4_request, SignedHeaders=([a-z0-9;\-]+), Signature=([0-9a-f]{64})$#', $auth, $am ) ) {
		s3_err( 403, 'AccessDenied', 'Missing or malformed Authorization.' );
	}
	if ( ACCESS !== $am[1] || REGION !== $am[3] ) {
		s3_err( 403, 'InvalidAccessKeyId', 'Unknown access key or region.' );
	}
	$payload = $headers['x-amz-content-sha256'] ?? '';
	if ( hash( 'sha256', $body ) !== $payload ) {
		s3_err( 400, 'XAmzContentSHA256Mismatch', 'The body does not match x-amz-content-sha256.' );
	}
	$time = strtotime( preg_replace( '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z$/', '$1-$2-$3T$4:$5:$6Z', (string) ( $headers['x-amz-date'] ?? '' ) ) ?: '' );
	if ( ! $time || abs( time() - $time ) > 900 ) {
		s3_err( 403, 'RequestTimeTooSkewed', 'Bad or skewed x-amz-date.' );
	}
	$sign_h = array();
	foreach ( explode( ';', $am[4] ) as $h ) {
		if ( 'x-amz-date' === $h || 'x-amz-content-sha256' === $h ) {
			continue; // Added by the signer itself.
		}
		$sign_h[ 'host' === $h ? 'Host' : $h ] = $headers[ $h ] ?? '';
	}
	$signer   = new \WPNextGenMigration\Storage\S3Signer( ACCESS, SECRET, REGION );
	$expected = $signer->sign( $method, $path, $query, $sign_h, $payload, $time );
	if ( ! preg_match( '/Signature=([0-9a-f]{64})/', $expected['Authorization'], $em ) || ! hash_equals( $em[1], $am[5] ) ) {
		s3_err( 403, 'SignatureDoesNotMatch', 'The request signature we calculated does not match.' );
	}

	// ---- route ---------------------------------------------------------------
	if ( ! preg_match( '#^/' . BUCKET . '(?:/(.*))?$#', $path, $pm ) ) {
		s3_err( 404, 'NoSuchBucket', 'The specified bucket does not exist.' );
	}
	$key = $pm[1] ?? '';

	if ( '' === $key && 'GET' === $method && '2' === ( $query['list-type'] ?? '' ) ) {
		$prefix = $query['prefix'] ?? '';
		$keys   = array();
		foreach ( scandir( $data . '/objects' ) as $f ) {
			if ( '.' !== $f[0] && ! str_ends_with( $f, '.meta' ) ) {
				$k = rawurldecode( $f );
				if ( str_starts_with( $k, $prefix ) ) {
					$keys[] = $k;
				}
			}
		}
		sort( $keys );
		$start = isset( $query['continuation-token'] ) ? (int) base64_decode( $query['continuation-token'] ) : 0;
		$page  = array_slice( $keys, $start, PAGE );
		$xml   = '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult><Name>' . BUCKET . '</Name><KeyCount>' . count( $page ) . '</KeyCount>';
		foreach ( $page as $k ) {
			$xml .= '<Contents><Key>' . htmlspecialchars( $k, ENT_XML1 ) . '</Key><Size>' . filesize( obj_path( $data, $k ) ) . '</Size></Contents>';
		}
		$more = $start + PAGE < count( $keys );
		$xml .= '<IsTruncated>' . ( $more ? 'true' : 'false' ) . '</IsTruncated>';
		if ( $more ) {
			$xml .= '<NextContinuationToken>' . base64_encode( (string) ( $start + PAGE ) ) . '</NextContinuationToken>';
		}
		s3_out( 200, $xml . '</ListBucketResult>' );
	}
	if ( '' === $key ) {
		s3_err( 400, 'InvalidRequest', 'Bucket operation not supported by the mock.' );
	}

	$file = obj_path( $data, $key );
	$meta = $file . '.meta';
	$lock = static function () use ( $headers ): ?array {
		if ( empty( $headers['x-amz-object-lock-mode'] ) ) {
			return null;
		}
		return array( 'mode' => $headers['x-amz-object-lock-mode'], 'until' => strtotime( $headers['x-amz-object-lock-retain-until-date'] ) );
	};

	switch ( $method ) {
		case 'POST':
			if ( isset( $query['uploads'] ) ) {
				$id = bin2hex( random_bytes( 8 ) );
				mkdir( $data . '/uploads/' . $id );
				file_put_contents( $data . '/uploads/' . $id . '/info.json', json_encode( array( 'key' => $key, 'lock' => $lock() ) ) );
				s3_out( 200, '<?xml version="1.0" encoding="UTF-8"?><InitiateMultipartUploadResult><Bucket>' . BUCKET . '</Bucket><Key>' . htmlspecialchars( $key, ENT_XML1 ) . '</Key><UploadId>' . $id . '</UploadId></InitiateMultipartUploadResult>' );
			}
			if ( isset( $query['uploadId'] ) ) {
				$dir = $data . '/uploads/' . basename( $query['uploadId'] );
				if ( ! is_dir( $dir ) ) {
					s3_err( 404, 'NoSuchUpload', 'Unknown upload.' );
				}
				preg_match_all( '#<PartNumber>(\d+)</PartNumber><ETag>(.*?)</ETag>#', $body, $parts, PREG_SET_ORDER );
				$out = fopen( $file . '.tmp', 'wb' );
				foreach ( $parts as $i => $p ) {
					$pf = $dir . '/' . (int) $p[1];
					if ( (int) $p[1] !== $i + 1 || ! is_file( $pf ) || '"' . md5_file( $pf ) . '"' !== html_entity_decode( $p[2], ENT_XML1 ) ) {
						fclose( $out );
						unlink( $file . '.tmp' );
						s3_out( 200, '<?xml version="1.0" encoding="UTF-8"?><Error><Code>InvalidPart</Code><Message>Part ' . $p[1] . ' is missing or its ETag does not match.</Message></Error>' );
					}
					if ( $i + 1 < count( $parts ) && filesize( $pf ) < 5242880 ) {
						fclose( $out );
						unlink( $file . '.tmp' );
						s3_err( 400, 'EntityTooSmall', 'Every part but the last must be at least 5 MiB.' );
					}
					$in = fopen( $pf, 'rb' );
					stream_copy_to_stream( $in, $out );
					fclose( $in );
				}
				fclose( $out );
				$info = json_decode( (string) file_get_contents( $dir . '/info.json' ), true );
				rename( $file . '.tmp', $file );
				file_put_contents( $meta, json_encode( array( 'lock' => $info['lock'] ) ) );
				array_map( 'unlink', glob( $dir . '/*' ) );
				rmdir( $dir );
				s3_out( 200, '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUploadResult><Key>' . htmlspecialchars( $key, ENT_XML1 ) . '</Key><ETag>"x"</ETag></CompleteMultipartUploadResult>' );
			}
			s3_err( 400, 'InvalidRequest', 'Unsupported POST.' );
			break;

		case 'PUT':
			if ( isset( $headers['content-md5'] ) && base64_encode( md5( $body, true ) ) !== $headers['content-md5'] ) {
				s3_err( 400, 'BadDigest', 'Content-MD5 mismatch.' );
			}
			if ( isset( $query['uploadId'] ) ) {
				$fail = getenv( 'WPNGM_S3_FAIL' );
				if ( $fail && is_file( $fail ) && (int) file_get_contents( $fail ) > 0 ) {
					file_put_contents( $fail, (string) ( (int) file_get_contents( $fail ) - 1 ) );
					s3_err( 500, 'InternalError', 'Injected failure.' );
				}
				$dir = $data . '/uploads/' . basename( $query['uploadId'] );
				if ( ! is_dir( $dir ) ) {
					s3_err( 404, 'NoSuchUpload', 'Unknown upload.' );
				}
				$info = json_decode( (string) file_get_contents( $dir . '/info.json' ), true );
				if ( $info['lock'] && ! isset( $headers['content-md5'] ) ) {
					s3_err( 400, 'InvalidRequest', 'Content-MD5 is required for Object Lock uploads.' );
				}
				file_put_contents( $dir . '/' . (int) $query['partNumber'], $body );
				s3_out( 200, '', array( 'ETag' => '"' . md5( $body ) . '"' ) );
			}
			$l = $lock();
			if ( $l && ! isset( $headers['content-md5'] ) ) {
				s3_err( 400, 'InvalidRequest', 'Content-MD5 is required for Object Lock uploads.' );
			}
			file_put_contents( $file, $body );
			file_put_contents( $meta, json_encode( array( 'lock' => $l ) ) );
			s3_out( 200, '', array( 'ETag' => '"' . md5( $body ) . '"' ) );
			break;

		case 'HEAD':
		case 'GET':
			if ( ! is_file( $file ) ) {
				'HEAD' === $method ? s3_out( 404 ) : s3_err( 404, 'NoSuchKey', 'The specified key does not exist.' );
			}
			$size = filesize( $file );
			if ( 'HEAD' === $method ) {
				s3_out( 200, '', array( 'Content-Length' => (string) $size ) );
			}
			if ( isset( $headers['range'] ) && preg_match( '/^bytes=(\d+)-(\d+)$/', $headers['range'], $r ) ) {
				$start = (int) $r[1];
				$end   = min( (int) $r[2], $size - 1 );
				if ( $start >= $size ) {
					s3_err( 416, 'InvalidRange', 'The requested range is not satisfiable.' );
				}
				$fh = fopen( $file, 'rb' );
				fseek( $fh, $start );
				http_response_code( 206 );
				header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
				header( 'Content-Type: application/octet-stream' );
				echo fread( $fh, $end - $start + 1 );
				fclose( $fh );
				exit;
			}
			header( 'Content-Type: application/octet-stream' );
			readfile( $file );
			exit;

		case 'DELETE':
			if ( isset( $query['uploadId'] ) ) {
				$dir = $data . '/uploads/' . basename( $query['uploadId'] );
				if ( is_dir( $dir ) ) {
					array_map( 'unlink', glob( $dir . '/*' ) );
					rmdir( $dir );
				}
				s3_out( 204 );
			}
			if ( is_file( $meta ) ) {
				$m = json_decode( (string) file_get_contents( $meta ), true );
				if ( ! empty( $m['lock'] ) && $m['lock']['until'] > time() ) {
					s3_err( 403, 'AccessDenied', 'Access Denied because object protected by object lock.' );
				}
			}
			@unlink( $file );
			@unlink( $meta );
			s3_out( 204 );
	}
	s3_err( 405, 'MethodNotAllowed', 'Unsupported method.' );
}
