# WP NextGEN Migration — Architecture

Written for: developers working on or extending the plugin.

## Layout

```
wp-nextgen-migration/
├── wp-nextgen-migration.php        Bootstrap + PHP/WP version gate (parseable by old PHP)
├── uninstall.php            Data-retention-aware uninstall
├── includes/                Namespace WPNextGenMigration\*  (own PSR-4 autoloader; no Composer at runtime)
│   ├── Core/                Plugin (composition root), Container, Settings, Paths,
│   │                        Capabilities, Activator/Deactivator, SystemStatus, Clock
│   ├── Database/            Schema (table DDL), Migrator (versioned migrations)
│   ├── Security/            Crypto, StreamCipher, Keyring + KeyStores, ManifestSigner,
│   │                        PathGuard, ExtractionGuard, Redactor, Validator,
│   │                        RateLimiter, CredentialVault, RequestGuard
│   ├── Logger/              Logger (+ LogWriter), AuditLog (+ AuditStore)
│   ├── Archive/             SegmentedWriter, PartReader, Tar, TarReader (format: ARCHIVE-FORMAT.md)
│   ├── Import/              ImportService (chunked upload, server folder, unlock), ImportHandler, ImportRepository
│   ├── Restore/             RestoreService (one-click + selective restore over the migration engine)
│   ├── Migration/           MigrationService, Preflight, MigrationHandler, RollbackHandler,
│   │                        SearchReplace, SqlRewriter, Db, MigrationState
│   ├── Backup/              BackupService, BackupHandler, VerifyHandler, BackupVerifier,
│   │                        DatabaseExporter, FileScanner, ExclusionRules, Components,
│   │                        Manifest, BackupRepository
│   ├── Scheduler/           Job, JobRunner, JobRepository, LockManager, Worker,
│   │                        HandlerRegistry, StepResult, JobContext, MaintenanceHandler
│   ├── Storage/             StorageAdapter + adapters (Local, S3 + S3Signer, Ftp + FtpClient, Sftp,
│   │                        WebDav, GoogleDrive, Dropbox, OneDrive), Http (streaming curl), OAuth,
│   │                        StorageService, DestinationRepository, Upload/DownloadHandler
│   └── API/                 RestRouter (wp-nextgen-migration/v1)
├── admin/                   Namespace WPNextGenMigration\Admin\*
│   ├── Admin.php            Menu, assets, admin-post handlers
│   ├── Views/               Server-rendered pages
│   └── Assets/              admin.css (light/dark), admin.js
├── tests/                   PHPUnit (Unit/ runs without WordPress)
└── docs/
```

Later phases add `includes/{Restore,Migration,Storage,Cloud,AI,Security scanning,Malware,Recovery,Staging,CLI}`.

## Composition

`Core\Plugin::container()` builds a lazy `Container`. Services:

| id | class | notes |
|---|---|---|
| `clock` | `Core\Clock` | injectable time |
| `settings` | `Core\Settings` | strict schema, site option `wpngm_settings` |
| `redactor` | `Security\Redactor` | knows DB_PASSWORD + WP salts |
| `keyring` | `Security\Keyring` | `ConstantKeyStore` if `WPNGM_MASTER_KEY`, else `FileKeyStore` |
| `crypto` / `stream_cipher` / `signer` / `vault` | Security | |
| `rate_limiter` | `Security\RateLimiter` | transients |
| `logger` / `audit` | Logger | DB-backed |
| `jobs` / `locks` / `handlers` / `runner` / `worker` | Scheduler | |
| `system_status` | `Core\SystemStatus` | |
| `backups` | `Backup\BackupRepository` | `wpngm_backups` registry |
| `backup_service` | `Backup\BackupService` | validation + safety rules; used by REST, admin, (Phase 11) CLI |

Extension points:

* `wpngm_loaded( Container $c )` — after boot.
* `wpngm_register_job_handlers( HandlerRegistry $r, Container $c )` — add job types.
* `wpngm_admin_pages( array $pages )` — add admin pages (only for working modules).
* `wpngm_trusted_proxies( string[] $ips )` — honor `X-Forwarded-For` from these peers.
* `wpngm_backup_tables( string[] $tables )` — change which tables database backups include.

## Database (base prefix, network-wide on multisite)

