# FARAST incremental external backup architecture

Date: 2026-11-28
Base: `main` at `19871c971388f337e3363532271d76dbcf69f5ff`
Status: draft implementation under PR #767; `FARAST_BACKUP_INCREMENTAL=false`; no provider account, bucket, credentials, or production data touched.

## Decisions

1. **Do not use Arvan as a backup destination.** It remains the proposed Iran-resident primary only. PR #766 is merged and the service rejects Arvan endpoints for backup targets.
2. **Cloudflare R2 is not the current choice.** Its 10 GB-month Standard allowance, 1M Class A, 10M Class B, and free egress are attractive, but the current R2 activation guide requires completing a subscription checkout, and Cloudflare's billing guide says a primary payment method is required to purchase Cloudflare products. This conflicts with the no-foreign-card constraint. Sources: https://developers.cloudflare.com/r2/get-started/ and https://developers.cloudflare.com/billing/get-started/create-billing-profile/
3. **Tigris Standard is the selected external backup target** because it is S3-compatible, explicitly says no card to start, includes 5 GB Standard storage, 10,000 Class A (PUT/COPY/POST/LIST), 100,000 Class B (GET/SELECT/other), and zero egress. It is not unlimited: storage and operations beyond the free allowance are metered at published rates. FARAST enforces lower local ceilings and stops before any overage. Source: https://www.tigrisdata.com/pricing/.
4. **Backblaze B2 is a future candidate, not currently approved by FARAST.** It advertises 10 GB always-free storage and no-card signup, but B2 buckets are versioned by default: ordinary S3 DeleteObject creates a hide marker and leaves prior versions stored. Lifecycle rules delete hidden versions only after at least one day and a daily lifecycle pass. The current FARAST cleanup accounting assumes immediate deletion, so enabling B2 now could undercount stored bytes and risk overage. Do not configure B2 until version-aware deletion/lifecycle reconciliation is implemented and tested. Sources: https://www.backblaze.com/cloud-storage/pricing ; https://www.backblaze.com/docs/cloud-storage-s3-compatible-api-bucket-versions ; https://www.backblaze.com/docs/cloud-storage-lifecycle-rules.
4. **Backblaze B2 has a larger free allowance (10 GB) and no billing method is required to start, but it is not the selected backup provider yet.** Official sources: https://www.backblaze.com/cloud-storage/pricing and https://help.backblaze.com/hc/en-us. The B2 S3 endpoint is regional and supports both path-style and virtual-hosted addressing: https://www.backblaze.com/docs/cloud-storage-present-a-branded-s3-endpoint.
   - B2 retains all object versions by default. S3 DeleteObject hides a file by creating a hide marker; it does not immediately remove the older data. Hidden versions continue to count against storage until lifecycle deletion.
   - The “Keep only the last version” lifecycle setting still hides an older version for at least one day, and lifecycle processing runs daily. A normal S3 ListObjectsV2 inventory does not expose all hidden versions.
   - FARAST's current backup cleanup/capacity ledger assumes a completed DeleteObject has physically reclaimed object storage. Selecting B2 without a provider-aware version cleanup/reconciliation path would undercount actual usage and could exceed the free 10 GB allowance.
   - Therefore keep Tigris Standard as the selected destination for PR #767. Reconsider B2 only after implementing and testing version-aware B2 cleanup (or a provider-side lifecycle reconciliation that safely accounts for hidden versions), and reserve temporary capacity for the delayed physical deletion.
   - Storj's surfaced offer is a 30-day free trial, not a permanent free storage tier, so it is not a replacement for the ongoing backup target.
5. **Arianet BaaS Storage is a conditional Iran-resident add-on, not counted in the guaranteed capacity.** Its Free plan advertises 1 GB Storage, 500 MB Postgres, 5 GB/month egress and 50 MB/file in Tehran 1. The official S3 guide warns that S3 access may not be included in the Free plan; projects pause after 7 idle days (data remains and wakes on request). It is worth checking only when the user creates the free Project; do not build a new integration or count its capacity until the panel confirms S3 access. Sources: https://www.ariaservice.net/products/baas ; https://docs.ariaservice.net/en/baas/storage ; https://docs.ariaservice.net/en/baas/faq.
6. **Upload.am is a possible secondary cold-copy option, not the primary object store.** It advertises 25 GB free and 5 GB per file with a public REST API, but its GDPR page places files in Sweden and app servers in the US, its terms disclaim uninterrupted availability, and its FAQ warns about account deletion after 180 days of inactivity. It is only an optional encrypted cold copy after adapter and retention tests, not a dependable primary backup. Sources: https://www.upload.am/en/price, https://upload.am/en/faq, https://upload.am/docs/api, https://upload.am/en/gdpr, https://upload.am/en/terms
7. Google Drive is excluded for app/database backups unless Google grants express prior written consent under its Drive API terms: https://developers.google.com/drive/api/terms. No provider account or API key is created by this code change. No credentials go into Git.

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
7. Retain the latest verified weekly snapshot and latest verified manual snapshot (configurable, bounded). After the new manifest is verified, remove old manifests and garbage-collect only blobs that have no remaining run references. Delete remote blobs before deleting their DB rows/counters. Keep verified managed-source blobs for 35 days so an interrupted baseline can reuse already-uploaded content; if a run fails before manifest publication, immediately clean its unreferenced core database/local-files snapshot so repeated retries do not accumulate full core archives.
8. Restore downloads the selected encrypted manifest and its referenced blobs, authenticates/decrypts each blob into the existing safe staging paths, then reuses the current database restore and remote-object staging flow. Existing ZIP v1/v2 restore remains supported for old backups.

