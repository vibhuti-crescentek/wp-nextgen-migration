# Phase 3 Report: Import and migration engine

Written for: the project owner and reviewers tracking phase completion.

## Delivered

| Area | Implementation |
|---|---|
| Migration packages | A backup created with a passphrase becomes a portable package. It is always encrypted, and both the manifest and every part are bound to a key derived with PBKDF2-SHA256 (600,000 iterations). The passphrase is never stored. The derived key is kept on the creating site only, encrypted with the site key and bound to the backup UUID. `wp-config.php` is never included. Weak passphrases are refused. |
| Import | Resumable chunked upload: each chunk is SHA-256 checked, written at an explicit offset under a lock and committed with a compare-and-set, and duplicates are idempotent. The first chunk must be a package header. Alternatively, a `.tar` dropped into `wpngm-storage/imports/` over (S)FTP can be imported. |
| Extraction | Streamed, resumable tar extraction with a strict allow-list: only `manifest.json` and the known part names, inside a single `wpmai-backup-<uuid>/` folder. Anything else fails the import. |
| Unlock | The package is authenticated with its passphrase (wrong passphrases are rate-limited, 10 per 10 minutes) or with this site's key (its own backups). It then gets the full 5-check verification before it is registered as a usable backup. |
| Preflight | Pass/warn/fail checks for: package verified, components present, multisite (blocked), PHP and WordPress versions, `max_allowed_packet`, utf8mb4 and collation fallbacks (MySQL 8 ↔ MariaDB), table-name lengths, prefix conversion, disk space, writable folders, concurrent operations, leftover undo data, and a recent verified backup of this site (or an explicit acknowledgement). |
| Search & replace | Safe for serialized data without `unserialize()` (no object injection). String lengths are recomputed, nested serialized strings are handled recursively, and class names and array keys are untouched. Unparseable data is left unchanged and counted. Also handles https/http variants, protocol-relative, JSON-escaped and URL-encoded URLs, and forward, back and escaped Windows paths. It runs in a single pass with longest match first. `posts.guid` is never rewritten. |
| SQL safety | `SqlRewriter` accepts only the 4 statement shapes the exporter writes, plus whitelisted `SET`s. It rejects executable comments, `DATA DIRECTORY`, `CREATE … SELECT` and anything else. INSERT values are parsed literal by literal and re-quoted. Execution uses mysqli single-statement queries (no multi-query). |
| Migration job | verify → database (into `wpngmstg_*`) → transform → files → swap → finalize. See the details below this table. |
| Rollback | A failure or cancel after anything on the live site changed queues an automatic, resumable rollback job. The same job undoes a completed migration on request. **Keep migration** (finalize) deletes the undo data. A new migration is refused while undo data exists. |
| REST | `/imports` (list/start), `/imports/server-files`, `/imports/{uuid}` (get/delete), `/imports/{uuid}/chunk`, `/imports/{uuid}/unlock`, `/backups/{uuid}/migration/preflight`, `/backups/{uuid}/migration`, `/migration`, `/migration/undo`, `/migration/finalize`. All require `wpngm_migrate` (super admin on multisite), are rate limited and validate their input strictly. |
| Admin | New **Migration** page: create a package, upload with a progress bar and automatic retry/resume, import from the server folder, unlock, run compatibility checks, confirm by typing `MIGRATE`, watch live progress, and undo or keep the migration. |

Migration job phases:

* **verify:** the package is fully re-verified before anything is applied.
* **database:** the SQL is loaded into `wpngmstg_*` tables, never the live ones. URLs and paths are rewritten in parsed values, the prefix is mapped and unsupported collations are converted. After a crash, the current table is re-imported from its own `DROP`/`CREATE`.
* **transform:** `user_roles` and usermeta keys follow the new prefix, `siteurl`/`home` are set to this site, and this plugin stays active with its capabilities.
* **files:** written through a temp file and a rename. Each overwritten file is moved into `wpngm-storage/rollback/` and journaled first, and an original is never captured twice. Files created in a lost window after a crash are not mistaken for originals. This plugin's own folder is never written.
* **swap:** row counts are checked against the package, this plugin's options are carried over, then **one atomic `RENAME TABLE`** switches live → `wpngmold_*` and staging → live. A swap whose checkpoint was lost is detected.
* **finalize:** rewrite rules are cleared and caches flushed. Post-checks cover URLs, the active plugin and row counts, and a failure here rolls back. An HTTP probe of the home page is reported as a warning only.

## Test results

* **Unit: 193 tests, 702 assertions. Integration: 43 tests, 3,272 assertions. All pass on PHP 8.0.30 and 8.2.18. PHPStan level 6: no errors.**
* New unit coverage:
  * plain, https, protocol-relative, JSON, URL-encoded and Windows-path replacement;
  * single-pass replacement;
  * serialized data with Unicode, nested serialized strings, objects and untouched keys;
  * broken serialized data left alone;
  * **a randomized property test (300 nested values) proving that serialized replacement equals unserialize → replace → serialize**;
  * staging and table mapping, FK constraint renaming and collation mapping;
  * 12 forbidden-statement cases, each tested with and without replacement;
  * exact INSERT re-quoting with `guid` left untouched;
  * byte-for-byte pass-through, table selection, PBKDF2 determinism and bounds, and weak-passphrase rejection.
