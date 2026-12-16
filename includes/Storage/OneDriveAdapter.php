<?php
/**
 * OneDrive destination (Microsoft Graph, app folder only). Uploads use
 * upload sessions (pre-authenticated URL; the service reports the next
 * expected range), downloads use the item's pre-authenticated download URL.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class OneDriveAdapter extends OAuthAdapter {

	private const BASE = 'https://graph.microsoft.com/v1.0/me/drive/';

	protected function provider(): string {
		return 'onedrive';
	}

	protected function chunk(): int {
		return 327680 * 32; // 10 MiB: Graph requires multiples of 320 KiB.
	}

	private function item( string $path, string $suffix = '' ): string {
		return self::BASE . 'special/approot:/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) ) . ':' . $suffix;
	}

	public function upload_start( string $local, string $remote ): array {
		$s   = self::local_state( $local, $remote );
		$res = $this->api( 'POST', $this->item( $this->full( $remote ), '/createUploadSession' ), array( 'Content-Type' => 'application/json' ), array( 'body' => (string) json_encode( array( 'item' => array( '@microsoft.graph.conflictBehavior' => 'replace' ) ) ) ) );
		$s['session'] = (string) ( self::json( $res, 'Starting the upload' )['uploadUrl'] ?? '' );
		if ( ! preg_match( '#^https://#', $s['session'] ) ) {
			throw new RemoteException( 'OneDrive did not return an upload URL.' );
		}
		return $s;
	}

	public function upload_step( array $s ): array {
		$len = (int) min( $this->chunk(), $s['size'] - $s['offset'] );
		// The session URL is pre-authenticated: no Authorization header.
		$res = Http::request( 'PUT', (string) $s['session'], array( 'Content-Length' => (string) $len, 'Content-Range' => sprintf( 'bytes %d-%d/%d', $s['offset'], $s['offset'] + $len - 1, $s['size'] ) ), array( 'file' => $s['local'], 'offset' => (int) $s['offset'], 'length' => $len ) );
		if ( in_array( $res['status'], array( 200, 201 ), true ) ) {
			$s['offset'] = $s['size'];
			$s['done']   = true;
		} elseif ( 202 === $res['status'] ) {
			$j           = json_decode( $res['body'], true );
			$s['offset'] = isset( $j['nextExpectedRanges'][0] ) ? (int) strtok( (string) $j['nextExpectedRanges'][0], '-' ) : $s['offset'] + $len;
		} else {
			throw RemoteException::from_http( 'Uploading', $res );
		}
		return $s;
	}

	public function upload_abort( array $s ): void {
		if ( ! empty( $s['session'] ) ) {
			try {
				Http::request( 'DELETE', (string) $s['session'] );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
	}

	public function download_step( array $s ): array {
		$j = self::json( $this->api( 'GET', $this->item( $this->full( $s['remote'] ) ) ), 'Reading file details' );
		$u = (string) ( $j['@microsoft.graph.downloadUrl'] ?? '' );
		if ( ! preg_match( '#^https://#', $u ) ) {
			throw new RemoteException( 'OneDrive did not return a download URL.' );
		}
		return $this->ranged( $s, $u, array() );
	}

	public function list( string $prefix ): array {
		$root  = trim( (string) ( $this->config['root'] ?? 'wpngm-backups' ), '/' );
		$queue = array( '' === $prefix ? $root : $this->full( $prefix ) );
		$out   = array();
		for ( $i = 0; $queue && $i < 10000; $i++ ) {
			$dir = array_shift( $queue );
			$url = $this->item( $dir, '/children?$top=1000&$select=name,size,folder' );
			for ( $p = 0; $url && $p < 1000; $p++ ) {
				$res = $this->api( 'GET', $url );
				if ( 404 === $res['status'] ) {
					break;
				}
				$j = self::json( $res, 'Listing' );
				foreach ( (array) $j['value'] as $e ) {
					if ( isset( $e['folder'] ) ) {
						$queue[] = $dir . '/' . $e['name'];
					} else {
						$out[] = array( 'path' => substr( $dir . '/' . $e['name'], strlen( $root ) + 1 ), 'size' => (int) ( $e['size'] ?? 0 ) );
					}
				}
				$url = (string) ( $j['@odata.nextLink'] ?? '' );
			}
		}
		return $out;
	}

	public function delete( string $remote ): void {
		$res = $this->api( 'DELETE', $this->item( $this->full( $remote ) ) );
		if ( 204 !== $res['status'] && 404 !== $res['status'] ) {
			throw RemoteException::from_http( 'Deleting', $res );
		}
	}

	public function size( string $remote ): ?int {
		$res = $this->api( 'GET', $this->item( $this->full( $remote ) ) );
		if ( 404 === $res['status'] ) {
			return null;
		}
		return (int) ( self::json( $res, 'Reading file details' )['size'] ?? 0 );
	}

	public function usage(): ?array {
		$j = self::json( $this->api( 'GET', 'https://graph.microsoft.com/v1.0/me/drive?$select=quota' ), 'Reading storage usage' );
		return array( 'used' => (int) ( $j['quota']['used'] ?? 0 ), 'total' => isset( $j['quota']['total'] ) ? (int) $j['quota']['total'] : null );
	}

	public function capabilities(): array {
		return array( 'resume' => true, 'immutable' => false, 'usage' => true );
	}
}
