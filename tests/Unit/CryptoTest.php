<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Security\ConstantKeyStore;
use WPNextGenMigration\Security\Crypto;
use WPNextGenMigration\Security\CryptoException;
use WPNextGenMigration\Security\FileKeyStore;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Tests\Support\MemoryKeyStore;

final class CryptoTest extends TestCase {

	private Keyring $keyring;
	private Crypto $crypto;

	protected function setUp(): void {
		$this->keyring = new Keyring( new MemoryKeyStore() );
		$this->crypto  = new Crypto( $this->keyring );
	}

	public function test_round_trip(): void {
		foreach ( array( '', 'a', str_repeat( "\0\xff binary", 1000 ) ) as $plain ) {
			$this->assertSame( $plain, $this->crypto->decrypt( $this->crypto->encrypt( $plain, 'ctx' ), 'ctx' ) );
		}
	}

	public function test_nonce_is_random(): void {
		$this->assertNotSame( $this->crypto->encrypt( 'same' ), $this->crypto->encrypt( 'same' ) );
	}

	public function test_tampered_ciphertext_is_rejected(): void {
		$env = $this->crypto->encrypt( 'secret value' );
		$env[ strlen( $env ) - 1 ] = chr( ord( $env[ strlen( $env ) - 1 ] ) ^ 1 );
		$this->expectException( CryptoException::class );
		$this->crypto->decrypt( $env );
	}

	public function test_tampered_tag_is_rejected(): void {
		$env = $this->crypto->encrypt( 'secret value' );
		$pos = 2 + strlen( $this->keyring->active_id() ) + Crypto::NONCE_LEN;
		$env[ $pos ] = chr( ord( $env[ $pos ] ) ^ 1 );
		$this->expectException( CryptoException::class );
		$this->crypto->decrypt( $env );
	}

	public function test_wrong_aad_is_rejected(): void {
		$env = $this->crypto->encrypt( 'secret', 'vault:a' );
		$this->expectException( CryptoException::class );
		$this->crypto->decrypt( $env, 'vault:b' );
	}

	public function test_wrong_key_is_rejected(): void {
		$env   = $this->crypto->encrypt( 'secret' );
		$other = new Crypto( new Keyring( new MemoryKeyStore() ) );
		$this->expectException( CryptoException::class );
		$other->decrypt( $env );
	}

	public function test_truncated_envelope_is_rejected(): void {
		$this->expectException( CryptoException::class );
		$this->crypto->decrypt( substr( $this->crypto->encrypt( 'x' ), 0, 10 ) );
	}

	public function test_string_helpers(): void {
		$enc = $this->crypto->encrypt_string( 'p@ss', 'a' );
		$this->assertStringStartsWith( 'wpmai:', $enc );
		$this->assertStringNotContainsString( 'p@ss', $enc );
		$this->assertSame( 'p@ss', $this->crypto->decrypt_string( $enc, 'a' ) );
	}

	public function test_rotation_keeps_old_keys_for_decryption(): void {
		$old_id = $this->keyring->active_id();
		$env    = $this->crypto->encrypt( 'before rotation' );
		$new_id = $this->keyring->rotate();
		$this->assertNotSame( $old_id, $new_id );
		$this->assertSame( $new_id, Crypto::envelope_key_id( $this->crypto->encrypt( 'after' ) ) );
		$this->assertSame( 'before rotation', $this->crypto->decrypt( $env ) );
	}

	public function test_subkeys_are_purpose_bound(): void {
		$this->assertNotSame( $this->keyring->subkey( 'enc' ), $this->keyring->subkey( 'sign' ) );
		$this->assertSame( 32, strlen( $this->keyring->subkey( 'enc' ) ) );
	}

	public function test_unwritable_empty_store_fails_loudly(): void {
		$store           = new MemoryKeyStore();
		$store->writable = false;
		$this->expectException( CryptoException::class );
		( new Keyring( $store ) )->active_id();
	}

	public function test_constant_key_store(): void {
		$key  = random_bytes( 32 );
		$prev = random_bytes( 32 );
		$ring = new Keyring( new ConstantKeyStore( base64_encode( $key ), base64_encode( $prev ) ) );
		$this->assertSame( Keyring::key_id( $key ), $ring->active_id() );
		$this->assertTrue( $ring->has( Keyring::key_id( $prev ) ) );
		$this->expectException( CryptoException::class );
		$ring->rotate();
	}

	public function test_constant_key_store_rejects_bad_key(): void {
		$this->expectException( CryptoException::class );
		( new Keyring( new ConstantKeyStore( base64_encode( 'short' ) ) ) )->active_id();
	}

	public function test_file_key_store_round_trip_and_guard(): void {
		$dir  = sys_get_temp_dir() . '/wpngm-keys-' . bin2hex( random_bytes( 4 ) );
		$path = $dir . '/keyring.php';
		$ring = new Keyring( new FileKeyStore( $path ) );
		$id   = $ring->active_id();

		$raw = (string) file_get_contents( $path );
		$this->assertStringStartsWith( '<?php exit; ?>', $raw, 'Key file must not be readable via direct web request.' );

		$reloaded = new Keyring( new FileKeyStore( $path ) );
		$this->assertSame( $id, $reloaded->active_id() );
		$this->assertSame( $ring->subkey( 'enc' ), $reloaded->subkey( 'enc' ) );

		unlink( $path );
		rmdir( $dir );
	}

	public function test_corrupt_key_file_is_rejected(): void {
		$path = tempnam( sys_get_temp_dir(), 'wpngm' );
		file_put_contents( $path, "<?php exit; ?>\n{\"v\":1,\"active\":\"x\",\"keys\":{\"x\":\"bm90MzI=\"}}" );
		try {
			$this->expectException( CryptoException::class );
			( new FileKeyStore( $path ) )->load();
		} finally {
			unlink( $path );
		}
	}
}
