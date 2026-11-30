# FARAST incremental external backup architecture

Date: 2026-11-28
Base: `main` at `19871c971388f337e3363532271d76dbcf69f5ff`
Status: draft implementation under PR #767; `FARAST_BACKUP_INCREMENTAL=false`; no provider account, bucket, credentials, or production data touched.

## Decisions

1. **Do not use Arvan as a backup destination.** It remains the proposed Iran-resident primary only. PR #766 is merged and the service rejects Arvan endpoints for backup targets.
2. **Cloudflare R2 is not the current choice.** Its 10 GB-month Standard allowance, 1M Class A, 10M Class B, and free egress are attractive, but the current R2 activation guide requires completing a subscription checkout, and Cloudflare's billing guide says a primary payment method is required to purchase Cloudflare products. This conflicts with the no-foreign-card constraint. Sources: https://developers.cloudflare.com/r2/get-started/ and https://developers.cloudflare.com/billing/get-started/create-billing-profile/
3. **Backblaze B2 is now the preferred external backup target** because its official pricing gives the first 10 GB permanently free, Class A/B/C API transactions free, and egress free up to 3× average monthly stored data. Backblaze's official help guide says B2 can be started without a billing method; account creation and B2 enablement do not require a payment card. FARAST caps storage at 9,000,000,000 bytes (9 GB decimal) and remote downloads at 20 GB/month, below the 27 GB egress allowance at 9 GB average storage. Sources: https://www.backblaze.com/cloud-storage/pricing and https://help.backblaze.com/hc/en-us (Backblaze B2 signup guide).
4. **Tigris Standard is the S3-compatible fallback if Backblaze registration or connectivity fails.** It includes 5 GB Standard storage, 10,000 Class A, 100,000 Class B and zero egress, with metered overage. FARAST caps Tigris at 4 GiB and 8,000/80,000 operations. Source: https://www.tigrisdata.com/pricing/
5. **Upload.am is a possible secondary cold-copy option, not the primary object store.** It advertises 25 GB free and 5 GB per file with a public REST API, but its GDPR page places files in Sweden and app servers in the US, its terms disclaim uninterrupted availability, and its FAQ warns about account deletion after 180 days of inactivity. It is only an optional encrypted cold copy after adapter and retention tests, not a dependable primary backup. Sources: https://www.upload.am/en/price, https://upload.am/en/faq, https://upload.am/docs/api, https://upload.am/en/gdpr, https://upload.am/en/terms
6. Google Drive is excluded for app/database backups unless Google grants express prior written consent under its Drive API terms: https://developers.google.com/drive/api/terms. No provider account or API key is created by this code change. No credentials go into Git.

## Current backup behavior and why it is blocked

- The existing `StorageBackupService::createArchive()` downloads every active managed object into a full encrypted ZIP every run.
- It then uploads the ZIP, downloads the entire ZIP again, and verifies the archive. This can consume the whole Arvan 20 GB monthly traffic allowance if the source volume holds 5 GB and the backup runs weekly.
- PR #766 now blocks full archive creation when `iran_primary` sources exist unless a dangerous override is explicitly configured. That is a safety gate, not incremental backup.
- Existing `StorageManagedFile.checksum` and `size_bytes` provide a source identity without downloading the object again. This metadata must be validated before it is trusted.

## Target design: immutable content-addressed objects + encrypted snapshot manifests

### Data model

- `storage_backup_objects`: one row per immutable encrypted blob per destination volume; fields include destination volume, plaintext SHA-256, plaintext size, encrypted object key, encrypted size, status, verified timestamp, and metadata. Unique key: (destination volume, plaintext SHA-256, keyed encryption-key fingerprint). This prevents reuse of ciphertext created under a different backup key.
- `storage_backup_run_objects`: pivot linking each completed snapshot run to the exact set of blobs referenced by its manifest.
- Existing `storage_backup_runs` remains the run/audit record. Its `object_key` points to the encrypted manifest, not a full ZIP, for format v3.
- Never infer that a blob exists solely because a row exists. New blobs are read back and authenticated before publication; retained blobs are reconciled by HEAD at least every 30 days. If a required object is missing, scheduled jobs fail closed rather than unexpectedly downloading Iran-primary sources.

### Snapshot algorithm

