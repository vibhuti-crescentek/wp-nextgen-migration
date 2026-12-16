<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Archive\ArchiveException;
use WPNextGenMigration\Archive\PartReader;
use WPNextGenMigration\Archive\SegmentedWriter;
use WPNextGenMigration\Archive\Tar;
use WPNextGenMigration\Archive\TarReader;
use WPNextGenMigration\Security\CryptoException;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\StreamEncryptor;
use WPNextGenMigration\Tests\Support\MemoryKeyStore;

final class ArchiveTest extends TestCase {

	private string $dir;
	private Keyring $keyring;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/wpngm-archive-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
		$this->keyring = new Keyring( new MemoryKeyStore() );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->dir . '/*' ) ?: array() as $f ) {
			unlink( $f );
		}
		rmdir( $this->dir );
	}

	/** Simulate persisting writer state in a job checkpoint (JSON in the DB). */
	private static function persist( array $state ): array {
		return json_decode( (string) json_encode( $state ), true );
	}

	/** @param list<string> $segments plaintext per segment */
	private function write_part( string $name, array $segments, bool $encrypt, string $aad = 'aad' ): array {
		$key   = $encrypt ? $this->keyring : null;
		$state = self::persist( SegmentedWriter::create( $this->dir . '/' . $name, $key, 1024, 6, $aad ) );
		foreach ( $segments as $plain ) {
			$w = SegmentedWriter::open( $state, $key );
			foreach ( str_split( $plain, 777 ) ?: array( '' ) as $piece ) {
				$w->write( $piece );
			}
			$state = self::persist( $w->close() );
		}
		return self::persist( SegmentedWriter::finalize( $state, $key ) );
	}

	private function read_all( array $state, bool $encrypt, string $aad = 'aad' ): string {
		$d   = PartReader::descriptor( $state );
		$out = '';
		foreach ( array_keys( $d['segments'] ) as $i ) {
			PartReader::decode_segment(
				$d,
				$i,
				$encrypt ? $this->keyring : null,
				static function ( string $s ) use ( &$out ): void {
					$out .= $s;
				},
				$aad
			);
		}
		PartReader::verify_trailer( $d, $encrypt ? $this->keyring : null, $aad );
		return $out;
	}

	/** @return iterable<string, array{bool}> */
	public function modes(): iterable {
		yield 'plain' => array( false );
		yield 'encrypted' => array( true );
	}

	/** @dataProvider modes */
	public function test_segments_round_trip_across_requests( bool $encrypt ): void {
		$segments = array( random_bytes( 5000 ), str_repeat( 'compressible ', 2000 ), '', 'x' );
		$state    = $this->write_part( 'p.gz', $segments, $encrypt );

		self::assertTrue( $state['finalized'] );
		self::assertCount( 4, $state['segments'] );
		self::assertSame( implode( '', $segments ), $this->read_all( $state, $encrypt ) );
		self::assertSame( hash_file( 'sha256', $state['file'] ), $state['sha256'] );
		self::assertSame( filesize( $state['file'] ), $state['committed'] );
	}

	public function test_plain_part_is_standard_gzip_members(): void {
		$state = $this->write_part( 'p.gz', array( 'hello ', 'world' ), false );
		// Every segment is an independent gzip member.
		$raw = (string) file_get_contents( $state['file'] );
		$out = '';
		foreach ( $state['segments'] as list( $offset, , $length ) ) {
			$out .= gzdecode( substr( $raw, $offset, $length ) );
		}
		self::assertSame( 'hello world', $out );
	}

	/** @dataProvider modes */
	public function test_crash_mid_segment_is_rolled_back( bool $encrypt ): void {
		$key   = $encrypt ? $this->keyring : null;
		$state = self::persist( SegmentedWriter::create( $this->dir . '/c.gz', $key, 1024, 6, 'aad' ) );
		$w     = SegmentedWriter::open( $state, $key );
		$w->write( 'committed-data' );
		$state = self::persist( $w->close() );

		// Attempt 2 writes a lot, then the process dies before close()/checkpoint.
		$w = SegmentedWriter::open( $state, $key );
		$w->write( random_bytes( 20000 ) );
		$w->abort();
		self::assertGreaterThan( $state['committed'], filesize( $state['file'] ) );

		// Retry from the last checkpoint with different content.
		$w = SegmentedWriter::open( $state, $key );
		$w->write( '+retried' );
		$state = self::persist( SegmentedWriter::finalize( self::persist( $w->close() ), $key ) );

		self::assertSame( 'committed-data+retried', $this->read_all( $state, $encrypt ) );
		self::assertSame( hash_file( 'sha256', $state['file'] ), $state['sha256'] );
	}

	public function test_retry_after_crash_never_reuses_a_nonce(): void {
		$state = self::persist( SegmentedWriter::create( $this->dir . '/n.gz.enc', $this->keyring, 1024, 1, 'aad' ) );
		$w     = SegmentedWriter::open( $state, $this->keyring );
		$w->write( random_bytes( 300000 ) ); // Incompressible, beyond deflate's buffering: many 1 KiB records reach disk.
		$w->abort();
		$tail_records_max = intdiv( (int) filesize( $state['file'] ) - (int) $state['committed'], StreamEncryptor::RECORD_OVERHEAD ) + 1;
		self::assertGreaterThan( 5, $tail_records_max );

		$w     = SegmentedWriter::open( $state, $this->keyring );
		$w->write( 'retry' );
		$state = self::persist( $w->close() );

		// The retried segment starts past every counter the abandoned attempt could have used.
		self::assertSame( $tail_records_max, $state['segments'][0][1] );
		$state = self::persist( SegmentedWriter::finalize( $state, $this->keyring ) );
		self::assertSame( 'retry', $this->read_all( $state, true ) );
	}

	public function test_uncommitted_reopen_without_crash_keeps_counters_contiguous(): void {
		$state = $this->write_part( 'k.gz.enc', array( 'a', 'b', 'c' ), true );
		$segs  = $state['segments'];
		// Each segment here is one record, counters 0, 1, 2 (no gaps without crashes).
		self::assertSame( array( 0, 1, 2 ), array_column( $segs, 1 ) );
	}

	public function test_tampered_ciphertext_is_rejected(): void {
		$state = $this->write_part( 't.gz.enc', array( str_repeat( 'secret ', 500 ) ), true );
		$raw   = (string) file_get_contents( $state['file'] );
		$pos   = $state['segments'][0][0] + 20;
		$raw[ $pos ] = chr( ord( $raw[ $pos ] ) ^ 1 );
		file_put_contents( $state['file'], $raw );

		$this->expectException( CryptoException::class );
		$this->read_all( $state, true );
	}

	public function test_part_bound_to_its_aad_cannot_be_swapped(): void {
		$state = $this->write_part( 's.gz.enc', array( 'database dump' ), true, 'wpmai-backup:uuid-a:database.sql.gz.enc' );
		$this->expectException( CryptoException::class );
		$this->read_all( $state, true, 'wpmai-backup:uuid-b:database.sql.gz.enc' );
	}

	/** @dataProvider modes */
	public function test_truncated_part_is_detected( bool $encrypt ): void {
		$state = $this->write_part( 'tr.gz', array( 'one', 'two' ), $encrypt );
		$fh    = fopen( $state['file'], 'r+b' );
		ftruncate( $fh, $state['committed'] - 3 );
		fclose( $fh );

		$this->expectException( \RuntimeException::class );
		$this->read_all( $state, $encrypt );
	}

	public function test_corrupt_plain_segment_is_detected(): void {
		$state = $this->write_part( 'cp.gz', array( str_repeat( 'abc', 3000 ) ), false );
		$raw   = (string) file_get_contents( $state['file'] );
		$raw[30] = chr( ord( $raw[30] ) ^ 0xFF );
		file_put_contents( $state['file'], $raw );

		$this->expectException( ArchiveException::class );
		$d = PartReader::descriptor( $state );
		PartReader::decode_segment( $d, 0, null, static function (): void {} );
	}

	public function test_finalized_part_cannot_be_reopened(): void {
		$state = $this->write_part( 'f.gz', array( 'x' ), false );
		$this->expectException( ArchiveException::class );
		SegmentedWriter::open( $state, null );
	}

	public function test_create_refuses_to_overwrite(): void {
		touch( $this->dir . '/exists.gz' );
		$this->expectException( ArchiveException::class );
		SegmentedWriter::create( $this->dir . '/exists.gz', null );
	}

	// --- tar ---------------------------------------------------------------

	/** @return array<string, string> name => content */
	private static function tar_fixture(): array {
		return array(
			'plugins/a/readme.txt'                                => "hello\n",
			'plugins/a/empty.txt'                                 => '',
			'uploads/block-512.bin'                               => str_repeat( 'b', 512 ),
			'uploads/block-513.bin'                               => str_repeat( 'c', 513 ),
			'uploads/' . str_repeat( 'long-directory-name/', 8 ) . 'file.jpg' => random_bytes( 3000 ),
			'uploads/ünïcödé/фото.png'                            => 'unicode',
		);
	}

	private static function build_tar( array $files ): string {
		$tar = '';
		foreach ( $files as $name => $content ) {
			$tar .= Tar::file_header( $name, strlen( $content ), 1700000000 ) . $content . Tar::padding( strlen( $content ) );
		}
		return $tar . Tar::end();
	}

	/** @return iterable<string, array{int}> */
	public function feed_sizes(): iterable {
		yield 'byte by byte' => array( 1 );
		yield 'odd chunks' => array( 333 );
		yield 'whole' => array( 1 << 20 );
	}

	/** @dataProvider feed_sizes */
	public function test_tar_round_trip_with_reader_state_persisted( int $chunk ): void {
		$files = self::tar_fixture();
		$tar   = self::build_tar( $files );
		$got   = array();
		$state = null;
		foreach ( str_split( $tar, $chunk ) as $piece ) {
			$r         = new TarReader( $state ? self::persist( $state ) : null );
			$r->on_end = static function ( array $e ) use ( &$got ): void {
				$got[ $e['name'] ] = $e;
			};
			$r->feed( $piece );
			$state = $r->state();
		}
		$r = new TarReader( $state );
		self::assertTrue( $r->finished() );
		self::assertSame( count( $files ), $r->entries() );
		self::assertSame( array_keys( $files ), array_keys( $got ) );
		foreach ( $files as $name => $content ) {
			self::assertSame( strlen( $content ), $got[ $name ]['size'], $name );
			self::assertSame( hash( 'sha256', $content ), $got[ $name ]['sha256'], $name );
		}
	}

	public function test_tar_is_readable_by_system_tar(): void {
		$bin = stripos( PHP_OS, 'WIN' ) === 0 ? getenv( 'SystemRoot' ) . '\\System32\\tar.exe' : '/usr/bin/tar';
		if ( ! is_file( $bin ) ) {
			self::markTestSkipped( 'No system tar.' );
		}
		$files = self::tar_fixture();
		unset( $files['uploads/ünïcödé/фото.png'] ); // Console code pages mangle the listing, not the archive.
		file_put_contents( $this->dir . '/t.tar', self::build_tar( $files ) );
		exec( escapeshellarg( $bin ) . ' -tf ' . escapeshellarg( $this->dir . '/t.tar' ) . ' 2>&1', $out, $code );
		self::assertSame( 0, $code, implode( "\n", $out ) );
		self::assertSame( array_keys( $files ), array_map( 'trim', $out ) );
	}

	public function test_tar_rejects_bad_checksum(): void {
		$tar     = self::build_tar( array( 'a.txt' => 'x' ) );
		$tar[10] = 'Z';
		$this->expectException( ArchiveException::class );
		( new TarReader() )->feed( $tar );
	}

	public function test_tar_rejects_links_and_devices(): void {
		$h = Tar::file_header( 'evil', 0, 0 );
		// Turn the regular file into a symlink (type "2") and fix the checksum.
		$h      = substr_replace( $h, '2', 156, 1 );
		$h      = substr_replace( $h, '        ', 148, 8 );
		$sum    = array_sum( array_map( 'ord', str_split( $h ) ) );
		$h      = substr_replace( $h, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
		$this->expectException( ArchiveException::class );
		$this->expectExceptionMessage( 'Unsupported tar entry type' );
		( new TarReader() )->feed( $h . Tar::end() );
	}

	public function test_tar_rejects_data_after_end(): void {
		$this->expectException( ArchiveException::class );
		( new TarReader() )->feed( self::build_tar( array( 'a' => 'b' ) ) . 'trailing' );
	}

	public function test_tar_rejects_names_with_nul(): void {
		$this->expectException( ArchiveException::class );
		Tar::file_header( "a\0b", 1, 0 );
	}
}