### Core snapshot chunking and remaining limitation

Large core snapshots are now split into independently encrypted, content-addressed 8 MiB chunks. The manifest stores the complete ordered chunk inventory, each chunk is authenticated on upload, and restore reassembles the ZIP archive as a stream before verifying its full size and SHA-256. Small core snapshots retain the compact single-object representation. Existing v3 single-object manifests remain restorable.

This removes the single-object size bottleneck and lets unchanged 8 MiB ranges be reused between snapshots. However, chunking is fixed-boundary rather than content-defined: an insertion or size change near the beginning of the archive can shift later boundaries and reduce deduplication. The application still creates a complete compressed core archive locally on each run, so CPU, temporary disk space, and database-dump work are not yet incremental. A future content-defined chunker or database-native incremental strategy could reduce this remaining work.

Before enabling on production, CI must pass the chunked-core round-trip test and a real restore drill must confirm the configured host has enough temporary disk space for the complete core archive plus chunk scratch files. The feature remains disabled by default.

### Encryption

- Use PHP Sodium `secretstream_xchacha20poly1305` for bounded-memory streaming encryption/decryption. Never read a multi-GB file into a PHP string.
- Derive separate encryption/authentication keys from `FARAST_BACKUP_ENCRYPTION_KEY` using domain-separated HMAC-SHA-256 derivation. Deduplication identity includes a keyed fingerprint; do not rotate this key until a multi-key restore/keyring design exists. Preserve the exact Laravel `APP_KEY` too, because encrypted storage credentials depend on it.
- Each new blob uses a fresh secretstream header. Reused content reuses the already encrypted blob; no deterministic nonce reuse.
- The manifest is authenticated and encrypted independently. Object keys are HMAC-derived opaque identifiers, not plaintext paths, user IDs, or raw SHA-256 hashes.
- Fail closed if sodium is unavailable or the backup key is missing/weak. Do not introduce a plaintext fallback.

### Cost and traffic controls

- Tigris local caps must be below its published free tier, with reserved headroom: default maximum 4 GiB stored, 8,000 Class A and 80,000 Class B operations per monthly period. These are conservative application limits, not provider-enforced guarantees.
- Maintain one active Tigris target and per-destination monthly operation counters transactionally. Count failed/uncertain requests conservatively. A separate source ledger caps Iran-primary reads at 1 GiB per run, 5 GiB per month, and 7,000 HEAD+GET operations/month (two operations per new source object). If counters are missing or cannot be reconciled, pause uploads.
- Tigris Standard egress is free; FARAST records remote download bytes for audit but does not impose an artificial egress cap.
- Ordinary S3 uploads must not perform a full-object readback after PUT. Send Content-MD5 so the provider validates transport integrity, attach SHA-256 object metadata, and verify with a single HEAD. Full authenticated readback remains mandatory for newly written incremental backup blobs/manifests; those reads are recorded in the monthly usage ledger for audit.
- Do not enable Infrequent Access or Archive tiers; retrieval/minimum-retention charges and restore delay are unnecessary for the free Standard tier.
- Do not run periodic full-object source verification. Verify every new blob once by remote readback and authenticated decryption; verify the manifest every run; HEAD-reconcile reused blobs at most once per 30 days; full restore drills remain explicit.
- Initial baseline is a one-time read of current source objects, capped at 1 GiB/run and 5 GiB/month. It is resumable: verified unreferenced blobs survive for 35 days and are reused on retry. Start it explicitly only after the user configures the provider. Subsequent runs read only changed/new objects.
- A changed or newly added file is a new blob; unchanged files are not downloaded from Iran again. Deleted files are omitted from the next manifest, and their old blobs are garbage-collected only after all retained snapshots stop referencing them.
- The current 5 GB Arvan storage allowance does not imply the entire 5 GB can be used for a one-shot baseline: preserve traffic headroom for normal site use and stop at the configured daily/monthly budget.

