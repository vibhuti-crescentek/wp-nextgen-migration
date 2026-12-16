<?php

declare(strict_types=1);

namespace WPNextGenMigration\Tests\Integration;

use WP_REST_Request;
use WPNextGenMigration\Admin\Admin;
use WPNextGenMigration\Scheduler\Job;
use WPNextGenMigration\Scheduler\MaintenanceHandler;

final class RestAndAdminTest extends IntegrationTestCase {

	public function test_routes_registered(): void {
		$routes = rest_get_server()->get_routes( 'wp-nextgen-migration/v1' );
		foreach ( array( '/status', '/jobs', '/jobs/(?P<id>\d+)', '/jobs/(?P<id>\d+)/cancel', '/maintenance', '/logs', '/audit', '/audit/verify', '/worker/run' ) as $r ) {
			$this->assertArrayHasKey( '/wp-nextgen-migration/v1' . $r, $routes );
		}
	}

	public function test_anonymous_and_low_privilege_users_are_rejected(): void {
		foreach ( array( array( 'GET', '/status' ), array( 'GET', '/logs' ), array( 'POST', '/maintenance' ), array( 'POST', '/audit/verify' ) ) as list( $m, $p ) ) {
			wp_set_current_user( 0 );
			$this->assertSame( 401, rest_do_request( new WP_REST_Request( $m, '/wp-nextgen-migration/v1' . $p ) )->get_status(), "anon $m $p" );
			wp_set_current_user( $this->user_with_role( 'editor' ) );
			$this->assertSame( 403, rest_do_request( new WP_REST_Request( $m, '/wp-nextgen-migration/v1' . $p ) )->get_status(), "editor $m $p" );
		}
	}

	public function test_admin_can_use_endpoints(): void {
		wp_set_current_user( $this->admin_id() );

		$status = rest_do_request( new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/status' ) );
		$this->assertSame( 200, $status->get_status() );
		$this->assertArrayHasKey( 'summary', $status->get_data() );

		$queued = rest_do_request( new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/maintenance' ) );
		$this->assertSame( 202, $queued->get_status() );
		$id = $queued->get_data()['job']['id'];
		$this->assertArrayNotHasKey( 'payload', $queued->get_data()['job'], 'Payloads are never exposed.' );

		$this->assertSame( 409, rest_do_request( new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/maintenance' ) )->get_status(), 'Duplicate maintenance rejected.' );

		$job = rest_do_request( new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/jobs/' . $id ) );
		$this->assertSame( Job::QUEUED, $job->get_data()['status'] );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/jobs/999999' ) )->get_status() );

		$cancel = rest_do_request( new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/jobs/' . $id . '/cancel' ) );
		$this->assertSame( 200, $cancel->get_status() );
		$this->c->get( 'runner' )->run( 10 );
		$this->assertSame( Job::CANCELLED, $this->c->get( 'jobs' )->find( $id )->status );
		$this->assertSame( 409, rest_do_request( new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/jobs/' . $id . '/cancel' ) )->get_status() );

		$verify = rest_do_request( new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/audit/verify' ) );
		$this->assertTrue( $verify->get_data()['valid'], $verify->get_data()['reason'] );

		$audit = new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/audit' );
		$audit->set_query_params( array( 'search' => 'job.cancel' ) );
		$this->assertNotEmpty( rest_do_request( $audit )->get_data() );
	}

	public function test_input_validation_rejects_bad_query(): void {
		wp_set_current_user( $this->admin_id() );
		$r = new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/logs' );
		$r->set_query_params( array( 'level' => 'nonsense' ) );
		$this->assertSame( 400, rest_do_request( $r )->get_status() );

		$r = new WP_REST_Request( 'GET', '/wp-nextgen-migration/v1/logs' );
		$r->set_query_params( array( 'per_page' => '100000' ) );
		$this->assertSame( 400, rest_do_request( $r )->get_status() );
	}

	public function test_rate_limit_returns_429(): void {
		wp_set_current_user( $this->admin_id() );
		$codes = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$codes[] = rest_do_request( new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/audit/verify' ) )->get_status();
		}
		$this->assertSame( array( 200, 200, 200, 200, 200, 429 ), $codes );
	}

	public function test_worker_endpoint_requires_secret(): void {
		$r = new WP_REST_Request( 'POST', '/wp-nextgen-migration/v1/worker/run' );
		$this->assertSame( 403, rest_do_request( $r )->get_status() );

		$r->set_header( 'X-WPNGM-Worker-Key', 'wrong' );
		$this->assertSame( 403, rest_do_request( $r )->get_status() );

		$this->c->get( 'jobs' )->create( MaintenanceHandler::TYPE, array() );
		$r->set_header( 'X-WPNGM-Worker-Key', $this->c->get( 'worker' )->cron_secret() );
		$ok = rest_do_request( $r );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertGreaterThanOrEqual( 1, $ok->get_data()['steps'] );
		$this->assertSame( 'server-cron', get_site_option( 'wpngm_worker_last_run' )['trigger'] );
	}

	public function test_loopback_signature(): void {
		$worker = $this->c->get( 'worker' );
		$ts     = (string) time();
		$this->assertSame( $worker->loopback_signature( $ts ), $worker->loopback_signature( $ts ) );
		$this->assertNotSame( $worker->loopback_signature( $ts ), $worker->loopback_signature( (string) ( time() + 1 ) ) );
	}

	/** Every admin page renders for an administrator without errors or notices. */
	public function test_admin_pages_render(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		wp_set_current_user( $this->admin_id() );
		$this->c->get( 'logger' )->warning( 'test', 'A <script>alert(1)</script> message' );
		$admin = new Admin( $this->c );

		$errors = array();
		set_error_handler(
			static function ( int $no, string $str, string $file, int $line ) use ( &$errors ): bool {
				if ( str_contains( $file, 'wp-nextgen-migration' ) ) {
					$errors[] = "$str in $file:$line";
				}
				return true;
			}
		);
		try {
			foreach ( array_keys( Admin::pages() ) as $slug ) {
				foreach ( 'wp-nextgen-migration-logs' === $slug ? array( array(), array( 'tab' => 'audit' ) ) : array( array() ) as $extra ) {
					$_GET = array( 'page' => $slug ) + $extra;
					ob_start();
					$admin->render();
					$html = (string) ob_get_clean();
					$this->assertStringContainsString( 'wpngm-header', $html, $slug );
					$this->assertStringNotContainsString( '<script>alert(1)</script>', $html, 'Output must be escaped.' );
				}
			}
		} finally {
			restore_error_handler();
			$_GET = array();
		}
		$this->assertSame( array(), $errors );
	}
	/** Without Pro: Lite sections only, every Lite page in one, and an Overview built from Lite data. */
	public function test_lite_sections_and_overview(): void {
		wp_set_current_user( $this->admin_id() );
		$groups = Admin::groups();
		$this->assertSame( array( 'overview', 'backup', 'migration', 'storage', 'automation', 'reports', 'license', 'settings' ), array_keys( $groups ) );
		$this->assertEqualsCanonicalizing( array_keys( Admin::pages() ), array_merge( ...array_values( array_column( $groups, 'pages' ) ) ) );
		$o = ( new \WPNextGenMigration\Admin\Overview( $this->c ) )->collect();
		$this->assertSame( array( 'readiness' ), array_column( $o['scores'], 'id' ) );
		$this->assertIsArray( $o['recommendations'] );
		$this->assertIsArray( $o['activity'] );
	}
}