1. Acquire the existing global backup lock and preflight a healthy, non-Arvan S3-compatible external destination.
2. Create a consistent local database dump using the existing supported driver-specific tools. Collect local private/public/legacy files, but exclude managed staging files from these directories because they are stored once as separate content-addressed blobs.
3. For each managed file, use its persisted SHA-256 and size. If a verified content-addressed blob already exists on the external target, reuse it without reading the source object. If it is new, reserve two Iran operations, issue HEAD to verify the provider-reported size against SQL metadata, then GET exactly once, verify SHA-256 and size, encrypt it as a streaming object, and upload it. If the HEAD size differs, stop before downloading bytes. A missing/invalid checksum is a hard failure; never silently fall back to reading the entire Iran volume.
4. Encrypt local files and the database dump using the same streaming encryption format; deduplicate by SHA-256.
5. Build an authenticated encrypted manifest mapping every restore path to a blob key, checksum, size, and source metadata. The manifest includes database driver, schema/format version, snapshot time, object count and inventory HMAC.
6. Upload the manifest last. Read it back and verify checksum, authentication, and structure. Only then mark the run completed and attach the blob-reference pivot rows.
7. Retain the latest verified weekly snapshot and latest verified manual snapshot (configurable, bounded). After the new manifest is verified, remove old manifests and garbage-collect only blobs that have no remaining run references. Delete remote blobs before deleting their DB rows/counters. Keep verified orphan blobs for 35 days so an interrupted baseline can reuse already-uploaded content; garbage-collect only after the grace period.
8. Restore downloads the selected encrypted manifest and its referenced blobs, authenticates/decrypts each blob into the existing safe staging paths, then reuses the current database restore and remote-object staging flow. Existing ZIP v1/v2 restore remains supported for old backups.

### Important limitation before enabling at larger scale

The current v3 format is **incremental for managed object blobs, not for the database/local-files core archive**. Each run still creates a complete encrypted core snapshot (database dump plus local private/public files) and uploads it as a new content-addressed blob. That core blob is verified and retained alongside the previous verified run until the new manifest is committed. Therefore:
- the full compressed core snapshot must fit under the provider's per-object and local capacity limits;
- old and new core snapshots may temporarily coexist during safe rotation;
- if the database/core snapshot becomes large, the current 9 GB B2 / 4 GiB Tigris cap may prevent rotation even when the final retained backup would fit.

Do not describe this as fully incremental database backup and do not enable it for a large core snapshot until a separate chunked-core format (or a tested database-native incremental strategy) is implemented. The current PR intentionally keeps the feature disabled by default.

### Encryption

- Use PHP Sodium `secretstream_xchacha20poly1305` for bounded-memory streaming encryption/decryption. Never read a multi-GB file into a PHP string.
- Derive separate encryption/authentication keys from `FARAST_BACKUP_ENCRYPTION_KEY` using domain-separated HMAC-SHA-256 derivation. Deduplication identity includes a keyed fingerprint; do not rotate this key until a multi-key restore/keyring design exists. Preserve the exact Laravel `APP_KEY` too, because encrypted storage credentials depend on it.
- Each new blob uses a fresh secretstream header. Reused content reuses the already encrypted blob; no deterministic nonce reuse.
- The manifest is authenticated and encrypted independently. Object keys are HMAC-derived opaque identifiers, not plaintext paths, user IDs, or raw SHA-256 hashes.
- Fail closed if sodium is unavailable or the backup key is missing/weak. Do not introduce a plaintext fallback.

### Cost and traffic controls

