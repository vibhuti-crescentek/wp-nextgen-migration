<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\DatabaseExporter;
use WPNextGenMigration\Backup\ExclusionRules;
use WPNextGenMigration\Backup\FileScanner;

final class BackupComponentsTest extends TestCase {

	private string $dir;

	protected function setUp(): void {
		$this->dir = str_replace( '\\', '/', sys_get_temp_dir() ) . '/wpngm-scan-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
	}

	protected function tearDown(): void {
		BackupHandler::delete_tree( $this->dir );
	}

	private function tree( array $files ): void {
		foreach ( $files as $rel => $content ) {
			$path = $this->dir . '/' . $rel;
			if ( ! is_dir( dirname( $path ) ) ) {
				mkdir( dirname( $path ), 0777, true );
			}
			file_put_contents( $path, $content );
		}
	}

	// --- exclusion rules ----------------------------------------------------

	/** @return iterable<string, array{string, string, bool, ?bool}> */
	public function rule_cases(): iterable {
		// pattern, archive path, is_dir, excluded?
		yield 'bare name any depth' => array( 'node_modules/', 'plugins/x/node_modules', true, true );
		yield 'dir-only skips files' => array( 'cache/', 'plugins/x/cache', false, false );
		yield 'anchored path' => array( 'wp-content/cache/', 'wp-content/cache', true, true );
		yield 'anchored does not float' => array( 'wp-content/cache/', 'plugins/wp-content/cache', true, false );
		yield 'single star stays in segment' => array( 'uploads/*.log', 'uploads/a/b.log', false, false );
		yield 'single star match' => array( 'uploads/*.log', 'uploads/debug.log', false, true );
		yield 'double star crosses' => array( 'uploads/**.log', 'uploads/a/b/c.log', false, true );
		yield 'case insensitive' => array( 'Thumbs.db', 'uploads/2024/thumbs.DB', false, true );
		yield 'question mark' => array( 'file?.txt', 'themes/t/file1.txt', false, true );
		yield 'regex chars are literal' => array( 'a+b(1).txt', 'uploads/a+b(1).txt', false, true );
		yield 'no partial name match' => array( 'cache', 'plugins/x/mycache', true, false );
	}

	/** @dataProvider rule_cases */
	public function test_exclusion_patterns( string $pattern, string $path, bool $is_dir, bool $excluded ): void {
		$rules = new ExclusionRules( array( $pattern ) );
		self::assertSame( $excluded, null !== $rules->match( $path, '/nowhere/' . $path, $is_dir ) );
	}

	public function test_absolute_exclusions_cover_subtree_only(): void {
		$this->tree( array( 'keep/a.txt' => 'a', 'secret/key.php' => 'k', 'secret-not/b.txt' => 'b' ) );
		$rules = new ExclusionRules( array(), array( $this->dir . '/secret' ) );
		self::assertNotNull( $rules->match( 'x/secret', $this->dir . '/secret', true ) );
		self::assertNotNull( $rules->match( 'x/secret/key.php', $this->dir . '/secret/key.php', false ) );
		self::assertNull( $rules->match( 'x/secret-not', $this->dir . '/secret-not', true ) );
	}

	public function test_parse_list_ignores_comments_and_blanks(): void {
		self::assertSame( array( 'a/', '*.log' ), ExclusionRules::parse_list( "# comment\n\na/\r\n  *.log  \n" ) );
	}

	// --- file scanner -------------------------------------------------------

	private function scan( array $roots, bool $yield_every_dir, array $excluded_files = array() ): array {
		$list    = $this->dir . '/../wpngm-list-' . bin2hex( random_bytes( 3 ) ) . '.jsonl';
		$scanner = new FileScanner( $roots, array(), $excluded_files, $list );
		$state   = $scanner->initial_state();
		$guard   = 0;
		while ( ! $state['done'] && $guard++ < 1000 ) {
			$state = json_decode( (string) json_encode( $scanner->step( $state, static fn() => $yield_every_dir ) ), true );
		}
		$lines = array_map( array( FileScanner::class, 'decode_line' ), file( $list ) ?: array() );
		unlink( $list );
		return array( $state, array_map( static fn( $l ) => $l['alias'] . '/' . $l['rel'], $lines ) );
	}

