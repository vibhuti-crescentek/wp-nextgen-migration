<?php
/**
 * Google Drive destination (drive.file scope: the plugin only ever sees the
 * files it created). Folders are resolved by name under the root folder;
 * uploads use resumable sessions (the server reports the committed range),
 * downloads are ranged.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class GoogleDriveAdapter extends OAuthAdapter {

	private const API    = 'https://www.googleapis.com/drive/v3/';
	private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
	private const FOLDER = 'application/vnd.google-apps.folder';

	/** @var array<string, string> path => id */
	private array $ids = array();

	protected function provider(): string {
		return 'gdrive';
	}

	protected function chunk(): int {
		return 8388608; // Must be a multiple of 256 KiB.
	}

	private static function q( string $s ): string {
		return str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $s );
	}

	/** @return array<string, mixed>|null */
	private function find( string $name, string $parent, ?bool $folder = null ): ?array {
		$q = sprintf( "name = '%s' and '%s' in parents and trashed = false", self::q( $name ), self::q( $parent ) );
		if ( null !== $folder ) {
			$q .= $folder ? " and mimeType = '" . self::FOLDER . "'" : " and mimeType != '" . self::FOLDER . "'";
		}
		$j = self::json( $this->api( 'GET', self::API . 'files?' . http_build_query( array( 'q' => $q, 'fields' => 'files(id,name,size,mimeType)', 'spaces' => 'drive' ) ) ), 'Finding ' . $name );
		return $j['files'][0] ?? null;
	}

	/** Folder id for a path, creating folders when $create. */
	private function folder( string $path, bool $create ): ?string {
		$id  = 'root';
		$cur = '';
		foreach ( array_filter( explode( '/', $path ), static fn( string $p ): bool => '' !== $p ) as $seg ) {
			$cur .= '/' . $seg;
			if ( isset( $this->ids[ $cur ] ) ) {
				$id = $this->ids[ $cur ];
				continue;
			}
			$f = $this->find( $seg, $id, true );
			if ( ! $f ) {
				if ( ! $create ) {
					return null;
				}
				$f = self::json( $this->api( 'POST', self::API . 'files?fields=id', array( 'Content-Type' => 'application/json' ), array( 'body' => (string) json_encode( array( 'name' => $seg, 'mimeType' => self::FOLDER, 'parents' => array( $id ) ) ) ) ), 'Creating folder' );
			}
			$id                = (string) $f['id'];
			$this->ids[ $cur ] = $id;
		}
		return $id;
	}

	/** @return array<string, mixed>|null */
	private function file( string $remote ): ?array {
		$full   = $this->full( $remote );
		$parent = $this->folder( dirname( $full ), false );
		return $parent ? $this->find( basename( $full ), $parent, false ) : null;
	}

	public function upload_start( string $local, string $remote ): array {
		$full   = $this->full( $remote );
		$parent = (string) $this->folder( dirname( $full ), true );
		$old    = $this->find( basename( $full ), $parent, false );
		if ( $old ) {
			$this->api( 'DELETE', self::API . 'files/' . rawurlencode( (string) $old['id'] ) ); // Drive allows duplicate names: replace.
		}
		$s   = self::local_state( $local, $remote );
		$res = $this->api(
			'POST',
			self::UPLOAD . '?uploadType=resumable',
			array( 'Content-Type' => 'application/json; charset=UTF-8', 'X-Upload-Content-Type' => 'application/octet-stream', 'X-Upload-Content-Length' => (string) $s['size'] ),
			array( 'body' => (string) json_encode( array( 'name' => basename( $full ), 'parents' => array( $parent ) ) ) )
		);
		if ( 200 !== $res['status'] || empty( $res['headers']['location'] ) ) {
			throw RemoteException::from_http( 'Starting the upload', $res );
		}
		$s['session'] = $res['headers']['location'];
		return $s;
	}

	public function upload_step( array $s ): array {
		$len = (int) min( $this->chunk(), $s['size'] - $s['offset'] );
		$h   = array( 'Content-Length' => (string) $len );
		if ( $s['size'] > 0 ) {
			$h['Content-Range'] = sprintf( 'bytes %d-%d/%d', $s['offset'], $s['offset'] + $len - 1, $s['size'] );
		}
		$res = Http::request( 'PUT', (string) $s['session'], $h, array( 'file' => $s['local'], 'offset' => (int) $s['offset'], 'length' => $len ) );
		if ( in_array( $res['status'], array( 200, 201 ), true ) ) {
			$s['offset'] = $s['size'];
			$s['done']   = true;
		} elseif ( 308 === $res['status'] ) {
			// The server tells us what it committed ("bytes=0-N").
			$s['offset'] = preg_match( '/bytes=0-(\d+)/', (string) ( $res['headers']['range'] ?? '' ), $m ) ? (int) $m[1] + 1 : 0;
		} else {
			throw RemoteException::from_http( 'Uploading', $res );
		}
		return $s;
	}

	public function download_step( array $s ): array {
		$f = $this->file( $s['remote'] );
		if ( ! $f ) {
			throw new RemoteException( 'The file is missing at the destination.' );
		}
		return $this->ranged( $s, self::API . 'files/' . rawurlencode( (string) $f['id'] ) . '?alt=media', array( 'Authorization' => 'Bearer ' . $this->token() ) );
	}

	public function list( string $prefix ): array {
		$root  = trim( (string) ( $this->config['root'] ?? 'wpngm-backups' ), '/' );
		$start = '' === $prefix ? $root : $this->full( $prefix );
		$id    = $this->folder( $start, false );
		$out   = array();
		$queue = $id ? array( array( $id, $start ) ) : array();
		for ( $i = 0; $queue && $i < 10000; $i++ ) {
			list( $fid, $path ) = array_shift( $queue );
			$token              = null;
			do {
				$q = array( 'q' => sprintf( "'%s' in parents and trashed = false", self::q( $fid ) ), 'fields' => 'nextPageToken,files(id,name,size,mimeType)', 'pageSize' => '1000' );
				if ( $token ) {
					$q['pageToken'] = $token;
				}
				$j = self::json( $this->api( 'GET', self::API . 'files?' . http_build_query( $q ) ), 'Listing' );
				foreach ( (array) $j['files'] as $f ) {
					$p = $path . '/' . $f['name'];
					if ( self::FOLDER === $f['mimeType'] ) {
						$queue[] = array( (string) $f['id'], $p );
					} else {
						$out[] = array( 'path' => substr( $p, strlen( $root ) + 1 ), 'size' => (int) ( $f['size'] ?? 0 ) );
					}
				}
				$token = $j['nextPageToken'] ?? null;
			} while ( $token );
		}
		return $out;
	}

	public function delete( string $remote ): void {
		$f = $this->file( $remote );
		if ( $f ) {
			$res = $this->api( 'DELETE', self::API . 'files/' . rawurlencode( (string) $f['id'] ) );
			if ( 204 !== $res['status'] && 404 !== $res['status'] ) {
				throw RemoteException::from_http( 'Deleting', $res );
			}
		}
	}

	public function size( string $remote ): ?int {
		$f = $this->file( $remote );
		return $f ? (int) ( $f['size'] ?? 0 ) : null;
	}

	public function usage(): ?array {
		$j = self::json( $this->api( 'GET', self::API . 'about?fields=storageQuota' ), 'Reading storage usage' );
		return array( 'used' => (int) ( $j['storageQuota']['usage'] ?? 0 ), 'total' => isset( $j['storageQuota']['limit'] ) ? (int) $j['storageQuota']['limit'] : null );
	}

	public function capabilities(): array {
		return array( 'resume' => true, 'immutable' => false, 'usage' => true );
	}
}
