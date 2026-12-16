<?php
/**
 * Backup manifest: versioned, signed description of a backup.
 * See docs/ARCHIVE-FORMAT.md.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Security\ManifestSigner;

final class Manifest {

	public const FILE           = 'manifest.json';
	public const FORMAT         = 'wpmai-backup';
	public const FORMAT_VERSION = 1;
	public const COMPRESSION    = 'gzip-multimember';
	public const ENCRYPTION     = 'aes-256-gcm-stream-v1';

	/** Additional authenticated data binding an encrypted part to its backup and role. */
	public static function part_aad( string $uuid, string $name ): string {
		return 'wpmai-backup:' . $uuid . ':' . $name;
	}

	/** Site metadata recorded in every backup (no secrets). @return array<string, mixed> */
	public static function site_info(): array {
		global $wpdb, $wp_version;
		$theme = wp_get_theme();
		return array(
			'home'           => home_url(),
			'siteurl'        => site_url(),
			'wp_version'     => (string) $wp_version,
			'php_version'    => PHP_VERSION,
			'db_server'      => (string) $wpdb->get_var( 'SELECT VERSION()' ), // phpcs:ignore WordPress.DB
			'db_charset'     => (string) $wpdb->charset,
			'db_collate'     => (string) $wpdb->collate,
			'table_prefix'   => (string) $wpdb->prefix,
			'base_prefix'    => (string) $wpdb->base_prefix,
			'multisite'      => is_multisite(),
			'abspath'        => str_replace( '\\', '/', ABSPATH ),
			'content_dir'    => str_replace( '\\', '/', WP_CONTENT_DIR ),
			'uploads_dir'    => str_replace( '\\', '/', wp_get_upload_dir()['basedir'] ),
			'active_plugins' => array_values( (array) get_option( 'active_plugins', array() ) ),
			'network_plugins'=> is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array(),
			'stylesheet'     => $theme->get_stylesheet(),
			'template'       => $theme->get_template(),
			'locale'         => get_locale(),
		);
	}

	/**
	 * Write manifest.json atomically and return its SHA-256.
	 *
	 * @param array<string, mixed> $manifest
	 */
	public static function write( string $dir, array $manifest, ManifestSigner $signer, ?array $kdf = null ): string {
		$doc = array(
			'format'         => self::FORMAT,
			'format_version' => self::FORMAT_VERSION,
			'manifest'       => $manifest,
			'signature'      => $signer->sign( $manifest ),
		);
		if ( $kdf ) {
			// Passphrase key-derivation parameters (needed before the key exists).
			$doc['kdf'] = $kdf;
		}
		$json = json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		if ( false === $json ) {
			throw new \RuntimeException( 'Unable to encode the backup manifest.' );
		}
		$tmp = $dir . '/' . self::FILE . '.tmp';
		if ( false === file_put_contents( $tmp, $json ) || ! rename( $tmp, $dir . '/' . self::FILE ) ) { // phpcs:ignore
			throw new \RuntimeException( 'Unable to write the backup manifest.' );
		}
		return hash( 'sha256', $json );
	}

	/**
	 * Read the unauthenticated envelope of a manifest (format and kdf only).
	 * Nothing from it may be trusted until read() succeeds.
	 *
	 * @return array{format_version: int, kdf: array<string, mixed>|null, uuid: string}
	 * @throws VerificationException
	 */
	public static function peek( string $dir ): array {
		$path = $dir . '/' . self::FILE;
		if ( ! is_file( $path ) || filesize( $path ) > 64 * 1048576 ) {
			throw new VerificationException( 'The backup manifest is missing or too large.' );
		}
		$doc = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore
		if ( ! is_array( $doc ) || self::FORMAT !== ( $doc['format'] ?? null ) || ! is_array( $doc['manifest'] ?? null ) ) {
			throw new VerificationException( 'This is not a WP NextGEN Migration backup.' );
		}
		$uuid = (string) ( $doc['manifest']['uuid'] ?? '' );
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid ) ) {
			throw new VerificationException( 'The backup manifest has an invalid id.' );
		}
		return array(
			'format_version' => (int) ( $doc['format_version'] ?? 0 ),
			'kdf'            => is_array( $doc['kdf'] ?? null ) ? $doc['kdf'] : null,
			'uuid'           => $uuid,
		);
	}

	/**
	 * Read and authenticate a manifest.
	 *
	 * @return array<string, mixed> The manifest body.
	 * @throws VerificationException
	 */
	public static function read( string $dir, ManifestSigner $signer ): array {
		$path = $dir . '/' . self::FILE;
		if ( ! is_file( $path ) || filesize( $path ) > 64 * 1048576 ) {
			throw new VerificationException( 'The backup manifest is missing or too large.' );
		}
		$doc = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore
		if ( ! is_array( $doc ) || self::FORMAT !== ( $doc['format'] ?? null ) || ! isset( $doc['manifest'], $doc['signature'] ) || ! is_array( $doc['manifest'] ) ) {
			throw new VerificationException( 'The backup manifest is not a valid WP NextGEN Migration manifest.' );
		}
		if ( (int) ( $doc['format_version'] ?? 0 ) > self::FORMAT_VERSION ) {
			throw new VerificationException( 'This backup was created by a newer version of WP NextGEN Migration. Update the plugin to use it.' );
		}
		try {
			$ok = $signer->verify( $doc['manifest'], (array) $doc['signature'] );
		} catch ( \Throwable $e ) {
			throw new VerificationException( 'The manifest signature cannot be checked: ' . $e->getMessage() );
		}
		if ( ! $ok ) {
			throw new VerificationException( 'The manifest signature is invalid: the backup description was modified.' );
		}
		return $doc['manifest'];
	}
}