| table | purpose |
|---|---|
| `wpngm_jobs` | background jobs: status, payload, checkpoint, progress, attempts, lease |
| `wpngm_logs` | operational log (redacted), purged after retention |
| `wpngm_audit_log` | append-only HMAC chain; never purged automatically |
| `wpngm_locks` | cross-request named locks with expiry |
| `wpngm_backups` | backup registry: status, components, size, encryption, verification, protection, warnings |
| `wpngm_imports` | package imports (upload, server folder, cloud download) awaiting unlock/verification |
| `wpngm_schedules` | backup schedules and retention |
| `wpngm_destinations` | remote storage destinations (config only; secrets in the vault as `dest.<id>`) |
| `wpngm_backup_copies` | one row per backup UUID per destination: status, bytes, `locked_until` |

Schema changes: bump `WPNGM_DB_VERSION`, add an idempotent step in `Migrator::steps()`.
Migrations also run on `plugins_loaded` when the stored version is behind (updates do not fire activation).

## Background jobs

```
enqueue (JobRepository::create) ──► Worker::kick() (non-blocking loopback, HMAC-signed)
                                    WP-Cron every minute
                                    Server cron → POST /worker/run (secret header)
                                           │
                                     JobRunner::run(budget)
                                       ├─ acquire "worker" lock (one runner at a time)
                                       ├─ claim_next(): atomic compare-and-set lease
                                       └─ loop handler->step(job, ctx) until:
                                            COMPLETE → completed
                                            FAIL     → retry with 30s·2^n backoff, or failed + cleanup()
                                            CONTINUE → save checkpoint; at deadline re-queue and release lease
                                          cancel_requested checked before every step
```

* A claimable job still in `running` means its worker died (graceful yields re-queue):
  the attempt counter is incremented and the job resumes from its last checkpoint.
* `JobContext::should_yield()` triggers on the time budget or 80% of the memory ceiling.
* Handlers must do bounded work per step and keep the checkpoint sufficient to resume.

## Writing a job handler

```php
final class MyHandler implements \WPNextGenMigration\Scheduler\JobHandler {
    public function type(): string { return 'my.job'; }

    public function step( Job $job, JobContext $ctx ): StepResult {
        $offset = $job->checkpoint['offset'] ?? 0;
        while ( ! $ctx->should_yield() ) {
            // ... process one unit at $offset ...
            if ( $done ) {
                return StepResult::complete( 'Finished.' );
            }
            $offset++;
        }
        return StepResult::continue( array( 'offset' => $offset ), $progress );
    }

    public function cleanup( Job $job, string $final_status ): void {
        // remove partial output; never delete verified backups or evidence
    }
}

add_action( 'wpngm_register_job_handlers', fn( $r, $c ) => $r->register( new MyHandler() ), 10, 2 );
```

## Backup pipeline (Phase 2)

```
BackupService::request()  validate · one-at-a-time · config only if encrypted · queue job
        │
backup.create job (BackupHandler), every phase resumable from the checkpoint:
  prepare   lock "backup", disk-space check, create part files
  database  DatabaseExporter → database.sql.gz[.enc]   (one gzip segment per step)
  scan      FileScanner → work list (sorted DFS, no links/junctions)
  files     tar entries → files.tar.gz[.enc] + files.index.jsonl.gz[.enc]
  finalize  seal parts, signed manifest.json           status: verifying
  verify    BackupVerifier (5 checks)                  status: completed + verified
  failure/cancel → cleanup(): partial output removed, lock released
```

* The writer state (`SegmentedWriter`) and the caller progress are saved together in the
  job checkpoint. After a crash the part is truncated to its last committed byte and the
  lost segment is rewritten. Encrypted parts skip the counters of the discarded bytes
  (no nonce reuse).
* `backup.verify` (VerifyHandler) re-runs verification on demand. A failure marks the
  backup unverified and keeps the files.
* REST: `GET/POST /backups`, `GET/DELETE /backups/{uuid}`, `POST /backups/{uuid}/verify|protect|unprotect`.
  Create/list/verify/protect need `wpngm_backup`. Delete and unprotect need `wpngm_manage`.
* Download: `admin-post.php?action=wpngm_download_backup&uuid=…` (nonce) streams a tar of
  the manifest and parts with bounded memory.

## Migration pipeline (Phase 3)

