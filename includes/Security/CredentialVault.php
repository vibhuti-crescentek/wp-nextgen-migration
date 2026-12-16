<?php
/**
 * Encrypted credential storage (cloud keys, SFTP passwords, AI API keys).
 *
 * Each secret is encrypted with AES-256-GCM using the credential name as AAD,
 * so a ciphertext copied to another slot fails to decrypt. Ciphertexts live in
 * a non-autoloaded option; the key lives outside the database, so a database
 * dump alone does not reveal credentials.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Security;

final class CredentialVault {

	public const OPTION = 'wpngm_credentials';

	/** @var callable(): array<string, string> */
	private $load;

	/** @var callable(array<string, string>): void */
	private $save;

	/**
	 * @param callable(): array<string, string>      $load
	 * @param callable(array<string, string>): void  $save
	 */
	public function __construct( private Crypto $crypto, callable $load, callable $save ) {
		$this->load = $load;
		$this->save = $save;
	}

	public static function with_options( Crypto $crypto ): self {
		return new self(
			$crypto,
			static function (): array {
				$v = get_option( self::OPTION, array() );
				return is_array( $v ) ? $v : array();
			},
			static function ( array $data ): void {
				update_option( self::OPTION, $data, false );
			}
		);
	}

	public function put( string $name, string $secret ): void {
		$this->assert_name( $name );
		$data          = ( $this->load )();
		$data[ $name ] = $this->crypto->encrypt_string( $secret, 'vault:' . $name );
		( $this->save )( $data );
	}

	public function get( string $name ): ?string {
		$this->assert_name( $name );
		$data = ( $this->load )();
		if ( ! isset( $data[ $name ] ) ) {
			return null;
		}
		return $this->crypto->decrypt_string( $data[ $name ], 'vault:' . $name );
	}

	public function has( string $name ): bool {
		return isset( ( $this->load )()[ $name ] );
	}

	public function delete( string $name ): void {
		$data = ( $this->load )();
		unset( $data[ $name ] );
		( $this->save )( $data );
	}

	/** @return list<string> Names only, never values. */
	public function names(): array {
		return array_keys( ( $this->load )() );
	}

	private function assert_name( string $name ): void {
		if ( ! preg_match( '/^[a-z0-9_.\-]{1,100}$/', $name ) ) {
			throw new SecurityException( 'Invalid credential name.' );
		}
	}
}
