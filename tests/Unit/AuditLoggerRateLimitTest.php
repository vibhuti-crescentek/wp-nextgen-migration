<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Core\Container;
use WPNextGenMigration\Logger\AuditLog;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Security\CredentialVault;
use WPNextGenMigration\Security\Crypto;
use WPNextGenMigration\Security\CryptoException;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\RateLimiter;
use WPNextGenMigration\Security\Redactor;
use WPNextGenMigration\Security\SecurityException;
use WPNextGenMigration\Tests\Support\MemoryAuditStore;
use WPNextGenMigration\Tests\Support\MemoryKeyStore;
use WPNextGenMigration\Tests\Support\MemoryLogWriter;

final class AuditLoggerRateLimitTest extends TestCase {

	private function audit( ?MemoryAuditStore &$store = null, ?Keyring &$ring = null ): AuditLog {
		$store = new MemoryAuditStore();
		$ring  = new Keyring( new MemoryKeyStore() );
		return new AuditLog( $store, $ring, new Redactor(), Clock::frozen( 1700000000 ) );
	}

	public function test_audit_chain_verifies(): void {
		$audit = $this->audit( $store );
		$audit->record( 'backup.create', 'success', 'backup', '1', array( 'size' => 10 ), 1, '127.0.0.1' );
		$audit->record( 'restore.start', 'success', 'backup', '1', array(), 1, '127.0.0.1' );
		$audit->record( 'settings.update', 'success' );
		$res = $audit->verify();
		$this->assertTrue( $res['valid'], $res['reason'] );
		$this->assertSame( 3, $res['checked'] );
	}

	public function test_audit_detects_modification(): void {
		$audit = $this->audit( $store );
		$audit->record( 'a', 'success' );
		$audit->record( 'b', 'success' );
		$store->rows[1]['result'] = 'failure';
		$res = $audit->verify();
		$this->assertFalse( $res['valid'] );
		$this->assertSame( 1, $res['first_invalid_id'] );
	}

	public function test_audit_detects_deletion_in_middle(): void {
		$audit = $this->audit( $store );
		foreach ( array( 'a', 'b', 'c' ) as $a ) {
			$audit->record( $a, 'success' );
		}
		unset( $store->rows[2] );
		$res = $audit->verify();
		$this->assertFalse( $res['valid'] );
		$this->assertSame( 3, $res['first_invalid_id'] );
	}

	public function test_audit_detects_tail_truncation(): void {
		$audit = $this->audit( $store );
		$audit->record( 'a', 'success' );
		$audit->record( 'b', 'success' );
		unset( $store->rows[2] );
		$res = $audit->verify();
		$this->assertFalse( $res['valid'] );
		$this->assertStringContainsString( 'truncated', $res['reason'] );
	}

	public function test_audit_forgery_without_key_fails(): void {
		$audit = $this->audit( $store );
		$audit->record( 'a', 'success' );
		// Attacker with DB access recomputes a plain SHA-256 "hash" for a modified row.
		$row                 = $store->rows[1];
		$row['action']       = 'innocent';
		$row['hash']         = explode( ':', $row['hash'] )[0] . ':' . hash( 'sha256', $row['prev_hash'] . $row['action'] );
		$store->rows[1]      = $row;
		$store->head         = $row['hash'];
		$this->assertFalse( $audit->verify()['valid'] );
	}

	public function test_audit_survives_key_rotation(): void {
		$audit = $this->audit( $store, $ring );
		$audit->record( 'a', 'success' );
		$ring->rotate();
		$audit->record( 'b', 'success' );
		$this->assertTrue( $audit->verify()['valid'] );
	}

	public function test_audit_details_are_redacted(): void {
		$audit = $this->audit( $store );
		$audit->record( 'cloud.connect', 'success', '', '', array( 'secret_key' => 'SUPERSECRET', 'bucket' => 'b' ) );
		$this->assertStringNotContainsString( 'SUPERSECRET', $store->rows[1]['details'] );
		$this->assertStringContainsString( '"bucket":"b"', $store->rows[1]['details'] );
	}

