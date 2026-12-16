# WP NextGEN Migration — Security Design (Phase 1)

Written for: developers and security reviewers.

## Keys

* One or more 32-byte master keys in a **keyring** with ids (`sha256` prefix, non-secret).
* Location, in order of preference:
  1. `WPNGM_MASTER_KEY` constant (base64) in `wp-config.php`, read-only;
     `WPNGM_PREVIOUS_KEYS` (comma-separated) for old keys.
  2. `wp-content/wpngm-keys/keyring.php` (override with `WPNGM_KEY_DIR`): begins with
     `<?php exit; ?>`, written atomically with mode 0600, directory web-denied.
* Keys are **never** stored in the database (which is itself backed up), and the key
  directory is in `Paths::backup_exclusions()`.
* Master keys are never used directly. Purpose-bound subkeys come from HKDF-SHA256:
  `enc`, `stream`, `sign`, `audit`, `worker`.
* Rotation adds a new active key and keeps old ones, so existing ciphertexts, signatures
  and audit entries stay verifiable.
* If no key exists and the store is not writable, the keyring fails loudly. It never
  falls back to weaker storage.

## Encryption

| use | construction |
|---|---|
| small values (`Crypto`) | AES-256-GCM, random 96-bit nonce, 128-bit tag; version + key id bound as AAD |
| files (`StreamCipher`) | chunked AES-256-GCM (STREAM): per-file key = HKDF(stream subkey, random 128-bit salt); nonce = record counter; AAD = header ‖ counter ‖ final-flag ‖ caller AAD |

`StreamCipher` detects bit flips, record reordering, truncation (missing final record),
forged final flags, trailing data and header changes. Record lengths are bounded by the
declared chunk size before any allocation. Output goes to `*.part` and is renamed only
after full authentication. On failure nothing is left behind.

## Integrity

* `ManifestSigner`: HMAC-SHA256 over canonical JSON (keys sorted recursively, lists in
  order). The signature records its key id.
* Audit trail: `hash_n = keyid ":" HMAC(audit subkey, hash_{n-1} ‖ canonical(entry_n))`.
  A head pointer stored outside the table detects tail truncation. Forging a consistent
  chain requires the key file, not just database access.

## Input and request handling

* REST: every route has a capability-based `permission_callback`, a per-user
  fixed-window rate limit, and `Validator` schemas that reject unknown fields.
* admin-post / AJAX: `RequestGuard::enforce()` checks capability and nonce.
* Loopback worker: HMAC-signed timestamp (±120 s). Server-cron worker: random 192-bit
  secret stored encrypted in the credential vault, compared in constant time and rate
  limited per IP. It can only run already-queued jobs.
* Client IP: `REMOTE_ADDR` unless the peer is in the `wpngm_trusted_proxies` filter.
* Multisite: restore and migrate capabilities additionally require super admin.

## Filesystem

* `PathGuard::sanitize_relative()` rejects empty paths, absolute and UNC paths, drive
  letters, stream wrappers, `..`, control characters and null bytes, and Windows dot/space
  aliases. `resolve()` realpaths the deepest existing ancestor, so symlinks and junctions
  cannot escape.
* `ExtractionGuard` enforces entry count, per-entry and total size, compression ratio
  (ZIP bombs), actual-vs-declared bytes and free disk space. It rejects symlink entries
  and flags executable names in data-only locations.
* Storage directories get `.htaccess`, `web.config` and `index.php`. System Status makes
  a real HTTP request for a canary file and reports **EXPOSED** if it downloads (e.g.
  Nginx without deny rules).

## Secrets in output

`Redactor` masks secret-looking keys (password, token, api_key, secret, …), known
secret values (DB password, WP salts, master key), AWS keys, bearer tokens, JWTs,
private-key blocks, URL credentials, `key=value` secrets and wp-config `define()`s.
Every log entry, audit detail and exported report goes through it.

## Known limitations (Phase 1)

* The HMAC audit chain is tamper-evident, not tamper-proof: an attacker who can read the
  key file and write the database can rewrite history. Shipping the audit log off-site
  is planned with cloud storage (Phase 6).
* Server-cron key and keyring rotation are available to administrators. There is no
  separate approval workflow yet.

## Remote storage (Phase 6)

* Destination credentials and OAuth tokens are stored only in the AES-256-GCM credential vault
  (`dest.<id>`); they are never returned by the REST API, rendered in pages, or written to logs.
  Blank secret fields on edit keep the stored value.
* Backups are uploaded as stored: encrypted backups stay encrypted end to end; the provider never
  sees the key.
* TLS certificates are verified on every HTTPS request (WordPress CA bundle). WebDAV refuses plain
  http except to localhost; FTP offers explicit FTPS (plain FTP is clearly labelled as unencrypted).
  FTP data connections always go to the control host (PASV address ignored: no FTP bounce / SSRF).
* SFTP pins the host-key fingerprint (trust on first successful test, or entered by the admin).
* OAuth: authorization code + PKCE (S256); single-use `state` bound to the initiating user, 15 min
  expiry; callback requires the settings capability; least-privilege scopes (Drive `drive.file`,
  OneDrive app folder).
* Downloaded backups are untrusted until authenticated (site key or passphrase) and fully verified;
  only known package file names are accepted.
* S3 Object Lock makes copies immutable for N days; the plugin also refuses to delete locked copies.
* Destinations may point at private network addresses on purpose (NAS, MinIO); only administrators
  with `wpngm_manage_settings` can configure them.
## Lite/Pro licensing (0.7.0)

- Lite contains no paid logic. It asks the `ProBridge` (supplied by the Pro add-on through `wpngm_pro_bridge`), and every Pro feature is refused **in the backend** with `NotEntitledException`, which REST maps to 403 `wpngm_not_entitled`. Hiding UI is never the only check.
- Restore, import, download, verify and delete of existing backups are never gated.
- License verification, the key and token handling, and the threat model are in the Pro add-on's `docs/LICENSE-API.md` and `docs/LITE-PRO-ARCHITECTURE.md`.
