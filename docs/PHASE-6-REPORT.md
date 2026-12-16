# Phase 6 Report: Remote storage

Written for: the project owner and reviewers tracking phase completion.

## Delivered

| Area | Implementation |
|---|---|
| Destinations | Eight types behind one resumable adapter interface (`StorageAdapter`). **Folder on this server** (e.g. a mounted backup disk). **S3-compatible**: Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, or any endpoint such as MinIO. **FTP / explicit FTPS**. **SFTP** (needs the PHP `ssh2` extension). **WebDAV** (Nextcloud, ownCloud, NAS). **Google Drive**, **Dropbox**, **OneDrive**. Managed on a new **Remote Storage** admin page and over REST. |
| No new dependencies | HTTP uses PHP curl directly, because the WordPress HTTP API buffers whole bodies in memory. Uploads stream a byte range of the file and downloads stream to disk, so memory stays bounded for multi-GB backups. AWS Signature V4 is implemented in-house and checked against AWS's published test vectors. FTP/FTPS speaks the protocol over sockets (the PHP `ftp` extension is often missing). |
| What is uploaded | The backup exactly as stored: the signed manifest plus its parts. Encrypted backups stay encrypted, so the provider never sees the key. Layout: `<root>/<site>/<backup-uuid>/…`. The manifest is uploaded **last**, so a remote copy without one is visibly incomplete. Each file's remote size is checked before moving on, and the manifest signature is re-checked before uploading. |
| Resumable transfers | Every adapter is a state machine (`upload_start` / `upload_step`, `download_start` / `download_step`) whose state is saved in the job checkpoint after each chunk. **S3**: multipart upload; a part is re-sent after a crash. **Dropbox**: upload sessions, resuming at the offset Dropbox reports. **Google Drive**: resumable sessions, resuming at the range the server committed. **OneDrive**: upload sessions with `nextExpectedRanges`. **FTP**: `.part` file plus `APPE` at the server's `SIZE`, then rename. **Local**: `.part` file plus rename. **WebDAV**: whole-file PUT to `.part` plus MOVE (not resumable within a file; see gaps). |
| Jobs | `storage.upload` (one backup to one destination) and `storage.download`. Transient errors (timeouts, 408/429/5xx) retry from the checkpoint with backoff. Permanent errors (bad credentials, 403, quota) fail at once with the provider's message. Cancelling or failing an upload aborts the remote multipart/session. A local backup cannot be deleted while it is being uploaded. |
| Auto-sync | A destination can copy **every new backup** automatically (hook `wpngm_backup_completed`). Any completed backup can also be copied from the Backups page, where each backup shows its remote copies and their status. |
| Cloud restore | **Browse backups** lists what is at a destination, including other sites' folders (useful for migration). **Download to this site** turns a remote backup into an *import*. Only file names a backup package may contain are accepted; anything else aborts the download. It then goes through the existing Phase 3 flow: unlock (this site's key, or the migration passphrase) and full verification before it becomes a backup that can be restored. Nothing downloaded is trusted before that. |
| Immutability | S3 **Object Lock** (GOVERNANCE or COMPLIANCE, N days) is set on every object, with Content-MD5 as Object Lock requires. The plugin records `locked_until` per copy. Manual deletion and remote retention refuse locked copies, and the storage service itself refuses a delete (tested against a mock that enforces locks). |
| Remote retention | "Keep the newest N copies" per destination. It never deletes a locked copy or a copy of a protected backup. Removing a destination never deletes remote files. |
| 3-2-1 health | Backup health reports whether the newest verified backup has a remote copy. A warning is raised when destinations exist but the newest backup is not off-site. A non-failing hint is shown when there are no destinations. |
| Alerts | Email (throttled, redacted) when an upload fails for good and when a backup is deleted (an early sign of a compromised admin account). |
| OAuth | Authorization code with **PKCE (S256)**. The single-use `state` is bound to the user who started the flow, expires after 15 minutes, and the callback requires the settings capability. Tokens are stored only in the encrypted vault; refreshed and rotated tokens are persisted, and a 401 triggers one refresh and retry. The site owner registers their own app (a client secret shipped in a public plugin cannot stay secret). Scopes are least privilege: Google `drive.file` (only files this plugin created) and the OneDrive app folder. |
| Secrets | Credentials live only in the AES-256-GCM vault (`dest.<id>`), are never returned by the API or rendered in pages, and are kept when an edit leaves the field empty. Changing the app's client ID drops its tokens, and changing an SFTP host clears the pinned host key. |
| SFTP host keys | The first successful test pins the server's host-key fingerprint, or you can enter it. After that, a different key is refused. |
| Schema | Version 5: `wpngm_destinations` and `wpngm_backup_copies` (keyed by backup UUID, so the copy record outlives the local backup). Upgrades apply automatically. |
| REST | `GET/POST /storage`, `PUT/DELETE /storage/{id}`, `POST /storage/{id}/test`, `POST /storage/{id}/connect`, `GET /storage/{id}/backups`, `POST …/backups/{site}/{uuid}/download`, `DELETE …/backups/{site}/{uuid}`, and `GET/POST /backups/{uuid}/copies`. Configuring destinations needs `wpngm_manage_settings`, downloading needs `wpngm_migrate`, deleting remote copies needs `wpngm_manage`. Users who can only back up see destination names and status, not configuration. |

## Test results

