<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Security\ExtractionGuard;
use WPNextGenMigration\Security\PathGuard;
use WPNextGenMigration\Security\SecurityException;

final class PathAndArchiveGuardTest extends TestCase {

	private string $base;

	protected function setUp(): void {
		$this->base = sys_get_temp_dir() . '/wpngm-pg-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->base . '/sub', 0777, true );
	}

	protected function tearDown(): void {
		if ( file_exists( $this->base . '/link' ) || is_link( $this->base . '/link' ) ) {
			// Junctions/dir symlinks are removed with rmdir on Windows, unlink elsewhere.
			@unlink( $this->base . '/link' ) || @rmdir( $this->base . '/link' );
		}
		@rmdir( $this->base . '/sub' );
		@rmdir( $this->base );
	}

	/** @return iterable<string, array{string}> */
	public function malicious_paths(): iterable {
		yield 'parent' => array( '../etc/passwd' );
		yield 'nested parent' => array( 'a/b/../../../x' );
		yield 'backslash parent' => array( '..\\..\\windows\\win.ini' );
		yield 'absolute unix' => array( '/etc/passwd' );
		yield 'absolute windows' => array( 'C:\\Windows\\system.ini' );
		yield 'drive relative' => array( 'C:foo' );
		yield 'unc' => array( '\\\\server\\share\\x' );
		yield 'null byte' => array( "ok.txt\0.php" );
		yield 'control char' => array( "a\nb" );
		yield 'stream wrapper' => array( 'phar://x/y' );
		yield 'php filter' => array( 'php://filter/resource=x' );
		yield 'dots only' => array( '...' );
		yield 'trailing dot space' => array( 'a/. ./b' );
		yield 'empty' => array( '' );
		yield 'only slashes' => array( '///' );
	}

	/** @dataProvider malicious_paths */
	public function test_rejects_malicious_paths( string $path ): void {
		$this->expectException( SecurityException::class );
		( new PathGuard( $this->base ) )->resolve( $path );
	}

	public function test_accepts_and_normalizes_safe_paths(): void {
		$guard = new PathGuard( $this->base );
		$this->assertSame( 'a/b/c.txt', PathGuard::sanitize_relative( './a//b/./c.txt' ) );
		$this->assertSame( PathGuard::normalize_separators( realpath( $this->base ) ) . '/sub/new/file.txt', $guard->resolve( 'sub\\new\\file.txt' ) );
		$this->assertSame( 'wp-content/uploads/2024/a..b.jpg', PathGuard::sanitize_relative( 'wp-content/uploads/2024/a..b.jpg' ) );
	}

	public function test_symlink_escape_is_blocked(): void {
		$target = sys_get_temp_dir();
		$link   = $this->base . '/link';
		if ( ! @symlink( $target, $link ) && DIRECTORY_SEPARATOR === '\\' ) {
			// Windows without symlink privilege: an NTFS junction escapes the same way.
			exec( 'mklink /J ' . escapeshellarg( str_replace( '/', '\\', $link ) ) . ' ' . escapeshellarg( $target ) . ' 2>NUL' );
		}
		if ( ! file_exists( $link ) ) {
			$this->markTestSkipped( 'Creating symlinks or junctions is not permitted on this system.' );
		}
		$this->expectException( SecurityException::class );
		( new PathGuard( $this->base ) )->resolve( 'link/evil.php' );
	}

	public function test_contains(): void {
		$guard = new PathGuard( $this->base );
		$this->assertTrue( $guard->contains( $this->base . '/sub' ) );
		$this->assertFalse( $guard->contains( sys_get_temp_dir() ) );
		$this->assertFalse( $guard->contains( $this->base . '-sibling' ) );
	}

	public function test_extraction_guard_limits(): void {
		$guard = new ExtractionGuard( array( 'max_entries' => 2, 'max_entry_bytes' => 100, 'max_total_bytes' => 150, 'ratio_min_bytes' => 10, 'max_ratio' => 10 ) );
		$this->assertSame( 'a.txt', $guard->check_entry( 'a.txt', 50, 40 ) );

		try {
			$guard->check_entry( 'b.txt', 101 );
			$this->fail( 'Oversized entry accepted.' );
		} catch ( SecurityException $e ) {
			$this->assertStringContainsString( 'maximum allowed size', $e->getMessage() );
		}

		$this->expectException( SecurityException::class );
		$guard->check_entry( 'c.txt', 99, 90 ); // total 149 ok, but 3rd entry > max_entries
	}

	public function test_zip_bomb_ratio_rejected(): void {
		$guard = new ExtractionGuard( array( 'ratio_min_bytes' => 1000, 'max_ratio' => 100 ) );
		$this->expectExceptionMessageMatches( '/ZIP bomb/' );
		$guard->check_entry( 'bomb.bin', 10 * 1024 * 1024, 1024 );
	}

	public function test_total_size_limit(): void {
		$guard = new ExtractionGuard( array( 'max_total_bytes' => 100 ) );
		$guard->check_entry( 'a', 60 );
		$this->expectException( SecurityException::class );
		$guard->check_entry( 'b', 60 );
	}

	public function test_actual_bytes_exceeding_declared_rejected(): void {
		$guard = new ExtractionGuard();
		$this->expectException( SecurityException::class );
		$guard->record_written( 10, 110, 100 );
	}

	public function test_symlink_entries_rejected(): void {
		$this->expectException( SecurityException::class );
		( new ExtractionGuard() )->check_entry( 'link', 0, 0, true );
	}

	public function test_traversal_entries_rejected(): void {
		$this->expectException( SecurityException::class );
		( new ExtractionGuard() )->check_entry( '../../wp-config.php', 10, 10 );
	}

	public function test_executable_name_detection(): void {
		foreach ( array( 'x.php', 'x.PHP5', 'a/b.phtml', 'x.phar', '.htaccess', 'dir/.user.ini', 'shell.sh' ) as $bad ) {
			$this->assertTrue( ExtractionGuard::is_executable_name( $bad ), $bad );
		}
		foreach ( array( 'x.jpg', 'php.txt', 'a/phpinfo.png', 'htaccess.txt' ) as $ok ) {
			$this->assertFalse( ExtractionGuard::is_executable_name( $ok ), $ok );
		}
	}
}
