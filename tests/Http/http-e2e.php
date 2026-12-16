<?php
/**
 * End-to-end test over real HTTP against a running, DISPOSABLE WordPress site
 * with the plugin installed (e.g. PHP's built-in server):
 *
 *   php tests/Http/http-e2e.php http://127.0.0.1:8089 admin <password>
 *
 * Acts like a browser + server cron: logs in, renders every plugin page,
 * uses the REST API with cookie + nonce, drives jobs through the server-cron
 * endpoint, downloads backups, uploads a package in chunks, restores, reads
 * the report, undoes and keeps. It changes the site: never run it on a real one.
 */

declare(strict_types=1);

require dirname( __DIR__, 2 ) . '/includes/autoload.php';

use WPNextGenMigration\Archive\TarReader;

[ , $base, $user, $pass ] = $argv + array( null, null, null, null );
if ( ! $base || ! $user || ! $pass ) {
	fwrite( STDERR, "usage: php http-e2e.php <base-url> <user> <password>\n" );
	exit( 2 );
}
$base   = rtrim( $base, '/' );
$jar    = tempnam( sys_get_temp_dir(), 'wpngm-cookies' );
$passed = 0;
$failed = array();

function http( string $method, string $url, array $opt = array() ): array {
	global $jar;
	$ch = curl_init( $url );
	$headers = array();
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER         => false,
			CURLOPT_TIMEOUT        => 180,
			CURLOPT_COOKIEJAR      => $opt['no_cookies'] ?? false ? '' : $jar,
			CURLOPT_COOKIEFILE     => $opt['no_cookies'] ?? false ? '' : $jar,
			CURLOPT_HTTPHEADER     => $opt['headers'] ?? array(),
			CURLOPT_FOLLOWLOCATION => $opt['follow'] ?? false,
			CURLOPT_HEADERFUNCTION => static function ( $ch, $line ) use ( &$headers ) {
				if ( str_contains( $line, ':' ) ) {
					[ $k, $v ]                          = explode( ':', $line, 2 );
					$headers[ strtolower( trim( $k ) ) ] = trim( $v );
				}
				return strlen( $line );
			},
		)
	);
	if ( isset( $opt['body'] ) ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $opt['body'] );
	}
	$body = (string) curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	curl_close( $ch );
	return array( $code, $body, $headers );
}

function check( string $name, bool $ok, string $detail = '' ): void {
	global $passed, $failed;
	if ( $ok ) {
		++$passed;
		echo "  ok   $name\n";
	} else {
		$failed[] = $name;
		echo "  FAIL $name " . substr( $detail, 0, 400 ) . "\n";
	}
}

$nonce = '';
function rest( string $method, string $route, ?array $json = null, array $extra = array(), bool $with_nonce = true, ?string $raw = null ): array {
	global $base, $nonce;
	[ $path, $query ] = array_pad( explode( '?', $route, 2 ), 2, '' );
	$headers          = $extra;
	if ( $with_nonce ) {
		$headers[] = 'X-WP-Nonce: ' . $nonce;
	}
	$opt = array( 'headers' => $headers );
	if ( null !== $json ) {
		$opt['headers'][] = 'Content-Type: application/json';
		$opt['body']      = json_encode( $json );
	} elseif ( null !== $raw ) {
		$opt['body'] = $raw;
	}
	[ $code, $body, $h ] = http( $method, $base . '/?rest_route=' . rawurlencode( $path ) . ( '' !== $query ? '&' . $query : '' ), $opt );
	return array( $code, json_decode( $body, true ), $h, $body );
}

$worker_key = '';
function run_worker_until( int $job_id, int $max = 200 ): array {
	global $worker_key;
	for ( $i = 0; $i < $max; $i++ ) {
		[ , $job ] = rest( 'GET', '/wp-nextgen-migration/v1/jobs/' . $job_id );
		if ( in_array( $job['status'] ?? '', array( 'completed', 'failed', 'cancelled' ), true ) ) {
			// Let anything it queued (rollback, etc.) run too.
			[ , $jobs ] = rest( 'GET', '/wp-nextgen-migration/v1/jobs', null, array(), true );
			$busy = array_filter( (array) $jobs, static fn( $j ) => in_array( $j['status'], array( 'queued', 'running' ), true ) );
			if ( ! $busy ) {
				return $job;
			}
		}
		rest( 'POST', '/wp-nextgen-migration/v1/worker/run', null, array( 'X-WPNGM-Worker-Key: ' . $worker_key ), false );
		// Jobs waiting on another job become runnable after a few seconds.
		usleep( 300000 );
	}
	return $job ?? array();
}

