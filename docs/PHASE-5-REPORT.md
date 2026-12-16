# Phase 5 Report: Incremental backups and scheduling

Written for: the project owner and reviewers tracking phase completion.

## Delivered

| Area | Implementation |
|---|---|
| Schedules | Every 15 minutes, hourly (at a chosen minute), daily, weekly, monthly (day 1–31, clamped to the month's length) and every N hours. Times are in the site timezone and DST-safe: a time that doesn't exist runs at the next valid moment, and an ambiguous time runs once. Managed from the **Backups** page (create, edit, pause, run now, delete) and over REST. |
| Not only WP-Cron | Due schedules are checked on **every worker run**, whatever triggered it: WP-Cron, the server-cron endpoint, loopback, and later CLI. Each due run is claimed with a compare-and-set on its next run time, so two concurrent ticks can never start it twice. A site that was idle runs a missed schedule **once** (no catch-up storm). If another backup is running, the schedule is postponed 5 minutes; it is never skipped silently. |
| Incremental / differential | Files only (the database is always complete). **Incremental**: changes since the previous backup of the chain. **Differential**: changes since the last full backup. "Changed" means a different size or modification time. The base chain's state is kept in a temporary **database table** (bounded memory for any number of files) and deletions are recorded. A path that still exists but is now excluded is **never** recorded as deleted. A schedule starts a new full chain every *N* runs. With no valid base, a full backup is made instead (logged). |
| Chain restore | Restoring an incremental applies the whole chain through the Phase 3/4 engine. Every member is fully verified first, then each member's files and deletions are applied in order. Undo and crash safety still apply. The preflight check refuses an incomplete or unverified chain. |
| Retention | Per schedule: keep the last *N*, keep everything from the last *D* days, plus grandfather-father-son retention (newest per day, ISO week and month for *n* of each). **Never deleted:** protected backups, the newest verified backup of the site, and any backup an otherwise-kept incremental depends on. Bases with dependents cannot be deleted manually either. Retention runs after every scheduled backup and daily. |
| Notifications | Email on a failed backup, a failed re-verification, a schedule that could not start, a restore or migration rolled back, and daily health problems. Throttled to one per event kind per 6 hours, secrets redacted, and the recipient is configurable (default: the site admin email). The log records whether `wp_mail()` accepted each message. |
| Health | `BackupHealth` uses measured facts only: the newest verified backup's age against a setting, each schedule's last success against twice its interval, consecutive failures, and free disk space. Shown as a dashboard card, via REST `GET /health`, and in the daily email. |
| Pre-update backup | Before WordPress updates a plugin or theme (manual, bulk or automatic), that item's folder is backed up **synchronously within a 45 s cap**, so the files captured really are the pre-update ones. The update is never blocked: if the backup is too slow it is cancelled and reported. This plugin itself and core updates are not covered (core relies on the scheduled full backups). |
| Scheduler additions | `StepResult::wait()` (Phase 4), `JobRunner::run_one()` (run one specific job now, waiting briefly for a busy worker) and `JobRepository::claim()`. Daily maintenance runs retention for all schedules, the health notification, and cleanup of failed-backup records older than 30 days. |
| REST | `GET/POST /schedules`, `PUT/DELETE /schedules/{id}`, `POST /schedules/{id}/run`, `GET /health`. Changing schedules needs `wpngm_manage`, because retention deletes backups. |
| Settings | Failure emails on/off, recipient, health age threshold, pre-update backup on/off. |

## Test results

* **Unit: 220 tests. Integration: 59 tests. All pass on PHP 8.0.30 and 8.2.18. PHPStan level 6: no errors.**
* **HTTP end-to-end (`tests/Http/http-e2e.php`): 51/51** against the zip-installed plugin, **upgraded in place from 0.4.0 to 0.5.0**. The database upgraded automatically to schema 4, the existing backups were kept, and the new checks create a schedule, run it through the server-cron endpoint and read health over HTTP.
* New unit tests:
  * schedule calculation for 15 cases in America/New_York, including the March DST gap, month-end clamping (31 → Feb 28, Apr 30) and custom intervals with the anchor before or after now;
  * an ambiguous fall-back time runs exactly once;
  * an exhaustive check that successive runs never repeat or go backwards (a full year, and DST weeks for 15-minute and hourly schedules);
  * retention: no policy, keep-last plus protected, minimum one, GFS daily/weekly/monthly over 90 days, chains kept whole, unverified backups removed, the site's newest backup kept;
  * the job runner: wait, `run_one` running only its own job, and `run_one` giving up when the worker stays busy.
* `IncrementalTest` (full → incremental → incremental, plus a differential):
  * only changed and new files are stored (the 1,200 unchanged files are not), and deletions are recorded;
  * a file created by one increment and deleted by the next is handled;
  * the differential correctly omits a file that was never in the full base;
  * bases with dependents cannot be deleted;
  * **a chain restore over damaged files yields exactly the backed-up state**, and **undo returns exactly the damaged state**, with a journal larger than 64 KB.
* `ScheduleTest`:
  * a due schedule fires from a worker run exactly once, and the next run moves to the future;
  * a schedule that is due while another backup runs is postponed 5 minutes;
  * retention keeps the newest 2 plus the protected backup, and the others' files are removed;
  * incremental schedules restart the chain every 3 runs (`full, incr, incr, full`);
  * two failures send **one** throttled email (correct recipient, the reason, no database password), the health check reports "failed 2 times in a row", and a success resets it;
  * the pre-update backup captures only that plugin, synchronously, and skips installs, this plugin itself, and the disabled setting;
  * REST permissions and validation.

## Bugs found and fixed in this phase

1. **Undo replayed its journal forwards, which is wrong for create-then-delete sequences.** I found this by analysing the incremental restore design. If an operation created a file and a later step removed it, forward replay deleted nothing and then moved the file back, leaving a file that never existed before. The journal is now replayed **in reverse** (64 KB blocks read backwards, bounded memory, resumable). The incremental test exercises exactly this case.
2. **Validator rejected empty lists** (Phase 1): `range( 0, -1 )` is `[0, -1]`. An earlier test that sent `components: []` had been passing for the wrong reason: it got a type error instead of the intended message.
3. **Hook name collision:** the new "before worker run" action reused the worker's WP-Cron hook name, so the worker recursed until the stack overflowed. The action was renamed. The cron hook keeps its original name so existing scheduled events keep working.
4. A long run of unchanged files skipped the time-budget check in incremental backups; it now yields every 200 files.
5. `ScheduleService::run_now()` first changed the schedule's next run time to reuse the tick, which would race with a real tick. It now calls a shared `fire()` instead.
6. Nested schedule defaults were not applied when the `backup`/`retention` objects were omitted.
7. Test isolation: a Phase 1 test saves Settings in form mode, where an unchecked box means "off". That correctly persisted `pre_update_backup = false` in the shared test database, so the pre-update test passed alone but failed after it. Every integration test now starts from default settings. A Phase 1 maintenance test also compared the log too strictly, because daily maintenance now logs health notifications.

## Not yet verified (honest gaps)

* Emails were captured with WordPress's `pre_wp_mail` filter. No real mail server was used, so delivery is unverified (the plugin reports only whether `wp_mail()` accepted the message).
* The pre-update hook was exercised by calling the `upgrader_pre_install` filter directly with the arguments WordPress passes. An actual plugin update from wordpress.org was not run (no internet access here).
* The schedule and health UI were rendered and their endpoints tested over HTTP, but they were not clicked through in a browser.
* Incremental change detection uses size and modification time, like rsync's default. A change that keeps both is not detected; a periodic full backup (the "full every N" setting) bounds this.

## Remaining limitations

* There are no database incrementals: the database is always dumped completely.
* Restoring a single incremental backup needs every backup of its chain on this site. An incremental downloaded alone cannot be imported elsewhere; migration packages are always full.
* "Every 15 minutes" depends on something running the worker that often. WP-Cron alone only runs when the site has visits; use the server-cron command from Settings.
* Restore still overwrites but does not remove files newer than the backup (unchanged from Phase 4). Files deleted *between* chain members are removed, because they are recorded.

## Next: Phase 6 (cloud storage integrations)

A storage adapter interface with Amazon S3, S3-compatible services (Cloudflare R2, Backblaze B2, Wasabi), SFTP, FTP/FTPS, WebDAV, Google Drive, Dropbox and OneDrive. Credentials kept in the encrypted vault, resumable multipart uploads, remote browsing, restore from the cloud, 3-2-1 replication, and retention-locked storage where the provider supports it.
