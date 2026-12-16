<?php
/**
 * A directory on this server (ideally another disk or a mounted volume)
 * as a backup destination. Copies in bounded chunks; resumable.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

use WPNextGenMigration\Core\Paths;
use WPNextGenMigration\Security\PathGuard;

final class LocalAdapter extends AbstractAdapter {

	private function base(): string {
		$dir = rtrim( str_replace( '\\', '/', (string) ( $this->config['path'] ?? '' ) ), '/' );
		if ( '' === $dir || ! is_dir( $dir ) || ! is_writable( $dir ) ) {
			throw new RemoteException( 'The folder does not exist or is not writable.' );
		}
		$real    = str_replace( '\\', '/', (string) realpath( $dir ) );
		$storage = str_replace( '\\', '/', (string) realpath( Paths::storage_root() ) );
		if ( '' !== $storage && ( $real === $storage || str_starts_with( $real . '/', $storage . '/' ) ) ) {
			throw new RemoteException( 'Choose a folder outside the plugin\'s own backup storage.' );
		}
		return $real;
	}

	private function abs( string $remote ): string {
		return ( new PathGuard( $this->base() ) )->resolve( $this->full( $remote ) );
	}

	public function upload_start( string $local, string $remote ): array {
		$dest = $this->abs( $remote );
		if ( ! is_dir( dirname( $dest ) ) && ! mkdir( dirname( $dest ), 0755, true ) ) { // phpcs:ignore
			throw new RemoteException( 'Unable to create the destination folder.' );
		}
		file_put_contents( $dest . '.part', '' ); // phpcs:ignore
		return self::local_state( $local, $remote, array( 'dest' => $dest ) );
	}

	public function upload_step( array $s ): array {
		$in  = fopen( $s['local'], 'rb' ); // phpcs:ignore
		$out = fopen( $s['dest'] . '.part', 'c+b' ); // phpcs:ignore
		if ( ! $in || ! $out ) {
			throw new RemoteException( 'Unable to copy the file.' );
		}
		fseek( $in, (int) $s['offset'] );
		ftruncate( $out, (int) $s['offset'] ); // Resume exactly at the committed offset.
		fseek( $out, (int) $s['offset'] );
		$copied = (int) stream_copy_to_stream( $in, $out, $this->chunk() );
		fflush( $out );
		fclose( $in ); // phpcs:ignore
		fclose( $out ); // phpcs:ignore
		$s['offset'] += $copied;
		if ( $s['offset'] >= $s['size'] ) {
			if ( ! @rename( $s['dest'] . '.part', $s['dest'] ) ) { // phpcs:ignore
				throw new RemoteException( 'Unable to finalize the copied file.' );
			}
			$s['done'] = true;
		} elseif ( 0 === $copied ) {
			throw new RemoteException( 'The local file shrank during the copy.' );
		}
		return $s;
	}

	public function upload_abort( array $s ): void {
		if ( ! empty( $s['dest'] ) ) {
			@unlink( $s['dest'] . '.part' ); // phpcs:ignore
		}
	}

	public function download_start( string $remote, string $local ): array {
		$src = $this->abs( $remote );
		if ( ! is_file( $src ) ) {
			throw new RemoteException( 'The file is missing at the destination.' );
		}
		file_put_contents( $local, '' ); // phpcs:ignore
		return array( 'src' => $src, 'local' => $local, 'size' => (int) filesize( $src ), 'offset' => 0, 'done' => false );
	}

	public function download_step( array $s ): array {
		$in  = fopen( $s['src'], 'rb' ); // phpcs:ignore
		$out = fopen( $s['local'], 'c+b' ); // phpcs:ignore
		fseek( $in, (int) $s['offset'] );
		ftruncate( $out, (int) $s['offset'] );
		fseek( $out, (int) $s['offset'] );
		$s['offset'] += (int) stream_copy_to_stream( $in, $out, $this->chunk() );
		fclose( $in ); // phpcs:ignore
		fclose( $out ); // phpcs:ignore
		$s['done'] = $s['offset'] >= $s['size'];
		return $s;
	}

	public function list( string $prefix ): array {
		$root = $this->base();
		$base = trim( (string) ( $this->config['root'] ?? 'wpngm-backups' ), '/' );
		$dir  = '' === $prefix ? rtrim( $root . '/' . $base, '/' ) : $root . '/' . $this->full( $prefix );
		$out  = array();
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			/** @var \SplFileInfo $f */
			if ( $f->isFile() && ! str_ends_with( $f->getFilename(), '.part' ) ) {
				$rel   = substr( str_replace( '\\', '/', $f->getPathname() ), strlen( $root ) + 1 );
				$out[] = array( 'path' => '' === $base ? $rel : substr( $rel, strlen( $base ) + 1 ), 'size' => (int) $f->getSize() );
			}
		}
		usort( $out, static fn( $a, $b ) => strcmp( $a['path'], $b['path'] ) );
		return $out;
	}

	public function delete( string $remote ): void {
		$p = $this->abs( $remote );
		if ( is_file( $p ) && ! @unlink( $p ) ) { // phpcs:ignore
			throw new RemoteException( 'Unable to delete the file.' );
		}
	}

	public function size( string $remote ): ?int {
		$p = $this->abs( $remote );
		clearstatcache( true, $p );
		return is_file( $p ) ? (int) filesize( $p ) : null;
	}

	public function usage(): ?array {
		$free  = @disk_free_space( $this->base() ); // phpcs:ignore
		$total = @disk_total_space( $this->base() ); // phpcs:ignore
		return false === $free || false === $total ? null : array( 'used' => (int) ( $total - $free ), 'total' => (int) $total );
	}

	public function capabilities(): array {
		return array( 'resume' => true, 'immutable' => false, 'usage' => true );
	}
}
