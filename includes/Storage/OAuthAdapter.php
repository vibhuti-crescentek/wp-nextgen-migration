<?php
/**
 * Base for OAuth-backed adapters: refreshes the access token when needed
 * and hands updated tokens to $persist (the vault) so a refresh survives.
 *
 * Secrets: client_secret, refresh_token, access_token, expires_at.
 * Config: client_id, root.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

abstract class OAuthAdapter extends AbstractAdapter {

	/** @var callable|null fn(array $secrets): void */
	public $persist = null;

	abstract protected function provider(): string;

	protected function token(): string {
		if ( empty( $this->secrets['refresh_token'] ) && empty( $this->secrets['access_token'] ) ) {
			throw new RemoteException( 'Not connected yet: use "Connect" to authorize access.' );
		}
		if ( ! empty( $this->secrets['access_token'] ) && (int) ( $this->secrets['expires_at'] ?? 0 ) > time() ) {
			return (string) $this->secrets['access_token'];
		}
		$t = OAuth::token(
			$this->provider(),
			(string) ( $this->config['client_id'] ?? '' ),
			(string) ( $this->secrets['client_secret'] ?? '' ),
			array( 'grant_type' => 'refresh_token', 'refresh_token' => (string) $this->secrets['refresh_token'] )
		);
		$this->secrets['access_token'] = $t['access_token'];
		$this->secrets['expires_at']   = (string) $t['expires_at'];
		if ( $t['refresh_token'] ) {
			$this->secrets['refresh_token'] = $t['refresh_token']; // Rotated by some providers.
		}
		if ( $this->persist ) {
			( $this->persist )( $this->secrets );
		}
		return $t['access_token'];
	}

	/** @param array<string, string> $headers @param array<string, mixed> $opt */
	protected function api( string $method, string $url, array $headers = array(), array $opt = array() ): array {
		$res = Http::request( $method, $url, array( 'Authorization' => 'Bearer ' . $this->token() ) + $headers, $opt );
		if ( 401 === $res['status'] && empty( $opt['_retried'] ) ) {
			$this->secrets['expires_at'] = '0'; // Revoked/expired early: refresh once.
			return $this->api( $method, $url, $headers, $opt + array( '_retried' => true ) );
		}
		return $res;
	}

	/** @return array<string, mixed> */
	protected static function json( array $res, string $what ): array {
		$j = json_decode( $res['body'], true );
		if ( $res['status'] >= 300 || ! is_array( $j ) ) {
			throw RemoteException::from_http( $what, $res );
		}
		return $j;
	}

	public function download_start( string $remote, string $local ): array {
		$size = $this->size( $remote );
		if ( null === $size ) {
			throw new RemoteException( 'The file is missing at the destination.' );
		}
		file_put_contents( $local, '' ); // phpcs:ignore
		return array( 'remote' => $remote, 'local' => $local, 'size' => $size, 'offset' => 0, 'done' => 0 === $size );
	}

	/** Shared ranged download: subclasses provide the URL and headers. */
	protected function ranged( array $s, string $url, array $headers, string $method = 'GET', array $opt = array() ): array {
		$end = (int) min( $s['size'], $s['offset'] + $this->chunk() ) - 1;
		$fh  = fopen( $s['local'], 'c+b' ); // phpcs:ignore
		ftruncate( $fh, (int) $s['offset'] );
		fclose( $fh ); // phpcs:ignore
		$res = Http::request( $method, $url, $headers + array( 'Range' => 'bytes=' . $s['offset'] . '-' . $end ), $opt + array( 'sink' => $s['local'], 'sink_offset' => (int) $s['offset'] ) );
		if ( 206 !== $res['status'] && ! ( 200 === $res['status'] && 0 === $s['offset'] ) ) {
			throw RemoteException::from_http( 'Downloading', $res );
		}
		clearstatcache( true, $s['local'] );
		$s['offset'] = (int) filesize( $s['local'] );
		$s['done']   = $s['offset'] >= $s['size'];
		return $s;
	}
}