function page( string $slug ): string {
	global $base;
	[ $code, $html ] = http( 'GET', $base . '/wp-admin/admin.php?page=' . $slug );
	// Core notices unrelated to this plugin (e.g. no internet for update checks) are ignored.
	$plugin_error = preg_match( '/Fatal error|(?:Warning|Notice|Deprecated):[^\n]{0,600}wp-nextgen-migration/', $html );
	check( "page $slug renders (HTTP $code)", 200 === $code && str_contains( $html, 'wpngm' ) && ! $plugin_error, substr( strip_tags( $html ), 0, 300 ) );
	return $html;
}

echo "Login\n";
http( 'GET', $base . '/wp-login.php' );
[ $code ] = http( 'POST', $base . '/wp-login.php', array( 'body' => http_build_query( array( 'log' => $user, 'pwd' => $pass, 'wp-submit' => 'Log In', 'testcookie' => 1, 'redirect_to' => $base . '/wp-admin/' ) ), 'headers' => array( 'Cookie: wordpress_test_cookie=WP%20Cookie%20check' ) ) );
check( 'login redirects (302)', 302 === $code, (string) $code );

echo "Admin pages\n";
$dash = page( 'wp-nextgen-migration' );
preg_match( '/createNonceMiddleware\(\s*"([^"]+)"\s*\)/', $dash, $m );
$nonce = $m[1] ?? '';
check( 'REST nonce present on admin page', '' !== $nonce );
foreach ( array( 'wp-nextgen-migration-backups', 'wp-nextgen-migration-restore', 'wp-nextgen-migration-migration', 'wp-nextgen-migration-logs', 'wp-nextgen-migration-status' ) as $slug ) {
	page( $slug );
}
$settings = page( 'wp-nextgen-migration-settings' );
preg_match( '/X-WPNGM-Worker-Key: ([A-Za-z0-9_\-]+)/', html_entity_decode( $settings ), $m );
$worker_key = $m[1] ?? '';
check( 'server-cron key shown on Settings', '' !== $worker_key );

echo "Security over HTTP\n";
[ $code ] = rest( 'GET', '/wp-nextgen-migration/v1/backups', null, array(), false );
check( 'cookie without nonce is rejected (CSRF): 401', 401 === $code, (string) $code );
[ $code ] = http( 'GET', $base . '/?rest_route=/wp-nextgen-migration/v1/backups', array( 'no_cookies' => true ) );
check( 'anonymous request rejected: 401', 401 === $code, (string) $code );
[ $code ] = rest( 'POST', '/wp-nextgen-migration/v1/worker/run', null, array( 'X-WPNGM-Worker-Key: wrong' ), false );
check( 'wrong server-cron key rejected: 403', 403 === $code, (string) $code );
[ $code, $raw ] = http( 'GET', $base . '/wp-content/wpngm-storage/backups/', array( 'no_cookies' => true ) );
check( 'storage folder is not listable over HTTP', ! str_contains( (string) $raw, 'manifest' ), (string) $code );

echo "Backup over HTTP (server-cron worker)\n";
[ $code, $res ] = rest( 'POST', '/wp-nextgen-migration/v1/backups', array( 'type' => 'custom', 'components' => array( 'database', 'uploads' ), 'encrypt' => true, 'label' => 'http restore point' ) );
check( 'create backup: 202', 202 === $code, json_encode( $res ) );
$job = run_worker_until( (int) $res['job_id'] );
check( 'backup completed + verified via /worker/run', 'completed' === ( $job['status'] ?? '' ), json_encode( $job ) );
$restore_point = $res['backup']['uuid'];
[ $code ] = http( 'GET', $base . '/wp-content/wpngm-storage/backups/' . $restore_point . '/manifest.json', array( 'no_cookies' => true ) );
echo '  info direct GET of a backup manifest without login: HTTP ' . $code . ( 200 === $code ? ' (this server ignores .htaccess, like Nginx)' : '' ) . "
";
if ( 200 === $code ) {
	[ , $status ] = rest( 'GET', '/wp-nextgen-migration/v1/status?network=1' );
	$public        = array_values( array_filter( (array) ( $status['checks'] ?? array() ), static fn( $c ) => 'storage_public' === ( $c['id'] ?? '' ) ) );
	check( 'System Status does not claim the exposed storage is safe', isset( $public[0] ) && 'pass' !== $public[0]['status'], json_encode( $public ) );
	echo '  info System Status says: ' . ( $public[0]['status'] ?? '?' ) . ' - ' . ( $public[0]['value'] ?? $public[0]['detail'] ?? '' ) . "
";
}

