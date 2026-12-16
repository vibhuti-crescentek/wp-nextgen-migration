<?php
/**
 * Minimal WebDAV server for tests (router for `php -S`), rooted at /dav.
 * Basic auth (dav / dav-pass). Supports PUT, GET (Range), MKCOL (409 when
 * the parent is missing, 405 when it exists), MOVE (Overwrite), PROPFIND
 * (Depth 0/1) and DELETE (recursive).
 *
 * Env: WPNGM_DAV_DATA (storage dir).
 */

declare(strict_types=1);

$data = getenv( 'WPNGM_DAV_DATA' ) ?: sys_get_temp_dir() . '/wpngm-dav';
@mkdir( $data, 0777, true );

function dav_out( int $status, string $body = '', array $headers = array() ): void {
	http_response_code( $status );
	foreach ( $headers as $k => $v ) {
		header( $k . ': ' . $v );
	}
	echo $body;
	exit;
}

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ( 'Basic ' . base64_encode( 'dav:dav-pass' ) !== $auth ) {
	dav_out( 401, 'Unauthorized', array( 'WWW-Authenticate' => 'Basic realm="dav"' ) );
}

$uri  = (string) parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$path = rawurldecode( $uri );
if ( ! str_starts_with( $path . '/', '/dav/' ) || str_contains( $path, '..' ) ) {
	dav_out( 404 );
}
$rel  = trim( substr( $path, 4 ), '/' );
$file = $data . ( '' === $rel ? '' : '/' . $rel );

function dav_entry( string $href, string $file ): string {
	$dir = is_dir( $file );
	return '<d:response><d:href>' . htmlspecialchars( $href, ENT_XML1 ) . '</d:href><d:propstat><d:prop>'
		. ( $dir ? '<d:resourcetype><d:collection/></d:resourcetype>' : '<d:resourcetype/><d:getcontentlength>' . filesize( $file ) . '</d:getcontentlength>' )
		. '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
}

function dav_rm( string $p ): void {
	if ( is_dir( $p ) ) {
		foreach ( array_diff( scandir( $p ), array( '.', '..' ) ) as $f ) {
			dav_rm( $p . '/' . $f );
		}
		rmdir( $p );
	} elseif ( is_file( $p ) ) {
		unlink( $p );
	}
}

$enc = static fn( string $r ): string => '/dav/' . implode( '/', array_map( 'rawurlencode', explode( '/', $r ) ) );

switch ( $_SERVER['REQUEST_METHOD'] ) {
	case 'MKCOL':
		if ( file_exists( $file ) ) {
			dav_out( 405 );
		}
		if ( ! is_dir( dirname( $file ) ) ) {
			dav_out( 409 );
		}
		mkdir( $file );
		dav_out( 201 );
		break;
	case 'PUT':
		if ( ! is_dir( dirname( $file ) ) ) {
			dav_out( 409 );
		}
		$existed = is_file( $file );
		$in      = fopen( 'php://input', 'rb' );
		$out     = fopen( $file, 'wb' );
		stream_copy_to_stream( $in, $out );
		fclose( $out );
		dav_out( $existed ? 204 : 201 );
		break;
	case 'MOVE':
		$dest = rawurldecode( (string) parse_url( (string) ( $_SERVER['HTTP_DESTINATION'] ?? '' ), PHP_URL_PATH ) );
		if ( ! str_starts_with( $dest, '/dav/' ) || str_contains( $dest, '..' ) || ! file_exists( $file ) ) {
			dav_out( 400 );
		}
		$target = $data . '/' . trim( substr( $dest, 4 ), '/' );
		$exists = file_exists( $target );
		if ( $exists && 'F' === ( $_SERVER['HTTP_OVERWRITE'] ?? 'T' ) ) {
			dav_out( 412 );
		}
		dav_rm( $target );
		rename( $file, $target );
		dav_out( $exists ? 204 : 201 );
		break;
	case 'GET':
		if ( ! is_file( $file ) ) {
			dav_out( 404 );
		}
		$size = filesize( $file );
		if ( preg_match( '/^bytes=(\d+)-(\d+)$/', (string) ( $_SERVER['HTTP_RANGE'] ?? '' ), $r ) ) {
			$start = (int) $r[1];
			$end   = min( (int) $r[2], $size - 1 );
			$fh    = fopen( $file, 'rb' );
			fseek( $fh, $start );
			dav_out( 206, (string) fread( $fh, $end - $start + 1 ), array( 'Content-Range' => "bytes $start-$end/$size" ) );
		}
		readfile( $file );
		exit;
	case 'PROPFIND':
		if ( ! file_exists( $file ) ) {
			dav_out( 404 );
		}
		$xml = '<?xml version="1.0" encoding="utf-8"?><d:multistatus xmlns:d="DAV:">' . dav_entry( $enc( $rel ) . ( is_dir( $file ) ? '/' : '' ), $file );
		if ( '1' === ( $_SERVER['HTTP_DEPTH'] ?? '1' ) && is_dir( $file ) ) {
			foreach ( array_diff( scandir( $file ), array( '.', '..' ) ) as $f ) {
				$r    = ltrim( $rel . '/' . $f, '/' );
				$xml .= dav_entry( $enc( $r ) . ( is_dir( $file . '/' . $f ) ? '/' : '' ), $file . '/' . $f );
			}
		}
		dav_out( 207, $xml . '</d:multistatus>', array( 'Content-Type' => 'application/xml; charset=utf-8' ) );
		break;
	case 'DELETE':
		if ( ! file_exists( $file ) ) {
			dav_out( 404 );
		}
		dav_rm( $file );
		dav_out( 204 );
}
dav_out( 405 );