* **Unit: 244 tests. Integration: 72 tests. All pass on PHP 8.0.30 and 8.2.18. PHPStan level 6: no errors.**
* **HTTP end-to-end: 63/63** against the zip-installed plugin, **upgraded in place from 0.5.0 to 0.6.0**. The schema upgraded to 5 automatically, and all 28 existing backups were kept.
* **`StorageServersTest`** (10 tests) runs the adapters against real network servers started by the test:
  * a **mock S3 server** that verifies every SigV4 signature and every `x-amz-content-sha256` against the bytes actually received, implements multipart (rejecting non-final parts under 5 MiB and ETag mismatches), ListObjectsV2 with 3-key pages (to exercise continuation), ranged GET, and Object Lock;
  * a **WebDAV mock** with Basic auth, MKCOL/PUT/MOVE/PROPFIND/ranged GET/DELETE;
  * a **socket FTP server** (PASV, STOR/APPE/RETR/REST/SIZE/MLSD/RNFR/RNTO).

  For each: upload a 12 MiB file in 5 MiB chunks, with the state round-tripped through JSON between steps exactly as a job checkpoint does; list with and without a prefix; ranged download compared by SHA-256; idempotent delete; built-in connection test. Also: a wrong secret gives a permanent (non-retried) 403 that does not echo the secret; an injected 500 on a part is transient and the upload resumes from the saved state; Object Lock blocks deletion for single and multipart objects; correct virtual-host and path-style URLs (dotted buckets, R2); WebDAV refuses plain http to remote hosts; FTP login failure; path traversal is rejected.
* **`OAuthAdaptersTest`** (10 tests) runs Dropbox, Google Drive and OneDrive against in-memory fakes of their APIs that enforce bearer tokens, session offsets and ranges, pagination and not-found shapes. Full upload, list, download, delete and usage contract for each. **Dropbox** resumes at the server's `correct_offset` after a stale checkpoint. **Google Drive** resumes after the server committed only part of a chunk, folders are created once, and a re-upload replaces rather than duplicates. Token refresh, rotation and persistence; a mid-run revocation triggers one refresh; a revoked refresh token is a permanent error without the token in the message. PKCE S256 challenge and least-privilege scopes are checked, and the code exchange sends the verifier.
* **`RemoteStorageTest`** (13 WordPress integration tests):
  * validation and secret handling (ciphertext only in the database);
  * a local destination inside plugin storage is refused;
  * **upload → list → local deletion → cloud download → unlock → full verification gives a byte-identical backup**;
  * a remote copy tampered by one bit never becomes a backup (fails verification);
  * an unexpected file (`evil.php`) in the remote folder aborts the download and leaves no files;
  * auto-sync, remote retention, and locked copies surviving retention and manual deletion (HTTP 423) until the lock expires;
  * a permanent failure is not retried, marks the copy failed and sends the alert;
  * a transient failure is re-queued and resumes to completion;
  * health off-site states;
  * OAuth state bound to the user and single-use, and a new client ID drops the tokens;
  * REST permissions, no secrets in responses;
  * the storage page renders.
* **HTTP end-to-end:** extended with remote storage over real HTTP: create, test, copy, run the worker, list, refused duplicate download, page render, delete.

## Bugs found and fixed in this phase

1. **Container dependency cycle (would have stopped the plugin booting).** Job handlers → storage service → worker → runner → job handlers, and the same through the backup service. The integration bootstrap failed with "Circular dependency while resolving worker". The storage service now resolves the worker lazily, and the upload handler reads package files through a static `BackupService::package_files()`. This is also why the interrupted Phase 5 PHP 8.2 run (started before Phase 6 edits landed in the same files) hung; it was stopped and all suites were re-run on the final code.
2. **S3 path style:** an explicit `path_style = false` was ignored, and dotted bucket names broke TLS host matching with virtual-host URLs. Fixed: an explicit setting wins, and dotted buckets use path style. The UI offers Automatic / Path / Virtual-hosted.
3. **Ranged downloads could leave stale bytes** after an interrupted attempt (S3, WebDAV, OAuth providers). The local file is now truncated to the committed offset before each chunk.
4. **FTP protocol desynchronisation:** after a data transfer, the 226 reply was consumed by the next command. `FtpClient::finish()` now reads it explicitly.
5. **SFTP key authentication:** libssh2 needs the public key file as well, and the temporary key files were world-readable. Both keys are now written to owner-only (0600) temp files that are deleted in `finally`.
6. **`LocalAdapter::list('')`** rejected the empty prefix (found by the integration test). Fixed.
7. OAuth callback results were passed in the redirect URL. They now travel via a per-user transient, so no provider message is reflected from the query string.
8. Test-harness bugs found while writing the tests (not product bugs): the Drive fake reused IDs after deletes, and the integration comparison included the web-server protection files (`index.php`, `web.config`) that every storage folder carries.

## Not yet verified (honest gaps)

* **No real cloud accounts were used.** Amazon S3, R2, B2, Wasabi, Google Drive, Dropbox and OneDrive were tested against mocks that follow their documented protocols, and SigV4 was checked against AWS's official vectors. Provider-specific quirks (rate limits, eventual consistency, exact error bodies) still need one live run per provider before release.
* **SFTP is untested here:** this PHP build has no `ssh2` extension. The adapter shows a clear "extension missing" message and the type is disabled in the form. **Decision for you:** bundling `phpseclib` (pure PHP, MIT, about 1 MB) would make SFTP work on every host and allow testing it here. It is a dependency, so I have not added it without your approval.
* **FTPS** was not run against a TLS server. Many FTPS servers require TLS session reuse on the data connection, which PHP streams cannot provide; the adapter reports that case explicitly. Plain FTP was tested end to end.
* **WebDAV uploads are not resumable within a file** (whole-file PUT, up to a 1-hour timeout). An interrupted file restarts; completed files are not re-sent. Nextcloud's chunked-upload extension could be added later.
* The OAuth **browser redirect** (consent screen → `admin-post.php` callback) was tested at the service level, not clicked through with a real provider.
* Remote retention counts copies made by this plugin (copy records). Files placed at the destination by other means are listed but never deleted automatically.
