# WP NextGEN Migration backup format, version 1

This document is for developers writing tools that read, restore or migrate WP NextGEN Migration backups. The plugin must keep reading every format version it has ever written.

## Layout

A backup is a directory named after its UUID:

```
wp-content/wpngm-storage/backups/<uuid>/
  manifest.json                 signed description (always plain JSON)
  database.sql.gz[.enc]         SQL dump            (if the database was selected)
  files.tar.gz[.enc]            file archive        (if any file component was selected)
  files.index.jsonl.gz[.enc]    per-file SHA-256    (with files.tar)
  files.deleted.jsonl.gz[.enc]  deleted files       (incremental / differential only)
  .htaccess, web.config, index.php   web-access denial (not part of the backup)
```

A download is a plain, uncompressed tar named `wpmai-backup-<uuid>.tar`. It contains `wpmai-backup-<uuid>/manifest.json` and the part files, stored unchanged.

## manifest.json

```json
{
  "format": "wpmai-backup",
  "format_version": 1,
  "manifest": { ... },
  "signature": { "algorithm": "hmac-sha256", "key_id": "...", "value": "<hex>" }
}
```

`signature` is computed by `ManifestSigner` over the canonical JSON of `manifest`, using a subkey of the site keyring. If anything inside `manifest` changes (sizes, checksums, segment tables, site data), verification fails. Readers must reject a `format_version` higher than the one they support.

Fields in `manifest`:

| field | meaning |
|---|---|
| `uuid`, `type`, `trigger`, `label`, `components` | identity and scope |
| `created_at`, `finished_at` | ISO-8601 UTC |
| `generator` | `{plugin, version}` |
| `site` | home/siteurl, WP/PHP/DB versions, charset, table prefixes, multisite, paths, active plugins, theme, locale. No secrets. |
| `parts` | file name → part descriptor (below) |
| `database` | `{format: 1, tables[], rows{table: n}, total_rows}` or `null` |
| `files` | `{count, bytes, roots{alias: source path}, excluded_patterns[], excluded_count}` or `null` |
| `warnings` | `skipped`, `changed`, `vanished` (each a list of up to 200–500 items) plus their `*_count` totals |
| `mode` | `full`, `incremental` or `differential` (absent in older backups = `full`) |
| `chain` | UUIDs of the backups this one builds on, oldest first (the first is a full backup); empty for full backups |

Part descriptor:

| field | meaning |
|---|---|
| `role` | `database`, `files`, `index` or `deleted` |
| `compression` | `gzip-multimember` |
| `encrypted`, `encryption`, `key_id` | `aes-256-gcm-stream-v1` and the keyring key id, when encrypted |
| `size`, `sha256` | exact byte length and SHA-256 of the part file |
| `plain_bytes` | total decompressed length |
| `records` | number of encrypted records **including counter gaps** (= last counter + 1) |
| `segments` | list of `[file offset, first record counter, byte length, decompressed bytes]` |

## Segments and compression

Each background-job step writes one **segment**: a complete gzip member. A segment's compressed bytes are, if encrypted, wrapped in StreamCipher records (below). Because every segment is self-contained:

* a reader can start at any segment, given its offset (and counter, if encrypted) from the manifest;
* a writer that crashes mid-segment truncates the file back to the last committed byte and rewrites only that segment.

An unencrypted part is a standard multi-member gzip file (`gzip -dc` works).

## Encryption (`aes-256-gcm-stream-v1`)

The file header is:

```
"WPMAIENC" | version(1) | key_id_len(1) | key_id | chunk_size(u32 BE) | salt(16)
```

The record key is `HKDF-SHA256(master[key_id], salt, info "wpmai-v1-stream")`. Each record is laid out as:

```
final_flag(1) | ciphertext_len(u32 BE) | ciphertext | GCM tag(16)
```

* Nonce: `0x00000000 || counter (u64 BE)`.
* AAD: `header || counter (u64 BE) || final_flag || part_aad`.
* `part_aad` = `"wpmai-backup:<uuid>:<part file name>"`, so a part cannot be swapped into another backup or into another role.
* The last record is an empty record with `final_flag = 1`, which detects truncation.

**Counter gaps.** If a write is interrupted, the records it already put on disk are discarded. The retry then jumps the counter past every counter those discarded bytes could have used, so a GCM nonce is never reused with different plaintext. Counters are therefore increasing but not necessarily contiguous between segments. Always decrypt segment by segment, starting each one at the counter in its descriptor (`PartReader`). `StreamCipher::decrypt_file()` assumes contiguous counters and is not used for backup parts.

The key file is stored outside the backup directory and outside every backup. Without it, encrypted parts cannot be decrypted.

## database.sql