### User setup required before any live connection

No provider account, bucket, key or API call has been created by this work. When the code PR is merged and the user is ready to configure the services, the exact setup is:

1. **Tigris external backup:** create the free account (no payment card), create one Standard bucket with private access, keep Versioning and Object Lock off, and do not add Lifecycle deletion rules. Create one S3 key restricted to this bucket. The key is entered only in FARAST's existing admin storage screen; never send it in chat or commit it to Git.
2. **Tigris S3 settings:** endpoint `https://t3.storage.dev`, region `auto`, virtual-host addressing (`use_path_style_endpoint=false`), provider `tigris`. FARAST enforces 4 GiB storage, 8,000 Class A and 80,000 Class B operations per month.
3. **Arvan Iran-resident primary:** wait until the exact Standard/Simin endpoint `s3.ir-thr-at1.arvanstorage.ir` is shown as active in the account. Then create one Standard/Simin bucket, private bucket and private objects, Versioning off initially, Object Lock off, Multi-zone off, no Lifecycle auto-delete, no CORS and no Replication. The detailed Arvan settings are in `docs/infrastructure/arvan-object-storage-free-tier.md`.
4. **Do not run a live test until both endpoints are confirmed ready and the code is deployed.** The first test must use one small non-sensitive object, verify private access and remove it; no bulk migration or product data is involved.
5. **Arianet BaaS is optional and not part of the required setup.** Its Free plan may not include S3 access, has 1 GB Storage / 5 GB monthly egress / 50 MB per file, and pauses after 7 days idle. It is not counted as guaranteed capacity.

## Implementation sequence and current status

1. **Implemented on PR #767:** schema/models for content-addressed blobs, run references, and monthly usage ledger; no provider calls.
2. **Implemented on PR #767:** streaming Sodium secretstream encryption/decryption, authenticated chunks, partial-file cleanup, and tamper/wrong-key tests. Large-file memory is bounded to 1 MiB chunks.
3. **Implemented on PR #767:** format-v3 manifest writer alongside legacy ZIP v1/v2; feature remains disabled by default.
4. **Implemented on PR #767:** atomic monthly operation/source-read reservations, Tigris-only target validation, one-active-Tigris guard, 4 GiB storage ceiling and remote download-byte metering for audit, and no-full-readback ordinary S3 upload verification.
5. **Implemented on PR #767:** v3 restore materialization into existing safe staging paths; legacy ZIP restore remains supported.
6. **Implemented on PR #767:** reference-aware retention, 35-day verified-orphan grace for interrupted baseline retries, monthly HEAD reconciliation, and one-active-Tigris enforcement.
7. **Added on PR #767:** service-level baseline/unchanged/changed/new-object tests; deleted-file exclusion; zero repeated source reads for unchanged content; two-request HEAD+GET accounting; orphan grace/reuse and key-rotation dedup tests; authenticated manifest-tamper rejection; and a full v3 restore-command test that restores the database, managed-file staging, backup inventory and exhausted quota ledger. Existing legacy ZIP v1/v2 restore tests remain in the suite. **Still required before enablement:** all required CI on the final head and a live non-sensitive Tigris upload/restore drill. The latest suite also passes dedicated tests that fail closed on missing SHA-256, reject stale HEAD size before GET, and remove partial remote uploads.
8. On 2026-11-30, the completed Phase 3 test job on code head `892620e` passed **1,040 tests, 5 skipped, 5,901 assertions**; the Phase 4 agent job also passed. The current PR head `0c9d8d2` adds documentation only; final-head CI is still queued/in progress. Voice-model smoke is skipped by workflow condition. Keep PR #767 draft and `FARAST_BACKUP_INCREMENTAL=false` until all required checks pass.
9. Only after the user has created a Tigris account and configured a private bucket through the protected admin UI, perform one tiny non-sensitive upload/restore drill and verify quotas. The initial baseline is resumable, capped at 1 GiB/run and 5 GiB/month, and counts HEAD+GET as two Iran operations per new object with a 7,000/month cap. Preserve both `FARAST_BACKUP_ENCRYPTION_KEY` and Laravel `APP_KEY`; never enable production backup automatically merely because a volume exists.

## Non-actions

- No Arvan API call, bucket creation, upload, download, listing, deletion, or credential use.
- No Cloudflare R2 subscription or payment setup.
- No Tigris or Upload.am account/API token creation; no Backblaze B2 API call or bucket setup.
- No live data migration, deletion, or production environment change.
- No override of `FARAST_BACKUP_ALLOW_IRAN_PRIMARY_FULL_READS`.
