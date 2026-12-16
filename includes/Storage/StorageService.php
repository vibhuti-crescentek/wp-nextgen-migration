<?php
/**
 * Remote storage: destination CRUD (secrets in the vault), connection
 * tests, queuing uploads/downloads, remote listing, remote retention and
 * deletion (respecting immutability locks), and the OAuth connect flow.
 *
 * Remote layout: <root>/<site-slug>/<backup-uuid>/<manifest.json|parts>.
 * The manifest is uploaded last, so its presence marks a complete copy.
 *
 * @package WPNextGenMigration
 */

declare(strict_types=1);

namespace WPNextGenMigration\Storage;

use WPNextGenMigration\Backup\BackupException;
use WPNextGenMigration\Backup\BackupRepository;
use WPNextGenMigration\Core\Clock;
use WPNextGenMigration\Core\Plugin;
use WPNextGenMigration\Import\ImportRepository;
use WPNextGenMigration\Logger\Logger;
use WPNextGenMigration\Scheduler\JobRepository;
use WPNextGenMigration\Scheduler\Worker;
use WPNextGenMigration\Security\CredentialVault;
use WPNextGenMigration\Security\ValidationException;

final class StorageService {

	private const COMMON = array(
		'root'     => array( 'type' => 'path', 'default' => 'wpngm-backups' ),
		'chunk_mb' => array( 'type' => 'int', 'min' => 5, 'max' => 100, 'default' => 8 ),
	);

	/**
	 * Destination types. "config" fields are stored in the table; "secrets"
	 * only in the encrypted vault and never returned by the API.
	 */
	public const TYPES = array(
		'local'    => array(
			'label'   => 'Folder on this server (e.g. a mounted backup disk)',
			'config'  => array( 'path' => array( 'type' => 'text', 'required' => true ) ),
			'secrets' => array(),
		),
		's3'       => array(
			'label'   => 'S3-compatible (Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, MinIO)',
			'config'  => array(
				'provider'      => array( 'type' => 'enum', 'values' => array( 'aws', 'r2', 'b2', 'wasabi', 'custom' ), 'default' => 'aws' ),
				'bucket'        => array( 'type' => 'text', 'required' => true ),
				'region'        => array( 'type' => 'text' ),
				'endpoint'      => array( 'type' => 'url' ),
				'account'       => array( 'type' => 'text' ),
				'path_style'    => array( 'type' => 'tristate' ),
				'storage_class' => array( 'type' => 'text' ),
				'lock_mode'     => array( 'type' => 'enum', 'values' => array( '', 'GOVERNANCE', 'COMPLIANCE' ), 'default' => '' ),
				'lock_days'     => array( 'type' => 'int', 'min' => 0, 'max' => 3650, 'default' => 0 ),
			),
			'secrets' => array( 'access_key' => true, 'secret_key' => true ),
		),
		'ftp'      => array(
			'label'   => 'FTP / FTPS',
			'config'  => array(
				'host'       => array( 'type' => 'host', 'required' => true ),
				'port'       => array( 'type' => 'int', 'min' => 1, 'max' => 65535, 'default' => 21 ),
				'tls'        => array( 'type' => 'bool', 'default' => true ),
				'verify_tls' => array( 'type' => 'bool', 'default' => true ),
			),
			'secrets' => array( 'user' => true, 'password' => true ),
		),
		'sftp'     => array(
			'label'   => 'SFTP (requires the PHP ssh2 extension)',
			'config'  => array(
				'host'        => array( 'type' => 'host', 'required' => true ),
				'port'        => array( 'type' => 'int', 'min' => 1, 'max' => 65535, 'default' => 22 ),
				'fingerprint' => array( 'type' => 'text' ),
			),
			'secrets' => array( 'user' => true, 'password' => false, 'private_key' => false, 'public_key' => false, 'passphrase' => false ),
		),
		'webdav'   => array(
			'label'   => 'WebDAV (Nextcloud, ownCloud, NAS)',
			'config'  => array( 'url' => array( 'type' => 'url', 'required' => true ) ),
			'secrets' => array( 'user' => true, 'password' => true ),
		),
		'gdrive'   => array(
			'label'   => 'Google Drive',
			'config'  => array( 'client_id' => array( 'type' => 'text', 'required' => true ) ),
			'secrets' => array( 'client_secret' => true ),
		),
		'dropbox'  => array(
			'label'   => 'Dropbox',
			'config'  => array( 'client_id' => array( 'type' => 'text', 'required' => true ) ),
			'secrets' => array( 'client_secret' => true ),
		),
		'onedrive' => array(
			'label'   => 'Microsoft OneDrive',
			'config'  => array( 'client_id' => array( 'type' => 'text', 'required' => true ) ),
			'secrets' => array( 'client_secret' => true ),
		),
	);

