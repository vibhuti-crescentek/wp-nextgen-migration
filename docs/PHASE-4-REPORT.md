# Phase 4 Report: One-click restore and rollback

Written for: the project owner and reviewers tracking phase completion.

## Delivered

| Area | Implementation |
|---|---|
| One-click restore | The **Restore** page and a **Restore** button on every backup in the history list. You pick a restore point, run the checks, type `RESTORE`, and it runs. The restore uses the Phase 3 engine in "restore" mode: full re-verification, staged database import, journaled file writes, one atomic table switch, automatic rollback on failure, and undo until you keep the result. |
| Selective restore | By component (database, plugins, must-use plugins, themes, uploads, other wp-content, core), by **table** (a checklist with row counts), and by **path**: one plugin or theme folder, a media folder, or single files, picked in a browser of the backup's contents. Selections that match nothing, and unsafe paths, are refused up front. |
| Backup browser | `BackupBrowser` lists any folder of a backup from its signed per-file index without extracting anything, in bounded memory. REST: `GET /backups/{uuid}/contents?prefix=`. |
| Pre-restore safety backup | On by default. A verified backup of exactly what the restore will overwrite is created first. The restore job waits for it and starts only if it succeeded; otherwise nothing changes. This uses a new scheduler outcome, `StepResult::wait()`: a job can wait for another job without using a retry attempt or blocking the worker. |
| Before restore | Integrity, signature and decryption key (via the full verifier), PHP/WordPress/database compatibility, disk space, writable folders, concurrent operations, and a clear data-loss warning stating the backup's date. A rollback checkpoint is created automatically: the replaced tables plus every overwritten file. |
| After restore | URLs and paths are adapted if the site moved since the backup, serialization-safe. Database references (`siteurl`/`home`, prefix keys, plugin active, administrator capabilities) are repaired, caches flushed and rewrite rules reset. Checks: **`CHECK TABLE` on every restored table**, row counts against the backup, URLs, the plugin still active, readability of every restored file, and an HTTP probe of the home page. Any failed check rolls the restore back. |
| Restore report | Stored with the operation and downloadable as JSON from the Restore page (redacted). It records what was restored, from which backup, each check's result, and any notes. |
| Crash safety fixes | Found while preparing the crash tests, both in the table-switch recovery: if a worker died right after the atomic `RENAME TABLE` but before saving its checkpoint, the swap was detected but **the list of renamed tables was lost**, so a later undo could not switch back. It is now rebuilt from the database. The same gap existed in the failure cleanup. Detection also no longer depends on the site having had old tables. |
| REST | `POST /backups/{uuid}/restore/preflight`, `POST /backups/{uuid}/restore`, `GET /restore`, `POST /restore/undo`, `POST /restore/finalize`. All require `wpngm_restore` (super admin on multisite). Browsing contents needs `wpngm_backup`. |

## Test results

* **Unit: 194 tests, 711 assertions. Integration: 50 tests. All pass on PHP 8.0.30 and 8.2.18. PHPStan level 6: no errors.** The final counts are in the hand-off note.
* New `RestoreTest` (7 tests):
  * **Full restore after simulated damage.** The damage was a defaced post, a changed option, a modified file, a deleted file and a modified plugin. Afterwards the site exactly equals the backup. The safety backup was created and verified first, and the audit trail shows the restore started only after it. The report says `check_table` passed, and **undo** returns the site exactly to the damaged pre-restore state.
  * **Selective restores.**
    * Only `plugins/rfix-plugin/`: everything else stays as it was and the database is untouched.
    * Then only the options table: posts stay as they were.
    * Paths that match nothing, and traversal paths, are refused.
  * **Three simulated worker crashes in one restore: mid-database, mid-files and right after the table switch.** Each time the worker had done real work and "died" before checkpointing: the job row is put back to its previous snapshot and marked as held by a dead worker. The restore still ends **exactly** equal to the backup, and undo afterwards still restores the pre-restore state perfectly. This is the first test of the crash-recovery paths designed in Phase 3.
  * A cancelled safety backup means the restore fails and **nothing changes**.
  * A second restore while one is queued is refused, and cancelling cleans up.
  * A package whose key is unavailable is refused at preflight.
  * REST permissions: an editor gets 403, and the backup capability alone cannot restore. Also checked: confirmation required, traversal in `prefix`, and injection in table names.
