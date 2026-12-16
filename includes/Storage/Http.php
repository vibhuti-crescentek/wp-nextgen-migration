<?php
/**
 * Minimal HTTP client on PHP's curl for storage transfers.
 *
 * WordPress's HTTP API keeps whole bodies in memory; backups can be many GB,
 * so uploads stream a byte range of a file and downloads stream straight to
 * disk. TLS certificates are always verified (WordPress's CA bundle).
 *
 * Tests replace the transport with Http::$transport.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class Http {

	/** @var callable|null fn(array $request): array{status: int, headers: array<string, string>, body: string} */
	public static $transport = null;

	/**
	 * @param array<string, string> $headers
	 * @param array{file?: string, offset?: int, length?: int, body?: string, sink?: string, sink_offset?: int, timeout?: int} $opt
	 *        file/offset/length: upload that byte range of a file as the body;
	 *        body: string body; sink: write the response body to this file (at sink_offset).
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	public static function request( string $method, string $url, array $headers = array(), array $opt = array() ): array {
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			throw new RemoteException( 'Only http(s) URLs are allowed.' );
		}
		$req = array( 'method' => $method, 'url' => $url, 'headers' => $headers ) + $opt;
		if ( self::$transport ) {
			$res = ( self::$transport )( $req );
			if ( isset( $opt['sink'], $res['body'] ) && $res['status'] < 300 ) {
				$fh = fopen( $opt['sink'], 'c+b' ); // phpcs:ignore
				fseek( $fh, (int) ( $opt['sink_offset'] ?? 0 ) );
				fwrite( $fh, $res['body'] ); // phpcs:ignore
				fclose( $fh ); // phpcs:ignore
				$res['body'] = '';
			}
			return $res + array( 'headers' => array(), 'body' => '' );
		}
		if ( ! function_exists( 'curl_init' ) ) {
			throw new RemoteException( 'The PHP curl extension is required for remote storage.' );
		}

		$ch       = curl_init( $url );
		$resp_h   = array();
		$in       = null;
		$out      = null;
		$curl_hdr = array();
		foreach ( $headers as $k => $v ) {
			$curl_hdr[] = $k . ': ' . $v;
		}
		$curl_hdr[] = 'Expect:'; // No 100-continue round trip.
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_TIMEOUT        => (int) ( $opt['timeout'] ?? 300 ),
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
				CURLOPT_USERAGENT      => 'WP-Migrate-AI/' . ( defined( 'WPNGM_VERSION' ) ? WPNGM_VERSION : 'dev' ),
				CURLOPT_HEADERFUNCTION => static function ( $c, $line ) use ( &$resp_h ) {
					$p = strpos( $line, ':' );
					if ( false !== $p ) {
						$resp_h[ strtolower( trim( substr( $line, 0, $p ) ) ) ] = trim( substr( $line, $p + 1 ) );
					}
					return strlen( $line );
				},
			)
		);
		if ( defined( 'ABSPATH' ) && defined( 'WPINC' ) && is_file( ABSPATH . WPINC . '/certificates/ca-bundle.crt' ) ) {
			curl_setopt( $ch, CURLOPT_CAINFO, ABSPATH . WPINC . '/certificates/ca-bundle.crt' );
		}
		if ( 'HEAD' === $method ) {
			curl_setopt( $ch, CURLOPT_NOBODY, true );
		}
		if ( isset( $opt['file'] ) ) {
			$in = fopen( $opt['file'], 'rb' ); // phpcs:ignore
			if ( ! $in || 0 !== fseek( $in, (int) ( $opt['offset'] ?? 0 ) ) ) {
				throw new RemoteException( 'Unable to read the file to upload.' );
			}
			$length = (int) ( $opt['length'] ?? 0 );
			$left   = $length;
			curl_setopt( $ch, CURLOPT_UPLOAD, true );
			curl_setopt( $ch, CURLOPT_INFILESIZE, $length );
			curl_setopt(
				$ch,
				CURLOPT_READFUNCTION,
				static function ( $c, $fh, $size ) use ( $in, &$left ) {
					if ( $left <= 0 ) {
						return '';
					}
					$data  = (string) fread( $in, (int) min( $size, $left ) ); // phpcs:ignore
					$left -= strlen( $data );
					return $data;
				}
			);
		} elseif ( isset( $opt['body'] ) ) {
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $opt['body'] );
		}
		if ( isset( $opt['sink'] ) ) {
			$out = fopen( $opt['sink'], 'c+b' ); // phpcs:ignore
			if ( ! $out || 0 !== fseek( $out, (int) ( $opt['sink_offset'] ?? 0 ) ) ) {
				throw new RemoteException( 'Unable to write the downloaded file.' );
			}
			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, false );
			curl_setopt(
				$ch,
				CURLOPT_WRITEFUNCTION,
				static function ( $c, $data ) use ( $out, $ch ) {
					// Error bodies (XML/JSON) must not end up in the file.
					if ( (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ) >= 300 ) {
						return strlen( $data );
					}
					return (int) fwrite( $out, $data ); // phpcs:ignore
				}
			);
			curl_setopt_array( $ch, array( CURLOPT_HTTPHEADER => $curl_hdr ) );
		} else {
			curl_setopt( $ch, CURLOPT_HTTPHEADER, $curl_hdr );
		}
		$body   = curl_exec( $ch );
		$errno  = curl_errno( $ch );
		$error  = curl_error( $ch );
		$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		curl_close( $ch );
		if ( $in ) {
			fclose( $in ); // phpcs:ignore
		}
		if ( $out ) {
			fflush( $out );
			fclose( $out ); // phpcs:ignore
		}
		if ( $errno ) {
			throw new RemoteException( 'Network error: ' . $error, 0, true );
		}
		return array(
			'status'  => $status,
			'headers' => $resp_h,
			'body'    => is_string( $body ) ? $body : '',
		);
	}
}