	public function test_scanner_is_deterministic_and_resumable(): void {
		$this->tree(
			array(
				'site/b.txt'            => 'b',
				'site/a/z.txt'          => 'z',
				'site/a/y/x.txt'        => 'x',
				'site/c/.git/HEAD'      => 'ref',
				'site/c/keep.txt'       => 'k',
				'site/cache/junk.tmp'   => 'j',
				'site/storage/back.zip' => 'nope',
			)
		);
		$rules = new ExclusionRules( array( '.git/', 'cache/' ), array( $this->dir . '/site/storage' ) );
		$roots = array( 'wp-content' => array( $this->dir . '/site', $rules ) );

		list( $one_shot, $files ) = $this->scan( $roots, false );
		list( $resumed, $files2 ) = $this->scan( $roots, true );

		self::assertSame( array( 'wp-content/b.txt', 'wp-content/a/z.txt', 'wp-content/a/y/x.txt', 'wp-content/c/keep.txt' ), $files );
		self::assertSame( $files, $files2, 'Yielding after every directory must produce the same list.' );
		self::assertSame( 3, $one_shot['excluded_count'] ); // .git, cache, storage
		self::assertSame( 4, $resumed['count'] );
		self::assertSame( 4, $resumed['bytes'] );
	}

	public function test_scanner_honours_excluded_files(): void {
		$this->tree( array( 'r/wp-config.php' => 'secret', 'r/index.php' => 'ok' ) );
		$roots     = array( 'core' => array( $this->dir . '/r', new ExclusionRules( array() ) ) );
		list( , $files ) = $this->scan( $roots, false, array( str_replace( '\\', '/', (string) realpath( $this->dir . '/r/wp-config.php' ) ) ) );
		self::assertSame( array( 'core/index.php' ), $files );
	}

	public function test_scanner_does_not_follow_links(): void {
		$this->tree( array( 'outside/secret.txt' => 's', 'root/real.txt' => 'r' ) );
		$link = $this->dir . '/root/escape';
		if ( ! @symlink( $this->dir . '/outside', $link ) ) { // phpcs:ignore
			// Windows without symlink privilege: use a junction, which is_link() also reports.
			exec( 'cmd /c mklink /J ' . escapeshellarg( str_replace( '/', '\\', $link ) ) . ' ' . escapeshellarg( str_replace( '/', '\\', $this->dir . '/outside' ) ) . ' 2>&1', $o, $code );
			if ( 0 !== $code ) {
				self::markTestSkipped( 'Cannot create links here.' );
			}
		}
		$roots                   = array( 'uploads' => array( $this->dir . '/root', new ExclusionRules( array() ) ) );
		list( $state, $files ) = $this->scan( $roots, false );
		self::assertSame( array( 'uploads/real.txt' ), $files );
		self::assertSame( 1, $state['skipped_count'] );
		self::assertStringContainsString( 'link', $state['skipped'][0]['reason'] );

		// Deleting the tree removes the link itself and never touches its target.
		BackupHandler::delete_tree( $this->dir . '/root' );
		self::assertDirectoryDoesNotExist( $this->dir . '/root' );
		self::assertFileExists( $this->dir . '/outside/secret.txt' );
	}

	// --- SQL literals --------------------------------------------------------

	public function test_quote_escapes_everything_that_breaks_a_line_or_literal(): void {
		self::assertSame( 'NULL', DatabaseExporter::quote( null ) );
		$q = DatabaseExporter::quote( "it's\\a\nb\r\0\x1a" );
		self::assertSame( "'it\\'s\\\\a\\nb\\r\\0\\Z'", $q );
		self::assertStringNotContainsString( "\n", $q );
		self::assertSame( '0x00ff', DatabaseExporter::quote( "\x00\xff", true ) );
		self::assertSame( "''", DatabaseExporter::quote( '', true ) );
		self::assertSame( '`we``ird`', DatabaseExporter::ident( 'we`ird' ) );
	}

	public function test_create_statement_is_collapsed_to_one_line(): void {
		self::assertSame( 'CREATE TABLE `t` ( `a` int, PRIMARY KEY (`a`) )', DatabaseExporter::single_line( "CREATE TABLE `t` (\n  `a` int,\r\n  PRIMARY KEY (`a`)\n)" ) );
	}
}
