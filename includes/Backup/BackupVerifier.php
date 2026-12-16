<?php
/**
 * Resumable, end-to-end backup verification. A backup is only reported as
 * good after every check passes:
 *
 *  1. manifest   signature valid (HMAC, site key), format supported
 *  2. checksums  SHA-256 of every part file equals the signed manifest
 *  3. database   every segment decrypts + decompresses; every line is a
 *                complete statement; per-table row counts and the end marker
 *                match the manifest
 *  4. files      every tar segment decodes; each file's SHA-256 and size equal
 *                the signed index; counts match the manifest
 *  5. trailers   encrypted parts end with an authenticated final record
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Backup;

use WPNextGenMigration\Archive\PartReader;
use WPNextGenMigration\Archive\TarReader;
use WPNextGenMigration\Security\Keyring;
use WPNextGenMigration\Security\ManifestSigner;

final class BackupVerifier {

	private const HASH_READ = 8388608;

	public function __construct( private string $dir, private Keyring $keyring, private ManifestSigner $signer ) {
	}

	/** @return array<string, mixed> */
	public static function initial_state(): array {
		return array(
			'stage'   => 'manifest',
			'part'    => 0,
			'offset'  => 0,
			'hash'    => '',
			'seg'     => 0,
			'tar'     => null,
			'db'      => array( 'tables' => array(), 'statements' => 0, 'ended' => false ),
			'checked' => array( 'files' => 0, 'bytes' => 0, 'statements' => 0 ),
			'done'    => false,
		);
	}

	/**
	 * @param array<string, mixed> $state
	 * @param callable(): bool     $should_yield
	 * @return array<string, mixed>
	 * @throws VerificationException
	 */
	public function step( array $state, callable $should_yield ): array {
		$m     = Manifest::read( $this->dir, $this->signer );
		$parts = $m['parts'] ?? array();
		$names = array_keys( $parts );

		try {
			if ( 'manifest' === $state['stage'] ) {
				foreach ( $parts as $name => $p ) {
					if ( ! preg_match( '/^[a-z0-9.\-]+$/', (string) $name ) || ! is_file( $this->dir . '/' . $name ) ) {
						throw new VerificationException( sprintf( 'Archive part %s is missing.', $name ) );
					}
				}
				$state['stage'] = 'hash';
			}

			while ( 'hash' === $state['stage'] ) {
				if ( $state['part'] >= count( $names ) ) {
					$state['stage'] = 'database';
					$state['part']  = 0;
					break;
				}
				$name = $names[ $state['part'] ];
				$ctx  = '' === $state['hash'] ? hash_init( 'sha256' ) : unserialize( (string) base64_decode( $state['hash'], true ), array( 'allowed_classes' => array( \HashContext::class ) ) );
				$fh   = fopen( $this->dir . '/' . $name, 'rb' ); // phpcs:ignore
				fseek( $fh, (int) $state['offset'] );
				while ( ! feof( $fh ) ) {
					$buf = (string) fread( $fh, self::HASH_READ ); // phpcs:ignore
					hash_update( $ctx, $buf );
					$state['offset'] += strlen( $buf );
					if ( $should_yield() && ! feof( $fh ) ) {
						fclose( $fh ); // phpcs:ignore
						$state['hash'] = base64_encode( serialize( $ctx ) );
						return $state;
					}
				}
				fclose( $fh ); // phpcs:ignore
				$actual = hash_final( $ctx );
				if ( (int) $state['offset'] !== (int) $parts[ $name ]['size'] || ! hash_equals( (string) $parts[ $name ]['sha256'], $actual ) ) {
					throw new VerificationException( sprintf( 'Checksum mismatch for %s: the file is corrupt or was modified.', $name ) );
				}
				++$state['part'];
				$state['offset'] = 0;
				$state['hash']   = '';
			}

			if ( 'database' === $state['stage'] ) {
				$db = $this->descriptor( $m, 'database' );
				if ( $db ) {
					while ( $state['seg'] < count( $db['segments'] ) ) {
						$state = $this->verify_sql_segment( $m, $db, $state );
						++$state['seg'];
						if ( $should_yield() && $state['seg'] < count( $db['segments'] ) ) {
							return $state;
						}
					}
					$this->assert_sql_complete( $m, $state );
				}
				$state['stage'] = 'files';
				$state['seg']   = 0;
			}

			if ( 'files' === $state['stage'] ) {
				$tar   = $this->descriptor( $m, 'files' );
				$index = $this->descriptor( $m, 'index' );
				if ( $tar ) {
					if ( ! $index || count( $index['segments'] ) !== count( $tar['segments'] ) ) {
						throw new VerificationException( 'The file index does not match the file archive.' );
					}
					while ( $state['seg'] < count( $tar['segments'] ) ) {
						$state = $this->verify_files_segment( $m, $tar, $index, $state );
						++$state['seg'];
						if ( $should_yield() && $state['seg'] < count( $tar['segments'] ) ) {
							return $state;
						}
					}
					$reader = new TarReader( $state['tar'] );
					if ( ! $reader->finished() ) {
						throw new VerificationException( 'The file archive is incomplete (no end-of-archive marker).' );
					}
					if ( $reader->entries() !== (int) $m['files']['count'] || $reader->bytes() !== (int) $m['files']['bytes'] ) {
						throw new VerificationException( sprintf( 'The file archive holds %d files / %d bytes; the manifest expects %d / %d.', $reader->entries(), $reader->bytes(), $m['files']['count'], $m['files']['bytes'] ) );
					}
					$state['tar'] = null;
				}
				$state['stage'] = 'trailers';
			}

			if ( 'trailers' === $state['stage'] ) {
				foreach ( $names as $name ) {
					PartReader::verify_trailer( $this->descriptor( $m, $parts[ $name ]['role'] ), $this->keyring, Manifest::part_aad( (string) $m['uuid'], (string) $name ) );
				}
				$state['stage'] = 'done';
				$state['done']  = true;
			}
		} catch ( VerificationException $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			throw new VerificationException( 'Verification failed: ' . $e->getMessage(), 0, $e );
		}
		return $state;
	}

	/** @return array<string, mixed>|null */
	private function descriptor( array $m, string $role ): ?array {
		foreach ( $m['parts'] ?? array() as $name => $p ) {
			if ( $p['role'] === $role ) {
				return array(
					'name'      => $name,
					'file'      => $this->dir . '/' . $name,
					'segments'  => $p['segments'],
					'encrypted' => (bool) $p['encrypted'],
					'size'      => (int) $p['size'],
					'records'   => (int) $p['records'],
				);
			}
		}
		return null;
	}

	/** @param array<string, mixed> $state */
	private function verify_sql_segment( array $m, array $db, array $state ): array {
		$buffer = '';
		$aad    = Manifest::part_aad( (string) $m['uuid'], $db['name'] );
		PartReader::decode_segment(
			$db,
			(int) $state['seg'],
			$db['encrypted'] ? $this->keyring : null,
			function ( string $chunk ) use ( &$buffer, &$state ): void {
				$buffer .= $chunk;
				while ( false !== ( $nl = strpos( $buffer, "\n" ) ) ) {
					$this->check_sql_line( substr( $buffer, 0, $nl ), $state );
					$buffer = substr( $buffer, $nl + 1 );
				}
				if ( strlen( $buffer ) > 64 * 1048576 ) {
					throw new VerificationException( 'The database dump contains an over-long line.' );
				}
			},
			$aad
		);
		if ( '' !== $buffer ) {
			throw new VerificationException( 'A database dump segment ends in the middle of a statement.' );
		}
		return $state;
	}

	/** @param array<string, mixed> $state */
	private function check_sql_line( string $line, array &$state ): void {
		if ( $state['db']['ended'] ) {
			throw new VerificationException( 'The database dump has data after its end marker.' );
		}
		if ( preg_match( '/^-- WPMAI-TABLE-END `((?:[^`]|``)+)` rows=(\d+)$/', $line, $mm ) ) {
			$state['db']['tables'][ str_replace( '``', '`', $mm[1] ) ] = (int) $mm[2];
			return;
		}
		if ( preg_match( '/^-- WPMAI-END tables=(\d+) rows=(\d+)$/', $line, $mm ) ) {
			$state['db']['ended'] = array( (int) $mm[1], (int) $mm[2] );
			return;
		}
		if ( str_starts_with( $line, '--' ) || '' === $line ) {
			return;
		}
		if ( ! str_ends_with( $line, ';' ) ) {
			throw new VerificationException( 'The database dump contains an incomplete statement.' );
		}
		++$state['db']['statements'];
		++$state['checked']['statements'];
	}

	/** @param array<string, mixed> $state */
	private function assert_sql_complete( array $m, array $state ): void {
		if ( ! $state['db']['ended'] ) {
			throw new VerificationException( 'The database dump is incomplete (no end marker).' );
		}
		list( $tables, $rows ) = $state['db']['ended'];
		$expected_rows        = (int) $m['database']['total_rows'];
		if ( $rows !== $expected_rows || $tables !== count( $m['database']['tables'] ) ) {
			throw new VerificationException( 'The database dump totals do not match the manifest.' );
		}
		foreach ( $m['database']['rows'] as $table => $n ) {
			if ( ( $state['db']['tables'][ $table ] ?? -1 ) !== (int) $n ) {
				throw new VerificationException( sprintf( 'Row count for table %s does not match the manifest.', $table ) );
			}
		}
	}

	/** @param array<string, mixed> $state */
	private function verify_files_segment( array $m, array $tar, array $index, array $state ): array {
		// Index lines for files completed in this segment (written in the same step).
		$expected = array();
		$buffer   = '';
		PartReader::decode_segment(
			$index,
			(int) $state['seg'],
			$index['encrypted'] ? $this->keyring : null,
			static function ( string $chunk ) use ( &$buffer, &$expected ): void {
				$buffer .= $chunk;
				while ( false !== ( $nl = strpos( $buffer, "\n" ) ) ) {
					$row = json_decode( substr( $buffer, 0, $nl ), true );
					if ( ! is_array( $row ) || ! isset( $row['h'], $row['s'] ) ) {
						throw new VerificationException( 'The file index is corrupt.' );
					}
					$expected[] = $row;
					$buffer     = substr( $buffer, $nl + 1 );
				}
			},
			Manifest::part_aad( (string) $m['uuid'], $index['name'] )
		);
		if ( '' !== $buffer ) {
			throw new VerificationException( 'The file index is truncated.' );
		}

		$reader         = new TarReader( $state['tar'] );
		$pos            = 0;
		$reader->on_end = function ( array $entry ) use ( &$expected, &$pos, &$state ): void {
			$row  = $expected[ $pos ] ?? null;
			$name = $row ? ( isset( $row['p64'] ) ? (string) base64_decode( (string) $row['p64'], true ) : (string) $row['p'] ) : null;
			if ( null === $row || $name !== $entry['name'] || (int) $row['s'] !== $entry['size'] || ! hash_equals( (string) $row['h'], $entry['sha256'] ) ) {
				throw new VerificationException( sprintf( 'File "%s" in the archive does not match the signed index.', substr( (string) preg_replace( '/[^\x20-\x7E]/', '?', $entry['name'] ), 0, 200 ) ) );
			}
			++$pos;
			++$state['checked']['files'];
			$state['checked']['bytes'] += $entry['size'];
		};
		PartReader::decode_segment( $tar, (int) $state['seg'], $tar['encrypted'] ? $this->keyring : null, array( $reader, 'feed' ), Manifest::part_aad( (string) $m['uuid'], $tar['name'] ) );
		if ( $pos !== count( $expected ) ) {
			throw new VerificationException( 'The file index lists files that are not in the archive.' );
		}
		$state['tar'] = $reader->state();
		return $state;
	}
}
