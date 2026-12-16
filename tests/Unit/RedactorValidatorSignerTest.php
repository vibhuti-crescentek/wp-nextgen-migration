<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Security\CryptoException;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\ManifestSigner;
use WPNextGenMigration\Security\Redactor;
use WPNextGenMigration\Security\ValidationException;
use WPNextGenMigration\Security\Validator;
use WPNextGenMigration\Tests\Support\MemoryKeyStore;

final class RedactorValidatorSignerTest extends TestCase {

	// ---------------------------------------------------------------- Redactor.

	public function test_redacts_sensitive_keys_recursively(): void {
		$r   = new Redactor();
		$out = $r->redact(
			array(
				'user'        => 'alice',
				'author'      => 'Bob',
				'password'    => 'hunter2',
				'nested'      => array( 'api_key' => 'abc123', 'Client-Secret' => 'x', 'path' => '/tmp' ),
				'db_password' => 'p',
				'enabled'     => true,
			)
		);
		$this->assertSame( 'alice', $out['user'] );
		$this->assertSame( 'Bob', $out['author'], '"author" must not be treated as an auth secret.' );
		$this->assertSame( Redactor::MASK, $out['password'] );
		$this->assertSame( Redactor::MASK, $out['nested']['api_key'] );
		$this->assertSame( Redactor::MASK, $out['nested']['Client-Secret'] );
		$this->assertSame( '/tmp', $out['nested']['path'] );
		$this->assertSame( Redactor::MASK, $out['db_password'] );
		$this->assertTrue( $out['enabled'] );
	}

	/** @return iterable<string, array{string, string}> */
	public function secret_strings(): iterable {
		yield 'aws key' => array( 'key AKIAIOSFODNN7EXAMPLE used', 'AKIAIOSFODNN7EXAMPLE' );
		yield 'bearer' => array( 'Authorization: Bearer abcdef1234567890xyz', 'abcdef1234567890xyz' );
		yield 'url creds' => array( 'sftp://deploy:s3cr3tPass@host.example/path', 's3cr3tPass' );
		yield 'query secret' => array( 'GET /x?token=abcd1234&x=1', 'abcd1234' );
		yield 'wp-config' => array( "define( 'DB_PASSWORD', 'my-db-pass' );", 'my-db-pass' );
		yield 'private key' => array( "-----BEGIN RSA PRIVATE KEY-----\nMIIEow\n-----END RSA PRIVATE KEY-----", 'MIIEow' );
		yield 'github token' => array( 'ghp_aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789', 'ghp_aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789' );
		yield 'api key' => array( 'using sk-ant-api03-abcdefghijklmnopqrstuv', 'abcdefghijklmnopqrstuv' );
		yield 'jwt' => array( 'jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NSJ9.c2lnbmF0dXJlLXZhbHVl', 'eyJzdWIiOiIxMjM0NSJ9' );
	}

	/** @dataProvider secret_strings */
	public function test_redacts_secret_patterns_in_text( string $text, string $secret ): void {
		$this->assertStringNotContainsString( $secret, ( new Redactor() )->redact_string( $text ) );
	}

	public function test_known_secrets_are_masked_everywhere(): void {
		$r = new Redactor();
		$r->add_secret( 'Tr0ub4dor&3' );
		$this->assertSame( 'connect failed for [REDACTED]', $r->redact_string( 'connect failed for Tr0ub4dor&3' ) );
	}

	public function test_exceptions_are_redacted(): void {
		$out = ( new Redactor() )->redact( array( 'e' => new \RuntimeException( 'password=abc123 rejected' ) ) );
		$this->assertStringNotContainsString( 'abc123', (string) json_encode( $out ) );
	}

	// --------------------------------------------------------------- Validator.

	public function test_validator_coerces_and_defaults(): void {
		$out = Validator::validate(
			array( 'n' => '42', 'flag' => 'on', 'mode' => 'full' ),
			array(
				'n'    => array( 'type' => 'int', 'min' => 1, 'max' => 100 ),
				'flag' => array( 'type' => 'bool' ),
				'mode' => array( 'type' => 'enum', 'values' => array( 'full', 'db' ) ),
				'opt'  => array( 'type' => 'string', 'default' => 'x' ),
			)
		);
		$this->assertSame( array( 'n' => 42, 'flag' => true, 'mode' => 'full', 'opt' => 'x' ), $out );
	}