	private const OAUTH_TOKENS = array( 'access_token', 'refresh_token', 'expires_at' );

	/** @var array<string, StorageAdapter> test hook: type => adapter override */
	public static array $fake = array();

	public function __construct(
		private DestinationRepository $repo,
		private BackupRepository $backups,
		private ImportRepository $imports,
		private JobRepository $jobs,
		private CredentialVault $vault,
		private Logger $logger,
		private Clock $clock,
		private ?\Closure $worker = null
	) {
	}

	/** The worker is resolved lazily: job handlers depend on this service, and the worker on the handlers. */
	private function kick(): void {
		if ( $this->worker ) {
			$w = ( $this->worker )();
			if ( $w instanceof Worker ) {
				$w->kick();
			}
		}
	}

	public function register(): void {
		add_action( 'wpngm_backup_completed', array( $this, 'on_backup_completed' ) );
		add_filter( 'wpngm_backup_delete_blocked', array( $this, 'delete_blocked' ), 10, 2 );
		add_action( 'admin_post_wpngm_oauth', array( $this, 'oauth_callback_request' ) );
	}

	// ---- destinations ------------------------------------------------------

	/** @throws BackupException */
	public function get( int $id ): array {
		$d = $this->repo->find( $id );
		if ( ! $d ) {
			throw new BackupException( __( 'Storage destination not found.', 'wp-nextgen-migration' ), 404 );
		}
		return $d;
	}

	/** @return list<array<string, mixed>> */
	public function all(): array {
		return array_map( array( $this, 'to_public' ), $this->repo->all() );
	}

	/** API shape: config plus which secrets are set, never their values. */
	public function to_public( array $d ): array {
		$secrets = $this->secrets( (int) $d['id'] );
		$type    = self::TYPES[ $d['type'] ] ?? array( 'secrets' => array() );
		$d['secrets_set'] = array();
		foreach ( array_keys( $type['secrets'] ) as $k ) {
			$d['secrets_set'][ $k ] = '' !== (string) ( $secrets[ $k ] ?? '' );
		}
		$d['oauth']     = isset( OAuth::PROVIDERS[ $d['type'] ] );
		$d['connected'] = $d['oauth'] ? ! empty( $secrets['refresh_token'] ) : null;
		$d['label']     = self::TYPES[ $d['type'] ]['label'] ?? $d['type'];
		return $d;
	}

	/** @return array<string, string> */
	private function secrets( int $id ): array {
		$raw = $this->vault->get( 'dest.' . $id );
		return $raw ? (array) json_decode( $raw, true ) : array();
	}

	/** @param array<string, string> $secrets */
	private function save_secrets( int $id, array $secrets ): void {
		$this->vault->put( 'dest.' . $id, (string) wp_json_encode( $secrets ) );
	}

