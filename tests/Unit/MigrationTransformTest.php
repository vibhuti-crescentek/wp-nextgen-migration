<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPNextGenMigration\Backup\DatabaseExporter;
use WPNextGenMigration\Migration\SearchReplace;
use WPNextGenMigration\Migration\SqlRewriter;
use WPNextGenMigration\Security\CryptoException;
use WPNextGenMigration\Security\PassphraseKdf;
use WPNextGenMigration\Security\SecurityException;
use WPNextGenMigration\Security\ValidationException;

final class MigrationTransformTest extends TestCase {

	private function sr(): SearchReplace {
		return SearchReplace::for_sites(
			array( 'home' => 'http://old.test', 'siteurl' => 'http://old.test', 'abspath' => 'C:/www/old/', 'uploads_dir' => 'C:/www/old/wp-content/uploads' ),
			array( 'home' => 'https://new.example/sub', 'siteurl' => 'https://new.example/sub', 'abspath' => '/var/www/new/', 'uploads_dir' => '/var/www/new/wp-content/uploads' )
		);
	}

	// --- search & replace ----------------------------------------------------

	/** @return iterable<string, array{string, string}> */
	public function plain_cases(): iterable {
		yield 'url' => array( 'see http://old.test/page', 'see https://new.example/sub/page' );
		yield 'https variant' => array( 'https://old.test/x', 'https://new.example/sub/x' );
		yield 'protocol relative' => array( '<img src="//old.test/a.png">', '<img src="//new.example/sub/a.png">' );
		yield 'json escaped' => array( '{"u":"http:\/\/old.test\/a"}', '{"u":"https:\/\/new.example\/sub\/a"}' );
		yield 'url encoded' => array( '?r=http%3A%2F%2Fold.test%2Fa', '?r=https%3A%2F%2Fnew.example%2Fsub%2Fa' );
		yield 'windows path' => array( 'C:\\www\\old\\wp-content\\x', '/var/www/new\\wp-content\\x' );
		yield 'forward path' => array( 'C:/www/old/wp-content/uploads/a.jpg', '/var/www/new/wp-content/uploads/a.jpg' );
		yield 'untouched' => array( 'nothing here old.test', 'nothing here old.test' );
	}

	/** @dataProvider plain_cases */
	public function test_plain_replacements( string $in, string $out ): void {
		self::assertSame( $out, $this->sr()->replace( $in ) );
	}

	public function test_replacement_is_single_pass(): void {
		$sr = SearchReplace::for_sites( array( 'home' => 'http://a.test', 'siteurl' => 'http://a.test' ), array( 'home' => 'http://a.test/a.test', 'siteurl' => 'http://a.test/a.test' ) );
		self::assertSame( 'http://a.test/a.test/x', $sr->replace( 'http://a.test/x' ) );
	}

	public function test_serialized_values_keep_valid_lengths(): void {
		$data = array(
			'url'    => 'http://old.test/x',
			'n'      => 5,
			'f'      => 1.5,
			'b'      => true,
			'null'   => null,
			'ü'      => 'héllo http://old.test ✓',
			'nested' => array( 'u' => 'http://old.test', 'list' => array( 'http://old.test/1', 2 ) ),
			'http://old.test' => 'key is not rewritten',
		);
		$sr  = $this->sr();
		$out = unserialize( $sr->replace( serialize( $data ) ) );
		self::assertSame( 'https://new.example/sub/x', $out['url'] );
		self::assertSame( 'héllo https://new.example/sub ✓', $out['ü'] );
		self::assertSame( array( 'https://new.example/sub/1', 2 ), $out['nested']['list'] );
		self::assertArrayHasKey( 'http://old.test', $out );
		self::assertSame( 1.5, $out['f'] );
		self::assertNull( $out['null'] );
	}

	public function test_nested_serialized_strings_and_objects(): void {
		$obj      = new \stdClass();
		$obj->url = 'http://old.test/o';
		$inner    = serialize( array( 'deep' => 'http://old.test/d' ) );
		$value    = serialize( array( 'obj' => $obj, 'inner' => $inner ) );

		$out = $this->sr()->replace( $value );
		self::assertStringContainsString( 'O:8:"stdClass"', $out );
		$decoded = unserialize( $out, array( 'allowed_classes' => array( \stdClass::class ) ) );
		self::assertSame( 'https://new.example/sub/o', $decoded['obj']->url );
		self::assertSame( array( 'deep' => 'https://new.example/sub/d' ), unserialize( $decoded['inner'] ) );
	}