echo "Download over HTTP\n";
$backups = page( 'wp-nextgen-migration-backups' );
preg_match( '#href="([^"]*action=wpngm_download_backup[^"]*uuid=' . preg_quote( $restore_point, '#' ) . '[^"]*)"#', $backups, $m );
check( 'download link on Backups page', isset( $m[1] ) );
[ $code, $tar, $h ] = http( 'GET', html_entity_decode( $m[1] ?? '' ) );
check( 'download: 200 application/x-tar', 200 === $code && str_contains( $h['content-type'] ?? '', 'x-tar' ), (string) $code . ' ' . ( $h['content-type'] ?? '' ) );
check( 'download: Content-Length matches body', (int) ( $h['content-length'] ?? -1 ) === strlen( $tar ), ( $h['content-length'] ?? '?' ) . ' vs ' . strlen( $tar ) );
$names          = array();
$reader         = new TarReader();
$reader->on_end = static function ( array $e ) use ( &$names ) {
	$names[] = $e['name'];
};
try {
	$reader->feed( $tar );
	check( 'download is a complete tar with manifest and parts', $reader->finished() && in_array( 'wpmai-backup-' . $restore_point . '/manifest.json', $names, true ) && count( $names ) >= 3, implode( ',', $names ) );
} catch ( \Throwable $e ) {
	check( 'download parses as tar', false, $e->getMessage() );
}
[ $code ] = http( 'GET', preg_replace( '/_wpnonce=[^&]+/', '_wpnonce=bad', html_entity_decode( $m[1] ?? '' ) ) );
check( 'download with a bad nonce is refused: 403', 403 === $code, (string) $code );

echo "Restore over HTTP\n";
$marker = 'HTTP DAMAGE ' . bin2hex( random_bytes( 4 ) ); // Unique per run: the test is repeatable.
[ , $prev ] = rest( 'GET', '/wp-nextgen-migration/v1/restore' );
if ( 'applied' === ( $prev['status'] ?? '' ) ) {
	rest( 'POST', '/wp-nextgen-migration/v1/restore/finalize' ); // Leftover from an interrupted earlier run.
}
[ $code, $post ] = rest( 'POST', '/wp/v2/posts', array( 'title' => $marker, 'status' => 'publish' ) );
check( 'created a post after the backup (core REST)', 201 === $code, (string) $code );
[ $code, $pre ] = rest( 'POST', '/wp-nextgen-migration/v1/backups/' . $restore_point . '/restore/preflight', array( 'pre_backup' => true ) );
check( 'restore preflight passes', 200 === $code && ! empty( $pre['ok'] ), json_encode( $pre ) );
[ $code ] = rest( 'POST', '/wp-nextgen-migration/v1/backups/' . $restore_point . '/restore', array( 'pre_backup' => true ) );
check( 'restore without confirmation: 400', 400 === $code, (string) $code );
[ $code, $res ] = rest( 'POST', '/wp-nextgen-migration/v1/backups/' . $restore_point . '/restore', array( 'pre_backup' => true, 'confirm' => 'RESTORE' ) );
check( 'restore queued with safety backup: 202', 202 === $code && ! empty( $res['pre_backup'] ), json_encode( $res ) );
$job = run_worker_until( (int) $res['job_id'] );
check( 'restore completed', 'completed' === ( $job['status'] ?? '' ), json_encode( $job ) );
[ $code, $found ] = rest( 'GET', '/wp/v2/posts?search=' . rawurlencode( $marker ) );
check( 'post created after the backup is gone (session still valid)', 200 === $code && 0 === count( (array) $found ), $code . ' ' . json_encode( $found ) );
$restore_html = page( 'wp-nextgen-migration-restore' );
preg_match( '#href="([^"]*action=wpngm_download_report[^"]*)"#', $restore_html, $m );
[ $code, $report_raw ] = http( 'GET', html_entity_decode( $m[1] ?? '' ) );
$report = json_decode( $report_raw, true );
check( 'restore report downloads as JSON with passed checks', 200 === $code && 'passed' === ( $report['operation']['report']['checks']['check_table'] ?? '' ), substr( $report_raw, 0, 300 ) );
check( 'report contains no DB password', ! str_contains( $report_raw, 'wpngm-test-pass' ) );