- Backblaze B2 Standard local cap: 9,000,000,000 bytes (9 GB decimal), leaving at least 1 GB below the published 10 GB free storage. Its free egress is up to 3× average monthly stored data; FARAST uses a stricter 20 GB/month remote-download cap, below 27 GB at the maximum 9 GB storage level. The code records every remote GET before transfer.
- Tigris fallback local cap: 4 GiB, 8,000 Class A and 80,000 Class B operations/month, below its 5 GB / 10,000 / 100,000 free tier. Tigris egress is free, but the same local egress cap remains as a safety limit.
- Only one active external backup destination is allowed. Operation, Iran-source-read and external-egress reservations are transactional. Count failed/uncertain requests conservatively. The account-wide source ledger caps Iran-primary reads at 1 GiB per run, 5 GiB per month, and 7,000 HEAD+GET operations/month (two operations per new source object). If counters are missing or cannot be reconciled, pause uploads.
- Backblaze's Class A/B/C transactions are free; its published Class D allowance is 2,500/day before a small charge. FARAST avoids high-frequency listings and full bucket scans and applies low request caps to its own S3 operations. Tigris has its own monthly Class A/B quotas.
- Ordinary S3 uploads must not perform a full-object readback after PUT. Send Content-MD5 so the provider validates transport integrity, attach SHA-256 object metadata, and verify with a single HEAD. Full authenticated readback remains mandatory for newly written incremental backup blobs/manifests; those reads are charged against the 20 GB/month local egress ledger.
- Do not enable Infrequent Access or Archive tiers; retrieval/minimum-retention charges and restore delay are unnecessary for the free Standard tier.
- Do not run periodic full-object source verification. Verify every new blob once by remote readback and authenticated decryption; verify the manifest every run; HEAD-reconcile reused blobs at most once per 30 days; full restore drills remain explicit.
- Initial baseline is a one-time read of current source objects, capped at 1 GiB/run and 5 GiB/month. It is resumable: verified unreferenced blobs survive for 35 days and are reused on retry. Start it explicitly only after the user configures the provider. Subsequent runs read only changed/new objects.
- A changed or newly added file is a new blob; unchanged files are not downloaded from Iran again. Deleted files are omitted from the next manifest, and their old blobs are garbage-collected only after all retained snapshots stop referencing them.
- The current 5 GB Arvan storage allowance does not imply the entire 5 GB can be used for a one-shot baseline: preserve traffic headroom for normal site use and stop at the configured daily/monthly budget.

## Implementation sequence and current status

1. **Implemented on PR #767:** schema/models for content-addressed blobs, run references, and monthly usage ledger; no provider calls.
2. **Implemented on PR #767:** streaming Sodium secretstream encryption/decryption, authenticated chunks, partial-file cleanup, and tamper/wrong-key tests. Large-file memory is bounded to 1 MiB chunks.
3. **Implemented on PR #767:** format-v3 manifest writer alongside legacy ZIP v1/v2; feature remains disabled by default.
4. **Implemented on PR #767:** atomic monthly operation/source-read reservations, Backblaze-first / Tigris-fallback target validation, one-active-target guard, provider-specific 9 GB Backblaze / 4 GiB Tigris storage ceilings, 20 GB monthly egress ceiling, and no-full-readback ordinary S3 upload verification.
5. **Implemented on PR #767:** v3 restore materialization into existing safe staging paths; legacy ZIP restore remains supported.
6. **Implemented on PR #767:** reference-aware retention, 35-day verified-orphan grace for interrupted baseline retries, monthly HEAD reconciliation, and one-active-external-target enforcement.
7. **Added on PR #767:** service-level baseline/unchanged/changed/new-object tests; deleted-file exclusion; zero repeated source reads for unchanged content; two-request HEAD+GET accounting; orphan grace/reuse and key-rotation dedup tests; authenticated manifest-tamper rejection; and a full v3 restore-command test that restores the database, managed-file staging, backup inventory and exhausted quota ledger. Existing legacy ZIP v1/v2 restore tests remain in the suite. **Still required before enablement:** all required CI on the final head and a live non-sensitive Tigris upload/restore drill. The latest suite also passes dedicated tests that fail closed on missing SHA-256, reject stale HEAD size before GET, and remove partial remote uploads.
8. The latest observed CI on 2026-11-30 passed all required checks on head `6d0e30a`; later commits add initial-manifest egress metering, pre-upload capacity reservations, cleanup tracking, Backblaze B2 support and tests. The current head must complete CI again. Voice-model smoke is skipped by workflow condition. Keep PR #767 draft and `FARAST_BACKUP_INCREMENTAL=false` until all required checks pass.
9. Only after the user has created a Tigris account and configured a private bucket through the protected admin UI, perform one tiny non-sensitive upload/restore drill and verify quotas. The initial baseline is resumable, capped at 1 GiB/run and 5 GiB/month, and counts HEAD+GET as two Iran operations per new object with a 7,000/month cap. Preserve both `FARAST_BACKUP_ENCRYPTION_KEY` and Laravel `APP_KEY`; never enable production backup automatically merely because a volume exists.

## Non-actions

- No Arvan API call, bucket creation, upload, download, listing, deletion, or credential use.
- No Cloudflare R2 subscription or payment setup.
- No Tigris or Upload.am account/API token creation.
- No live data migration, deletion, or production environment change.
- No override of `FARAST_BACKUP_ALLOW_IRAN_PRIMARY_FULL_READS`.
