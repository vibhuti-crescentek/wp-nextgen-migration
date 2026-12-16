<?php
/**
 * Incremental tar parser. Feed it arbitrary byte chunks; it emits entry
 * start/data/end events and computes a SHA-256 per entry. Its state can be
 * exported between requests (an entry may span many segments).
 *
 * Only regular files and PAX headers are accepted; links, devices and other
 * types are rejected because this plugin never writes them.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Archive;

final class TarReader {

	private string $buf = '';
	private string $mode = 'header';
	private int $remaining = 0;
	private int $pad = 0;
	/** @var array{name: string, size: int, mtime: int, mode: int, pax: bool}|null */
	private ?array $entry = null;
	private ?\HashContext $hash = null;
	/** @var array<string, string> */
	private array $pax = array();
	private string $pax_body = '';
	private int $entries = 0;
	private int $bytes = 0;
	private int $zero_blocks = 0;

	/** @var callable|null */
	public $on_start = null;
	/** @var callable|null */
	public $on_data = null;
	/** @var callable|null */
	public $on_end = null;

	/** @param array<string, mixed>|null $state */
	public function __construct( ?array $state = null ) {
		if ( $state ) {
			$this->buf         = (string) base64_decode( $state['buf'], true );
			$this->mode        = $state['mode'];
			$this->remaining   = (int) $state['remaining'];
			$this->pad         = (int) $state['pad'];
			$this->entry       = $state['entry'];
			$this->pax         = $state['pax'];
			$this->pax_body    = (string) base64_decode( $state['pax_body'], true );
			$this->entries     = (int) $state['entries'];
			$this->bytes       = (int) $state['bytes'];
			$this->zero_blocks = (int) $state['zero_blocks'];
			if ( '' !== $state['hash'] ) {
				$h = unserialize( (string) base64_decode( $state['hash'], true ), array( 'allowed_classes' => array( \HashContext::class ) ) );
				if ( ! $h instanceof \HashContext ) {
					throw new ArchiveException( 'Corrupt tar reader state.' );
				}
				$this->hash = $h;
			}
		}
	}

	/** @return array<string, mixed> */
	public function state(): array {
		return array(
			'buf'         => base64_encode( $this->buf ),
			'mode'        => $this->mode,
			'remaining'   => $this->remaining,
			'pad'         => $this->pad,
			'entry'       => $this->entry,
			'pax'         => $this->pax,
			'pax_body'    => base64_encode( $this->pax_body ),
			'entries'     => $this->entries,
			'bytes'       => $this->bytes,
			'zero_blocks' => $this->zero_blocks,
			'hash'        => $this->hash ? base64_encode( serialize( $this->hash ) ) : '',
		);
	}

	public function finished(): bool {
		return 'end' === $this->mode;
	}

	public function entries(): int {
		return $this->entries;
	}

	public function bytes(): int {
		return $this->bytes;
	}

	public function feed( string $data ): void {
		$pos = 0;
		$len = strlen( $data );
		while ( $pos < $len ) {
			switch ( $this->mode ) {
				case 'end':
					if ( trim( substr( $data, $pos ), "\0" ) !== '' ) {
						throw new ArchiveException( 'Unexpected data after the end of the tar archive.' );
					}
					return;

				case 'header':
				case 'paxbody':
					$need       = 'header' === $this->mode ? Tar::BLOCK - strlen( $this->buf ) : $this->remaining;
					$take       = min( $need, $len - $pos );
					$this->buf .= substr( $data, $pos, $take );
					$pos       += $take;
					if ( 'paxbody' === $this->mode ) {
						$this->remaining -= $take;
						if ( 0 === $this->remaining ) {
							$this->parse_pax( $this->buf );
							$this->buf  = '';
							$this->mode = $this->pad > 0 ? 'pad' : 'header';
						}
					} elseif ( strlen( $this->buf ) === Tar::BLOCK ) {
						$block     = $this->buf;
						$this->buf = '';
						$this->header( $block );
					}
					break;

				case 'data':
					$take = min( $this->remaining, $len - $pos );
					$chunk = substr( $data, $pos, $take );
					$pos  += $take;
					$this->remaining -= $take;
					hash_update( $this->hash, $chunk );
					if ( $this->on_data ) {
						( $this->on_data )( $this->entry, $chunk );
					}
					if ( 0 === $this->remaining ) {
						$this->finish_entry();
					}
					break;

				case 'pad':
					$take       = min( $this->pad, $len - $pos );
					if ( trim( substr( $data, $pos, $take ), "\0" ) !== '' ) {
						throw new ArchiveException( 'Tar padding contains data.' );
					}
					$pos       += $take;
					$this->pad -= $take;
					if ( 0 === $this->pad ) {
						$this->mode = 'header';
					}
					break;
			}
		}
	}

	private function header( string $block ): void {
		if ( trim( $block, "\0" ) === '' ) {
			if ( ++$this->zero_blocks >= 2 ) {
				$this->mode = 'end';
			}
			return;
		}
		if ( $this->zero_blocks > 0 ) {
			throw new ArchiveException( 'Tar archive contains a stray empty block.' );
		}
		$stored = self::octal( substr( $block, 148, 8 ) );
		$sum    = 0;
		$check  = substr_replace( $block, '        ', 148, 8 );
		for ( $i = 0; $i < Tar::BLOCK; $i++ ) {
			$sum += ord( $check[ $i ] );
		}
		if ( $sum !== (int) $stored ) {
			throw new ArchiveException( 'Tar header checksum mismatch.' );
		}
		$type = $block[156];
		$size = self::octal( substr( $block, 124, 12 ) );
		$name = rtrim( substr( $block, 0, 100 ), "\0" );
		$pfx  = rtrim( substr( $block, 345, 155 ), "\0" );
		if ( '' !== $pfx ) {
			$name = $pfx . '/' . $name;
		}

		if ( 'x' === $type ) {
			if ( $size > 1048576 ) {
				throw new ArchiveException( 'PAX header is too large.' );
			}
			$this->mode      = 'paxbody';
			$this->remaining = $size;
			$this->pad       = strlen( Tar::padding( $size ) );
			if ( 0 === $size ) {
				$this->mode = 'header';
			}
			return;
		}
		if ( '0' !== $type && "\0" !== $type ) {
			throw new ArchiveException( sprintf( 'Unsupported tar entry type "%s".', $type ) );
		}
		if ( isset( $this->pax['path'] ) ) {
			$name = $this->pax['path'];
		}
		if ( isset( $this->pax['size'] ) ) {
			$size = (int) $this->pax['size'];
		}
		$this->pax   = array();
		$this->entry = array(
			'name'  => $name,
			'size'  => $size,
			'mtime' => self::octal( substr( $block, 136, 12 ) ),
			'mode'  => self::octal( substr( $block, 100, 8 ) ),
			'pax'   => false,
		);
		$this->hash  = hash_init( 'sha256' );
		if ( $this->on_start ) {
			( $this->on_start )( $this->entry );
		}
		$this->remaining = $size;
		$this->pad       = strlen( Tar::padding( $size ) );
		$this->mode      = 'data';
		if ( 0 === $size ) {
			$this->finish_entry();
		}
	}

	/** Strict octal header field (rejects garbage instead of guessing). */
	private static function octal( string $field ): int {
		$v = trim( $field, " \0" );
		if ( ! preg_match( '/^[0-7]{0,12}$/', $v ) ) {
			throw new ArchiveException( 'Invalid tar header (not a tar archive?).' );
		}
		return '' === $v ? 0 : (int) octdec( $v );
	}

	private function finish_entry(): void {
		$entry           = $this->entry;
		$entry['sha256'] = hash_final( $this->hash );
		$this->hash      = null;
		$this->entry     = null;
		++$this->entries;
		$this->bytes += $entry['size'];
		$this->mode   = $this->pad > 0 ? 'pad' : 'header';
		if ( $this->on_end ) {
			( $this->on_end )( $entry );
		}
	}

	private function parse_pax( string $body ): void {
		$pos = 0;
		while ( $pos < strlen( $body ) ) {
			$sp = strpos( $body, ' ', $pos );
			if ( false === $sp ) {
				throw new ArchiveException( 'Malformed PAX header.' );
			}
			$len = (int) substr( $body, $pos, $sp - $pos );
			if ( $len <= 0 || $pos + $len > strlen( $body ) ) {
				throw new ArchiveException( 'Malformed PAX record length.' );
			}
			$rec = substr( $body, $sp + 1, $len - ( $sp - $pos ) - 2 );
			$eq  = strpos( $rec, '=' );
			if ( false !== $eq ) {
				$this->pax[ substr( $rec, 0, $eq ) ] = substr( $rec, $eq + 1 );
			}
			$pos += $len;
		}
	}
}