[ $code, $res ] = rest( 'POST', '/wp-nextgen-migration/v1/restore/undo' );
$job = run_worker_until( (int) ( $res['job_id'] ?? 0 ) );
check( 'undo completed', 'completed' === ( $job['status'] ?? '' ), json_encode( $job ) );
[ , $found ] = rest( 'GET', '/wp/v2/posts?search=' . rawurlencode( $marker ) );
check( 'undo brought the newer post back', 1 === count( (array) $found ), json_encode( $found ) );

echo "Package, chunked upload and import over HTTP\n";
[ $code, $res ] = rest( 'POST', '/wp-nextgen-migration/v1/backups', array( 'type' => 'database', 'passphrase' => 'http-e2e-passphrase-42' ) );
$job            = run_worker_until( (int) $res['job_id'] );
$pkg            = $res['backup']['uuid'];
check( 'migration package created', 'completed' === ( $job['status'] ?? '' ), json_encode( $job ) );
$backups = page( 'wp-nextgen-migration-backups' );
preg_match( '#href="([^"]*action=wpngm_download_backup[^"]*uuid=' . preg_quote( $pkg, '#' ) . '[^"]*)"#', $backups, $m );
[ , $tar ] = http( 'GET', html_entity_decode( $m[1] ?? '' ) );
[ $code ] = rest( 'DELETE', '/wp-nextgen-migration/v1/backups/' . $pkg . '?confirm_last=1' );
check( 'package deleted locally so it can be re-imported', 200 === $code, (string) $code );

[ $code, $imp ] = rest( 'POST', '/wp-nextgen-migration/v1/imports', array( 'filename' => 'package.tar', 'size' => strlen( $tar ) ) );
check( 'import session created: 201', 201 === $code, json_encode( $imp ) );
$chunk = 262144;
for ( $off = 0; $off < strlen( $tar ); $off += $chunk ) {
	$data              = substr( $tar, $off, $chunk );
	[ $code, $state ] = rest( 'POST', '/wp-nextgen-migration/v1/imports/' . $imp['uuid'] . '/chunk', null, array( 'Content-Type: application/octet-stream', 'X-WPNGM-Offset: ' . $off, 'X-WPNGM-Chunk-SHA256: ' . hash( 'sha256', $data ) ), true, $data );
	if ( 200 !== $code ) {
		break;
	}
}
check( 'all chunks accepted over HTTP', 200 === $code, (string) $code . ' ' . json_encode( $state ) );
check( 'server received every byte', ( $state['received_bytes'] ?? 0 ) === strlen( $tar ), json_encode( $state ) );
run_worker_until( (int) ( $state['job_id'] ?? 0 ) );
[ $code, $state ] = rest( 'POST', '/wp-nextgen-migration/v1/imports/' . $imp['uuid'] . '/unlock', array( 'passphrase' => 'wrong-passphrase-000' ) );
check( 'wrong passphrase refused: 422', 422 === $code, (string) $code );
[ $code, $state ] = rest( 'POST', '/wp-nextgen-migration/v1/imports/' . $imp['uuid'] . '/unlock', array( 'passphrase' => 'http-e2e-passphrase-42' ) );
check( 'unlocked: 202', 202 === $code, json_encode( $state ) );
run_worker_until( (int) ( $state['job_id'] ?? 0 ) );
[ , $state ] = rest( 'GET', '/wp-nextgen-migration/v1/imports/' . $imp['uuid'] );
check( 'imported package verified and ready', 'ready' === ( $state['status'] ?? '' ), json_encode( $state ) );

[ $code ] = rest( 'POST', '/wp-nextgen-migration/v1/restore/finalize' );
check( 'nothing to keep after undo: 409', 409 === $code, (string) $code );

echo "Schedules over HTTP\n";
[ $code, $s ] = rest( 'POST', '/wp-nextgen-migration/v1/schedules', array( 'name' => 'HTTP nightly', 'frequency' => 'daily', 'time' => '02:30', 'backup' => array( 'components' => array( 'database' ), 'encrypt' => true ), 'retention' => array( 'keep_last' => 3 ) ) );
check( 'schedule created: 201 with a next run', 201 === $code && ! empty( $s['next_run_at'] ), json_encode( $s ) );
[ $code, $run ] = rest( 'POST', '/wp-nextgen-migration/v1/schedules/' . (int) ( $s['id'] ?? 0 ) . '/run' );
check( 'run now: 202', 202 === $code, json_encode( $run ) );
$job = run_worker_until( (int) ( $run['job_id'] ?? 0 ) );
check( 'scheduled backup completed via server cron', 'completed' === ( $job['status'] ?? '' ), json_encode( $job ) );
[ , $list ] = rest( 'GET', '/wp-nextgen-migration/v1/schedules' );
$mine       = array_values( array_filter( (array) $list, static fn( $x ) => (int) $x['id'] === (int) $s['id'] ) );
check( 'schedule shows the completed run', 'completed' === ( $mine[0]['last_status'] ?? '' ), json_encode( $mine ) );
[ $code, $health ] = rest( 'GET', '/wp-nextgen-migration/v1/health' );
check( 'health endpoint reports measured status', 200 === $code && in_array( $health['status'] ?? '', array( 'pass', 'warn', 'fail' ), true ), json_encode( $health ) );
page( 'wp-nextgen-migration-backups' );
[ $code ] = rest( 'DELETE', '/wp-nextgen-migration/v1/schedules/' . (int) $s['id'] );
check( 'schedule deleted', 200 === $code, (string) $code );

