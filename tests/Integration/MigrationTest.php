<?php
/**
 * Real site-to-site migration: site A (this process: wp_ prefix,
 * http://localhost) creates a passphrase-protected package; site B (a second
 * disposable install: wpb_ prefix, http://newsite.test/sub, its own database
 * and folder) imports it over the chunked-upload API, migrates, undoes,
 * survives a failure after the table swap and a cancel mid-files, and
 * finally keeps the migration. Every site-B step runs in its own process.
 *
 * Requires WPNGM_WP_B_PATH (a second disposable install with the plugin).
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WPNextGenMigration\Backup\BackupHandler;
use WPNextGenMigration\Backup\PackageWriter;
use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Database\Schema;
use WPNextGenMigration\Scheduler\Job;

final class MigrationTest extends IntegrationTestCase {

	private const PASS = 'correct-horse-battery-staple-42';

	private static string $b_path = '';
	private static string $tar    = '';
	private static string $a_only_hash = '';

	public static function setUpBeforeClass(): void {
		self::$b_path = (string) getenv( 'WPNGM_WP_B_PATH' );
		if ( '' === self::$b_path || ! is_file( self::$b_path . '/wp-config.php' ) ) {
			self::markTestSkipped( 'Set WPNGM_WP_B_PATH to a second disposable WordPress install.' );
		}
	}

	/** Run one step on site B in a fresh process. */
	private static function b( string ...$args ): array {
		set_time_limit( 0 ); // Steps on site B can take minutes; this process only waits.
		$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/site-runner.php' );
		foreach ( $args as $a ) {
			$cmd .= ' ' . escapeshellarg( $a );
		}
		$env  = array_merge( getenv(), array( 'WPNGM_WP_PATH' => self::$b_path, 'WPNGM_I_UNDERSTAND_THIS_DB_IS_DISPOSABLE' => '1' ) );
		$proc = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, null, $env );
		$out  = stream_get_contents( $pipes[1] );
		$err  = stream_get_contents( $pipes[2] );
		proc_close( $proc );
		if ( ! preg_match( '/^WPNGM-RESULT: (.*)$/m', (string) $out, $m ) ) {
			self::fail( "Site B step '{$args[0]}' produced no result.\n" . substr( (string) $out, -3000 ) . "\n" . substr( (string) $err, -2000 ) );
		}
		$res = json_decode( $m[1], true );
		self::assertArrayNotHasKey( 'exception', $res, (string) ( $res['exception'] ?? '' ) );
		return $res;
	}

	private static function reset_site_b(): void {
		$db  = new \mysqli( '127.0.0.1', DB_USER, DB_PASSWORD, 'wpngm_site_b', (int) ( explode( ':', DB_HOST )[1] ?? 3306 ) );
		$res = $db->query( 'SHOW TABLES' );
		while ( $r = $res->fetch_row() ) {
			$db->query( 'DROP TABLE `' . $r[0] . '`' );
		}
		$db->close();
		foreach ( array( 'uploads', 'wpngm-storage', 'wpngm-keys' ) as $d ) {
			if ( is_dir( self::$b_path . '/wp-content/' . $d ) ) {
				BackupHandler::delete_tree( str_replace( '\\', '/', self::$b_path . '/wp-content/' . $d ) );
			}
		}
		$env  = array_merge( getenv(), array( 'WPNGM_WP_PATH' => self::$b_path ) );
		$proc = proc_open( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/install-wp.php' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, null, $env );
		$out  = stream_get_contents( $pipes[1] );
		proc_close( $proc );
		self::assertStringContainsString( 'Installed WordPress', (string) $out );
	}

	/** Site A content with URLs in every shape WordPress stores them. */
	private function build_site_a_package(): void {
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}fixture_custom" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}fixture_custom ( id bigint unsigned NOT NULL AUTO_INCREMENT, v text, PRIMARY KEY (id) ) DEFAULT CHARSET=utf8mb4" );
		for ( $i = 0; $i < 500; $i++ ) {
			$wpdb->insert( "{$wpdb->prefix}fixture_custom", array( 'v' => 0 === $i % 5 ? "link http://localhost/item/$i" : "row $i" ) );
		}
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_title IN ('MIGFIX POST')" );
		$post = wp_insert_post(
			array(
				'post_title'   => 'MIGFIX POST',
				'post_status'  => 'publish',
				'post_content' => 'Visit http://localhost/about and <img src="http://localhost/wp-content/uploads/mig/a.png"> or //localhost/x <!-- wp:image {"url":"http:\/\/localhost\/wp-content\/uploads\/mig\/a.png"} /-->',
			)
		);
		// Stored directly: wp_insert_post() would strip the JSON escaping backslashes.
		$wpdb->update( $wpdb->posts, array( 'post_content' => 'Visit http://localhost/about and <img src="http://localhost/wp-content/uploads/mig/a.png"> or //localhost/x <!-- wp:image {"url":"http:\/\/localhost\/wp-content\/uploads\/mig\/a.png"} /-->' ), array( 'ID' => $post ) );
		self::assertStringContainsString( 'http:\/\/localhost', (string) $wpdb->get_var( "SELECT post_content FROM {$wpdb->posts} WHERE ID = " . (int) $post ) );
		update_post_meta( $post, 'migfix_meta', array( 'url' => 'http://localhost/meta', 'nested' => array( 'img' => 'http://localhost/i.png', 'n' => 3 ) ) );
		update_option( 'migfix_option', array( 'home' => 'http://localhost', 'path' => str_replace( '\\', '/', ABSPATH ) . 'wp-content/uploads' ) );
		update_option( 'migfix_json', '{"u":"http:\/\/localhost\/x"}' );

		$up = wp_get_upload_dir()['basedir'];
		wp_mkdir_p( $up . '/mig' );
		file_put_contents( $up . '/mig/overwrite.txt', 'A version' );
		file_put_contents( $up . '/mig/a-only.bin', random_bytes( 2 * 1048576 + 5 ) );
		self::$a_only_hash     = hash_file( 'sha256', $up . '/mig/a-only.bin' );

		$this->c->get( 'settings' )->update( array( 'loopback_enabled' => false ) );
		wp_set_current_user( $this->admin_id() );
		$res    = $this->c->get( 'backup_service' )->request( array( 'type' => 'custom', 'components' => array( 'database', 'uploads', 'themes' ), 'passphrase' => self::PASS ), $this->admin_id() );
		$runner = $this->c->get( 'runner' );
		for ( $i = 0; $i < 20000 && ! $this->c->get( 'jobs' )->find( $res['job_id'] )->is_terminal(); $i++ ) {
			$runner->run( 0.05 );
		}
		$job = $this->c->get( 'jobs' )->find( $res['job_id'] );
		self::assertSame( Job::COMPLETED, $job->status, (string) $job->error );
		$row = $this->c->get( 'backups' )->find( (int) $res['backup']['id'] );
		self::assertTrue( $row['portable'] );

		$files     = $this->c->get( 'backup_service' )->files_for_download( $row['uuid'] );
		self::$tar = str_replace( '\\', '/', sys_get_temp_dir() ) . '/wpngm-package-' . $row['uuid'] . '.tar';
		$out       = fopen( self::$tar, 'wb' );
		self::assertTrue( PackageWriter::write( $row['uuid'], $files, $out ) );
		fclose( $out );
		self::assertSame( PackageWriter::length( $row['uuid'], $files ), filesize( self::$tar ) );
		// The manifest records the KDF parameters, never the passphrase or the key.
		$manifest = (string) file_get_contents( BackupHandler::backup_dir( $row['uuid'] ) . '/manifest.json' );
		self::assertStringContainsString( '"kdf"', $manifest );
		self::assertStringNotContainsString( self::PASS, $manifest );
	}

	public function test_site_to_site_migration_with_undo_failure_rollback_and_finalize(): void {
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( 'backups' ) );
		$this->build_site_a_package();
		self::reset_site_b();
		self::assertSame( Job::COMPLETED, self::b( 'baseline' )['backup'] );
		$before = self::b( 'inspect' );
		self::assertSame( 'http://newsite.test/sub', $before['home'] );
		self::assertSame( 'Site B', $before['blogname'] );
		self::assertSame( 1, $before['b_only_post'] );
		self::assertSame( 'B version', $before['files']['overwrite'] );

		// ---- Import over the chunked upload API.
		$imp = self::b( 'import', self::$tar, 'wrong-passphrase-123', self::PASS );
		self::assertSame( 'locked', $imp['extracted'] );
		self::assertSame( 'ready', $imp['status'], (string) $imp['error'] );
		self::assertContains( 'out_of_order:offset', $imp['events'] );
		self::assertContains( 'bad_checksum:chunk_checksum', $imp['events'] );
		self::assertContains( 'duplicate_ok', $imp['events'] );
		self::assertContains( 'wrong_passphrase:unauthenticated', $imp['events'] );
		self::assertTrue( $imp['backup']['verified'] );
		self::assertTrue( $imp['backup']['portable'] );
		self::assertSame( 'http://localhost', $imp['backup']['source'] );
		self::assertTrue( $imp['upload_gone'], 'The uploaded .tar is removed after extraction.' );
		$uuid = (string) $imp['backup_uuid'];

		$pre = self::b( 'preflight', $uuid );
		self::assertTrue( $pre['ok'], wp_json_encode( $pre['checks'] ) );
		self::assertContains( 'prefix', array_column( $pre['checks'], 'id' ) );

		// ---- Migrate.
		$mig = self::b( 'migrate', $uuid );
		self::assertSame( array( 'confirm' ), $mig['unconfirmed'] ?? null, 'Must refuse without typed confirmation.' );
		self::assertSame( Job::COMPLETED, $mig['status'], (string) $mig['error'] );
		self::assertSame( 'applied', $mig['state'] );

		$after = self::b( 'inspect' );
		self::assertSame( 'http://newsite.test/sub', $after['home'] );
		self::assertSame( 'http://newsite.test/sub', $after['siteurl'] );
		self::assertSame( 'WPNGM Test', $after['blogname'], 'Content comes from site A.' );
		self::assertSame( 0, $after['b_only_post'] );
		self::assertStringContainsString( 'http://newsite.test/sub/about', (string) $after['content'] );
		self::assertStringContainsString( '//newsite.test/sub/x', (string) $after['content'] );
		self::assertStringContainsString( 'http:\/\/newsite.test\/sub\/wp-content\/uploads\/mig\/a.png', (string) $after['content'] );
		self::assertStringNotContainsString( 'localhost', (string) $after['content'] );
		self::assertStringStartsWith( 'http://localhost/', (string) $after['guid'], 'GUIDs are never rewritten.' );
		self::assertSame( array( 'url' => 'http://newsite.test/sub/meta', 'nested' => array( 'img' => 'http://newsite.test/sub/i.png', 'n' => 3 ) ), $after['meta'] );
		self::assertSame( 'http://newsite.test/sub', $after['option']['home'] );
		self::assertStringStartsWith( str_replace( '\\', '/', self::$b_path ), $after['option']['path'], 'Paths are moved to site B.' );
		self::assertSame( '{"u":"http:\/\/newsite.test\/sub\/x"}', $after['json'] );
		self::assertTrue( $after['roles_key'] );
		self::assertFalse( $after['old_roles_key'] );
		self::assertTrue( $after['admin_has_caps'] );
		self::assertGreaterThan( 0, $after['cap_meta'] );
		self::assertSame( 0, $after['old_cap_meta'] );
		self::assertContains( 'wp-nextgen-migration/wp-nextgen-migration.php', $after['active_plugins'] );
		self::assertSame( 77, $after['retention'], 'Site B\'s plugin settings survive the migration.' );
		self::assertSame( 500, $after['custom_count'] );
		self::assertSame( 'A version', $after['files']['overwrite'] );
		self::assertSame( self::$a_only_hash, $after['files']['a_only'] );
		self::assertSame( 'B only', $after['files']['b_only'], 'Files not in the package are left alone.' );
		self::assertSame( 0, $after['files']['tmp_left'] );
		self::assertNotEmpty( $after['old_tables'], 'Previous tables are kept for undo.' );
		self::assertGreaterThan( 0, $after['jobs_table'], 'The plugin\'s own tables are untouched.' );

		// ---- Undo.
		$undo = self::b( 'undo' );
		self::assertSame( Job::COMPLETED, $undo['status'], (string) ( $undo['message'] ?? '' ) );
		$back = self::b( 'inspect' );
		self::assertSame( 'rolled_back', $back['state'] );
		self::assertSame( 1, $back['b_only_post'] );
		self::assertSame( $before['blogname'], $back['blogname'] );
		self::assertSame( 'B version', $back['files']['overwrite'] );
		self::assertNull( $back['files']['a_only'], 'Files the migration created are removed.' );
		self::assertSame( 'B only', $back['files']['b_only'] );
		self::assertSame( array(), $back['leftover_tables'] );
		self::assertSame( 0, $back['rollback_dirs'] );
		self::assertSame( 77, $back['retention'] );

		// ---- Failure AFTER the table swap: automatic rollback.
		$fail = self::b( 'migrate', $uuid, 'tamper' );
		self::assertSame( Job::FAILED, $fail['status'] );
		self::assertStringContainsString( 'Post-migration checks failed', (string) $fail['error'] );
		self::assertSame( 'rolled_back', $fail['state'] );
		$back = self::b( 'inspect' );
		self::assertSame( 1, $back['b_only_post'] );
		self::assertSame( 'B version', $back['files']['overwrite'] );
		self::assertSame( array(), $back['leftover_tables'] );

		// ---- Cancel in the middle of writing files: automatic rollback.
		$cancel = self::b( 'migrate', $uuid, 'cancel' );
		self::assertSame( Job::CANCELLED, $cancel['status'] );
		self::assertSame( 'rolled_back', $cancel['state'] );
		$back = self::b( 'inspect' );
		self::assertSame( 1, $back['b_only_post'] );
		self::assertSame( 'B version', $back['files']['overwrite'] );
		self::assertNull( $back['files']['a_only'] );
		self::assertSame( array(), $back['leftover_tables'] );
		self::assertSame( 0, $back['files']['tmp_left'] );

		// ---- Migrate again and keep it.
		self::assertSame( Job::COMPLETED, self::b( 'migrate', $uuid )['status'] );
		self::assertSame( 'finalized', self::b( 'finalize' )['state'] );
		$final = self::b( 'inspect' );
		self::assertSame( array(), $final['leftover_tables'] );
		self::assertSame( 0, $final['rollback_dirs'] );
		self::assertSame( 0, $final['b_only_post'] );
		self::assertSame( 'A version', $final['files']['overwrite'] );
		self::assertSame( 'http://newsite.test/sub', $final['home'] );

		@unlink( self::$tar );
	}
}
