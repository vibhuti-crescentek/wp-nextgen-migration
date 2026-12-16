# Phase 1 Report: Architecture, Foundation, Security Framework

Written for: the project owner and reviewers tracking phase completion.

## Delivered

| Area | Implementation |
|---|---|
| Bootstrap | Version gate parseable by old PHP; own PSR-4 autoloader (no runtime Composer) |
| DI | `Core\Container` (lazy, shared, cycle detection); `Core\Plugin` composition root |
| Schema | 5 tables + versioned `Migrator`, auto-run on update, verifies tables exist |
| Capabilities | 7 custom caps; restore/migrate require super admin on multisite |
| Crypto | AES-256-GCM values + chunked file STREAM cipher; HKDF subkeys; rotatable keyring outside DB/backups |
| Integrity | HMAC-SHA256 signed canonical manifests; HMAC-chained audit trail with truncation detection |
| Filesystem safety | `PathGuard` (traversal, symlink/junction escape, UNC, wrappers); `ExtractionGuard` (ZIP bombs, limits, disk reserve) |
| Input | `Validator` strict schemas (unknown fields rejected); `RequestGuard` nonce + capability |
| Secrets | `Redactor` applied to all logs, audit details and exported reports; `CredentialVault` (encrypted, AAD-bound) |
| Rate limiting | Per-user/IP fixed window on every REST route |
| Jobs | Leased, resumable, checkpointed jobs; backoff retries; crash recovery; cancellation; single-worker lock; memory/time yielding |
| Triggers | WP-Cron (1 min), HMAC-signed loopback, server cron REST endpoint with secret, (WP-CLI in Phase 11) |
| REST | `wp-nextgen-migration/v1`: status, jobs, job, cancel, maintenance, logs, audit, audit/verify, worker/run |
| Admin | Dashboard, Activity Logs (logs + audit, filter/search/paginate, verify), Settings, System Status (+ JSON export), light/dark/system theme |
| Maintenance | Daily job: log retention purge, stale tmp cleanup, expired lock purge |
| Uninstall | Keeps everything by default; opt-in data deletion; separate opt-in for backups + keys |

## Test results

* **PHPUnit unit suite: 110 tests, 224 assertions, all passing on PHP 8.0.30 and 8.2.18.**
  Covers crypto tamper/truncation/reorder/wrong-key/rotation, bounded memory on a 24 MB
  file, 15 traversal vectors plus a real NTFS junction escape, ZIP-bomb limits, redaction
  patterns, validator rejection cases, manifest signatures, audit chain
  modification/deletion/truncation/forgery/rotation, rate limiter windows, vault slot
  swapping, and job runner budget/yield/resume/retry/backoff/crash-recovery/cancel/priority/exclusivity.
* `php -l`: all files clean on PHP 8.0 and 8.2.
* PHPStan level 6 with WordPress stubs (PHP 8.0 target): **no errors**. The first run
  found 5 issues (missing return types, a float passed to `size_format`, and a cron
  action that returned a value), all fixed.

* **Integration suite: 26 tests, 181 assertions, all passing on PHP 8.0.30 and 8.2.18**
  against WordPress 6.7.2 + MariaDB 11.3 (isolated, disposable database). Covers real
  activation (tables, caps, protected storage, key file outside storage and DB, cron),
  idempotent migrations, wpdb job repository (atomic leasing, delays, cancel flags),
  lock manager, the runner executing the maintenance job end to end, redacted logging
  and SQL-injection-safe search, audit tampering made directly in the database, settings
  validation, the vault storing ciphertext only, REST auth (401 anonymous / 403 editor),
  validation (400), rate limiting (429), worker secret, cancellation, rendering of every
  admin page with output escaping and no PHP notices, and both uninstall modes
  followed by clean reactivation.
* The integration run found one bug, in the test harness (a global `$wp` collision in
  the bootstrap), not in plugin code.

### Running integration tests

```
# one-time: disposable WP install with wp-config pointing at a throwaway DB,
# plugin symlinked/junctioned into wp-content/plugins/wp-nextgen-migration
export WPNGM_WP_PATH=/path/to/disposable/wp
php tests/Integration/install-wp.php
WPNGM_I_UNDERSTAND_THIS_DB_IS_DISPOSABLE=1 vendor/bin/phpunit -c phpunit-integration.xml.dist
```

## Not yet verified (honest gaps)

* Not yet tested on Nginx, LiteSpeed or multisite.
* No web server was running, so the HTTP-based checks (loopback, public-storage
  canary) only exercised their failure paths. They were not verified against a live
  Apache/Nginx response.
* The `storage_public` check depends on the site being able to request its own URL.

## Remaining limitations (by design for Phase 1)

* No backup, restore, migration, cloud, AI, malware or staging functionality yet.
  Those modules are hidden from the UI until they work.
* Audit log tamper evidence relies on the key file. Off-site audit shipping comes with Phase 6.
* Audit log is never purged; a size-bounded archival strategy is needed for very busy sites.

## Next: Phase 2 (full backup and export engine)

Versioned archive format + signed manifest, streaming DB export (bounded-memory row
batching), file scanner with exclusion rules, encrypted archive writing via `StreamCipher`,
backup registry, post-backup verification (re-read and checksum), and the Backups page.
