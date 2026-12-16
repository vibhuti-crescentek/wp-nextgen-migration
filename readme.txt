=== WP NextGEN Migration Lite ===
Contributors: wpnextgenmigration
Tags: backup, migration, restore, security, malware
Requires at least: 6.3
Tested up to: 6.8
Requires PHP: 8.0
Stable tag: 0.16.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Migration, backup, restoration and AI-assisted cyber recovery for WordPress.

== Description ==

WP NextGEN Migration Lite is the free edition. Backup, restore and migration are complete and
never depend on a license. **WP NextGEN Migration Pro** is a separate add-on that unlocks paid
features with a license key; the "Pro Features" page lists them.

**Lite and Pro (0.7.0)**

* New name: WP NextGEN Migration Lite (formerly WP Migrate AI). Backups made by 0.x stay importable.
* Pro add-on support: Pro plugs into Lite without duplicate menus or hooks.
* Incremental/differential backups and pre-update backups are now Pro features. Schedules that
  use them keep running as full backups without Pro, and existing incremental backups can always
  be restored, imported and downloaded.


**Scheduling and incremental backups (Phase 5)**

* Backup schedules: every 15 minutes, hourly, daily, weekly, monthly or every N hours, in the
  site timezone. Works with WP-Cron, server cron or loopback.
* Incremental and differential file backups (only what changed), restorable as a chain (Pro).
* Retention: keep the last N, keep D days, or daily/weekly/monthly rotation. Protected backups
  and backups that newer ones depend on are never deleted.
* Email alerts for failures and backup health problems; a health card on the dashboard.
* Automatic backup of a plugin or theme right before WordPress updates it (Pro).

**Restore (Phase 4)**

* One-click restore of this site from any verified backup, or restore only some parts
  (database, plugins, themes, media, other files). Restoring individual tables, plugins,
  themes, folders or files is a Pro feature.
* A safety backup of what will be replaced is made first (on by default).
* Staged, verified and atomic: a failed restore rolls back automatically, and any
  restore can be undone until you choose to keep it. A JSON restore report is provided.

**Migration (Phase 3)**

* Passphrase-protected migration packages (encrypted, authenticated, portable to any host).
* Import by resumable chunked upload or from a server folder (for very large sites).
* Compatibility checks before migrating; nothing starts unless they pass.
* URL, path and table-prefix conversion that is safe for serialized data.
* The live database is switched in one atomic step; failures roll back automatically,
  and a finished migration can be undone until you choose to keep it.

**Backups (Phase 2)**

* Full, database-only, files-only and custom backups (database, plugins, must-use
  plugins, themes, uploads, other wp-content files, optionally WordPress core and an
  encrypted copy of wp-config.php).
* Runs in the background in small resumable steps, so it works on shared hosting with
  short time limits and low memory. Interrupted backups resume where they stopped.
* Optional AES-256-GCM encryption, signed manifest, per-file SHA-256 index.
* Every backup is re-read and checked end to end before it is marked complete.
  Re-verify any backup at any time.
* Exclusion rules, protected backups, safe deletion, download as a standard tar file.

**Foundation (Phase 1)**


* AES-256-GCM encryption with a rotatable keyring stored outside the database and backups.
* Chunked, bounded-memory file encryption that detects tampering, truncation and reordering.
* Signed (HMAC-SHA256) manifests for backup integrity.
* Path traversal, symlink and ZIP-bomb protection for archive extraction.
* Tamper-evident audit trail (HMAC hash chain).
* Secret redaction for all logs and reports.
* Resumable background job engine: checkpoints, retries with backoff, crash recovery,
  cancellation and locking. Works with WP-Cron, loopback requests or real server cron.
* REST API with capability checks and rate limiting.
* System Status with real environment checks (including whether backup storage is
  publicly downloadable).

**Remote storage (Phase 6)**

* Copy backups to Amazon S3, Cloudflare R2, Backblaze B2, Wasabi or any S3-compatible
  storage, FTP/FTPS, SFTP (PHP ssh2 extension), WebDAV (Nextcloud), Google Drive,
  Dropbox, OneDrive, or another folder/disk on the server.
* Resumable chunked uploads and downloads in bounded memory; automatic copy of every new
  backup; remote retention; immutable copies with S3 Object Lock.
* Restore from the cloud: a remote backup is downloaded, authenticated and fully verified
  before it can be used.