	public function test_broken_serialized_data_is_left_unchanged(): void {
		$sr     = $this->sr();
		$broken = 'a:1:{s:3:"url";s:99:"http://old.test";}';
		self::assertSame( $broken, $sr->replace( $broken ) );
		self::assertSame( 1, $sr->unparseable );
	}

	public function test_property_serialized_replace_equals_deep_replace(): void {
		mt_srand( 42 );
		$sr = $this->sr();
		for ( $i = 0; $i < 300; $i++ ) {
			$value    = $this->random_value( 0 );
			$expected = serialize( $this->deep_replace( $value, $sr ) );
			self::assertSame( $expected, $sr->replace( serialize( $value ) ), 'Case ' . $i );
		}
	}

	private function random_value( int $depth ) {
		$r = mt_rand( 0, $depth > 3 ? 4 : 6 );
		$strings = array( 'http://old.test/a', 'plain', '', 'x"y;z}', "multi\nline http://old.test", 'ü http://old.test/ä', 's:3:"abc";', '//old.test/p' );
		switch ( $r ) {
			case 0: return $strings[ mt_rand( 0, count( $strings ) - 1 ) ];
			case 1: return mt_rand( -100, 100 );
			case 2: return mt_rand( 0, 1 ) ? true : null;
			case 3: return mt_rand( 0, 1000 ) / 7;
			case 4: return serialize( array( 'in' => $strings[ mt_rand( 0, 7 ) ] ) );
			default:
				$arr = array();
				for ( $j = mt_rand( 0, 4 ); $j > 0; $j-- ) {
					$arr[ mt_rand( 0, 1 ) ? 'k' . $j : $j ] = $this->random_value( $depth + 1 );
				}
				return $arr;
		}
	}

	private function deep_replace( $v, SearchReplace $sr ) {
		if ( is_array( $v ) ) {
			return array_map( fn( $x ) => $this->deep_replace( $x, $sr ), $v );
		}
		if ( is_string( $v ) ) {
			// A serialized string inside is replaced structurally, like the real thing.
			if ( SearchReplace::looks_serialized( $v ) && false !== @unserialize( $v ) ) {
				return serialize( $this->deep_replace( unserialize( $v ), $sr ) );
			}
			return strtr( $v, $sr->pairs() );
		}
		return $v;
	}

	// --- SQL rewriter --------------------------------------------------------

	private function rewriter( ?SearchReplace $sr = null, ?array $only = null ): SqlRewriter {
		return new SqlRewriter( 'wp_', 'wpngmstg_', $sr, array( 'utf8mb4_0900_ai_ci' => 'utf8mb4_unicode_520_ci' ), array( 'posts' => array( 'guid' ) ), $only );
	}

	public function test_structure_statements_are_mapped_to_staging(): void {
		$r = $this->rewriter();
		self::assertSame( 'DROP TABLE IF EXISTS `wpngmstg_posts`;', $r->rewrite( 'DROP TABLE IF EXISTS `wp_posts`;' ) );
		$create = $r->rewrite( 'CREATE TABLE `wp_wc_log` ( `id` int, `p` int, CONSTRAINT `fk_x` FOREIGN KEY (`p`) REFERENCES `wp_wc_perm` (`id`) ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;' );
		self::assertStringStartsWith( 'CREATE TABLE `wpngmstg_wc_log` (', (string) $create );
		self::assertStringContainsString( 'REFERENCES `wpngmstg_wc_perm`', (string) $create );
		self::assertStringNotContainsString( 'fk_x', (string) $create );
		self::assertStringContainsString( 'utf8mb4_unicode_520_ci', (string) $create );
		self::assertSame( 'SET NAMES utf8mb4;', $r->rewrite( 'SET NAMES utf8mb4;' ) );
		self::assertNull( $r->rewrite( '-- WPMAI-TABLE `wp_posts`' ) );
		self::assertNull( $r->rewrite( 'DROP TABLE IF EXISTS `other_table`;' ), 'Tables without the site prefix are skipped.' );
	}

	/** @return iterable<string, array{string}> */
	public function forbidden(): iterable {
		yield 'delete' => array( 'DELETE FROM `wp_users`;' );
		yield 'set global' => array( 'SET GLOBAL general_log = 1;' );
		yield 'set password' => array( "SET PASSWORD = 'x';" );
		yield 'executable comment' => array( 'CREATE TABLE `wp_x` ( `a` int ) /*!50100 PARTITION BY HASH(a) */;' );
		yield 'data directory' => array( "CREATE TABLE `wp_x` ( `a` int ) DATA DIRECTORY='/tmp';" );
		yield 'create select' => array( 'CREATE TABLE `wp_x` ( `a` int ) SELECT * FROM mysql.user;' );
		yield 'function call' => array( 'INSERT INTO `wp_x` (`a`) VALUES (NOW());' );
		yield 'subquery' => array( 'INSERT INTO `wp_x` (`a`) VALUES ((SELECT user_pass FROM wp_users));' );
		yield 'chained statement' => array( "INSERT INTO `wp_x` (`a`) VALUES ('1'); DROP TABLE `wp_users`;" );
		yield 'unterminated' => array( "INSERT INTO `wp_x` (`a`) VALUES ('abc);" );
		yield 'column count' => array( "INSERT INTO `wp_x` (`a`,`b`) VALUES ('1');" );
		yield 'grant' => array( 'GRANT ALL ON *.* TO x;' );
	}