* **Site-to-site migration test (`MigrationTest`, 100 assertions).**
  * **Setup:**
    * Site A (`wp_`, `http://localhost`) creates a passphrase package and writes it out with the download writer, whose byte count matches the `Content-Length` it computes.
    * Site B is a second disposable WordPress (`wpb_`, `http://newsite.test/sub`, its own database and folder). Each step on it runs in a separate PHP process.
  * **Import over the chunk API:** out-of-order (409), corrupted (422) and duplicate chunks are handled, a wrong passphrase is refused, and the package is extracted, verified and registered.
  * **Preflight and confirmation:** preflight passes, and starting without typing `MIGRATE` is refused.
  * **Migration results:**
    * URLs are rewritten in post content (plain, protocol-relative and JSON-escaped forms), serialized postmeta and options (still valid), and JSON options.
    * Filesystem paths are moved to site B's folder, and GUIDs are kept.
    * `wpb_user_roles` and `wpb_capabilities` exist, and no `wp_*` keys remain.
    * The admin still has the plugin's capabilities, the plugin is still active, and site B's plugin settings survived.
    * Files are overwritten or created as expected, unrelated files are left alone, and no temp files remain.
  * **Undo:** restores site B exactly (posts, title, files, created files removed) and leaves no staging, old or undo tables and no rollback folder.
  * **Automatic rollback:**
    * after a failure *after* the table swap (a migrated row deleted before the final checks);
    * after a cancel in the middle of writing files.
  * **Re-migrate and keep:** undo data is deleted.
* `ImportApiTest`:
  * 401/403 for anonymous users, editors, and editors with only the backup capability;
  * filename and size validation, with `../` stripped from names;
  * header, checksum, not-a-package (415) and out-of-range chunks;
  * server-file traversal attempts;
  * undo/finalize without state, injection in table names, weak passphrases and `wp-config` in packages;
  * the Migration page renders without notices.
* The new SHA-256 fallback in `admin.js` (for plain-HTTP admin screens without `crypto.subtle`) was checked against Node's SHA-256 on 12 sizes, including the padding boundaries.

## Bugs found and fixed in this phase

1. **Argon2id false positive (portability).** WordPress's `sodium_compat` polyfill defines `sodium_crypto_pwhash` but throws "not implemented", so packages would have failed to create on most hosts. Packages created on hosts with real libsodium also could not have been opened elsewhere. New packages now always use PBKDF2. Argon2id stays readable where native libsodium exists.
2. The tar header parser fed garbage to `octdec()`, which emits PHP deprecations on non-tar uploads. It now uses a strict octal parser.
3. The SQL literal parser matched `0x00ff` as the number `0` (alternation order).
4. Windows-path replacement converted the destination path to backslashes.
5. Missing required REST fields reached the service as undefined keys (HTTP 500 instead of 400).
6. While writing this phase: a cleanup condition that could never be true, a cumulative replacement counter that overcounted, and a stray `unset($wpdb)`. The last was caught in review before testing.
7. Test harness: `Worker::run()` correctly sets a per-request time limit. In a long PHPUnit process on Windows (where the limit is wall time) it killed the run, so tests now reset it.

## Not yet verified (honest gaps)

* No web server was running. The browser upload, the progress UI, the download over HTTP and the post-migration home-page probe were not exercised in a real browser or over HTTP. The REST endpoints and services behind them are tested, and the JavaScript parses.
* Not tested at scale (the largest test package was about 3 MB of files and 12k rows), on Nginx or LiteSpeed, or with MySQL 8 → MariaDB collation conversion against a real MySQL 8 dump (the conversion is unit-tested).
* Argon2id packages: untested here (no libsodium on this machine).

## Remaining limitations

* **Multisite migrations are blocked** by the preflight check.
* Migration always targets the current site. Pull from a remote URL and selective migration by post type or user are not built. Selection by component and table is supported (REST, `tables`).
* Files present on the destination but not in the package are kept. The migration overwrites; it does not mirror.
* Database users are replaced by the source's users, so the administrator logs in with a source-site account afterwards. The UI and the preflight check say so.
* During the files phase the live site briefly mixes old and new files. The database switch itself is atomic. No maintenance mode is used, because WordPress's would also block the background worker.
* Undo restores the database and files as they were. Anything changed on the site after the migration is lost on undo (the UI warns).
* Very large rollback journals are replayed by the background job. A rollback interrupted by a crash continues where it stopped.

## Next: Phase 4 (one-click restore and rollback)

Restore this site from its own backups (full and selective: tables, plugins, themes, media, configuration) using the Phase 3 engine with identical URLs. Add restore-specific UX, rollback checkpoints for every restore, a restore report, and post-restore checks.