	public function test_logger_redacts_and_filters_level(): void {
		$writer = new MemoryLogWriter();
		$red    = new Redactor();
		$red->add_secret( 'dbpass123' );
		$log = new Logger( $writer, $red, Clock::frozen( 1700000000 ), 'info' );
		$log->debug( 'core', 'hidden' );
		$log->error( 'db', 'Access denied using dbpass123', array( 'password' => 'x', 'job_id' => 7, 'table' => 'wp_posts' ) );

		$this->assertCount( 1, $writer->entries );
		$e = $writer->entries[0];
		$this->assertSame( 7, $e['job_id'] );
		$this->assertSame( 'error', $e['level'] );
		$this->assertStringNotContainsString( 'dbpass123', $e['message'] );
		$this->assertStringNotContainsString( '"x"', (string) $e['context'] );
		$this->assertStringContainsString( 'wp_posts', (string) $e['context'] );
		$this->assertSame( '2023-11-14 22:13:20', $e['created_at'] );
	}

	public function test_logger_invalid_min_level_falls_back_to_info(): void {
		$writer = new MemoryLogWriter();
		$log    = new Logger( $writer, new Redactor(), new Clock(), 'bogus' );
		$log->debug( 'c', 'no' );
		$log->info( 'c', 'yes' );
		$this->assertCount( 1, $writer->entries );
	}

	public function test_rate_limiter_window(): void {
		$store   = array();
		$clock   = Clock::frozen( 1000 );
		$limiter = new RateLimiter(
			static function ( string $k ) use ( &$store ) {
				return $store[ $k ] ?? false;
			},
			static function ( string $k, $v, int $ttl ) use ( &$store ): void {
				$store[ $k ] = $v;
			},
			$clock
		);
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertTrue( $limiter->hit( 'b', 'u1', 3, 60 ) );
		}
		$this->assertFalse( $limiter->hit( 'b', 'u1', 3, 60 ) );
		$this->assertTrue( $limiter->hit( 'b', 'u2', 3, 60 ), 'Limits are per subject.' );
		$this->assertTrue( $limiter->hit( 'other', 'u1', 3, 60 ), 'Limits are per bucket.' );
		$this->assertGreaterThan( 0, $limiter->retry_after( 'b', 'u1', 60 ) );
		$clock->advance( 60 );
		$this->assertTrue( $limiter->hit( 'b', 'u1', 3, 60 ), 'Window resets.' );
	}

	public function test_credential_vault(): void {
		$data  = array();
		$vault = new CredentialVault(
			new Crypto( new Keyring( new MemoryKeyStore() ) ),
			static function () use ( &$data ): array {
				return $data;
			},
			static function ( array $d ) use ( &$data ): void {
				$data = $d;
			}
		);
		$vault->put( 's3.secret', 'AKIA-secret-value' );
		$this->assertStringNotContainsString( 'AKIA-secret-value', (string) json_encode( $data ) );
		$this->assertSame( 'AKIA-secret-value', $vault->get( 's3.secret' ) );
		$this->assertSame( array( 's3.secret' ), $vault->names() );
		$this->assertNull( $vault->get( 'missing' ) );

		// A ciphertext moved to another slot must not decrypt (AAD binds the name).
		$data['dropbox.token'] = $data['s3.secret'];
		try {
			$vault->get( 'dropbox.token' );
			$this->fail( 'Swapped credential decrypted.' );
		} catch ( CryptoException $e ) {
			$this->addToAssertionCount( 1 );
		}

		$vault->delete( 's3.secret' );
		$this->assertFalse( $vault->has( 's3.secret' ) );

		$this->expectException( SecurityException::class );
		$vault->put( '../bad name', 'x' );
	}

	public function test_container_lazy_shared_and_cycle_detection(): void {
		$c     = new Container();
		$built = 0;
		$c->set(
			'a',
			static function () use ( &$built ) {
				++$built;
				return new \stdClass();
			}
		);
		$this->assertSame( $c->get( 'a' ), $c->get( 'a' ) );
		$this->assertSame( 1, $built );

		$c->set( 'x', static fn( Container $c ) => $c->get( 'y' ) );
		$c->set( 'y', static fn( Container $c ) => $c->get( 'x' ) );
		$this->expectExceptionMessageMatches( '/Circular/' );
		$c->get( 'x' );
	}
}