* **New: end-to-end test over real HTTP (`tests/Http/http-e2e.php`), 44 checks, run twice in a row.**
  * **Setup:** the plugin was installed from the built zip through WordPress's own uploader, then **upgraded 0.3.0 → 0.4.0 the same way** (existing backups kept). The site was served by PHP's built-in web server, and the test acts like a browser plus server cron.
  * **Pages and security:**
    * Real login and all 7 admin pages render.
    * A REST cookie without a nonce gets **401 (CSRF protection)**; anonymous requests get 401.
    * A wrong server-cron key gets 403.
  * **Backup and download:**
    * Jobs run through the real **`/worker/run` server-cron endpoint**.
    * **Download over HTTP:** `application/x-tar`, `Content-Length` equals the body, and a complete tar.
    * A bad download nonce gets 403.
  * **Restore:**
    * A post created after the backup disappears on restore, and the session stays valid.
    * The JSON report downloads with its checks passed and contains no database password.
    * Undo brings the post back.
  * **Import:** a passphrase package travels through a **chunked upload over HTTP** (raw bodies, every byte received). A wrong passphrase gets 422, and the package is unlocked, verified and ready.

## Bugs found and fixed in this phase

1. **Lost undo map after a crash during the table switch** (described above), in both the swap-resume and the failure-cleanup paths.
2. Swap-resume detection required pre-existing tables, so a restore of tables the site did not have could not detect a completed switch.
3. Test harness: a test that failed mid-way left a capability on the shared test editor and broke later tests. The base class now resets test users. Also, `wp_set_current_user()` with an unchanged ID keeps the stale user object.
4. HTTP test harness bugs found while writing it: a missing raw body for chunks, query strings encoded into `rest_route`, an always-true check, and repeatability across runs.

## Verified findings to act on

* **Backup storage on servers that ignore `.htaccess` (Nginx, PHP's built-in server).** Over HTTP, `wp-content/wpngm-storage/backups/<uuid>/manifest.json` was downloadable without login. Encrypted parts stay unreadable, but the manifest reveals metadata (site URL, table names, file counts), and **unencrypted backups would be fully downloadable**.
  * System Status has a check for this. On a single-threaded server it can only report "Not tested", because the site cannot request itself; it did not claim the storage was safe.
  * Mitigations available today: keep encryption on (the default), set `WPNGM_STORAGE_DIR` outside the web root, or add the Nginx rule that System Status shows.
  * Phase 12 should make the storage location outside the web root the default when the host allows it, and consider encrypting manifests of encrypted backups.

## Not yet verified (honest gaps)

* The new admin JavaScript (table checklist, file browser, path selection) parses and its endpoints are tested over HTTP, but it was **not clicked through in a real browser** (no browser automation available).
* Not tested on Apache, Nginx or LiteSpeed (only PHP's built-in server), nor at large scale.

## Remaining limitations

* A restore **overwrites but does not delete** files that are newer than the backup (for example, a malicious file added after the backup stays). A "clean restore" that also removes files not in the backup belongs with the malware recovery workflow (Phase 9).
* Restore from cloud storage comes with Phase 6, and restore to staging with Phase 10. Restoring to a different domain or server is the Phase 3 migration.
* Selective restore by post type, user or WooCommerce order is not available: selection is by table, component or path.
* Undo restores the exact pre-restore state. Content changed after the restore is lost on undo (the UI warns). Only one undoable operation exists at a time; keep or undo it before the next one.

## Next: Phase 5 (incremental backups and scheduling)

Schedules (every 15 minutes to monthly, plus custom), with real server cron as the primary trigger. Retention, rotation and cleanup of old backups that never removes the last verified or protected ones. Incremental and differential file backups against the per-file index. Failure notifications and backup health monitoring.