echo "Remote storage over HTTP\n";
$remote_dir = str_replace( chr( 92 ), '/', sys_get_temp_dir() ) . '/wpngm-e2e-remote-' . bin2hex( random_bytes( 3 ) );
mkdir( $remote_dir );
[ $code, $d ] = rest( 'POST', '/wp-nextgen-migration/v1/storage', array( 'type' => 'local', 'name' => 'E2E disk', 'config' => array( 'path' => $remote_dir ), 'auto_sync' => false ) );
check( 'destination created: 201', 201 === $code && ! empty( $d['id'] ), json_encode( $d ) );
[ $code, $t ] = rest( 'POST', '/wp-nextgen-migration/v1/storage/' . (int) ( $d['id'] ?? 0 ) . '/test' );
check( 'connection test passes', 200 === $code && true === ( $t['ok'] ?? null ), json_encode( $t ) );
[ $code ] = rest( 'POST', '/wp-nextgen-migration/v1/storage', array( 'type' => 's3', 'name' => 'x' ), array(), false );
check( 'creating a destination without a nonce is refused', in_array( $code, array( 401, 403 ), true ), (string) $code );
[ , $blist ]  = rest( 'GET', '/wp-nextgen-migration/v1/backups?status=completed' );
$first        = is_array( $blist ) ? ( $blist[0]['uuid'] ?? '' ) : '';
[ $code, $cp ] = rest( 'POST', '/wp-nextgen-migration/v1/backups/' . $first . '/copies', array( 'destination_id' => (int) $d['id'] ) );
check( 'copy queued: 202', 202 === $code && ! empty( $cp['job_id'] ), json_encode( $cp ) );
$job = run_worker_until( (int) ( $cp['job_id'] ?? 0 ) );
check( 'copy uploaded by the worker', 'completed' === ( $job['status'] ?? '' ), json_encode( $job ) );
[ $code, $rb ] = rest( 'GET', '/wp-nextgen-migration/v1/storage/' . (int) $d['id'] . '/backups' );
check( 'remote listing shows the complete copy', 200 === $code && 1 === count( (array) $rb ) && true === ( $rb[0]['complete'] ?? null ) && $first === ( $rb[0]['uuid'] ?? '' ), json_encode( $rb ) );
[ $code ] = rest( 'POST', '/wp-nextgen-migration/v1/storage/' . (int) $d['id'] . '/backups/' . $rb[0]['site'] . '/' . $first . '/download' );
check( 'download of a backup that is still local is refused: 409', 409 === $code, (string) $code );
$html = page( 'wp-nextgen-migration-storage' );
check( 'storage page lists the destination', str_contains( $html, 'E2E disk' ) );
check( 'storage page shows no secrets', ! str_contains( $html, 'wpngm-test-pass' ) );
[ $code ] = rest( 'DELETE', '/wp-nextgen-migration/v1/storage/' . (int) $d['id'] . '/backups/' . $rb[0]['site'] . '/' . $first );
check( 'remote copy deleted', 200 === $code, (string) $code );
[ $code ] = rest( 'DELETE', '/wp-nextgen-migration/v1/storage/' . (int) $d['id'] );
check( 'destination removed', 200 === $code, (string) $code );
array_map( 'rmdir', array_reverse( array_filter( (array) glob( $remote_dir . '/{,*/,*/*/}*', GLOB_BRACE | GLOB_ONLYDIR ) ) ) );
@rmdir( $remote_dir );

@unlink( $jar );
printf( "\n%d passed, %d failed%s\n", $passed, count( $failed ), $failed ? ': ' . implode( '; ', $failed ) : '' );
exit( $failed ? 1 : 0 );
