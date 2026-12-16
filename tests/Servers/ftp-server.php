<?php
/**
 * Tiny single-threaded FTP server for tests (plain FTP, passive mode only).
 * One client at a time (the adapter opens one control connection per step).
 * User "ftp" / password "ftp-pass". Commands: USER PASS TYPE PASV STOR APPE
 * RETR REST SIZE MKD DELE RNFR RNTO MLSD QUIT NOOP.
 *
 * Usage: php tests/Servers/ftp-server.php <port> <root-dir>
 */

declare(strict_types=1);

$port = (int) ( $argv[1] ?? 2121 );
$root = rtrim( str_replace( '\\', '/', (string) ( $argv[2] ?? sys_get_temp_dir() . '/wpngm-ftp' ) ), '/' );
@mkdir( $root, 0777, true );

$srv = stream_socket_server( 'tcp://127.0.0.1:' . $port, $errno, $err );
if ( ! $srv ) {
	fwrite( STDERR, "listen failed: $err\n" );
	exit( 1 );
}
fwrite( STDOUT, "ready\n" );

function ftp_reply( $c, string $line ): void {
	fwrite( $c, $line . "\r\n" );
}

function ftp_local( string $root, string $p ): ?string {
	$p = '/' . ltrim( str_replace( '\\', '/', $p ), '/' );
	if ( preg_match( '#(^|/)\.\.(/|$)#', $p ) ) {
		return null;
	}
	return $root . rtrim( $p, '/' );
}

while ( true ) {
	$c = @stream_socket_accept( $srv, -1 );
	if ( ! $c ) {
		continue;
	}
	ftp_reply( $c, '220 wpngm test ftp' );
	$authed = false;
	$user   = '';
	$pasv   = null;
	$rest   = 0;
	$rnfr   = null;
	while ( ( $line = fgets( $c ) ) !== false ) {
		$line = rtrim( $line, "\r\n" );
		$sp   = strpos( $line, ' ' );
		$cmd  = strtoupper( false === $sp ? $line : substr( $line, 0, $sp ) );
		$arg  = false === $sp ? '' : substr( $line, $sp + 1 );
		if ( ! $authed && ! in_array( $cmd, array( 'USER', 'PASS', 'QUIT' ), true ) ) {
			ftp_reply( $c, '530 Not logged in' );
			continue;
		}
		$open_data = static function () use ( &$pasv ) {
			if ( ! $pasv ) {
				return null;
			}
			$d = @stream_socket_accept( $pasv, 10 );
			fclose( $pasv );
			$pasv = null;
			return $d ?: null;
		};
		switch ( $cmd ) {
			case 'USER':
				$user = $arg;
				ftp_reply( $c, '331 Password required' );
				break;
			case 'PASS':
				$authed = 'ftp' === $user && 'ftp-pass' === $arg;
				ftp_reply( $c, $authed ? '230 Logged in' : '530 Login incorrect' );
				break;
			case 'TYPE':
			case 'NOOP':
				ftp_reply( $c, '200 OK' );
				break;
			case 'PASV':
				$pasv = stream_socket_server( 'tcp://127.0.0.1:0' );
				$p    = (int) substr( strrchr( stream_socket_get_name( $pasv, false ), ':' ), 1 );
				ftp_reply( $c, sprintf( '227 Entering Passive Mode (127,0,0,1,%d,%d)', intdiv( $p, 256 ), $p % 256 ) );
				break;
			case 'REST':
				$rest = (int) $arg;
				ftp_reply( $c, '350 Restarting at ' . $rest );
				break;
			case 'SIZE':
				$f = ftp_local( $root, $arg );
				if ( $f && is_file( $f ) ) {
					clearstatcache( true, $f );
					ftp_reply( $c, '213 ' . filesize( $f ) );
				} else {
					ftp_reply( $c, '550 No such file' );
				}
				break;
			case 'MKD':
				$f = ftp_local( $root, $arg );
				ftp_reply( $c, $f && ! file_exists( $f ) && @mkdir( $f ) ? '257 Created' : '550 Exists or cannot create' );
				break;
			case 'DELE':
				$f = ftp_local( $root, $arg );
				ftp_reply( $c, $f && is_file( $f ) && unlink( $f ) ? '250 Deleted' : '550 No such file' );
				break;
			case 'RNFR':
				$rnfr = ftp_local( $root, $arg );
				ftp_reply( $c, $rnfr && file_exists( $rnfr ) ? '350 Ready' : '550 No such file' );
				break;
			case 'RNTO':
				$t = ftp_local( $root, $arg );
				ftp_reply( $c, $rnfr && $t && @rename( $rnfr, $t ) ? '250 Renamed' : '550 Rename failed' );
				$rnfr = null;
				break;
			case 'STOR':
			case 'APPE':
				$f = ftp_local( $root, $arg );
				if ( ! $f || ! is_dir( dirname( $f ) ) ) {
					ftp_reply( $c, '553 Bad path' );
					break;
				}
				ftp_reply( $c, '150 Opening data connection' );
				$d = $open_data();
				if ( ! $d ) {
					ftp_reply( $c, '425 No data connection' );
					break;
				}
				$out = fopen( $f, 'STOR' === $cmd ? 'wb' : 'ab' );
				stream_copy_to_stream( $d, $out );
				fclose( $out );
				fclose( $d );
				ftp_reply( $c, '226 Transfer complete' );
				break;
			case 'RETR':
				$f = ftp_local( $root, $arg );
				if ( ! $f || ! is_file( $f ) ) {
					ftp_reply( $c, '550 No such file' );
					$rest = 0;
					break;
				}
				ftp_reply( $c, '150 Opening data connection' );
				$d = $open_data();
				if ( $d ) {
					$in = fopen( $f, 'rb' );
					fseek( $in, $rest );
					while ( ! feof( $in ) ) {
						$buf = fread( $in, 65536 );
						if ( false === @fwrite( $d, $buf ) ) {
							break; // Client closed early (chunked download).
						}
					}
					fclose( $in );
					@fclose( $d );
				}
				$rest = 0;
				ftp_reply( $c, '226 Transfer complete' );
				break;
			case 'MLSD':
				$f = ftp_local( $root, $arg );
				if ( ! $f || ! is_dir( $f ) ) {
					ftp_reply( $c, '550 No such directory' );
					break;
				}
				ftp_reply( $c, '150 Listing' );
				$d = $open_data();
				if ( $d ) {
					fwrite( $d, "type=cdir; .\r\n" );
					foreach ( array_diff( scandir( $f ), array( '.', '..' ) ) as $n ) {
						$fp = $f . '/' . $n;
						fwrite( $d, is_dir( $fp ) ? "type=dir; $n\r\n" : 'type=file;size=' . filesize( $fp ) . "; $n\r\n" );
					}
					fclose( $d );
				}
				ftp_reply( $c, '226 Listing complete' );
				break;
			case 'QUIT':
				ftp_reply( $c, '221 Bye' );
				break 2;
			default:
				ftp_reply( $c, '502 Not implemented' );
		}
	}
	@fclose( $c );
}
