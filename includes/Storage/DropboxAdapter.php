<?php
/**
 * Dropbox destination: upload sessions (resumable; Dropbox reports the
 * correct offset after an interruption), ranged downloads, recursive listing.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class DropboxAdapter extends OAuthAdapter {

	private const API     = 'https://api.dropboxapi.com/2/';
	private const CONTENT = 'https://content.dropboxapi.com/2/';

	protected function provider(): string {
		return 'dropbox';
	}

	/** Dropbox-API-Arg must be ASCII JSON. */
	private static function arg( array $a ): string {
		return str_replace( "\x7f", '\u007f', (string) json_encode( $a, JSON_UNESCAPED_SLASHES ) );
	}

	private function p( string $remote ): string {
		return '/' . $this->full( $remote );
	}

	public function upload_start( string $local, string $remote ): array {
		return self::local_state( $local, $remote, array( 'session' => null ) );
	}

	public function upload_step( array $s ): array {
		$len  = (int) min( $this->chunk(), $s['size'] - $s['offset'] );
		$last = $s['offset'] + $len >= $s['size'];
		$body = array( 'file' => $s['local'], 'offset' => (int) $s['offset'], 'length' => $len );
		$oct  = array( 'Content-Type' => 'application/octet-stream' );
		$commit = array( 'path' => $this->p( $s['remote'] ), 'mode' => 'overwrite', 'autorename' => false, 'mute' => true );

		if ( null === $s['session'] && $last ) {
			$res = $this->api( 'POST', self::CONTENT . 'files/upload', $oct + array( 'Dropbox-API-Arg' => self::arg( $commit ) ), $body );
			self::json( $res, 'Uploading' );
		} elseif ( null === $s['session'] ) {
			$res          = $this->api( 'POST', self::CONTENT . 'files/upload_session/start', $oct + array( 'Dropbox-API-Arg' => self::arg( array( 'close' => false ) ) ), $body );
			$s['session'] = (string) self::json( $res, 'Starting the upload' )['session_id'];
		} else {
			$cursor = array( 'session_id' => $s['session'], 'offset' => (int) $s['offset'] );
			$res    = $last
				? $this->api( 'POST', self::CONTENT . 'files/upload_session/finish', $oct + array( 'Dropbox-API-Arg' => self::arg( array( 'cursor' => $cursor, 'commit' => $commit ) ) ), $body )
				: $this->api( 'POST', self::CONTENT . 'files/upload_session/append_v2', $oct + array( 'Dropbox-API-Arg' => self::arg( array( 'cursor' => $cursor, 'close' => false ) ) ), $body );
			if ( 409 === $res['status'] ) {
				$e = json_decode( $res['body'], true );
				if ( isset( $e['error']['correct_offset'] ) ) {
					$s['offset'] = (int) $e['error']['correct_offset']; // Resume where Dropbox actually is.
					return $s;
				}
			}
			if ( $res['status'] >= 300 ) {
				throw RemoteException::from_http( 'Uploading', $res );
			}
		}
		$s['offset'] += $len;
		$s['done']    = $last;
		return $s;
	}

	public function download_step( array $s ): array {
		return $this->ranged( $s, self::CONTENT . 'files/download', array( 'Authorization' => 'Bearer ' . $this->token(), 'Dropbox-API-Arg' => self::arg( array( 'path' => $this->p( $s['remote'] ) ) ) ), 'POST' );
	}

	public function list( string $prefix ): array {
		$root = '/' . trim( (string) ( $this->config['root'] ?? 'wpngm-backups' ), '/' );
		$res  = $this->api( 'POST', self::API . 'files/list_folder', array( 'Content-Type' => 'application/json' ), array( 'body' => (string) json_encode( array( 'path' => '' === $prefix ? $root : $this->p( $prefix ), 'recursive' => true ) ) ) );
		if ( 409 === $res['status'] ) {
			return array();
		}
		$out = array();
		for ( $i = 0; $i < 1000; $i++ ) {
			$j = self::json( $res, 'Listing' );
			foreach ( (array) $j['entries'] as $e ) {
				if ( 'file' === ( $e['.tag'] ?? '' ) ) {
					$out[] = array( 'path' => ltrim( substr( (string) $e['path_display'], strlen( $root ) ), '/' ), 'size' => (int) $e['size'] );
				}
			}
			if ( empty( $j['has_more'] ) ) {
				break;
			}
			$res = $this->api( 'POST', self::API . 'files/list_folder/continue', array( 'Content-Type' => 'application/json' ), array( 'body' => (string) json_encode( array( 'cursor' => $j['cursor'] ) ) ) );
		}
		return $out;
	}

	public function delete( string $remote ): void {
		$res = $this->api( 'POST', self::API . 'files/delete_v2', array( 'Content-Type' => 'application/json' ), array( 'body' => (string) json_encode( array( 'path' => $this->p( $remote ) ) ) ) );
		if ( $res['status'] >= 300 && ! str_contains( $res['body'], 'not_found' ) ) {
			throw RemoteException::from_http( 'Deleting', $res );
		}
	}

	public function size( string $remote ): ?int {
		$res = $this->api( 'POST', self::API . 'files/get_metadata', array( 'Content-Type' => 'application/json' ), array( 'body' => (string) json_encode( array( 'path' => $this->p( $remote ) ) ) ) );
		if ( 409 === $res['status'] && str_contains( $res['body'], 'not_found' ) ) {
			return null;
		}
		return (int) ( self::json( $res, 'Reading file details' )['size'] ?? 0 );
	}

	public function usage(): ?array {
		$j = self::json( $this->api( 'POST', self::API . 'users/get_space_usage' ), 'Reading storage usage' );
		return array( 'used' => (int) ( $j['used'] ?? 0 ), 'total' => isset( $j['allocation']['allocated'] ) ? (int) $j['allocation']['allocated'] : null );
	}

	public function capabilities(): array {
		return array( 'resume' => true, 'immutable' => false, 'usage' => true );
	}
}
