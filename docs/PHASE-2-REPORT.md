# Phase 2 Report: Full backup and export engine

Written for: the project owner and reviewers tracking phase completion.

## Delivered

| Area | Implementation |
|---|---|
| Archive format v1 | Directory per backup: signed `manifest.json` plus up to three parts (`database.sql.gz`, `files.tar.gz`, `files.index.jsonl.gz`), each optionally `.enc`. Specified in `docs/ARCHIVE-FORMAT.md`. |
| Resumable writer | `SegmentedWriter`: one gzip member per job step, optional AES-256-GCM stream records, part-bound AAD, running SHA-256. All state lives in the job checkpoint. After a crash the part is truncated to its last committed byte. |
| Reader | `PartReader` decodes any single segment in bounded memory. `TarReader` is an incremental tar parser with persistable state (an entry can span many segments). It accepts regular files only. |
| Database export | `DatabaseExporter`: one statement per line, keyset paging on integer primary keys (OFFSET otherwise), batch size adapted to row width, about 1 MiB per INSERT, binary as hex, generated columns skipped. The plugin's own tables, options and transients are never exported. |
| File scan | `FileScanner`: deterministic sorted DFS, resumable after every directory, exclusion rules, plugin storage and keys always excluded. Links and junctions are recorded as skipped, never followed. |
| Exclusions | `ExclusionRules`: name / `dir/` / anchored path / `*` `?` `**` patterns, sensible defaults (caches, VCS folders, other backup plugins' archives), a permanent list in Settings, and per-backup extras. |
| Backup job | `backup.create`: prepare → database → scan → files → finalize → verify. Checks disk space, holds a single-operation lock, records changed, vanished and skipped files as warnings, and removes partial output on failure or cancel. |
| Verification | `BackupVerifier`: (1) manifest signature, (2) part checksums, (3) every SQL segment plus per-table row counts and the end marker, (4) every file's SHA-256 against the signed index, (5) authenticated final records. A backup is marked `completed` only after all five pass. `backup.verify` re-runs them on demand. |
| Safety rules | One backup operation at a time. `wp-config.php` only in encrypted backups. Protected backups cannot be deleted. Deleting the last verified backup needs explicit confirmation. Delete and unprotect require `wpngm_manage`. A failed re-verification never deletes the backup. |
| Service layer | `BackupService` is shared by REST and admin (and by WP-CLI in Phase 11). |
| REST | `GET/POST /backups`, `GET/DELETE /backups/{uuid}`, `POST /backups/{uuid}/verify`, `/protect`, `/unprotect`. Capability checks, rate limits, strict validation. No server paths in responses. |
| Admin | New **Backups** page: create form (type, components, encryption, label, extra exclusions), live progress with cancel, history with status/search filters and pagination, warning details, and Verify / Download / Protect / Unprotect / Delete actions. Dashboard links to it and warns when no verified backup exists. Settings gained default encryption, compression level and permanent exclusions. |
| Download | Streams one standard tar (manifest plus parts, unchanged) with an exact `Content-Length` and bounded memory. Nonce plus capability required; every download is audited. |

## Test results

* **Unit suite: 150 tests, 337 assertions, all passing on PHP 8.0.30 and 8.2.18**
  (40 new). New coverage:
  * segment round trips with state pushed through JSON between every step;
  * crash mid-segment rolled back, in plain and encrypted modes;
  * no nonce reuse after a crash;
  * ciphertext tampering, part-swap (AAD) and truncation detected;
  * corrupt gzip detected;
  * finalized parts are immutable and existing files are never overwritten;
  * tar round trip fed byte by byte with persisted reader state, including long, Unicode and empty entries;
  * archives readable by the system `tar`;
  * bad checksums, link entries, trailing data and NUL names rejected;
  * 11 exclusion-pattern cases;
  * the scanner is deterministic whether it yields after every directory or never;
  * junctions are not followed, and deleting a tree never touches a junction's target;
  * SQL literal escaping.
* **Integration suite: 37 tests, 3,107 assertions, all passing on PHP 8.0.30 and 8.2.18**
  against WordPress **6.8.1** and MariaDB 11.3 (isolated, disposable database). The 11 new
  backup tests drive the real `JobRunner` with a 50 ms budget, so every phase is
  interrupted and resumed many times. Then:
  * **the SQL dump is replayed into a second database and every table's `CHECKSUM TABLE`
    matches the source.** The fixtures include a table with no primary key, a composite
    key, all 256 byte values in a BLOB, quotes, backslashes, NUL, Ctrl-Z, emoji, a 2 MB
    text value, NULLs and 12,000 keyset-paged rows;
  * every archived file's SHA-256 matches its source, including a 3 MB file split across
    requests, an empty file, Unicode names and paths over 100 characters;
  * exclusions honoured: per-backup rules, cache, plugin storage, keys, `wp-config.php`, no duplicated plugin directory;
  * debris from a simulated crashed write is rolled back, and the retry provably skips every counter it might have used;
  * a flipped byte is caught by re-verification, and the files are kept;
  * an edited manifest fails its signature;
  * cancel removes partial output and releases the lock;
  * the protect, last-verified and delete rules hold;
  * request validation rejects bad input (`../etc`, unknown fields, unencrypted config);
  * `wp-config.php` appears only inside encrypted parts and its password never in plaintext;
  * REST returns 401/403/400/202/409/404/200 as appropriate, an editor granted `wpngm_backup` cannot delete, and labels are sanitized;
  * the Backups page renders with correct escaping and no PHP notices.
* `php -l` clean on PHP 8.0 and 8.2. **PHPStan level 6: no errors.**

## Bugs found and fixed in this phase

1. **AES-GCM nonce reuse on retry (security).** The record nonce is the record counter.
   After an interrupted write, the retry rewrote the same counters with different
   plaintext. `SegmentedWriter::open()` now skips past every counter the discarded bytes
   could have used. Readers already take each segment's starting counter from the
   manifest, so the format is unchanged.
2. **NTFS junctions followed on PHP 8.0 (security).** PHP 8.0 reports a junction as
   `is_link() = false, is_dir() = true`, so the scanner would have archived files from
   outside the backup root. Directory deletion would also have descended into the
   junction's target and deleted files there. Both now check each entry's resolved path
   instead of trusting `is_link()`. A test covers both, and it passes on 8.0 and 8.2.
3. A freshly written backup that failed verification was retried 3 times (thrown
   exceptions are retryable). It now fails once, with the reason.
4. The verify job held the backup lock until its TTL expired after a successful run
   (`cleanup()` only runs on failure). It now releases the lock itself.
5. Saving Settings ran the exclusions textarea through `sanitize_text_field`, which
   strips newlines and merged all patterns into one. That field now uses
   `sanitize_textarea_field`.
6. PHPStan: an undefined `Logger::notice()`, three unused constructor-promoted properties,
   and one redundant condition.

## Not yet verified (honest gaps)

* **No web server was running**, so the download handler, the loopback worker kick and
  the admin JavaScript were not exercised over real HTTP or in a browser (the browser
  automation tool failed to connect). Rendering, nonces and the services behind them
  are tested. The streaming code path is not.
* Not tested on Nginx, LiteSpeed, multisite, or Linux file permissions. Real symbolic
  links were not tested; only Windows junctions were (no symlink privilege here).
* No large-scale run. The largest test was 12,000 rows, a 2 MB value and a 3 MB file.
  Millions of rows or tens of GB are Phase 12 performance work. Memory is bounded by
  design (no step holds more than one batch, chunk or 1 MiB statement), but this has
  not been measured at scale.

## Remaining limitations

* **Restore is not available yet** (Phase 4). Backups can be verified and downloaded,
  not restored from the admin.
* The database dump is not a single transactional snapshot: rows changed during the
  export may be captured before or after the change. A consistent-snapshot option
  (InnoDB `START TRANSACTION WITH CONSISTENT SNAPSHOT` held across requests is not
  possible) will be evaluated with incremental backups in Phase 5.
* Tables without an integer primary key are paged with `OFFSET`, which is slow on very
  large tables.
* Files that change while being copied are stored at their original size (padded or
  cut) and listed as warnings. They are not re-copied.
* No scheduling, retention or incremental/differential backups yet (Phase 5), and no
  cloud copies (Phase 6). Every backup is local, in `wp-content/wpngm-storage`.
* Encrypted backups are unusable without the key file. The UI says so, but key escrow
  and off-site key backup are not built.

## Next: Phase 3 (import and migration engine)

Import a downloaded backup (chunked, resumable upload), validate it with the same
verifier, serialization-safe search and replace, URL/path and table-prefix conversion,
and pre-migration compatibility checks.
