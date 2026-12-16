<?php
/**
 * Shared helpers for adapters: path safety, chunk sizing, defaults.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

abstract class AbstractAdapter implements StorageAdapter {

	public const DEFAULT_CHUNK = 8388608;

	/** @param array<string, mixed> $config non-secret settings @param array<string, string> $secrets */
	public function __construct( protected array $config, protected array $secrets = array() ) {
	}

	protected function chunk(): int {
		return max( 5242880, min( 104857600, (int) ( $this->config['chunk_mb'] ?? 8 ) * 1048576 ) );
	}

	/** Validate and join a relative path under the configured root folder. */
	public static function clean( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		if ( '' === $path || str_contains( $path, "\0" ) || preg_match( '#(^|/)\.\.?(/|$)#', $path ) || preg_match( '#[\x00-\x1F\x7F]#', $path ) ) {
			throw new RemoteException( 'Invalid remote path.' );
		}
		return trim( (string) preg_replace( '#/+#', '/', $path ), '/' );
	}

	protected function full( string $remote ): string {
		$root = trim( (string) ( $this->config['root'] ?? 'wpngm-backups' ), '/' );
		$rel  = self::clean( $remote );
		return '' === $root ? $rel : $root . '/' . $rel;
	}

	protected function probe_name(): string {
		return '.wpngm-probe-' . bin2hex( random_bytes( 6 ) ) . '.txt';
	}

	public function capabilities(): array {
		return array( 'resume' => true, 'immutable' => false, 'usage' => false );
	}

	public function usage(): ?array {
		return null;
	}

	public function upload_abort( array $state ): void {
	}

	/** Generic test: write, read size, list, delete a probe file. */
	public function test(): void {
		$tmp = tempnam( sys_get_temp_dir(), 'wpngm' );
		file_put_contents( $tmp, 'wpngm connection test ' . gmdate( 'c' ) );
		$name = $this->probe_name();
		try {
			$s = $this->upload_start( $tmp, $name );
			for ( $i = 0; $i < 10 && empty( $s['done'] ); $i++ ) {
				$s = $this->upload_step( $s );
			}
			if ( $this->size( $name ) !== filesize( $tmp ) ) {
				throw new RemoteException( 'The test file was not stored correctly (size mismatch).' );
			}
			$this->delete( $name );
			if ( null !== $this->size( $name ) ) {
				throw new RemoteException( 'The test file could not be deleted (missing delete permission?).' );
			}
		} finally {
			@unlink( $tmp ); // phpcs:ignore
		}
	}

	/** @return array<string, mixed> */
	protected static function local_state( string $local, string $remote, array $extra = array() ): array {
		$size = @filesize( $local ); // phpcs:ignore
		if ( false === $size ) {
			throw new RemoteException( 'The local file to upload is missing.' );
		}
		return array( 'local' => $local, 'remote' => $remote, 'size' => (int) $size, 'offset' => 0, 'done' => false ) + $extra;
	}
}