* Credentials are stored encrypted; OAuth uses PKCE and least-privilege scopes.

AI and malware modules arrive in later phases and are not shown in the admin until they
work.

== Installation ==

1. Upload the `wp-nextgen-migration` folder to `/wp-content/plugins/`.
2. Activate it (network-activate on multisite).
3. Open **WP NextGEN Migration → System Status** and resolve any failures. On Nginx, add the rule it
   shows (or set WPNGM_STORAGE_DIR outside the web root) so backups cannot be downloaded directly.
4. Recommended: configure the server cron command shown under **Settings**.
5. Recommended: keep an offline copy of `wp-content/wpngm-keys/keyring.php`, or define
   `WPNGM_MASTER_KEY` in `wp-config.php`.

== Frequently Asked Questions ==

= Where are encryption keys stored? =

In `wp-content/wpngm-keys/keyring.php` (PHP-guarded, web-denied), or in the
`WPNGM_MASTER_KEY` constant if you define it. Keys are never stored in the database
and are excluded from backups.

= What happens when I delete the plugin? =

Nothing is deleted unless you enable "Delete plugin data on uninstall" in Settings.
Backups and keys are deleted only if you also enable "Delete backups on uninstall".

== Changelog ==

= 0.16.0 =
* New dashboard: an Overview with your restore points of the last 30 days, what needs attention, site status, recommended next steps and recent activity.
* Navigation in sections (Overview, Backup & Restore, Migration, Cloud Storage, Automation, Reports, License & Plans, Settings); the WordPress menu shows one entry per section.
* Backup schedules have their own page under Automation.

= 0.15.0 =
* Pro Features page: every Pro feature is now available (backup integrity monitoring, immutable backup protection, intelligent backup scheduler, advanced migration recovery).

= 0.14.0 =
* Pro Features page: the AI operations agent is now available in Pro.

= 0.13.0 =
* Restoring individual tables, files or folders is now part of Pro (selective_restore). Restoring whole parts (database, plugins, themes, media and so on) stays free.
* New action wpngm_operation_applied after a restore or migration is applied.

= 0.12.0 =
* Pro Features page: website digital twin and AI health intelligence are now available in Pro.

= 0.11.0 =
* Pro Features page: agency features are now available in Pro.

= 0.10.0 =
* Remote storage: wpngm_remote_delete_blocked filter (used by Pro ThreatGuard to freeze deletions during an incident).

= 0.9.0 =
* Migration engine: dry-run mode used by Pro's Migration Rehearsal (never changes the site).

= 0.8.0 =
* Pro Features page: AI Migration Planner is now available in Pro.

= 0.7.0 =
* Renamed to WP NextGEN Migration Lite (slug wp-nextgen-migration). Archive format unchanged.
* Pro add-on seams (ProBridge, ChangeTracker, wpngm_pro_boot); Pro Features page; locked Pro options.
* Incremental/differential and pre-update backups moved to the Pro add-on.

= 0.6.0 =
* Phase 6: remote storage (S3-compatible, FTP/FTPS, SFTP, WebDAV, Google Drive, Dropbox,
  OneDrive, local folder), auto-sync, cloud restore, Object Lock immutability, remote
  retention, 3-2-1 health, upload-failure and backup-deletion alerts.
* Database schema 5 (destinations, remote copies); upgrades automatically.

= 0.5.0 =
* Phase 5: schedules, incremental/differential backups, retention, failure notifications,
  backup health, pre-update backups.
* Fix: undo now replays its journal in reverse (correct for files created then removed).
* Fix: empty lists were rejected by input validation.

= 0.4.0 =
* Phase 4: one-click and selective restore, backup content browser, pre-restore safety
  backup, post-restore consistency checks and report, undo/keep.
* Fix: an interrupted table switch could lose the undo map.

= 0.3.0 =
* Phase 3: migration packages, import (chunked upload / server folder), preflight checks,
  serialization-safe search & replace, staged import with atomic switch, undo and automatic rollback.
* New Migration admin page and import/migration REST API.

= 0.2.0 =
* Phase 2: backup engine, verification, Backups admin page, backup REST API.
* Security: file scanning and directory deletion never follow NTFS junctions
  (PHP 8.0 reports them as directories).
* Security: an interrupted encrypted write never reuses an AES-GCM nonce on retry.

= 0.1.0 =
* Phase 1: architecture, plugin foundation and security framework.