	/** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
	public function invalid_inputs(): iterable {
		$int = array( 'v' => array( 'type' => 'int', 'min' => 1, 'max' => 10 ) );
		yield 'int float string' => array( array( 'v' => '1.5' ), $int );
		yield 'int out of range' => array( array( 'v' => 11 ), $int );
		yield 'int injection' => array( array( 'v' => '1 OR 1=1' ), $int );
		yield 'enum unknown' => array( array( 'v' => 'x' ), array( 'v' => array( 'type' => 'enum', 'values' => array( 'a' ) ) ) );
		yield 'unknown field' => array( array( 'v' => 1, 'evil' => 1 ), $int );
		yield 'missing required' => array( array(), array( 'v' => array( 'type' => 'int', 'required' => true ) ) );
		yield 'path traversal' => array( array( 'v' => '../x' ), array( 'v' => array( 'type' => 'path' ) ) );
		yield 'bad url scheme' => array( array( 'v' => 'javascript:alert(1)' ), array( 'v' => array( 'type' => 'url' ) ) );
		yield 'invalid utf8' => array( array( 'v' => "\xC3\x28" ), array( 'v' => array( 'type' => 'string' ) ) );
		yield 'too long' => array( array( 'v' => str_repeat( 'a', 11 ) ), array( 'v' => array( 'type' => 'string', 'max' => 10 ) ) );
		yield 'array as string' => array( array( 'v' => array( 'x' ) ), array( 'v' => array( 'type' => 'string' ) ) );
		yield 'slug with space' => array( array( 'v' => 'a b' ), array( 'v' => array( 'type' => 'slug' ) ) );
		yield 'list item invalid' => array( array( 'v' => array( 1, 'x' ) ), array( 'v' => array( 'type' => 'list', 'items' => array( 'type' => 'int' ) ) ) );
	}

	/** @dataProvider invalid_inputs */
	public function test_validator_rejects( array $input, array $schema ): void {
		$this->expectException( ValidationException::class );
		Validator::validate( $input, $schema );
	}

	public function test_validator_reports_all_errors(): void {
		try {
			Validator::validate( array( 'a' => 'x', 'b' => 'y' ), array( 'a' => array( 'type' => 'int' ), 'b' => array( 'type' => 'bool' ) ) );
			$this->fail( 'Expected exception.' );
		} catch ( ValidationException $e ) {
			$this->assertSame( array( 'a', 'b' ), array_keys( $e->errors() ) );
		}
	}

	// ---------------------------------------------------------- ManifestSigner.

	public function test_signature_verifies_and_is_key_order_independent(): void {
		$signer = new ManifestSigner( new Keyring( new MemoryKeyStore() ) );
		$doc    = array( 'b' => 2, 'a' => array( 'y' => 1, 'x' => array( 3, 2, 1 ) ), 'f' => 1.0 );
		$sig    = $signer->sign( $doc );
		$this->assertTrue( $signer->verify( array( 'a' => array( 'x' => array( 3, 2, 1 ), 'y' => 1 ), 'f' => 1.0, 'b' => 2 ), $sig ) );
	}

	public function test_signature_detects_changes(): void {
		$signer = new ManifestSigner( new Keyring( new MemoryKeyStore() ) );
		$doc    = array( 'files' => array( array( 'path' => 'a', 'sha256' => 'aa' ) ) );
		$sig    = $signer->sign( $doc );
		$doc['files'][0]['sha256'] = 'ab';
		$this->assertFalse( $signer->verify( $doc, $sig ) );
		$this->assertFalse( $signer->verify( array( 'files' => array() ), $sig ) );
		$this->assertFalse( $signer->verify( $doc, array( 'algorithm' => 'none' ) + $sig ) );
	}

	public function test_list_order_matters(): void {
		$signer = new ManifestSigner( new Keyring( new MemoryKeyStore() ) );
		$sig    = $signer->sign( array( 'l' => array( 1, 2 ) ) );
		$this->assertFalse( $signer->verify( array( 'l' => array( 2, 1 ) ), $sig ) );
	}

	public function test_unknown_signing_key_is_reported(): void {
		$a   = new ManifestSigner( new Keyring( new MemoryKeyStore() ) );
		$b   = new ManifestSigner( new Keyring( new MemoryKeyStore() ) );
		$sig = $a->sign( array( 'x' => 1 ) );
		$this->expectException( CryptoException::class );
		$b->verify( array( 'x' => 1 ), $sig );
	}
}