UTF-8 text with exactly one statement or comment per line. String literals escape `\n` and `\r`, so no statement contains a raw newline.

```
-- WPMAI-SQL 1
-- Server: <version>
SET NAMES utf8mb4; SET foreign_key_checks = 0; SET unique_checks = 0;
SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'; SET time_zone = '+00:00';
-- WPMAI-TABLE `wp_posts`
DROP TABLE IF EXISTS `wp_posts`;
CREATE TABLE `wp_posts` (...);
INSERT INTO `wp_posts` (`ID`,...) VALUES (...),(...);      at most ~1 MiB per statement
-- WPMAI-TABLE-END `wp_posts` rows=123
-- WPMAI-TABLE-MISSING `wp_x`                               table dropped during the backup
-- WPMAI-END tables=12 rows=4567
```

* Strings use MySQL backslash escaping. Binary, BIT and spatial columns are written as `0x…` hex.
* Generated columns are omitted (MySQL recomputes them).
* Tables are paged by an integer primary key where possible, otherwise by `ORDER BY key LIMIT/OFFSET`.
* The dump is **not** a single transactional snapshot: a row changed while the export runs may be captured before or after the change.
* Never exported: the plugin's own tables (`<base_prefix>wpngm_*`), options and site-meta named `wpngm_*`, and the plugin's transients.

## files.tar

POSIX ustar with PAX extended headers for names longer than 100 bytes, non-ASCII names, and sizes of 8 GiB or more. Only regular files are stored: no directories, links or devices. Readers must reject any other entry type. Entry names begin with a component alias:

| alias | restored to |
|---|---|
| `plugins/` | `WP_PLUGIN_DIR` |
| `mu-plugins/` | `WPMU_PLUGIN_DIR` |
| `themes/` | theme root |
| `uploads/` | uploads base directory |
| `wp-content/` | `WP_CONTENT_DIR` (other files, excluding the directories above) |
| `core/` | `ABSPATH` (WordPress core, opt-in) |
| `config/wp-config.php` | `wp-config.php` (encrypted backups only) |

Symbolic links and NTFS junctions are never followed. They are listed in `warnings.skipped`. A file that changed while it was being copied is stored with exactly the size recorded in its header (padded or cut) and listed in `warnings.changed`.

## files.index.jsonl

One JSON object per archived file, in archive order:

```json
{"p":"uploads/2024/11/a.jpg","s":12345,"m":1700000000,"h":"<sha256>"}
```

`p64` (base64) replaces `p` for names that are not valid UTF-8. Index segment *i* lists exactly the files whose data ends in tar segment *i*. The verifier relies on this to check each segment independently.

## Verification

A backup's status is `completed` only after `BackupVerifier` passes every check:

1. the manifest signature is valid and the format version is supported;
2. every part's size and SHA-256 match the manifest;
3. every database segment decrypts and decompresses, every line is a complete statement, and the per-table row counts and the end marker match the manifest;
4. every tar segment decodes, and every file's name, size and SHA-256 match the signed index, with the totals matching the manifest;
5. every encrypted part ends with an authenticated final record exactly at the end of the file.

Re-verification (`backup.verify`) repeats every check. A failure marks the backup unverified but never deletes it.

## Incremental and differential backups (added in 0.5.0, same format version)

* `files.tar` and `files.index` contain only files that are new or changed (different size or
  modification time) compared with the effective state of `chain`: each member applied oldest →
  newest, later versions win, and each member's deleted list removes paths.
* `files.deleted.jsonl` lists one `{"p": path}` (or `p64`) per line: paths present in that state
  that no longer exist on disk. A path that still exists but is now excluded is never listed.
* `manifest.files` adds `unchanged` (files skipped) and `deleted` (paths listed).
* The database part is always a complete dump.
* To restore: apply each chain member's files and then its deleted list, oldest first. The
  database comes from the backup itself. Every member must be present and verified.

## Frozen format identifiers (0.7.0 rename)

The product was renamed from "WP Migrate AI" to "WP NextGEN Migration" in 0.7.0. The strings below are **format identifiers, not branding**. They are bound into encryption (AAD/HKDF info) and signatures, so they keep their original `wpmai` spelling forever. Renaming any of them would make every existing backup unreadable:

`"format": "wpmai-backup"`, the `wpmai-backup:<uuid>:<part>` AAD, the `wpmai-backup-<uuid>/` tar prefix and download name, `WPMAIENC`, the `-- WPMAI-SQL/TABLE/TABLE-END/TABLE-MISSING/END` dump markers, `wpmai-portable-key:`, the `wpmai:` encrypted-string prefix, `wpmai-key-id|`, and the `wpmai-v1-<purpose>` HKDF info.