	/** @dataProvider forbidden */
	public function test_statements_the_exporter_never_writes_are_rejected( string $line ): void {
		$this->expectException( SecurityException::class );
		$this->rewriter( $this->sr() )->rewrite( $line );
	}

	/** @dataProvider forbidden */
	public function test_rejected_even_without_replacements( string $line ): void {
		$this->expectException( SecurityException::class );
		$this->rewriter( null )->rewrite( $line );
	}

	public function test_insert_values_are_replaced_and_requoted(): void {
		$values = array( "it's http://old.test/\\a\nb\0", serialize( array( 'u' => 'http://old.test/z' ) ), null, '42', 'http://old.test/?p=1' );
		$line   = 'INSERT INTO `wp_posts` (`post_content`,`meta`,`n`,`num`,`guid`) VALUES (' . implode( ',', array( DatabaseExporter::quote( $values[0] ), DatabaseExporter::quote( $values[1] ), 'NULL', '42', DatabaseExporter::quote( $values[4] ) ) ) . "),('x','y',NULL,-1.5e3,0x00ff);";
		$sr     = $this->sr();
		$out    = $this->rewriter( $sr )->rewrite( $line );
		$expect = 'INSERT INTO `wpngmstg_posts` (`post_content`,`meta`,`n`,`num`,`guid`) VALUES ('
			. DatabaseExporter::quote( $sr->replace( $values[0] ) ) . ','
			. DatabaseExporter::quote( serialize( array( 'u' => 'https://new.example/sub/z' ) ) ) . ',NULL,42,'
			. DatabaseExporter::quote( 'http://old.test/?p=1' ) . "),('x','y',NULL,-1.5e3,0x00ff);";
		self::assertSame( $expect, $out, 'guid must be left unchanged' );
	}

	public function test_no_replacement_passes_values_through_byte_for_byte(): void {
		$line = "INSERT INTO `wp_options` (`option_name`,`option_value`) VALUES ('a\\'b','c\\\\d'),('e',NULL);";
		self::assertSame( str_replace( '`wp_options`', '`wpngmstg_options`', $line ), $this->rewriter()->rewrite( $line ) );
	}

	public function test_table_selection(): void {
		$r = $this->rewriter( null, array( 'wp_posts' ) );
		self::assertNotNull( $r->rewrite( "INSERT INTO `wp_posts` (`a`) VALUES ('1');" ) );
		self::assertNull( $r->rewrite( "INSERT INTO `wp_users` (`a`) VALUES ('1');" ) );
	}

	// --- passphrase KDF ------------------------------------------------------

	public function test_pbkdf2_derivation_is_deterministic_and_bounded(): void {
		$params = array( 'alg' => 'pbkdf2-sha256', 'iter' => 100000, 'salt' => base64_encode( str_repeat( 's', 16 ) ) );
		$a      = PassphraseKdf::derive( 'correct horse battery', $params );
		self::assertSame( 32, strlen( $a ) );
		self::assertSame( $a, PassphraseKdf::derive( 'correct horse battery', $params ) );
		self::assertNotSame( $a, PassphraseKdf::derive( 'correct horse batterz', $params ) );
		self::assertSame( PassphraseKdf::keyring( $a )->active_id(), PassphraseKdf::keyring( $a )->active_id() );

		$this->expectException( CryptoException::class );
		PassphraseKdf::derive( 'x', array( 'alg' => 'pbkdf2-sha256', 'iter' => 900000000, 'salt' => $params['salt'] ) );
	}

	public function test_weak_passphrases_are_refused(): void {
		foreach ( array( 'short', 'aaaaaaaaaaaaaaaa', 'abababababababab' ) as $weak ) {
			try {
				PassphraseKdf::assert_strength( $weak );
				self::fail( "Accepted $weak" );
			} catch ( ValidationException $e ) {
				self::assertArrayHasKey( 'passphrase', $e->errors() );
			}
		}
		PassphraseKdf::assert_strength( 'purple-otter-42-sings' );
		self::assertTrue( true );
	}
}
