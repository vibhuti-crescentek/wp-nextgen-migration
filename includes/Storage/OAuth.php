<?php
/**
 * OAuth 2.0 (authorization code + PKCE) for Google Drive, Dropbox and
 * OneDrive, using the site owner's own app registration ("bring your own
 * app": a client secret shipped inside a public plugin cannot stay secret).
 *
 * Least privilege: Google uses the drive.file scope (only files this plugin
 * created), OneDrive its app folder. Tokens live only in the encrypted vault.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

final class OAuth {

	public const PROVIDERS = array(
		'gdrive'   => array(
			'auth'  => 'https://accounts.google.com/o/oauth2/v2/auth',
			'token' => 'https://oauth2.googleapis.com/token',
			'scope' => 'https://www.googleapis.com/auth/drive.file',
			'extra' => array( 'access_type' => 'offline', 'prompt' => 'consent' ),
		),
		'dropbox'  => array(
			'auth'  => 'https://www.dropbox.com/oauth2/authorize',
			'token' => 'https://api.dropboxapi.com/oauth2/token',
			'scope' => 'files.content.write files.content.read files.metadata.read account_info.read',
			'extra' => array( 'token_access_type' => 'offline' ),
		),
		'onedrive' => array(
			'auth'  => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
			'token' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
			'scope' => 'Files.ReadWrite.AppFolder offline_access User.Read',
			'extra' => array(),
		),
	);

	/**
	 * Authorization URL and the values to remember for the callback.
	 *
	 * @return array{url: string, state: string, verifier: string}
	 */
	public static function authorize_url( string $provider, string $client_id, string $redirect ): array {
		$p        = self::PROVIDERS[ $provider ] ?? null;
		if ( ! $p ) {
			throw new RemoteException( 'Unknown provider.' );
		}
		$verifier  = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
		$state     = bin2hex( random_bytes( 16 ) );
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
		$query     = array(
			'response_type'         => 'code',
			'client_id'             => $client_id,
			'redirect_uri'          => $redirect,
			'scope'                 => $p['scope'],
			'state'                 => $state,
			'code_challenge'        => $challenge,
			'code_challenge_method' => 'S256',
		) + $p['extra'];
		return array( 'url' => $p['auth'] . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ), 'state' => $state, 'verifier' => $verifier );
	}

	/**
	 * Exchange a code (or a refresh token) for tokens.
	 *
	 * @param array<string, string> $params grant-specific parameters
	 * @return array{access_token: string, refresh_token: ?string, expires_at: int}
	 */
	public static function token( string $provider, string $client_id, string $client_secret, array $params ): array {
		$p   = self::PROVIDERS[ $provider ];
		$res = Http::request(
			'POST',
			$p['token'],
			array( 'Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json' ),
			array( 'body' => http_build_query( $params + array( 'client_id' => $client_id, 'client_secret' => $client_secret ), '', '&' ) )
		);
		$j = json_decode( $res['body'], true );
		if ( 200 !== $res['status'] || ! is_array( $j ) || empty( $j['access_token'] ) ) {
			throw RemoteException::from_http( 'Authorizing with the storage provider', $res );
		}
		return array(
			'access_token'  => (string) $j['access_token'],
			'refresh_token' => isset( $j['refresh_token'] ) ? (string) $j['refresh_token'] : null,
			'expires_at'    => time() + (int) ( $j['expires_in'] ?? 3600 ) - 60,
		);
	}
}