	/**
	 * Create or update a destination. Blank secret fields on update keep the
	 * stored value (secrets are never sent back to the browser to re-submit).
	 *
	 * @param array<string, mixed> $in
	 * @throws ValidationException|BackupException
	 */
	public function save( ?int $id, array $in ): array {
		$old  = null !== $id ? $this->get( $id ) : null;
		$type = $old ? (string) $old['type'] : (string) ( $in['type'] ?? '' );
		if ( ! isset( self::TYPES[ $type ] ) ) {
			throw new ValidationException( array( 'type' => __( 'Choose a storage type.', 'wp-nextgen-migration' ) ) );
		}
		$spec   = self::TYPES[ $type ];
		$errors = array();
		$name   = trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) );
		if ( '' === $name || strlen( $name ) > 191 ) {
			$errors['name'] = __( 'Enter a name (up to 191 characters).', 'wp-nextgen-migration' );
		}
		$config = array();
		$src    = (array) ( $in['config'] ?? array() );
		foreach ( $spec['config'] + self::COMMON as $key => $f ) {
			$has = array_key_exists( $key, $src );
			$v   = $has ? $src[ $key ] : ( $old['config'][ $key ] ?? ( $f['default'] ?? null ) );
			$res = self::field( $key, $f, $v );
			if ( is_string( $res ) && str_starts_with( $res, "\0" ) ) {
				$errors[ 'config.' . $key ] = substr( $res, 1 );
				continue;
			}
			if ( null !== $res ) {
				$config[ $key ] = $res;
			}
		}
		if ( 's3' === $type && ! empty( $config['lock_mode'] ) && empty( $config['lock_days'] ) ) {
			$errors['config.lock_days'] = __( 'Set how many days copies stay locked.', 'wp-nextgen-migration' );
		}
		if ( 's3' === $type && 'custom' === ( $config['provider'] ?? '' ) && empty( $config['endpoint'] ) ) {
			$errors['config.endpoint'] = __( 'A custom S3 provider needs an endpoint URL.', 'wp-nextgen-migration' );
		}
		if ( 's3' === $type && 'r2' === ( $config['provider'] ?? '' ) && empty( $config['account'] ) && empty( $config['endpoint'] ) ) {
			$errors['config.account'] = __( 'Cloudflare R2 needs your account ID.', 'wp-nextgen-migration' );
		}

		$secrets = $old ? $this->secrets( (int) $old['id'] ) : array();
		foreach ( $spec['secrets'] as $key => $required ) {
			$v = isset( $in['secrets'][ $key ] ) ? (string) $in['secrets'][ $key ] : '';
			if ( '' !== $v ) {
				if ( strlen( $v ) > 16384 || ( 'private_key' !== $key && 'public_key' !== $key && preg_match( '/[\x00-\x1F]/', $v ) ) ) {
					$errors[ 'secrets.' . $key ] = __( 'This value is not valid.', 'wp-nextgen-migration' );
					continue;
				}
				$secrets[ $key ] = $v;
			} elseif ( $required && empty( $secrets[ $key ] ) ) {
				$errors[ 'secrets.' . $key ] = __( 'This field is required.', 'wp-nextgen-migration' );
			}
		}
		if ( 'sftp' === $type && empty( $secrets['password'] ) && empty( $secrets['private_key'] ) ) {
			$errors['secrets.password'] = __( 'Enter a password or a private key.', 'wp-nextgen-migration' );
		}
		if ( $errors ) {
			throw new ValidationException( $errors );
		}
		if ( $old && isset( OAuth::PROVIDERS[ $type ] ) && ( $old['config']['client_id'] ?? '' ) !== $config['client_id'] ) {
			$secrets = array_diff_key( $secrets, array_flip( self::OAUTH_TOKENS ) ); // Different app: reconnect.
		}
		if ( $old && 'sftp' === $type && ( $old['config']['host'] ?? '' ) !== $config['host'] && ( $old['config']['fingerprint'] ?? '' ) === ( $config['fingerprint'] ?? '' ) ) {
			$config['fingerprint'] = ''; // A new host must be re-verified.
		}

		$row = array(
			'name'        => $name,
			'config'      => (string) wp_json_encode( $config ),
			'enabled'     => isset( $in['enabled'] ) ? ( $in['enabled'] ? 1 : 0 ) : ( $old ? $old['enabled'] : 1 ),
			'auto_sync'   => isset( $in['auto_sync'] ) ? ( $in['auto_sync'] ? 1 : 0 ) : ( $old ? $old['auto_sync'] : 0 ),
			'keep_remote' => isset( $in['keep_remote'] ) ? max( 0, min( 1000, (int) $in['keep_remote'] ) ) : ( $old ? $old['keep_remote'] : 0 ),
		);
		if ( $old ) {
			$this->repo->update( (int) $old['id'], $row );
			$id = (int) $old['id'];
		} else {
			$id = (int) $this->repo->create( $row + array( 'type' => $type ) )['id'];
		}
		$this->save_secrets( $id, $secrets );
		Plugin::audit( $old ? 'storage.update' : 'storage.create', 'success', 'destination', (string) $id, array( 'type' => $type, 'name' => $name ) );
		return $this->to_public( (array) $this->repo->find( $id ) );
	}

	/**
	 * Validate one config field. Returns the clean value, null to omit, or
	 * "\0message" on error.
	 *
	 * @param array<string, mixed> $f
	 * @param mixed                $v
	 * @return mixed
	 */
	private static function field( string $key, array $f, $v ) {
		$req = ! empty( $f['required'] );
		switch ( $f['type'] ) {
			case 'tristate': // null = provider default.
				return null === $v || '' === $v ? null : (bool) $v;
			case 'bool':
				return null === $v ? null : (bool) $v;
			case 'int':
				if ( null === $v || '' === $v ) {
					return $f['default'] ?? null;
				}
				if ( ! is_numeric( $v ) || (int) $v < $f['min'] || (int) $v > $f['max'] ) {
					/* translators: 1: min, 2: max */
					return "\0" . sprintf( __( 'Enter a number from %1$d to %2$d.', 'wp-nextgen-migration' ), $f['min'], $f['max'] );
				}
				return (int) $v;
			case 'enum':
				$v = (string) ( $v ?? '' );
				return in_array( $v, $f['values'], true ) ? $v : "\0" . __( 'Choose a valid option.', 'wp-nextgen-migration' );
		}
		$v = trim( (string) ( $v ?? '' ) );
		if ( '' === $v ) {
			return $req ? "\0" . __( 'This field is required.', 'wp-nextgen-migration' ) : ( 'path' === $f['type'] ? '' : null );
		}
		if ( strlen( $v ) > 1024 || preg_match( '/[\x00-\x1F\x7F]/', $v ) ) {
			return "\0" . __( 'This value is not valid.', 'wp-nextgen-migration' );
		}
		switch ( $f['type'] ) {
			case 'url':
				// Private/LAN hosts are allowed on purpose (NAS, MinIO): only administrators configure destinations.
				$p = wp_parse_url( $v );
				return is_array( $p ) && in_array( strtolower( (string) ( $p['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) && ! empty( $p['host'] ) && ! isset( $p['user'] ) && ! preg_match( '/\s/', $v )
					? $v : "\0" . __( 'Enter a valid http(s) URL.', 'wp-nextgen-migration' );
			case 'host':
				return preg_match( '/^[A-Za-z0-9]([A-Za-z0-9.\-]{0,251}[A-Za-z0-9])?$|^\[?[0-9a-fA-F:]+\]?$/', $v ) ? $v : "\0" . __( 'Enter a host name or IP address.', 'wp-nextgen-migration' );
			case 'path':
				try {
					return AbstractAdapter::clean( $v );
				} catch ( RemoteException $e ) {
					return "\0" . __( 'Enter a folder path without "..".', 'wp-nextgen-migration' );
				}
		}
		return sanitize_text_field( $v );
	}

	/** @throws BackupException */
	public function delete( int $id ): void {
		$d = $this->get( $id );
		// Remote files are left in place: removing a destination never deletes backups.
		$this->repo->delete( $id );
		$this->vault->delete( 'dest.' . $id );
		Plugin::audit( 'storage.delete', 'success', 'destination', (string) $id, array( 'type' => $d['type'], 'name' => $d['name'] ) );
	}

	public function adapter( array $d ): StorageAdapter {
		if ( isset( self::$fake[ $d['type'] ] ) ) {
			return self::$fake[ $d['type'] ];
		}
		$cfg = $d['config'];
		$sec = $this->secrets( (int) $d['id'] );
		switch ( $d['type'] ) {
			case 'local':
				return new LocalAdapter( $cfg, $sec );
			case 's3':
				return new S3Adapter( $cfg, $sec );
			case 'ftp':
				return new FtpAdapter( $cfg, $sec );
			case 'sftp':
				return new SftpAdapter( $cfg, $sec );
			case 'webdav':
				return new WebDavAdapter( $cfg, $sec );
		}
		$a = match ( $d['type'] ) {
			'gdrive'   => new GoogleDriveAdapter( $cfg, $sec ),
			'dropbox'  => new DropboxAdapter( $cfg, $sec ),
			'onedrive' => new OneDriveAdapter( $cfg, $sec ),
			default    => throw new RemoteException( 'Unknown storage type.' ),
		};
		$id         = (int) $d['id'];
		$a->persist = function ( array $secrets ) use ( $id ): void {
			$this->save_secrets( $id, $secrets ); // Keep refreshed/rotated tokens.
		};
		return $a;
	}

	/**
	 * Upload, size-check, list and delete a probe file; read usage.
	 * SFTP: the first successful test pins the server's host key.
	 *
	 * @return array{ok: bool, message: string, destination: array<string, mixed>}
	 */
	public function test( int $id ): array {
		$d = $this->get( $id );
		$a = $this->adapter( $d );
		$u = array( 'last_test_at' => $this->clock->mysql() );
		try {
			if ( $a instanceof SftpAdapter && empty( $d['config']['fingerprint'] ) ) {
				try {
					$a->test();
				} finally {
					if ( $a->seen_fingerprint ) {
						$d['config']['fingerprint'] = $a->seen_fingerprint;
						$u['config']                = (string) wp_json_encode( $d['config'] );
					}
				}
			} else {
				$a->test();
			}
			$usage = null;
			try {
				$usage = $a->usage();
			} catch ( RemoteException $e ) {
				unset( $e ); // Usage is informational.
			}
			$u += array(
				'last_status' => 'ok',
				'last_error'  => null,
				'usage_used'  => $usage['used'] ?? null,
				'usage_total' => $usage['total'] ?? null,
			);
			$ok  = true;
			$msg = __( 'Connection works: a test file was uploaded, checked and deleted.', 'wp-nextgen-migration' );
		} catch ( RemoteException $e ) {
			$u  += array( 'last_status' => 'error', 'last_error' => $e->getMessage() );
			$ok  = false;
			$msg = $e->getMessage();
		}
		$this->repo->update( $id, $u );
		Plugin::audit( 'storage.test', $ok ? 'success' : 'failure', 'destination', (string) $id, $ok ? array() : array( 'error' => $msg ) );
		return array( 'ok' => $ok, 'message' => $msg, 'destination' => $this->to_public( (array) $this->repo->find( $id ) ) );
	}

	// ---- copies ------------------------------------------------------------

	public static function site_slug(): string {
		$u    = wp_parse_url( home_url() );
		$slug = strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', ( $u['host'] ?? 'site' ) . ( $u['path'] ?? '' ) ) );
		/** Folder name for this site's backups at remote destinations. */
		$slug = (string) apply_filters( 'wpngm_storage_site_slug', trim( $slug, '-' ) );
		return AbstractAdapter::clean( '' === $slug ? 'site' : $slug );
	}

	public static function remote_prefix( string $backup_uuid, ?string $site = null ): string {
		return ( $site ?? self::site_slug() ) . '/' . $backup_uuid;
	}

	/**
	 * Queue an upload of a completed backup to a destination.
	 *
	 * @throws BackupException
	 */
	public function queue_upload( string $backup_uuid, int $dest_id, int $user_id ): array {
		$d = $this->get( $dest_id );
		$b = $this->backups->find_by_uuid( $backup_uuid );
		if ( ! $b || BackupRepository::COMPLETED !== $b['status'] ) {
			throw new BackupException( __( 'Only completed backups can be copied to storage.', 'wp-nextgen-migration' ), 409 );
		}
		if ( ! $d['enabled'] ) {
			throw new BackupException( __( 'This destination is disabled.', 'wp-nextgen-migration' ), 409 );
		}
		$old = $this->repo->copy( $backup_uuid, $dest_id );
		if ( $old && in_array( $old['status'], array( DestinationRepository::COPY_QUEUED, DestinationRepository::COPY_UPLOADING ), true ) ) {
			throw new BackupException( __( 'This backup is already being copied there.', 'wp-nextgen-migration' ), 409 );
		}
		$copy = $this->repo->put_copy(
			$backup_uuid,
			$dest_id,
			array(
				'backup_id'   => (int) $b['id'],
				'status'      => DestinationRepository::COPY_QUEUED,
				'remote_path' => self::remote_prefix( $backup_uuid ),
				'error'       => null,
			)
		);
		$job = $this->jobs->create( UploadHandler::TYPE, array( 'copy_id' => $copy['id'] ), $user_id, 20, 5 );
		$this->repo->update_copy( (int) $copy['id'], array( 'job_id' => $job->id ) );
		$this->logger->info( 'storage', sprintf( 'Copy of backup %s to "%s" queued.', $backup_uuid, $d['name'] ), array( 'job_id' => $job->id ) );
		$this->kick();
		return (array) $this->repo->copy_by_id( (int) $copy['id'] );
	}

	/** Auto-sync: copy each newly completed backup to destinations that ask for it. */
	public function on_backup_completed( array $backup ): void {
		foreach ( $this->repo->all() as $d ) {
			if ( $d['enabled'] && $d['auto_sync'] ) {
				try {
					$this->queue_upload( (string) $backup['uuid'], (int) $d['id'], 0 );
				} catch ( \Throwable $e ) {
					$this->logger->error( 'storage', sprintf( 'Could not queue the copy to "%s": %s', $d['name'], $e->getMessage() ) );
				}
			}
		}
	}

	/** Local deletion waits for running uploads (they read the files). */
	public function delete_blocked( string $reason, array $backup ): string {
		if ( '' === $reason && $this->repo->has_active_upload( (string) $backup['uuid'] ) ) {
			return __( 'This backup is being copied to remote storage. Wait for the copy to finish or cancel it first.', 'wp-nextgen-migration' );
		}
		return $reason;
	}

	/** Remote copies of a backup, with destination names. @return list<array<string, mixed>> */
	public function copies( string $backup_uuid ): array {
		$names = array_column( $this->repo->all(), 'name', 'id' );
		return array_map(
			static fn( $c ) => $c + array( 'destination_name' => $names[ $c['destination_id'] ] ?? '' ),
			$this->repo->copies_for_backup( $backup_uuid )
		);
	}

	/**
	 * Backups present at a destination, grouped from the remote listing.
	 *
	 * @return list<array{site: string, uuid: string, size: int, files: int, complete: bool, local: bool, own: bool, locked_until: ?string}>
	 * @throws BackupException
	 */
	public function remote_backups( int $dest_id ): array {
		$d = $this->get( $dest_id );
		try {
			$items = $this->adapter( $d )->list( '' );
		} catch ( RemoteException $e ) {
			throw new BackupException( $e->getMessage(), 502 );
		}
		$own = self::site_slug();
		$out = array();
		foreach ( $items as $it ) {
			if ( ! preg_match( '#^([^/]+)/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/([^/]+)$#', $it['path'], $m ) ) {
				continue;
			}
			$k = $m[1] . '/' . $m[2];
			if ( ! isset( $out[ $k ] ) ) {
				$copy      = $this->repo->copy( $m[2], $dest_id );
				$out[ $k ] = array(
					'site'         => $m[1],
					'uuid'         => $m[2],
					'size'         => 0,
					'files'        => 0,
					'complete'     => false,
					'local'        => null !== $this->backups->find_by_uuid( $m[2] ),
					'own'          => $m[1] === $own,
					'locked_until' => $copy['locked_until'] ?? null,
					'uploaded_at'  => $copy['uploaded_at'] ?? null,
				);
			}
			$out[ $k ]['size'] += (int) $it['size'];
			++$out[ $k ]['files'];
			if ( 'manifest.json' === $m[3] ) {
				$out[ $k ]['complete'] = true;
			}
		}
		$out = array_values( $out );
		usort( $out, static fn( $a, $b ) => strcmp( (string) $b['uploaded_at'], (string) $a['uploaded_at'] ) ?: strcmp( $a['uuid'], $b['uuid'] ) );
		return $out;
	}

	/**
	 * Download a remote backup into an import, which then goes through the
	 * normal unlock + full verification before it can be restored.
	 *
	 * @throws BackupException
	 */
	public function queue_download( int $dest_id, string $site, string $backup_uuid, int $user_id ): array {
		$d = $this->get( $dest_id );
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $backup_uuid ) || ! preg_match( '/^[a-z0-9][a-z0-9\-]{0,190}$/', $site ) ) {
			throw new BackupException( __( 'Invalid remote backup.', 'wp-nextgen-migration' ), 400 );
		}
		if ( $this->backups->find_by_uuid( $backup_uuid ) ) {
			throw new BackupException( __( 'This backup is already on this site; restore it from the Backups list.', 'wp-nextgen-migration' ), 409, 'duplicate' );
		}
		$row = $this->imports->create(
			array(
				'source'      => 'cloud',
				'status'      => ImportRepository::EXTRACTING,
				'filename'    => substr( $d['name'] . ': ' . $site . '/' . $backup_uuid, 0, 255 ),
				'backup_uuid' => $backup_uuid,
				'created_by'  => $user_id,
			)
		);
		$job = $this->jobs->create( DownloadHandler::TYPE, array( 'import_id' => (int) $row['id'], 'destination_id' => $dest_id, 'prefix' => self::remote_prefix( $backup_uuid, $site ) ), $user_id, 10, 5 );
		$this->imports->update( (int) $row['id'], array( 'job_id' => $job->id ) );
		Plugin::audit( 'storage.download', 'success', 'destination', (string) $dest_id, array( 'backup' => $backup_uuid, 'site' => $site ) );
		$this->kick();
		return (array) $this->imports->find( (int) $row['id'] );
	}

	/**
	 * Delete a backup's files at a destination.
	 *
	 * @throws BackupException When the copy is still locked (immutable).
	 */
	public function delete_remote( int $dest_id, string $site, string $backup_uuid, string $why = 'manual' ): void {
		/**
		 * Return a non-empty reason to refuse deleting a remote copy (e.g. a
		 * security incident freezes all backup deletion).
		 *
		 * @param string $reason
		 * @param string $backup_uuid
		 * @param int    $dest_id
		 * @param string $why manual|retention|…
		 */
		$blocked = (string) apply_filters( 'wpngm_remote_delete_blocked', '', $backup_uuid, $dest_id, $why );
		if ( '' !== $blocked ) {
			Plugin::audit( 'storage.delete_copy', 'rejected', 'backup', $backup_uuid, array( 'destination' => $dest_id, 'reason' => 'blocked' ) );
			throw new BackupException( $blocked, 423, 'frozen' );
		}
		$d    = $this->get( $dest_id );
		$copy = $this->repo->copy( $backup_uuid, $dest_id );
		if ( $copy && $copy['locked_until'] && strtotime( $copy['locked_until'] . ' UTC' ) > $this->clock->now() ) {
			throw new BackupException( sprintf( /* translators: %s: date */ __( 'This copy is immutable until %s and cannot be deleted before then.', 'wp-nextgen-migration' ), $copy['locked_until'] ), 423, 'locked' );
		}
		if ( $copy && in_array( $copy['status'], array( DestinationRepository::COPY_QUEUED, DestinationRepository::COPY_UPLOADING ), true ) ) {
			throw new BackupException( __( 'This copy is still uploading.', 'wp-nextgen-migration' ), 409 );
		}
		$a      = $this->adapter( $d );
		$prefix = self::remote_prefix( $backup_uuid, $site );
		try {
			foreach ( $a->list( $prefix ) as $it ) {
				$a->delete( $it['path'] );
			}
		} catch ( RemoteException $e ) {
			Plugin::audit( 'storage.delete_copy', 'failure', 'backup', $backup_uuid, array( 'destination' => $dest_id, 'error' => $e->getMessage() ) );
			throw new BackupException( $e->getMessage(), 502 );
		}
		if ( $copy ) {
			$this->repo->delete_copy( (int) $copy['id'] );
		}
		Plugin::audit( 'storage.delete_copy', 'success', 'backup', $backup_uuid, array( 'destination' => $dest_id, 'reason' => $why ) );
		$this->logger->info( 'storage', sprintf( 'Remote copy of backup %s deleted from "%s" (%s).', $backup_uuid, $d['name'], $why ) );
	}

	/**
	 * Keep the newest N uploaded copies at a destination. Locked copies and
	 * copies of protected local backups are kept regardless.
	 *
	 * @return int copies deleted
	 */
	public function apply_remote_retention( int $dest_id ): int {
		$d = $this->repo->find( $dest_id );
		if ( ! $d || $d['keep_remote'] < 1 ) {
			return 0;
		}
		$deleted = 0;
		foreach ( array_slice( $this->repo->uploaded_at( $dest_id ), $d['keep_remote'] ) as $c ) {
			$local = $this->backups->find_by_uuid( (string) $c['backup_uuid'] );
			if ( $local && $local['protected'] ) {
				continue;
			}
			if ( $c['locked_until'] && strtotime( $c['locked_until'] . ' UTC' ) > $this->clock->now() ) {
				continue;
			}
			$site = explode( '/', (string) $c['remote_path'] )[0] ?: self::site_slug();
			try {
				$this->delete_remote( $dest_id, $site, (string) $c['backup_uuid'], 'retention' );
				++$deleted;
			} catch ( BackupException $e ) {
				$this->logger->warning( 'storage', sprintf( 'Remote retention could not delete %s: %s', $c['backup_uuid'], $e->getMessage() ) );
			}
		}
		return $deleted;
	}

	/**
	 * 3-2-1 summary for health: is the newest verified backup also off-site?
	 *
	 * @return array{destinations: int, newest_offsite: bool, immutable: bool}
	 */
	public function offsite_status( ?string $newest_uuid ): array {
		$enabled = array_filter( $this->repo->all(), static fn( $d ) => $d['enabled'] );
		$index   = $this->repo->offsite_index();
		$dests   = $newest_uuid ? ( $index[ $newest_uuid ] ?? array() ) : array();
		$imm     = false;
		foreach ( $enabled as $d ) {
			if ( in_array( $d['id'], $dests, true ) && 's3' === $d['type'] && ! empty( $d['config']['lock_mode'] ) ) {
				$imm = true;
			}
		}
		return array( 'destinations' => count( $enabled ), 'newest_offsite' => (bool) $dests, 'immutable' => $imm );
	}

	// ---- OAuth -------------------------------------------------------------

	public static function oauth_redirect_uri(): string {
		return admin_url( 'admin-post.php?action=wpngm_oauth' );
	}

	/** @throws BackupException */
	public function oauth_start( int $id, int $user_id ): string {
		$d = $this->get( $id );
		if ( ! isset( OAuth::PROVIDERS[ $d['type'] ] ) ) {
			throw new BackupException( __( 'This destination does not use "Connect".', 'wp-nextgen-migration' ), 400 );
		}
		$a = OAuth::authorize_url( $d['type'], (string) $d['config']['client_id'], self::oauth_redirect_uri() );
		set_transient( 'wpngm_oauth_' . $a['state'], array( 'id' => $id, 'verifier' => $a['verifier'], 'user' => $user_id ), 15 * MINUTE_IN_SECONDS );
		return $a['url'];
	}

	/**
	 * Complete the connect flow. The state is single-use, expires, and is
	 * bound to the user who started it (CSRF protection for the callback).
	 *
	 * @throws BackupException
	 */
	public function oauth_complete( string $state, string $code, int $user_id ): array {
		$key = 'wpngm_oauth_' . ( preg_match( '/^[0-9a-f]{32}$/', $state ) ? $state : 'invalid' );
		$st  = get_transient( $key );
		delete_transient( $key );
		if ( ! is_array( $st ) || (int) $st['user'] !== $user_id || 0 === $user_id ) {
			Plugin::audit( 'storage.connect', 'rejected', 'destination', '', array( 'reason' => 'state' ) );
			throw new BackupException( __( 'The authorization request expired or did not start here. Click "Connect" again.', 'wp-nextgen-migration' ), 400 );
		}
		$d       = $this->get( (int) $st['id'] );
		$secrets = $this->secrets( (int) $d['id'] );
		try {
			$t = OAuth::token(
				$d['type'],
				(string) $d['config']['client_id'],
				(string) ( $secrets['client_secret'] ?? '' ),
				array( 'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::oauth_redirect_uri(), 'code_verifier' => (string) $st['verifier'] )
			);
		} catch ( RemoteException $e ) {
			Plugin::audit( 'storage.connect', 'failure', 'destination', (string) $d['id'], array( 'error' => $e->getMessage() ) );
			throw new BackupException( $e->getMessage(), 502 );
		}
		if ( ! $t['refresh_token'] ) {
			throw new BackupException( __( 'The provider did not grant offline access (no refresh token). Remove the app\'s access in your account settings and connect again.', 'wp-nextgen-migration' ), 502 );
		}
		$this->save_secrets( (int) $d['id'], array( 'access_token' => $t['access_token'], 'refresh_token' => $t['refresh_token'], 'expires_at' => (string) $t['expires_at'] ) + $secrets );
		Plugin::audit( 'storage.connect', 'success', 'destination', (string) $d['id'] );
		return $d;
	}

	/** admin-post handler for the provider's redirect. */
	public function oauth_callback_request(): void {
		if ( ! current_user_can( \WPNextGenMigration\Core\Capabilities::SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wp-nextgen-migration' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the single-use OAuth state is the CSRF token.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable
		$result = array( 'ok' => false, 'message' => __( 'Access was not granted.', 'wp-nextgen-migration' ) );
		if ( '' === $error && '' !== $code ) {
			try {
				$d      = $this->oauth_complete( $state, $code, get_current_user_id() );
				$result = array( 'ok' => true, 'message' => sprintf( /* translators: %s: name */ __( '"%s" is connected. Run a connection test next.', 'wp-nextgen-migration' ), $d['name'] ) );
			} catch ( BackupException $e ) {
				$result['message'] = $e->getMessage();
			}
		}
		// The outcome travels via a per-user transient, never the URL.
		set_transient( 'wpngm_oauth_result_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( \WPNextGenMigration\Admin\Admin::page_url( \WPNextGenMigration\Admin\Admin::SLUG . '-storage', array( 'wpngm_oauth' => '1' ) ) );
		exit;
	}
}
