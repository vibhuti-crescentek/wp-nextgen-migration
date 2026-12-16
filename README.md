# WP NextGEN Migration Lite

Back up, restore and migrate WordPress sites. This is the free edition: backup, restore and migration are complete and never need a license.

**Version** 0.16.0 · **WordPress** 6.3+ · **PHP** 8.0+ · **License** GPL-2.0-or-later

> This is a pre-1.0 release. Try it on a staging site before relying on it in production.

## Features

**Backups**
- Full, database-only, files-only or custom backups, with exclusion rules.
- Run in small resumable steps in the background, so they suit shared hosting with short time limits and low memory.
- Optional AES-256-GCM encryption.
- Every backup is read back and checked before it is marked complete.

**Restore**
- Restore the whole site, or only the database, plugins, themes, media or other files.
- A safety backup is made first by default.
- A failed restore rolls back automatically, and a finished one can be undone until you choose to keep it.

**Migration**
- Passphrase-protected packages that work on any compatible host.
- Import by resumable upload, or from a server folder for very large sites.
- Compatibility checks run before anything changes.
- URLs, paths and table prefixes are converted safely, including in serialized data.

**Schedules and remote storage**
- Schedules from every 15 minutes to monthly, with retention rules and failure emails.
- Copy backups to Amazon S3 and compatible services (Cloudflare R2, Backblaze B2, Wasabi), Google Drive, Dropbox, OneDrive, WebDAV, FTP/FTPS, SFTP or another server folder.

## Requirements

- WordPress 6.3 or newer and PHP 8.0 or newer.
- The PHP `openssl` extension, for encryption.
- Recommended: `curl` for remote storage, `zlib` for compression and `sodium` for faster cryptography.
- SFTP storage needs the `ssh2` extension.

**System Status** in the plugin checks your server and explains anything that is missing.

## Installation

1. Select **Code → Download ZIP** on this page and extract it.
2. Rename the extracted folder to `wp-nextgen-migration` and copy it to `wp-content/plugins/`.
3. Activate **WP NextGEN Migration Lite** under **Plugins**.
4. Open **WP NextGEN Migration → System Status** and fix any failures.

Or clone it from your site's root folder:

```bash
git clone https://github.com/vibhuti-crescentek/wp-nextgen-migration.git wp-content/plugins/wp-nextgen-migration
```

The plugin has no build step and does not need Composer to run.

### Before your first backup

- **Block public downloads.** On Nginx, add the rule shown in System Status, or move storage outside the web root with `WPNGM_STORAGE_DIR`.
- **Keep a copy of your encryption key.** Store `wp-content/wpngm-keys/keyring.php` somewhere safe and offline. Keys are never included in backups.
- **Use server cron if you can.** Settings shows the command. It is more reliable than WP-Cron.

## Configuration

These optional constants go in `wp-config.php`:

| Constant | Purpose |
|---|---|
| `WPNGM_STORAGE_DIR` | Where backups are stored |
| `WPNGM_KEY_DIR` | Where the encryption keyring is stored |
| `WPNGM_MASTER_KEY` | Supplies the encryption key directly instead of using the keyring file |

## Uninstalling

Deleting the plugin keeps your data unless you turn on **Delete plugin data on uninstall**. Backups and keys are removed only if you also turn on **Delete backups on uninstall**.

## Pro add-on

WP NextGEN Migration Pro is a separate, licensed add-on. It adds incremental and pre-update backups, restoring individual files and tables, migration planning and rehearsal, security monitoring, multi-site management and AI assistance. The **Pro Features** page in the plugin has the full list.

You can always restore, import and download your existing backups without Pro, including incremental ones.

## Development

```bash
composer install
composer test      # unit tests, no WordPress needed
composer analyse   # PHPStan
```

Enable the `sodium` extension on the command line before running the tests.

Integration tests need a disposable WordPress install. **Never point them at a real site:** they empty tables and run the uninstaller. Setup notes are in [phpunit-integration.xml.dist](phpunit-integration.xml.dist).

| Document | Covers |
|---|---|
| [Architecture](docs/ARCHITECTURE.md) | Code layout, services and the job engine |
| [Archive format](docs/ARCHIVE-FORMAT.md) | How backup packages are structured |
| [Security](docs/SECURITY.md) | Encryption, access control and known limitations |
| [readme.txt](readme.txt) | Full feature list and changelog |

## License

[GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html)