```
source: BackupService::request(passphrase)  → portable package (PBKDF2 key, never stored)
        Download → PackageWriter (tar of manifest + parts)
dest:   ImportService upload/server file → import.process[extract] → locked
        unlock(passphrase) → import.process[verify] → registered backup (portable, verified)
        MigrationService::preflight → start(confirm MIGRATE)
        migration.apply: verify → database → transform → files → swap → finalize
        failure/cancel after changes → migration.rollback (automatic)
        undo → migration.rollback ; finalize → drop wpngmold_* + rollback folder
```

Table prefixes: `wpngmstg_` (staging), `wpngmold_` (pre-migration tables kept for undo), `wpngmundo_` (transient during undo).
State: site option `wpngm_migration_state`, re-written after every table switch. Undo files: `wpngm-storage/rollback/migration-<job>/` (`journal.jsonl` + `orig/`).

## Restore (Phase 4)

```
RestoreService::start(confirm RESTORE)
  ├─ pre_backup (default): backup.create of what will be overwritten  ──┐
  └─ migration.apply plan{mode: restore, after_job, components, tables, paths}
        step 0: StepResult::wait() until after_job is done (fails safely if it failed)
        verify → database → transform → files (paths filter) → swap → finalize
        finalize: row counts + CHECK TABLE + URLs + plugin active + file readability + HTTP probe
        report → wpngm_migration_state.report (download: admin-post wpngm_download_report)
```

* `BackupBrowser` lists backup contents from the signed index (REST `GET /backups/{uuid}/contents`).
* `StepResult::wait( seconds )`: re-queue without consuming an attempt; the worker moves on to other jobs.
* Undo / keep are shared with migrations (`/restore/undo`, `/restore/finalize` require `wpngm_restore`).
* HTTP end-to-end test: `php tests/Http/http-e2e.php <url> <user> <password>` against a disposable site.

## Scheduling (Phase 5)

```
Worker::run (WP-Cron | server cron | loopback)
  └─ do_action( wpngm_before_worker_run ) → ScheduleService::tick()
        due = enabled AND next_run_at <= now  →  CAS next_run_at (no double fire)
        → BackupService::request( mode, schedule_id )  [has_active → postpone 5 min]
wpngm_backup_completed → schedule status + since_full → apply_retention (RetentionPolicy)
wpngm_backup_failed / wpngm_verify_failed / wpngm_schedule_failed / wpngm_operation_rolled_back → Notifier (throttled email)
wpngm_daily_maintenance → retention for all schedules, BackupHealth email, purge failed rows
upgrader_pre_install → PreUpdateBackup (include = plugins/<slug>, JobRunner::run_one, 45 s cap)
```

* Incremental backups: `IncrementalIndex` (temporary table `<base_prefix>wpngm_inc_<job>`) holds the
  chain state; `BackupHandler` phases `baseindex` → `files` (skip unchanged) → `deleted`.
* Chain restore: `plan.file_sources` = chain ids; `MigrationHandler` verifies every member, then per
  member applies `files` then `deleted` (journaled); undo replays the journal in reverse.

## Remote storage (Phase 6)

```
wpngm_backup_completed ─(auto_sync)→ StorageService::queue_upload → job storage.upload
UploadHandler: package_files (signed manifest) → per file: adapter.upload_start/step… (state in checkpoint)
               → size check → next file (manifest last) → copy 'uploaded' (+locked_until) → remote retention
DownloadHandler: adapter.list(<site>/<uuid>) → names must match ImportHandler::PART_RE → download_step…
               → import 'locked' → ImportService::unlock → ImportHandler verify → registered backup
BackupService::delete ← filter wpngm_backup_delete_blocked (upload in flight) ; action wpngm_backup_deleted
```

* Adapter contract (`StorageAdapter`): all transfers are resumable state machines whose state is
  plain JSON-serialisable data. Paths are relative to the destination's root folder and validated by
  `AbstractAdapter::clean()` (no `..`, no control characters).
* Errors are `RemoteException` with `transient` (408/429/5xx/network): transient → job retry from
  checkpoint; permanent → fail now.
* New destination types: implement `StorageAdapter` (extend `AbstractAdapter`), add a `TYPES` entry
  and a factory case in `StorageService::adapter()`.
* Dependency note: job handlers are built inside the `handlers` service, so they must not depend on
  services that need the worker (`backup_service`, `import_service`, …). `StorageService` receives
  the worker as a lazy closure.