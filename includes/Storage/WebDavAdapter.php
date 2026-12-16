<?php
/**
 * WebDAV destination (Nextcloud, ownCloud, NAS devices, …).
 *
 * Standard WebDAV has no resumable upload, so a file is streamed in one
 * PUT to "<file>.part" and then MOVEd into place; an interrupted file is
 * restarted. Downloads are resumable with Range requests.
 * Credentials are never sent over plain HTTP (except to localhost).
 *
 * Config: url (collection URL), root. Secrets: user, password.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class WebDavAdapter extends AbstractAdapter {

	private function base(): string {
		$url = rtrim( (string) ( $this->config['url'] ?? '' ), '/' );
		if ( ! preg_match( '#^(https?)://([^/:]+)(:\d+)?(/.*)?$#i', $url, $m ) ) {
			throw new RemoteException( 'The WebDAV URL is not valid.' );
		}
		if ( 'http' === strtolower( $m[1] ) && ! in_array( strtolower( $m[2] ), array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) {
			throw new RemoteException( 'Use an https:// WebDAV URL: credentials must not travel unencrypted.' );
		}
		return $url;
	}

	private function url( string $path ): string {
		return $this->base() . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	/** @return array<string, string> */
	private function auth( array $extra = array() ): array {
		return array( 'Authorization' => 'Basic ' . base64_encode( ( $this->secrets['user'] ?? '' ) . ':' . ( $this->secrets['password'] ?? '' ) ) ) + $extra;
	}

	private function mkcols( string $dir ): void {
		$cur = '';
		foreach ( array_filter( explode( '/', $dir ), static fn( string $p ): bool => '' !== $p ) as $seg ) {
			$cur = ltrim( $cur . '/' . $seg, '/' );
			$res = Http::request( 'MKCOL', $this->url( $cur ), $this->auth() );
			if ( ! in_array( $res['status'], array( 201, 405 ), true ) ) { // 405 = already exists.
				throw RemoteException::from_http( 'Creating folder ' . $cur, $res );
			}
		}
	}

	public function upload_start( string $local, string $remote ): array {
		$this->mkcols( dirname( $this->full( $remote ) ) );
		return self::local_state( $local, $remote );
	}

	public function upload_step( array $s ): array {
		$target = $this->full( $s['remote'] );
		$res    = Http::request( 'PUT', $this->url( $target . '.part' ), $this->auth( array( 'Content-Type' => 'application/octet-stream' ) ), array( 'file' => $s['local'], 'offset' => 0, 'length' => (int) $s['size'], 'timeout' => 3600 ) );
		if ( ! in_array( $res['status'], array( 200, 201, 204 ), true ) ) {
			throw RemoteException::from_http( 'Uploading', $res );
		}
		$res = Http::request( 'MOVE', $this->url( $target . '.part' ), $this->auth( array( 'Destination' => $this->url( $target ), 'Overwrite' => 'T' ) ) );
		if ( ! in_array( $res['status'], array( 201, 204 ), true ) ) {
			throw RemoteException::from_http( 'Finalizing the upload', $res );
		}
		$s['offset'] = $s['size'];
		$s['done']   = true;
		return $s;
	}

	public function upload_abort( array $s ): void {
		try {
			Http::request( 'DELETE', $this->url( $this->full( (string) $s['remote'] ) . '.part' ), $this->auth() );
		} catch ( \Throwable $e ) {
			unset( $e );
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
		ftruncate( $fh, (int) $s['offset'] );
		fclose( $fh ); // phpcs:ignore
		$res = Http::request( 'GET', $this->url( $this->full( $s['remote'] ) ), $this->auth( array( 'Range' => 'bytes=' . $s['offset'] . '-' . $end ) ), array( 'sink' => $s['local'], 'sink_offset' => (int) $s['offset'] ) );
		if ( 206 !== $res['status'] && ! ( 200 === $res['status'] && 0 === $s['offset'] ) ) {
			throw RemoteException::from_http( 'Downloading', $res );
		}
		clearstatcache( true, $s['local'] );
		$s['offset'] = (int) filesize( $s['local'] );
		$s['done']   = $s['offset'] >= $s['size'];
		return $s;
	}

	/** @return list<array{href: string, size: int, dir: bool}> */
	private function propfind( string $path, string $depth ): array {
		$body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getcontentlength/><d:resourcetype/></d:prop></d:propfind>';
		$res  = Http::request( 'PROPFIND', $this->url( $path ), $this->auth( array( 'Depth' => $depth, 'Content-Type' => 'application/xml' ) ), array( 'body' => $body ) );
		if ( 404 === $res['status'] ) {
			return array();
		}
		if ( 207 !== $res['status'] ) {
			throw RemoteException::from_http( 'Listing', $res );
		}
		$out = array();
		preg_match_all( '#<(?:\w+:)?response\b.*?</(?:\w+:)?response>#s', $res['body'], $resp );
		foreach ( $resp[0] as $r ) {
			if ( ! preg_match( '#<(?:\w+:)?href>(.*?)</(?:\w+:)?href>#s', $r, $h ) ) {
				continue;
			}
			$out[] = array(
				'href' => rawurldecode( html_entity_decode( trim( $h[1] ), ENT_QUOTES | ENT_XML1 ) ),
				'size' => preg_match( '#<(?:\w+:)?getcontentlength>(\d+)<#', $r, $sz ) ? (int) $sz[1] : 0,
				'dir'  => (bool) preg_match( '#<(?:\w+:)?collection\s*/?>#', $r ),
			);
		}
		return $out;
	}

	public function list( string $prefix ): array {
		$root     = trim( (string) ( $this->config['root'] ?? 'wpngm-backups' ), '/' );
		$base_path = rtrim( (string) parse_url( $this->base(), PHP_URL_PATH ), '/' );
		$queue    = array( '' === $prefix ? $root : $this->full( $prefix ) );
		$out      = array();
		for ( $i = 0; $queue && $i < 10000; $i++ ) {
			$dir = array_shift( $queue );
			foreach ( $this->propfind( $dir, '1' ) as $e ) {
				$rel = ltrim( substr( (string) parse_url( $e['href'], PHP_URL_PATH ) ?: $e['href'], strlen( $base_path ) ), '/' );
				if ( rtrim( $rel, '/' ) === rtrim( $dir, '/' ) ) {
					continue; // The collection itself.
				}
				if ( $e['dir'] ) {
					$queue[] = rtrim( $rel, '/' );
				} elseif ( ! str_ends_with( $rel, '.part' ) ) {
					$out[] = array( 'path' => '' === $root ? $rel : substr( $rel, strlen( $root ) + 1 ), 'size' => $e['size'] );
				}
			}
		}
		usort( $out, static fn( $a, $b ) => strcmp( $a['path'], $b['path'] ) );
		return $out;
	}

	public function delete( string $remote ): void {
		$res = Http::request( 'DELETE', $this->url( $this->full( $remote ) ), $this->auth() );
		if ( ! in_array( $res['status'], array( 200, 204, 404 ), true ) ) {
			throw RemoteException::from_http( 'Deleting', $res );
		}
	}

	public function size( string $remote ): ?int {
		$r = $this->propfind( $this->full( $remote ), '0' );
		return $r && ! $r[0]['dir'] ? $r[0]['size'] : null;
	}

	public function capabilities(): array {
		return array( 'resume' => false, 'immutable' => false, 'usage' => false );
	}
}
