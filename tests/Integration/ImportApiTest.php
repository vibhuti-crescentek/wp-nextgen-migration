<?php
/**
 * REST permissions and input validation for import and migration endpoints,
 * plus rendering of the Migration page.
 */

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WP_REST_Request;
use WPNextGenMigration\Database\Schema;

final class ImportApiTest extends IntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . Schema::table( 'imports' ) ); // phpcs:ignore
	}

	private function json( string $method, string $path, array $body = array() ): \WP_REST_Response {
		$r = new WP_REST_Request( $method, '/wp-nextgen-migration/v1' . $path );
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $r );
	}

	private function chunk( string $uuid, string $data, ?int $offset = 0, ?string $sha = null ): \WP_REST_Response {
		$r = new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/imports/' . $uuid . '/chunk' );
		$r->set_header( 'Content-Type', 'application/octet-stream' );
		if ( null !== $offset ) {
			$r->set_header( 'X-WPNGM-Offset', (string) $offset );
		}
		if ( null !== $sha ) {
			$r->set_header( 'X-WPNGM-Chunk-SHA256', $sha );
		}
		$r->set_body( $data );
		return rest_do_request( $r );
	}

	public function test_only_migration_capable_users_reach_the_endpoints(): void {
		wp_set_current_user( 0 );
		self::assertSame( 401, $this->json( 'GET', '/imports' )->get_status() );
		wp_set_current_user( $this->user_with_role( 'editor' ) );
		foreach ( array( array( 'GET', '/imports' ), array( 'POST', '/imports' ), array( 'GET', '/migration' ), array( 'POST', '/migration/undo' ), array( 'POST', '/migration/finalize' ), array( 'GET', '/imports/server-files' ) ) as list( $m, $p ) ) {
			self::assertSame( 403, $this->json( $m, $p )->get_status(), "$m $p" );
		}
		// The backup capability alone is not enough to migrate.
		$editor = get_user_by( 'id', $this->user_with_role( 'editor' ) );
		$editor->add_cap( 'wpngm_backup' );
		self::assertSame( 403, $this->json( 'POST', '/imports', array( 'filename' => 'a.tar', 'size' => 5000 ) )->get_status() );
		$editor->remove_cap( 'wpngm_backup' );
	}

	public function test_upload_validation(): void {
		wp_set_current_user( $this->admin_id() );
		self::assertSame( 400, $this->json( 'POST', '/imports', array( 'filename' => 'evil.php', 'size' => 5000 ) )->get_status() );
		self::assertSame( 400, $this->json( 'POST', '/imports', array( 'filename' => 'a.tar', 'size' => 10 ) )->get_status() );
		self::assertSame( 400, $this->json( 'POST', '/imports', array( 'filename' => 'a.tar' ) )->get_status() );

		$res = $this->json( 'POST', '/imports', array( 'filename' => '../../x.tar', 'size' => 4096 ) );
		self::assertSame( 201, $res->get_status() );
		$data = $res->get_data();
		self::assertSame( 'x.tar', basename( $data['filename'] ) );
		self::assertStringNotContainsString( '..', $data['filename'] );
		$uuid = $data['uuid'];

		$body = str_repeat( 'A', 2048 );
		self::assertSame( 400, $this->chunk( $uuid, $body, null, hash( 'sha256', $body ) )->get_status(), 'Offset header required.' );
		self::assertSame( 400, $this->chunk( $uuid, $body, 0, 'nothex' )->get_status(), 'Checksum header required.' );
		self::assertSame( 422, $this->chunk( $uuid, $body, 0, str_repeat( '0', 64 ) )->get_status(), 'Checksum mismatch.' );
		self::assertSame( 415, $this->chunk( $uuid, $body, 0, hash( 'sha256', $body ) )->get_status(), 'Not a package: rejected at the first chunk.' );
		self::assertSame( 400, $this->chunk( $uuid, str_repeat( 'A', 5000 ), 0, hash( 'sha256', str_repeat( 'A', 5000 ) ) )->get_status(), 'Beyond the declared size.' );
		self::assertSame( 404, $this->chunk( '00000000-0000-4000-8000-000000000000', $body, 0, hash( 'sha256', $body ) )->get_status() );
		self::assertSame( 0, $this->json( 'GET', '/imports/' . $uuid )->get_data()['received_bytes'] );

		self::assertSame( 200, $this->json( 'DELETE', '/imports/' . $uuid )->get_status() );
		self::assertSame( 404, $this->json( 'GET', '/imports/' . $uuid )->get_status() );
	}

	public function test_server_file_import_only_from_the_imports_folder(): void {
		wp_set_current_user( $this->admin_id() );
		foreach ( array( '../wpngm-keys/keyring.php', 'C:/Windows/win.ini', 'missing.tar', '/etc/passwd' ) as $name ) {
			self::assertContains( $this->json( 'POST', '/imports/server-files', array( 'name' => $name ) )->get_status(), array( 400, 404 ), $name );
		}
	}

	public function test_migration_endpoints_refuse_without_state_or_confirmation(): void {
		wp_set_current_user( $this->admin_id() );
		self::assertSame( 409, $this->json( 'POST', '/migration/undo' )->get_status() );
		self::assertSame( 409, $this->json( 'POST', '/migration/finalize' )->get_status() );
		self::assertSame( 404, $this->json( 'POST', '/backups/00000000-0000-4000-8000-000000000000/migration', array( 'confirm' => 'MIGRATE' ) )->get_status() );
		self::assertSame( 400, $this->json( 'POST', '/backups/00000000-0000-4000-8000-000000000000/migration', array( 'tables' => array( 'wp_posts; DROP TABLE x' ) ) )->get_status() );
		self::assertSame( 400, $this->json( 'POST', '/backups', array( 'passphrase' => 'short' ) )->get_status(), 'Weak passphrases are refused.' );
		self::assertSame( 400, $this->json( 'POST', '/backups', array( 'type' => 'custom', 'components' => array( 'config', 'database' ), 'passphrase' => 'purple-otter-42-sings' ) )->get_status(), 'Packages never include wp-config.php.' );
	}

	public function test_migration_page_renders(): void {
		wp_set_current_user( $this->admin_id() );
		$_GET['page'] = 'wp-nextgen-migration-migration';
		set_current_screen( 'toplevel_page_wp-nextgen-migration' );
		ob_start();
		( new \WPNextGenMigration\Admin\Admin( $this->c ) )->render();
		$html = (string) ob_get_clean();
		unset( $_GET['page'] );
		foreach ( array( 'create-package', 'upload-package', 'wpngm-upload-file', 'Migrate this site' ) as $needle ) {
			self::assertStringContainsString( $needle, $html );
		}
		self::assertStringNotContainsString( 'Notice:', $html );
		self::assertStringNotContainsString( 'Warning:', $html );
		self::assertStringNotContainsString( 'Fatal', $html );
	}
}
