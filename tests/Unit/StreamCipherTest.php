<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Security\CryptoException;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\StreamCipher;
use WPNextGenMigration\Tests\Support\MemoryKeyStore;

final class StreamCipherTest extends TestCase {

	private string $dir;
	private Keyring $keyring;
	private StreamCipher $cipher;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/wpngm-stream-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
		$this->keyring = new Keyring( new MemoryKeyStore() );
		$this->cipher  = new StreamCipher( $this->keyring, 1024 );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->dir . '/*' ) ?: array() as $f ) {
			unlink( $f );
		}
		rmdir( $this->dir );
	}

	private function file( string $name, string $content ): string {
		$path = $this->dir . '/' . $name;
		file_put_contents( $path, $content );
		return $path;
	}

	/** @return iterable<string, array{int}> */
	public function sizes(): iterable {
		yield 'empty' => array( 0 );
		yield 'one byte' => array( 1 );
		yield 'just under a chunk' => array( 1023 );
		yield 'exactly one chunk' => array( 1024 );
		yield 'exactly three chunks' => array( 3072 );
		yield 'multi chunk, ragged' => array( 5000 );
	}

	/** @dataProvider sizes */
	public function test_round_trip( int $size ): void {
		$plain = $size > 0 ? random_bytes( $size ) : '';
		$src   = $this->file( 'plain', $plain );
		$this->cipher->encrypt_file( $src, $this->dir . '/enc', 'backup:1' );
		$this->assertTrue( StreamCipher::is_encrypted_file( $this->dir . '/enc' ) );
		$this->cipher->decrypt_file( $this->dir . '/enc', $this->dir . '/out', 'backup:1' );
		$this->assertSame( $plain, file_get_contents( $this->dir . '/out' ) );
		$this->assertFileDoesNotExist( $this->dir . '/out.part' );
	}

	private function encrypted( int $size = 5000 ): string {
		$this->cipher->encrypt_file( $this->file( 'plain', random_bytes( $size ) ), $this->dir . '/enc' );
		return (string) file_get_contents( $this->dir . '/enc' );
	}

	private function assert_decrypt_fails( string $bytes, string $aad = '' ): void {
		file_put_contents( $this->dir . '/bad', $bytes );
		try {
			$this->cipher->decrypt_file( $this->dir . '/bad', $this->dir . '/out', $aad );
			$this->fail( 'Decryption should have failed.' );
		} catch ( CryptoException $e ) {
			$this->assertFileDoesNotExist( $this->dir . '/out', 'No output may be left behind after a failed decryption.' );
			$this->assertFileDoesNotExist( $this->dir . '/out.part' );
		}
	}

	public function test_bit_flip_detected(): void {
		$enc = $this->encrypted();
		$i   = strlen( $enc ) - 100;
		$enc[ $i ] = chr( ord( $enc[ $i ] ) ^ 0x01 );
		$this->assert_decrypt_fails( $enc );
	}

	public function test_truncation_at_record_boundary_detected(): void {
		$enc       = $this->encrypted( 3000 );
		$header    = 8 + 1 + 1 + strlen( $this->keyring->active_id() ) + 4 + 16;
		$record    = 1 + 4 + 1024 + 16;
		$truncated = substr( $enc, 0, $header + 2 * $record ); // drop the final record
		$this->assert_decrypt_fails( $truncated );
	}

	public function test_record_reordering_detected(): void {
		$enc    = $this->encrypted( 3000 );
		$header = 8 + 1 + 1 + strlen( $this->keyring->active_id() ) + 4 + 16;
		$record = 1 + 4 + 1024 + 16;
		$h      = substr( $enc, 0, $header );
		$r1     = substr( $enc, $header, $record );
		$r2     = substr( $enc, $header + $record, $record );
		$rest   = substr( $enc, $header + 2 * $record );
		$this->assert_decrypt_fails( $h . $r2 . $r1 . $rest );
	}

	public function test_final_flag_forgery_detected(): void {
		$enc    = $this->encrypted( 3000 );
		$header = 8 + 1 + 1 + strlen( $this->keyring->active_id() ) + 4 + 16;
		$record = 1 + 4 + 1024 + 16;
		// Mark the first record as final and cut the rest.
		$forged              = substr( $enc, 0, $header + $record );
		$forged[ $header ]   = "\x01";
		$this->assert_decrypt_fails( $forged );
	}

	public function test_trailing_data_detected(): void {
		$this->assert_decrypt_fails( $this->encrypted() . 'extra' );
	}

	public function test_wrong_aad_detected(): void {
		$this->cipher->encrypt_file( $this->file( 'plain', 'data' ), $this->dir . '/enc', 'backup:1' );
		$this->assert_decrypt_fails( (string) file_get_contents( $this->dir . '/enc' ), 'backup:2' );
	}

	public function test_oversized_record_length_rejected_without_allocation(): void {
		$enc    = $this->encrypted( 100 );
		$header = 8 + 1 + 1 + strlen( $this->keyring->active_id() ) + 4 + 16;
		$enc    = substr_replace( $enc, pack( 'N', 0x7FFFFFFF ), $header + 1, 4 );
		$this->assert_decrypt_fails( $enc );
	}

	public function test_not_encrypted_file_rejected(): void {
		$this->assert_decrypt_fails( 'plain text file that is long enough to have a header' );
	}

	public function test_old_key_still_decrypts_after_rotation(): void {
		$plain = random_bytes( 2000 );
		$this->cipher->encrypt_file( $this->file( 'plain', $plain ), $this->dir . '/enc' );
		$this->keyring->rotate();
		$this->cipher->decrypt_file( $this->dir . '/enc', $this->dir . '/out' );
		$this->assertSame( $plain, file_get_contents( $this->dir . '/out' ) );
	}

	public function test_memory_stays_bounded_for_large_file(): void {
		$cipher = new StreamCipher( $this->keyring, 1048576 );
		$src    = $this->dir . '/big';
		$fh     = fopen( $src, 'wb' );
		$block  = random_bytes( 1048576 );
		for ( $i = 0; $i < 24; $i++ ) {
			fwrite( $fh, $block );
		}
		fclose( $fh );

		$before = memory_get_peak_usage();
		$cipher->encrypt_file( $src, $this->dir . '/big.enc' );
		$cipher->decrypt_file( $this->dir . '/big.enc', $this->dir . '/big.out' );
		$growth = memory_get_peak_usage() - $before;

		$this->assertLessThan( 12 * 1048576, $growth, 'A 24 MB file must be processed in bounded memory.' );
		$this->assertSame( hash_file( 'sha256', $src ), hash_file( 'sha256', $this->dir . '/big.out' ) );
	}
}
