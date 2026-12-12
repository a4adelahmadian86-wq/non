# FARAST storage cost and knowledge migration audit

Date: 2026-11-28  
Audited base: `main` at `19871c971388f337e3363532271d76dbcf69f5ff`  
Scope: read-only audit of existing Laravel storage, product-document knowledge, and the open infrastructure pull requests. No Arvan credentials or bucket were used.

## Executive decision

**Do not connect the Arvan Base bucket to FARAST yet. Do not migrate or delete existing knowledge rows.**

The existing storage engine is reusable, but its current S3 health and upload-verification paths can consume substantial free-tier traffic and operations. Its application-side capacity counter is not a hard concurrent quota reservation and does not track monthly egress or API operations. The product-document knowledge itself is still stored and read from MySQL; adding an Object Storage bucket alone would not move the knowledge base.

The next implementation must strengthen the existing `StorageManager`, `S3CompatibleAdapter`, `StorageConnectionService`, `ProductKnowledgeService` and existing queue. Do not add a second storage engine, a second knowledge service, Qdrant, or a new queue.

## 1. Confirmed code findings on main

### 1.1 Full-object download after every upload

File: `app/Services/Storage/StorageManager.php`

- `storeUploadedFile()` calculates a local SHA-256, writes the object, then calls `verifyWrittenObject()`.
- `verifyWrittenObject()` downloads the entire just-uploaded object to a temporary file and hashes it again.
- This means each successful upload adds approximately one full object-size download in addition to the upload. For a 100 MB object, the verification path can add about 100 MB of egress.
- The check is valuable for integrity, especially during migration, but applying it unconditionally to every routine upload is too expensive for a 5 GB / 20 GB monthly / 10,000-operation Base allowance.

**Required correction before Arvan use:** retain strong end-to-end checksum verification for explicit migration/restore and periodic audit workflows, but make routine-upload verification use a provider-supported metadata/checksum/HEAD strategy only after that exact behavior is proven against Arvan. Do not trust ETag as SHA-256 without provider-specific evidence. If the provider cannot prove an object checksum without a full GET, fail closed or use an explicitly selected strict mode rather than silently claiming checksum verification.

### 1.2 S3 health check writes, reads and deletes a probe object

Files:
- `app/Services/StorageConnectionService.php`
- `app/Services/Storage/S3CompatibleAdapter.php`
- `app/Console/Commands/CheckStorageVolumes.php`

- `StorageConnectionService::verify()` calls `S3CompatibleAdapter::probe()` for S3 volumes.
- `probe()` performs PUT, GET and DELETE of a temporary object. This is three provider operations and includes a small egress read.
- Inventory refresh calls S3 ListObjectsV2 and paginates up to 10,000 pages of 1,000 objects each.
- Inventory is attempted at least once and then at six-hour intervals; creating a volume forces verification and inventory.
- On main, the scheduled command has no per-volume interval guard. An unsuccessful volume is retried on every scheduled run.

The open PR #761 adds a configurable 5–1,440 minute interval for healthy volumes, with a documented 24-hour Arvan value. That reduces routine checks but does not remove the 3-operation probe, the initial forced probe/inventory, or repeated retries while a volume is unhealthy/unverified.

**Required correction before Arvan use:** split connectivity/authentication checks from write/read/delete capability tests; default scheduled checks must be non-mutating and low-operation. Make inventory an explicit, separately throttled/manual action for small free-tier buckets. Add bounded exponential retry/circuit-breaker behavior for unhealthy volumes instead of retrying every scheduler tick. Preserve an explicit admin-only full capability test for providers where write/read/delete validation is needed.

### 1.3 Capacity guard is not a hard quota reservation

File: `app/Services/Storage/StorageManager.php`

- `selectVolumes()` reads `capacity_bytes - used_bytes`, `file_limit`, and `max_file_bytes`.
- The remote upload occurs before `register()` increments `used_bytes` and `object_count`.
- Two concurrent uploads can both select the same apparent remaining capacity and both upload before either counter increment is committed.
- Counters can be stale if objects are uploaded outside FARAST or if a previous request stops between remote upload and database registration.
- S3 APIs do not generally expose the provider's commercial plan quota. The counter is therefore a local estimate, not a provider-enforced limit.

PR #761 adds configurable internal capacity/object/per-file caps; it does not make them atomic and does not track monthly egress or operation consumption.

**Required correction before Arvan use:** add an atomic reservation under a database transaction/row lock before the provider write; reserve both bytes and object count, release on every failed write/cleanup path, and reconcile only through an explicitly controlled inventory operation. Keep a safety margin below the provider's advertised limit. Do not describe this as a guarantee against all charges: monthly traffic and provider billing usage still need provider-side monitoring and a hard account budget/disable procedure.

### 1.4 Product knowledge remains in MySQL

Files:
- `app/Jobs/ProcessProductDocument.php`
- `app/Services/ProductKnowledgeService.php`
- `app/Models/StoreProductDocument.php`
- `app/Models/StoreProductDocumentChunk.php`
- `app/Models/StoreProductDocumentFact.php`
- `app/Models/StoreProductDocumentPage.php`

Confirmed behavior:
- `ProcessProductDocument` deletes and recreates `chunks`, `facts`, and `pages` as relational rows after processing.
- Each extracted chunk's text is persisted in `store_product_document_chunks.content_text`.
- Verified facts are persisted in `store_product_document_facts` with evidence, locator and `evidence_backed` status.
- Reader pages are persisted in `store_product_document_pages`.
- `ProductKnowledgeService::contextForProduct()` eager-loads and reads `files.document.chunks` and `files.document.facts` directly from Eloquent relationships.
- `contentGenerationContext()` also reads document facts and product/course relations from SQL.
- `GenerateProductDocumentAudio` reads SQL chunks to create the audio artifact.

Therefore the knowledge base is **not yet stored independently in Object Storage**. Existing SQL rows are still the live source of truth for these consumers.

**Required migration shape:**
1. Keep current document IDs, source SHA-256, processing state, approval/review state and relational references.
2. Build a deterministic, compressed, versioned JSON knowledge bundle per immutable source hash. Include schema version, document/source IDs, source SHA-256, extraction version, chunk text + locators + chunk hashes, evidence-backed facts, page/reader locators, completeness flags and approved review summary/findings. Do not include private user profiles in the product bundle.
3. Upload the bundle via the existing StorageManager using `critical` classification and private visibility. The bundle must be immutable/versioned at the application level.
4. Store only a compact manifest/reference in SQL: storage disk/path, bundle schema version, byte length, SHA-256, source SHA-256, status and timestamps.
5. Add a reader abstraction used by every consumer. It should prefer a verified bundle and fall back to SQL for legacy records. Validate source hash, bundle hash, schema version and completeness before returning knowledge.
6. Migrate in batches with resumability and idempotency. Verify destination bytes/checksum and sample actual context/audio/reader behavior before marking a record migrated.
7. Keep SQL rows until every consumer has moved, the whole migration is reconciled, and restore tests pass. Only then consider a separate retention/deletion proposal; no automatic cleanup in this phase.

### 1.5 User memory is separate and private

File: `app/Services/UserKnowledgeService.php`

- Explicit/confirmed and inferred knowledge are persisted in the existing `user_knowledge` model/table.
- Inferred entries have a 90-day expiry; confirmed entries are retained.
- Project-scoped entries are separate from global entries.
- Do not mix this data into public product indexes, public buckets, public sample documents, or product knowledge bundles.
- Internal inferred behavior/personality profiles must never be presented as a user-visible profile. Any future external AI use needs a separate privacy review and explicit data minimization.

## 2. Arvan account and provider constraints already documented

See PR #762: [ArvanCloud Base free-tier account snapshot](https://github.com/a4adelahmadian86-wq/non/pull/762).

Current documented allowance is 5 GB storage, 20 GB monthly traffic and 10,000 read/write operations, with PAYG overage risk. The bucket must be private, objects private, Object Lock off, Versioning off initially, Multi-zone off, CORS unset, no Lifecycle auto-delete and no Replication.

The exact Simin endpoint `s3.ir-thr-at1.arvanstorage.ir` was reported as provisioning/collecting. Do not substitute the generic endpoint or send an S3 probe until the bucket details/Access Management confirms the exact endpoint is active. No bucket creation, credential use, S3 probe, upload, listing, download or deletion was performed during this audit.

## 3. Open pull requests — refreshed status

Items below were refreshed against GitHub on 2026-11-28. PRs #761, #762 and #766 were subsequently merged into main; the new incremental-backup implementation remains an unmerged draft.

| PR | Scope | Current state / CI | Decision |
|---|---|---|---|
| #757 | Route private user files to `iran_primary` | Open; all three observed workflows passed (FARAST CI #7716, Phase 3 #4427, Phase 4 #6898). Branch base is older commit `d938dffd...`, not current main. | Keep open; rebase/update and re-review against current main before merge. Does not migrate already-active foreign objects. |
| #760 | Safer Runflare recreation command | Open; FARAST CI #7730, Product Supervisor #1350, Phase 4 #6912 passed. | Keep separate; no Runflare provisioning or deployment performed. |
| #761 | Internal storage quota caps and health interval | **Merged into main** after all required checks passed. | Adds configurable caps, skips automatic inventory on routine checks, and applies retry backoff. Still does not provide atomic byte reservations, remove the 3-operation S3 probe, or meter all application traffic. PR #767 adds Content-MD5 + SHA-256 metadata + HEAD verification for routine S3 uploads, avoiding a full-object readback. Not a no-overage guarantee. |
| #762 | Arvan free-tier documentation | **Merged into main** after all required checks passed. | Documents the private-bucket policy, endpoint readiness, free-tier limits, irreversible settings and the no-Arvan-backup decision. |
| #759 | Netlify AI gateway fallback | Open; FARAST CI #7726, Netlify contract tests #9, Phase 4 #6908 passed. | Not deployed; it does not establish a domestic fallback or bypass provider eligibility restrictions. |
| #763 | Reader toolbar icon regression | Open; FARAST CI #7741 and Phase 3 #4431 passed; an earlier duplicate FARAST CI run #7740 was cancelled; Phase 4 #6922 passed. | Unrelated to storage; leave untouched. |
| #753 | Broad AI gateway/infrastructure change | Open; deployment prerequisites are documented in that PR. | Do not merge wholesale; its gateway deployment/configuration prerequisite remains a separate decision. |
| #766 | Guard free-tier backups and bound external retention | **Merged into main** after all required checks passed. Phase 3: 1,005 passed, 5 skipped, 5,727 assertions; Laravel, reader-browser regression, admin E2E, MySQL integrity, agent, contract and document-audio checks passed; voice-model smoke skipped by branch condition. | Rejects Arvan endpoints as backup destinations, skips archive creation without a healthy external target, blocks full snapshots from reading iran_primary by default, and retains only the latest verified backup by default. It does not itself create an external backup or implement incrementals. |
| #767 | Incremental encrypted backup manifests and free-tier guards | Open draft; head `ae8ad7d` Phase 3 passed **1,045 tests / 5 skipped / 5,941 assertions** and Phase 4 agent passed; full Laravel/MySQL/admin/contract checks are queued. Voice-model smoke is skipped by workflow condition. | Adds content-addressed encrypted blobs, authenticated v3 manifests and restore with legacy ZIP compatibility; Tigris-only target validation (4 GiB, 8k Class A/80k Class B); 1 GiB/run and 5 GiB/month Iran-source budget; transactional pre-upload capacity reservations, cleanup-pending records, metered remote reads/deletes and budgeted missing-blob rehydration. Large core snapshots are split into independently encrypted 8 MiB content-addressed objects and reassembled/verified during restore. Fixed boundaries can reduce deduplication when earlier bytes shift; the complete core ZIP is still rebuilt locally. Incremental mode remains disabled by default. |
Workflow observations are based on the workflow runs returned for each exact PR head SHA. Empty combined-status arrays are not interpreted as success. A workflow still marked `in_progress` is not a pass.

## 4. Safe implementation sequence

### Gate A — before any Arvan connection
- Review and correct PR #761's guard and use the daily 24-hour interval for Arvan Base; even an hourly probe would consume about 2,160 operations/month at three operations per check.
- Add atomic storage reservations and a failure-safe release path.
- Change default S3 health checks to a non-mutating, bounded check; move inventory and write/read/delete capability tests to explicit manual operations.
- PR #767 adds tests for S3 HEAD metadata verification without full readback, backup byte/operation budgets, missing-blob fail-closed behavior, and retention.
- Still required: atomic reservations for ordinary concurrent StorageManager writes and failure-injection tests for metadata/Content-MD5 provider behavior.
- Validate the chosen checksum/metadata behavior against the exact Arvan S3 endpoint only after the user confirms it is active. Until then, use mocked S3 adapter tests only.

### Gate B — knowledge bundle implementation
- Audit every consumer of chunks/facts/pages, including reader, audio, preview, content-generation, product assistant and admin views.
- Add the versioned bundle writer and verified reader abstraction on a separate branch.
- Keep legacy SQL reads as fallback.
- Add round-trip, checksum mismatch, wrong source hash, unknown schema version, partial bundle, retry/idempotency and old-record compatibility tests.
- Run full Laravel CI and focused regression tests. Do not migrate production data until a real Arvan volume has been configured and verified.

### Gate C — controlled migration and user action
- Only after the code PRs pass and exact endpoint readiness is confirmed, the user creates the private Standard bucket with the documented settings and supplies credentials through the existing admin UI (never Git/chat).
- Perform one small, non-sensitive test object only after explicit confirmation, verify private ACL and readback, then stop and inspect actual usage/operation counters.
- Do not run bulk migration until the test proves cost and restore behavior.
- The user must perform the Arvan panel steps and provide the active endpoint/bucket details. No action is currently required from the user until the code-side gates are complete.


### Gate D — zero-cost external backup and storage tiers
- Keep the Arvan Iran-resident primary as the domestic anchor; do not use Arvan as a backup destination.
- Cloudflare R2 Standard is **not eligible for the current no-card constraint**: its official setup requires an R2 subscription checkout, and Cloudflare requires a primary payment method to purchase products. Exclude it unless the payment constraint changes. Official sources: https://developers.cloudflare.com/r2/get-started/ and https://developers.cloudflare.com/billing/get-started/create-billing-profile/.
- Google Drive is **not an approved backup destination for FARAST app/database content** under its Drive API terms without Google's express prior written consent. Its free 15 GB quota must not be counted in the usable backup total. Official source: https://developers.google.com/workspace/drive/api/terms.
- Arianet BaaS is a conditional local-Iran add-on, not a committed capacity source: official docs show Tehran 1, 1 GB Storage, 500 MB Postgres, 5 GB/month egress, 50 MB/file, and say S3 access may not be included on Free. Free Projects pause after 7 idle days but retain data and wake on the next request. It is not included in the 35 GB nominal total until a Free Project confirms S3 access and its no-cost limits. Sources: https://www.ariaservice.net/products/baas ; https://www.ariaservice.net/products/baas/storage ; https://docs.ariaservice.net/en/baas/storage ; https://docs.ariaservice.net/en/baas/faq.
- **Tigris Standard is conditional, not selected for activation:** 5 GB Standard storage, 10,000 Class A, 100,000 Class B and free egress, no card to start. Its Subscription Agreement §22.12 restricts use by persons located in or nationals of embargoed countries. Do not activate unless the account holder is eligible under the current terms. Sources: https://www.tigrisdata.com/pricing/ ; https://site.tigrisdata.com/service-terms.
- **Backblaze B2 is excluded for Iran-based users:** it advertises 10 GB always-free storage, free Class A/B/C transactions, free egress up to 3× average stored data and no-card signup, but Backblaze's International Customers policy explicitly lists Iran as unsupported. B2 buckets are also versioned by default; ordinary S3 DeleteObject creates a hide marker and retains older versions. Lifecycle deletion occurs after at least one day and a daily lifecycle pass. FARAST currently assumes immediate remote deletion when releasing capacity, so B2 could make internal usage counters understate actual storage. Do not connect B2 until version-aware deletion/lifecycle reconciliation is implemented and tested. Sources: https://www.backblaze.com/cloud-storage/pricing ; https://www.backblaze.com/docs/cloud-storage-s3-compatible-api-bucket-versions ; https://www.backblaze.com/docs/cloud-storage-lifecycle-rules.
- Upload.am Free is now a credible **secondary cold-backup** candidate: 25 GB total, 5 GB/file, $0, no card and no auto-upgrade. Its current API v1.7 supports bearer tokens, presigned uploads, multipart, SHA-256 and file list/details/download/trash/restore operations. Free API downloads impose a 10-second anti-bot wait; endpoint-level limits return 429/Retry-After but public numeric ceilings are not specified. The FAQ says files remain while the account is used; an account with no sign-in for 180 days is deleted after warning emails, and downloads count as activity. The GDPR page states files are stored in Sweden (EU) while application servers are in the United States; the operator is Leads.am in Armenia. Its Terms disclaim uninterrupted availability, so Free has no dependable SLA. The account FAQ says files remain while the account is used, and no sign-in for 180 days triggers warning emails before account deletion. Use only as a second encrypted cold copy, with opaque filenames and no public links, after a support confirmation and end-to-end adapter test; never use it as the live object store. Sources: https://upload.am/en/gdpr ; https://upload.am/en/terms ; https://upload.am/en/faq ; https://upload.am/docs/api ; https://upload.am/en/price.
- Nominal capacity that may be available without a foreign payment card is 5 GB Arvan primary + up to 25 GB Upload.am cold backup = 30 GB across separate pools. Upload.am is not yet integrated or configured; Tigris is conditional and is not included in this total. Neither external provider can be assumed reachable during an international outage. Local Iran-resident primary remains independent.
- The weekly full backup remains unacceptable for Arvan Base: 5 GB read weekly is about 20 GB/month source egress. Use encrypted content-addressed incrementals, bounded source-read budgets, operation caps, and restore verification before enabling any external target.
- PR #766 is merged and blocks the old full backup from reading iran_primary by default. PR #767 now includes the v3 encrypted incremental writer/reader, quota-safe restore handling, staging deduplication and a v3 materialization round-trip test. The latest completed test job on PR #767 passed with 1,034 tests / 5 skipped / 5,877 assertions. Coverage now includes baseline, unchanged and changed objects, a new object added after baseline, deleted-file exclusion, HEAD+GET source budgets, interrupted-run orphan reuse, manifest HMAC tampering, and full v3 database/managed-file restore. The final docs-only head is undergoing the remaining GitHub checks; voice-model smoke is skipped by workflow condition. Keep the feature disabled until all required checks pass and a live non-sensitive Tigris upload/restore drill succeeds.



### Gate E — backup safety code status
PR #766 is merged into main with all required CI checks green. It adds destination preflight, rejects Arvan endpoints as backup destinations, blocks full snapshots that would read iran_primary by default, and keeps only the latest verified backup by default. No external target has been configured.

## 5. Explicit non-actions

- PRs #761, #762 and #766 were merged into `main`; no Production deployment or live database mutation was performed by this audit.
- No bucket was created; no Arvan Access Key/Secret Key was used or stored.
- No S3 API operation was sent to Arvan or Tigris; Backblaze B2 was not configured or contacted.
- No user/product knowledge rows or existing remote objects were migrated, overwritten or deleted.
- No external provider account, bucket, paid service or credentials were provisioned.
- PR #767 remains a draft and its incremental format is disabled by default until the latest CI run and restore tests pass. Backblaze B2 is not configured yet.
- No test suite was executed in a local runtime by this audit. CI states above are the observed GitHub Actions results only.

## 6. Re-audit triggers

Repeat the audit against the then-current `main` before any implementation branch is merged. Re-check exact Arvan endpoint readiness, account quota/usage, PR base/head SHAs, CI runs and all consumers of product document chunks/facts/pages.


## 7. Consumer audit: SQL knowledge dependencies confirmed

A second read-only pass traced the current direct consumers that must be preserved during any bundle migration:

- `app/Http/Controllers/StoreController.php`: the product reader loads document `pages`, `chunks` and `artifacts`; reader audio timing is joined to chunk indexes; the page endpoint reads a page row and returns `content_text`, content blocks, locator and content hash.
- `app/Services/ProductContentGenerationService.php`: uses `ProductKnowledgeService::contentGenerationContext()`, consumes verified fact IDs/source IDs and includes them in its source-grounded content-generation workflow.
- `app/Jobs/GenerateProductDocumentAudio.php`: loads SQL chunks and sends their text/locators to the dedicated document-audio service; its timing metadata maps back to chunk indexes.
- `app/Services/StoreProductDocumentPageBuilder.php`: builds reader-ready page HTML/text and chunk-to-reader-page locator mappings from extracted chunks; the resulting page records are persisted by the ingestion job.
- `app/Services/ProductKnowledgeService.php`: reads SQL chunks and facts for assistant context and content-generation readiness.

This expands the migration surface beyond the assistant context service. A safe abstraction must preserve:
1. reader page retrieval and private no-store response behavior;
2. reader audio chunk-index/timing mapping;
3. content-generation fact IDs, evidence and source fingerprints;
4. page-builder output and reader-page locators;
5. existing incomplete/partial document safeguards.

Do not simply replace the Eloquent relation in `ProductKnowledgeService`. First introduce one verified document-knowledge repository/reader abstraction and route all five consumers through it with legacy SQL fallback. The ingestion writer must publish the immutable bundle and its manifest atomically from the application's perspective before the SQL status can advertise the new bundle as ready. The old SQL rows remain the rollback path until every reader/audio/content-generation regression test and production reconciliation is complete.

### Additional audit boundary

The repository tree was inspected for the named application services/jobs/controllers, and the files above were read. This was a targeted consumer trace, not a formal static-analysis proof that no other code path reads those tables. Before schema changes or SQL row deletion, run a repository-wide search against the exact table/model/relation names and review every result, including tests, admin tools and reporting queries.


### 7.1 Additional operational and publication consumers

The targeted pass also found these SQL dependencies that must be included in the repository-wide pre-migration search:

- `app/Http/Controllers/AdminStoreController.php`: admin product-document status/summary views read the document's evidence-backed fact count, audio state and reader page counts; upload/replacement flows lock document rows and call content-generation provenance checks.
- `app/Http/Controllers/AdminProductOperationsController.php`: operations dashboard queries document processing states and retries failed/stale/awaiting-provider documents. It relies on the existing document row and retry service.
- `app/Services/ProductPublicationReadiness.php`: publication readiness checks the existence/count of SQL reader page rows and validates source/document IDs and source hashes.
- `app/Services/ProductLifecycleHealthService.php`: product lifecycle health checks stale document-processing rows and reader readiness.
- `app/Console/Commands/RecoverStaleProductDocuments.php` and `RetryOfflineProductDocuments.php`: recovery/retry commands operate on existing document rows and statuses; their behavior must remain compatible with a bundle that is pending, unavailable or corrupt.
- `app/Console/Commands/VerifyStorageBackup.php` and `RestoreStorageBackup.php`: backup verification/restore use the current storage manager and encrypted archive; preserve these paths and test a knowledge bundle round-trip as part of backup/restore verification.

The knowledge bundle should not remove the SQL document row or its status machine. Publication readiness and admin monitoring should gain explicit bundle state fields (e.g. pending, verified, unavailable, schema_mismatch) without treating a missing/corrupt bundle as complete. A bundle read failure must preserve the legacy fallback when the SQL payload is still present; after any future SQL-retention change, it must fail closed rather than publishing partial knowledge.


## 8. Critical backup traffic finding — weekly full-volume reads

Files:
- `routes/console.php`
- `app/Services/Storage/StorageBackupService.php`
- `app/Console/Commands/RunStorageBackup.php`

A further audit of the backup path found a significant recurring egress cost:

- Laravel schedules `storage:backup-weekly` every Sunday at 02:00.
- `StorageBackupService::createArchive()` iterates all managed files in `active` or `delete_pending` state with a `storage_volume_id`.
- It downloads each remote object from its storage volume into a local temporary workspace and adds it to the encrypted backup archive.
- The archive is then uploaded to each configured backup target.
- After upload, the service downloads the entire backup archive again, recalculates SHA-256 and fully opens/verifies its encrypted entries.

Therefore, if Arvan is configured as `iran_primary`, a weekly backup can read approximately the entire stored Arvan object set each week. At 5 GB of stored objects, four weekly full backups could read roughly 20 GB/month from Arvan before counting routine user reads, upload verification GETs, health probes, inventory listings or transfer verification. Compression may reduce backup upload size, but it does not reduce the initial source-object GET bytes because the files are read before archive creation. This can consume the full published 20 GB monthly traffic allowance by itself.

**Required correction before Arvan use:**
1. Do not assume the current weekly full backup is affordable for the Arvan Base volume.
2. Add an explicit per-volume backup policy. Arvan Base should not silently enter the full weekly backup source set.
3. Design incremental/version-aware backup or a separate encrypted knowledge-bundle replication strategy with known traffic bounds; retain a tested full restore path.
4. Before enabling any backup to/from Arvan, calculate worst-case monthly source reads, backup upload, archive verification download, routine upload verification, scheduled probes and application reads against the provider's actual traffic meter.
5. Do not simply disable backups globally: keep the existing backup path for other volumes. The Arvan-specific exclusion/policy must be explicit, visible in admin status, and accompanied by a documented recovery/retention plan.

The current weekly backup job's presence does not prove that an Arvan volume has been configured as a backup target. This finding concerns the behavior if an Arvan volume is configured as a managed source volume.


### 8.1 Follow-up PR #761 code change (CI pending at audit refresh)

The existing quota-guard PR was extended in place on its original branch; no parallel storage implementation was created.

- Scheduled checks now call `StorageConnectionService::verify(..., skipInventory: true)`, avoiding automatic S3 ListObjectsV2 inventory scans.
- Initial volume registration also skips full inventory. A deliberate admin verification remains available and may enumerate the bucket.
- Failed health checks now persist a retry timestamp and exponential backoff based on the configured interval, capped at 24 hours; a successful scheduled check clears the retry state.
- The UI/docs explain that a full manual verification may use additional API operations and inventory listing.

PR #761 was merged after all required checks completed successfully. Scheduled checks skip full inventory, use retry backoff, and default the Arvan primary check interval to 24 hours. The three-operation probe remains, so the daily interval is intentional.

Still open before Arvan Base:
- S3 health probe remains PUT+GET+DELETE (three operations); routine checks are daily and skip inventory.
- Atomic reservations for ordinary StorageManager writes are still not implemented; concurrent application uploads can race local counters.
- Monthly traffic/operation accounting for all ordinary application traffic is not complete. PR #767 only meters the backup workflow.
- PR #767's incremental writer is still disabled by default until full CI and restore round-trip tests pass.
- The Arvan Standard/Simin endpoint must be confirmed active before creating a bucket or sending any S3 request.


## 9. Knowledge bundle data contract — implementation proposal

The schema below is a proposal for the future implementation, not an existing deployed format. It reflects the current model fields that were inspected.

### 9.1 Bundle envelope

```json
{
  "schema": "farast.product-knowledge",
  "schema_version": 1,
  "document_id": 123,
  "product_id": 45,
  "product_file_id": 678,
  "source_sha256": "<64-char-source-sha256>",
  "extraction_version": 1,
  "generated_at": "ISO-8601",
  "processing": {
    "status": "completed",
    "detected_type": "pdf",
    "page_count": 12,
    "word_count": 4200,
    "character_count": 26000,
    "completeness": {},
    "inspection": {},
    "ai_review": {}
  },
  "chunks": [
    {
      "id": 1001,
      "index": 0,
      "type": "paragraph",
      "locator": {},
      "content": "source-grounded text",
      "sha256": "<chunk-sha256>",
      "metadata": {}
    }
  ],
  "facts": [
    {
      "id": 2001,
      "source_sha256": "<64-char-source-sha256>",
      "type": "definition",
      "key": "example",
      "value": "example",
      "evidence": "verbatim evidence",
      "locator": {},
      "verification_status": "evidence_backed"
    }
  ],
  "reader_pages": [
    {
      "page_number": 1,
      "page_kind": "pdf_page",
      "locator_key": "page:1",
      "locator": {},
      "content_text": "page text",
      "content_html": "sanitized server-generated HTML",
      "content_sha256": "<page-sha256>",
      "has_extracted_text": true
    }
  ]
}
```

The envelope must include stable original SQL IDs for facts/chunks if any consumer, provenance report or generated-content citation refers to those IDs. IDs must not be regenerated during retries or re-serialization.

### 9.2 SQL manifest proposal

The SQL document row remains the stable relational identity and state machine. A separate manifest record or carefully versioned columns should record:
- bundle status: `pending`, `ready`, `unavailable`, `checksum_mismatch`, `schema_unsupported`;
- bundle schema version;
- storage managed-file ID and storage disk/path;
- compressed and uncompressed byte sizes;
- bundle SHA-256 and source SHA-256;
- chunk/fact/page counts;
- created/verified timestamps and last error code.

A bundle is not `ready` until the object has been written, read back/verified under the approved verification policy, and the manifest is committed. The manifest must never point at an unverified object.

### 9.3 Compression and identity

- Use deterministic JSON serialization (stable key ordering, UTF-8, unescaped Unicode/slashes) followed by gzip.
- Hash the exact compressed bytes for the stored-object checksum; separately preserve each source/chunk/page hash.
- Make retries idempotent by locking the document row and comparing source SHA-256 + extraction version + bundle schema version before creating a new object.
- Keep application-level immutable versions. Do not enable provider Versioning just to simulate application versioning on the 5 GB Base plan.
- Do not assume an ETag is SHA-256. Use the approved storage verification policy and keep explicit strict readback for migration/restore.
- Keep private ACL and `critical` classification.

### 9.4 Data that must remain outside this bundle

- `user_knowledge` rows and inferred behavior/personality/audience profiles;
- private conversation contents and per-user interaction history;
- unpublished/rejected customer reviews or unverified user experiences;
- any access token, provider credential, signed URL or environment value.

Approved user reviews/experiences, if ever included in a separate recommendation corpus, need their own approval/provenance state and must not be mixed into the immutable source-file extraction bundle.


## 10. Additional per-object API costs and transfer verification

Files:
- `app/Services/Storage/StorageManager.php`
- `app/Services/Storage/S3CompatibleAdapter.php`
- `app/Services/Storage/StorageTransferService.php`
- `app/Http/Controllers/StoreController.php`

Further request-path findings:
- `StorageManager::exists()` delegates to S3 `HEAD`; `size()` also uses `HEAD`. These are small-response requests, but they still consume provider operations when called for remote objects.
- Reader and preview paths call `exists()` before serving some managed objects, so a page view can generate metadata requests in addition to the actual range/full GET.
- `StorageTransferService::transferPending()` uploads each staged file to the target and then downloads the complete destination object again to calculate/compare SHA-256. This is another full-object egress read from the target volume for every transferred object.
- If a transfer attempt fails after a remote write, cleanup can issue DELETE as well.

A simplified per-file cost model for an S3 target is therefore:
- ordinary S3 upload: PUT with provider-validated Content-MD5 + SHA-256 metadata, followed by one HEAD (no full-object GET);
- scheduled health check: PUT + GET + DELETE;
- manual full verification: the three probe operations plus one or more LIST operations for inventory;
- staging transfer: destination PUT with Content-MD5/SHA-256 metadata + one HEAD (no full-object destination GET);
- ordinary object access: one or more HEAD metadata requests plus actual GET/Range GET bytes;
- v3 incremental backup (currently disabled): source GET only for new/changed Iran-primary objects within 1 GiB/run and 5 GiB/month; Tigris PUT + HEAD + authenticated GET readback for each new blob/manifest; unchanged blobs are reused.

These paths must all be included in the monthly operation/egress budget. Counting only application user downloads or only the scheduled health-check interval will substantially understate consumption.


### 10.1 Atomic reservation must cover every S3 writer

The quota race is not confined to `StorageManager::storeUploadedFile()`:

- `StorageTransferService::transferPending()` independently selects a target using `capacity_bytes - used_bytes`, uploads directly through `S3CompatibleAdapter::putFile()`, then updates the counters after transfer.
- `StorageBackupService` independently selects backup targets using the same pre-upload capacity check, writes the archive through `uploadBackup()`, then increments the counters after the remote write.

A correct reservation primitive must be shared by the primary upload, pending transfer and backup-target write paths. Fixing only `StorageManager` would leave two concurrent write paths able to overrun the same configured internal cap. Reservation recovery must be conservative: a crashed request must not release capacity for an object that may already exist remotely. Failed cleanup must retain or reconcile the reservation rather than silently undercounting storage.


### 10.2 Recommended Arvan Base health interval

For the current three-operation S3 probe:
- 5-minute interval: about 25,920 probe operations per 30-day month — more than the documented 10,000-request allowance.
- 60-minute interval: about 2,160 operations/month — about 21.6% of the 10,000-request allowance.
- 1,440-minute (24-hour) interval: about 90 operations/month — about 0.9% of the allowance.

These are estimates assuming every PUT, GET and DELETE is counted and the volume remains active/healthy for the full month. They exclude initial/manual verification, inventory LIST requests, normal HEAD/GET/PUT operations, transfers and backups.

**Recommended Arvan Base configuration: `health_check_interval_minutes=1440` (24 hours), not 60.** The default for generic volumes remains unchanged; this is an explicit setting for a very limited free-tier bucket. A manual full verification remains an intentional operator action and should be used only when needed.


## 11. Potential provider-side usage reporting API — unverified lead

A separate, potentially valuable lead surfaced during the cost audit:

- A community-maintained ArvanCloud API reference describes a Management API at `https://storage.arvanapis.ir/v1`, authenticated with a Machine User API key distinct from the S3 Access Key/Secret Key.
- It lists read-only usage-report paths `/v1/reports/storage`, `/v1/reports/traffic`, `/v1/reports/operations` and `/v1/reports/usage-rate`, with optional bucket/region/date filters.
- A public Grafana community dashboard for ArvanCloud describes per-bucket object count, storage size, upload/download bytes and successful request counts, reportedly refreshed every five minutes.

References discovered:
- Community API reference (not an official Arvan document): https://github.com/erfnzdeh/arvancloud-agent-skill/blob/main/skills/arvancloud-api/references/object-storage.md
- Arvan OpenAPI YAML linked by that reference: https://www.arvancloud.ir/api-docs/storage-1.0.0.yaml
- Grafana community dashboard: https://grafana.com/grafana/dashboards/20105-arvancloud-cdn/

**Verification status:** the official OpenAPI YAML URL could not be opened in this inspection, and no Machine User API key was available or used. These endpoints and their Base-plan availability are therefore **not yet confirmed**. Do not create a new API key, call these endpoints, or add a third-party exporter based only on the community reference.

**Next research step before implementing usage metering:** obtain the official OpenAPI schema or written confirmation from Arvan support for the read-only report endpoints, authentication scope, bucket-level filtering, update delay, and Base-plan availability. If confirmed, prefer a small first-party read-only usage-report client inside FARAST (separate from the S3 adapter) and display provider-reported storage/traffic/operations alongside local estimates. This may materially improve cost visibility, but it must never become a dependency for core file reads/writes or block the application when the report API is unavailable.


### 11.1 Initial inventory behavior and empty-bucket requirement

The updated PR #761 intentionally skips full inventory during new volume registration. This means a newly registered volume starts with the administrator-configured local counters (normally zero) until an explicit inventory is run. It is safe for the planned new empty Arvan bucket, but **not safe to attach a pre-populated bucket and immediately start uploading**: the local capacity guard would undercount existing objects. The admin UI and storage documentation now state that existing buckets require explicit full inventory before they are used for uploads.

## 12. Free-tier storage and external backup provider comparison (2026-11-28)

The user requirement is zero recurring spend, no foreign payment card, and maximum genuinely free storage. Free allowances are monthly quotas, not unlimited storage. Do not design around overage billing or create multiple accounts to evade provider limits.

### 12.1 Verified candidates

| Provider | Published free allowance | Card / duration evidence | Important limits | Decision |
|---|---:|---|---|---|
| ArvanCloud Object Storage Base | 5 GB storage, 20 GB traffic, 10,000 requests | Existing account; Base quota is the local-Iran option | PAYG excess; traffic and requests are finite | Iranian primary only, keep conservative budget |
| Cloudflare R2 Standard | 10 GB-month, 1M Class A, 10M Class B, free egress | R2 setup requires subscription checkout; Cloudflare billing requires a payment method to purchase products | Above free quotas are metered; incompatible with the no-foreign-card constraint | Excluded for now |
| Google Drive Personal | 15 GB shared across Drive, Gmail and Photos | Free personal account; no card needed | Google Drive API terms explicitly prohibit backing up user/app content from a developer's app/project to Drive without Google's express prior written consent; multi-account storage sharding is also prohibited | **Excluded for FARAST backups unless Google grants written permission** |
| Tigris Standard | 5 GB-month, 10,000 Class A, 100,000 Class B, free egress | Official pricing says no card to start | Subscription Agreement §22.12 restricts users located in or nationals of U.S.-embargoed countries; above allowance is metered | Conditional only; do not activate if user is ineligible |
| Arianet BaaS Storage | 1 GB file storage per Free Project; 500 MB Postgres database; 5 GB/month egress | Tehran 1 region; Free Plan, up to 2 Projects | Project pauses after 7 days idle (data retained); 50 MB/file; Free Plan may not include S3 access; no S3 versioning/ACL/tagging | Conditional Iran-resident secondary candidate only; do not count capacity until the actual Free Project exposes S3 access |
| Storj Object Storage | Current public pricing is pay-as-you-go ($4/TB-month storage, $7/TB egress); no current permanent free allowance confirmed | S3-compatible, globally distributed | Asset-sale process announced in Nov 2026; operations continue, but ownership transition adds uncertainty | Excluded from free-capacity plan |
| Upload.am Free | 25 GB total, 5 GB max per file | Official pricing/FAQ says $0, no card, no auto-upgrade | Bearer-token REST API, presigned uploads, multipart and SHA-256; Free API downloads have a 10-second wait; per-endpoint 429 limits are documented but numeric ceilings and storage region are not. FAQ says files remain while the account is used; an account with no sign-in for 180 days is deleted after warning emails, and file downloads count as activity. | Best extra free capacity for a second encrypted cold copy, only after support confirms region/retention and API tests pass; not live storage |
| Backblaze B2 | First 10 GB storage always free; Class A/B/C API transactions free; egress up to 3x average stored data free | Official signup guide says no billing method required to get started | Backblaze International Customers policy explicitly lists Iran as unsupported; B2 S3 deletes also use hide markers/version retention | Excluded for Iran-based users, regardless of free quota |
| Oracle Cloud Always Free Object Storage | 20 GB combined Standard, Infrequent Access and Archive; 50,000 API requests/month after trial | Official page explicitly accepts credit/debit cards that function like credit cards | Requires supported card; non-Iran region and account/capacity constraints | Excluded because no foreign card is available |
| Google Drive | 15 GB shared across Drive/Gmail/Photos | Personal account quota, not an app storage plan | Google Drive API prohibits app/project-content backups without express written permission | Do not use for FARAST backups |
| Storj | 25 GB | Official signup offers 30-day trial, no card | Trial expires; paid plan has a $5 monthly minimum under standard billing | Not a permanent free option |

Official evidence:
- Cloudflare R2 pricing: https://developers.cloudflare.com/r2/pricing/
- Cloudflare R2 activation checkout: https://developers.cloudflare.com/r2/get-started/
- Cloudflare billing profile/payment method requirement: https://developers.cloudflare.com/billing/get-started/create-billing-profile/
- Tigris pricing: https://www.tigrisdata.com/pricing/
- Backblaze B2 pricing: https://www.backblaze.com/cloud-storage/pricing
- Oracle Always Free resources: https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm
- Oracle accepted payment methods: https://www.oracle.com/cloud/free/
- Google Drive API prohibited use cases (including backup of app/project content): https://developers.google.com/drive/api/terms
- Google Workspace user data and developer policy: https://developers.google.com/workspace/workspace-api-user-data-developer-policy
- Storj pricing/trial: https://www.storj.io/pricing/
- Upload.am free plan: https://upload.am/en/register
- Upload.am API: https://upload.am/docs/api
- Upload.am Terms: https://upload.am/en/terms
- Upload.am Privacy: https://upload.am/en/privacy
- Upload.am DPA / infrastructure subprocessors: https://upload.am/en/dpa

### 12.2 Recommended placement

1. Keep Arvan Base (5 GB) as the Iran-resident primary for the subset of critical knowledge/source data that must remain available domestically.
2. Keep Arvan Base (5 GB) as the Iran-resident primary. Do not use Arvan for backups.
3. Treat Upload.am Free (25 GB total, 5 GB per file) as the leading candidate for a separately encrypted cold backup, subject to account eligibility, an end-to-end API test, and an explicit monthly activity check. Its API is REST/presigned-upload rather than a generic S3 endpoint; Free downloads have a 10-second wait and the account is deleted after 180 days without sign-in (after warnings).
4. Keep Tigris Standard only as a conditional S3-compatible option where the account holder is legally eligible under its U.S. embargo clause. The current PR #767 implementation targets Tigris, but it must remain disabled unless eligibility is confirmed. Do not bypass provider restrictions.
5. Exclude Backblaze B2 for Iran-based users because its official International Customers policy lists Iran as unsupported, despite its larger 10 GB free allowance.
6. Exclude Google Drive for FARAST application/database backups unless Google gives express prior written consent: its Drive API terms explicitly prohibit backing up user or app content from a developer's app/project to Drive. Do not implement an adapter around the prohibition.
7. Do not treat these as one transparent disk. Keep provider-specific volumes and an explicit placement policy; external volumes are unavailable during international connectivity failures.
8. Never split data across multiple accounts to bypass quotas. Use one legitimate account per provider and enforce each provider's published free allowance with a safety margin.

Nominal free capacity that is currently eligible without a provider-specific restriction is 5 GB Arvan primary + up to 25 GB Upload.am cold backup = 30 GB across two independent pools, not one disk. Upload.am is not yet configured or approved for production; its retention/API constraints must be handled first.

### 12.3 Backup policy and algorithm

- Do not store backup archives in Arvan. The iran_backup role must remain disabled for this project.
- A backup target must be a separately configured external volume. PR #767 currently implements only the conditional Tigris Standard path; it is not approved for activation where the account holder is ineligible. Backblaze B2 is excluded for Iran-based users. Upload.am may be implemented as a separate encrypted cold-copy adapter after eligibility, retention and restore behaviour are verified. Google Drive is prohibited for this application-backup use case without express written consent.
- The legacy weekly backup was a full snapshot: it read every managed object from its source volume, wrote a single encrypted ZIP, uploaded it, then downloaded the complete archive again for checksum and decryption verification. PR #766 blocks this path in production by default; PR #767 keeps it blocked until the v3 format is enabled after CI/restore validation.
- PR #766 is merged and adds bounded retention with FARAST_BACKUP_KEEP_LATEST (default 1, maximum 10): after a new archive is uploaded and fully verified, older completed archives of the same type/destination are deleted. If remote deletion fails, the old row and usage counters remain intact and cleanup is marked pending. This limits archive accumulation, but requires enough temporary capacity for the old and new archive to coexist.
- PR #767 now implements the first version of the preferred design on a draft branch: one encrypted core database/local-files snapshot plus content-addressed immutable encrypted managed-object blobs and an authenticated manifest. Only new/changed Iran-primary objects are read, with 1 GiB/run and 5 GiB/month source-read caps. External backup downloads are recorded for audit; Tigris egress is free, so no artificial egress cap is applied. New blob/manifest readbacks and restore/verification downloads reserve request operations before transfer. Each source object is size-checked with HEAD before GET; both requests are counted against a 7,000/month Iran operation budget. Only one active external backup target is allowed, preventing duplicate source reads. Verified orphan blobs are retained for 35 days so interrupted baseline runs can resume without rereading the source. Each new blob and manifest is read back and authenticated; unchanged objects are reused. The feature remains disabled until full CI and restore round-trip tests pass.
- The direct managed-file upload path and the staged-file transfer worker now use the same transactional reservation ledger (`storage_volume_reservations`). Capacity and file-count limits include in-flight uploads; successful commits convert reservations to used bytes, and failed remote cleanup keeps the reservation charged until a scheduled cleanup confirms deletion. The existing `storage:cleanup-deferred-deletes` task also retries stale reservations every five minutes. This closes the previous race where concurrent uploads could both consume the same apparent free capacity.
- Blob deduplication is scoped by a keyed fingerprint of the backup encryption key, so a key rotation cannot silently reuse ciphertext encrypted under the previous key. The current restore path uses one active backup key; preserve the exact `FARAST_BACKUP_ENCRYPTION_KEY` and do not rotate it until a separate multi-key restore/keyring design is implemented. Laravel `APP_KEY` must also be preserved because `StorageVolume.credentials` are encrypted at rest by Laravel; neither secret belongs in Git or in the same backup bucket.
- The v3 format creates a complete database/local-files core archive locally each run, then splits large archives into independently encrypted 8 MiB content-addressed chunks. Unchanged chunks and managed-object blobs are reused; only new/changed Iran-primary managed objects are read. The archive generation itself is still full and fixed chunk boundaries can reduce deduplication when early bytes shift.
- Retain one latest complete manifest per backup type. Shared blobs remain until no retained manifest references them. Delete old blobs only after all remaining manifest references are checked.
- Until v3 passes full CI and restore round-trip tests, production external backups remain blocked; do not re-enable legacy weekly full snapshots.
- Keep database recovery independent of object-store recovery: store backup manifests/checksums and schema version; never store encryption keys in the archive or in the same bucket.

### 12.4 New implementation safeguard

The current StorageBackupService::runWeeklyLocked() previously created the full archive before checking whether any healthy backup destination existed. PR #766 is merged: it preflights eligible external destinations, rejects Arvan as a backup target, blocks full snapshots that would read managed objects from iran_primary by default, and applies bounded retention. PR #767 adds the v3 incremental manifest writer/reader, content-addressed encrypted managed blobs, 8 MiB chunked core snapshots, streaming authenticated restore, and monthly free-tier budgets. The v3 path remains disabled by default until all required CI checks pass and a real restore drill is complete. Keep FARAST_BACKUP_ALLOW_IRAN_PRIMARY_FULL_READS false.
### 12.10 Provider eligibility and sanctions gate

Before enabling any foreign backup provider, verify both the account holder's eligibility and the provider's terms. A free tier does not override sanctions or export-control restrictions.

- Backblaze's official International Customers policy explicitly lists Iran as unsupported: https://www.backblaze.com/computer-backup/docs/international-customers. Its B2 free allowance does not change that restriction.
- Tigris's Subscription Agreement, Section 22.12, represents that the user is not located in or a national of a country subject to a U.S. government embargo: https://site.tigrisdata.com/service-terms. Do not activate Tigris where this condition is not met.
- Upload.am is operated by Leads.am in Armenia; its DPA lists object storage by Internetport in Sweden and application hosting by Contabo in the United States: https://www.upload.am/en/about ; https://www.upload.am/en/dpa. Its Free plan offers 25 GB total and 5 GB per file, but free accounts are deleted after 180 days without sign-in (after warnings), and API downloads on Free have a 10-second wait: https://upload.am/en/faq ; https://upload.am/docs/api.
- Do not use proxies, false account details, or VPNs to evade any provider restriction. If a provider's legal eligibility is unclear, leave it unconfigured and keep the Iran-resident primary as the only active copy until a compliant option is confirmed.

## 13. Data-efficiency policy for the knowledge store

To maximize effective capacity without paying for extra raw storage, the knowledge migration should follow these rules:

1. **Canonical sharded bundles:** serialize deterministic UTF-8 JSON shards for chunks, facts and reader pages; gzip each shard and encrypt it before storage. Keep one compact manifest in the document-artifact table and only shard metadata/managed-file references in MySQL. Page shards must be addressable by page range so opening one page never downloads the whole document. Preserve source locators, page numbers, chunk indexes, fact IDs, evidence and processing status.
2. **Content-addressed identity:** use source SHA-256 + extraction version + bundle schema version as the stable identity. Reprocessing an unchanged source with unchanged extraction/schema versions must be idempotent and must not create another full copy.
3. **Deduplicate only after authorization boundaries are proven:** do not globally deduplicate private source files or per-user data merely because hashes match. If deduplication is later implemented, use a scoped namespace and retain independent authorization/provenance records.
4. **Separate data classes:** source files, product knowledge bundles, generated audio, product images, approved user experiences, and private user-context data must have separate prefixes, retention and access rules. Never mix user profiles or conversations into product knowledge bundles.
5. **Avoid duplicate representations:** do not store the same extracted text repeatedly in multiple formats unless a consumer demonstrably needs each representation. Prefer a canonical text/page representation plus compact locators and derived indexes. Keep reader HTML only where the reader contract requires it.
6. **No destructive lifecycle by default:** never delete source files, bundle versions, approved evidence or backup objects based only on age. Garbage collection must first prove there are no SQL references, no active job, no pending restore and no retained baseline dependency.
7. **Budget before writing:** calculate compressed bundle size locally, reserve bytes/object count atomically, enforce a per-volume safety ceiling below each provider's free allowance, and refuse overflow before issuing a provider PUT.
8. **Graceful tiering:** when the Iran-resident free tier reaches its internal ceiling, do not silently send critical data abroad. Keep critical processing queued/staged locally and route only explicitly noncritical/approved classes to external tiers. Record the storage tier in the manifest so readers do not assume every object is domestic.

These are implementation requirements, not claims that the current application already follows them. Existing SQL knowledge remains authoritative until all readers and restore tests are migrated.

Implementation path: store shards through the existing `StorageManager` as `CRITICAL` product-knowledge objects on the Iran-primary volume; do not create a parallel direct-S3 code path. Store a manifest artifact with shard managed-file IDs, checksums, compressed/encrypted sizes, page/chunk ranges, and schema/extraction versions. Update every reader, AI-context builder and audio job to read through one bundle service with SQL fallback. Publish and verify the new manifest first; only then remove the corresponding SQL payload rows. If the Iran volume is unavailable or quota is exhausted, keep SQL as the authoritative copy and queue migration rather than silently placing critical knowledge abroad. Ordinary S3 upload verification now uses provider-validated Content-MD5 plus SHA-256 metadata and HEAD, avoiding a full-object GET after each upload.
### 12.5 Upload.am — larger free backup candidate, with material caveats

Upload.am is worth keeping in the candidate set because its official Free plan advertises 25 GB total storage, up to 5 GB per file, free forever and no credit card. Its public developer API supports Bearer tokens, presigned S3 uploads, multipart uploads, file listing/details, download URLs, trash/restore and quota reporting through GET /me. The Free plan's API download flow includes a 10-second anti-bot wait and the API rate-limits each endpoint with HTTP 429 / Retry-After.

However, it is not a native S3 endpoint for the application: it requires a dedicated REST adapter and per-file UUID/object mapping. Its DPA identifies object storage by Internetport in Sweden and application hosting by Contabo in the United States; this is more specific than the privacy policy's general statement that data may be processed in multiple countries. Its Terms disclaim uninterrupted availability and warranties, cap most liability at the greater of USD 20 or amounts paid in the previous 12 months, and recommend keeping another copy. Free-account inactivity rules also need to be handled: the FAQ describes warning before deletion after 180 days without sign-in; Terms separately describe deletion of accounts that never uploaded a file and remain unused for 90 days.

Decision: do not use Upload.am for primary data or the only copy. It may be the largest free encrypted cold-backup target after (a) written confirmation that automated app/business backups are permitted on Free, (b) exact per-token API rate limits and inactivity behavior are confirmed, (c) a dedicated adapter is implemented and tested, and (d) client-side encryption is used before upload. The 5 GB per-file limit means larger backups must be split into independently checksummed encrypted parts under a lower safe ceiling (e.g. 4 GB). Keep an independent second copy elsewhere if the data is important.

Official evidence: https://upload.am/en/register ; https://upload.am/docs/api ; https://upload.am/en/terms ; https://upload.am/en/privacy ; https://upload.am/en/dpa
### 12.6 External connectivity and backup queue retries

Current RunStorageBackupJob uses tries=1. A transient international network failure therefore does not automatically retry. The future external backup worker must use bounded exponential retry with Retry-After support for 429 and transient 5xx/network errors, stable idempotency keys, resumable multipart upload and persisted checkpoints. It must not rebuild the full archive or reread all source objects for every retry.

Backup remains asynchronous and non-blocking for the domestic application. If international connectivity is unavailable, the backup job stays queued/retryable while all core reads and writes continue against the Iran-resident primary. Do not add an untrusted free VPN tunnel to the production server as a hidden dependency.

Additional retention caveat: the API's normal DELETE moves a file to Trash; the FAQ says Trash normally retains deleted files for 10 days and recently deleted files cannot be permanently erased immediately. The block-level delta-sync feature is listed as Premium GOLD/Business/Enterprise, not Free. Therefore a rotating backup that uploads a new archive and deletes the old one may temporarily consume both copies and cannot be assumed to reclaim quota immediately. Do not implement Upload.am rotation until support confirms Free-plan permanent-delete timing, whether server-side backup snapshots are included, and whether same-file replacement is supported. Until then treat it as a possible cold archival copy, not the primary rolling backup target.
### 12.7 Other Iranian free file-storage leads (not selected for application storage)

- PersianGig advertises 8 GB free file-hosting space. Its public pages describe web/app-based file upload and sharing, but the reviewed public material does not establish an S3-compatible endpoint or a supported server API suitable for reliable automated backup. Its terms explicitly allow service limits and policy changes. Keep it as a possible manual/offline copy only; do not integrate it as a storage volume without a documented API and written commercial/automation permission.
- SkyStorage (ابر ایمن) advertises free Iran-hosted personal file storage, but the reviewed public page is centered on the Android application and does not establish an automation API, exact guaranteed quota or business backup contract. Not selected.
- Liara's 2.5 GB free Object Storage announcement described the product as experimental at the time of the announcement. It is not selected for production without current official confirmation of a permanent free tier and production support.
- SakooCloud plans and bucket limits are not a permanent free storage entitlement; excluded under the user's constraint.

References: https://www.persiangig.com/ ; https://www.persiangig.com/cloud-computing/file-hosting/ ; https://www.persiangig.com/terms-conditions/ ; https://skystorage.ir/ ; https://t.me/s/liara_cloud?after=84 ; https://sakoocloud.ir/object-storage/
### 12.8 Tigris endpoint and S3 compatibility

Tigris' current global S3 endpoint is \`https://t3.storage.dev\`; the SigV4 signing region must be \`auto\`. Use virtual-hosted-style addressing (FARAST \`use_path_style_endpoint=false\`). The legacy \`fly.storage.tigris.dev\` endpoint should not be used for this deployment. Tigris pricing confirms Standard free tier of 5 GB, 10,000 Class A, 100,000 Class B and zero egress; the free tier is metered beyond those allowances, so FARAST's local caps are intentionally lower.

Sources: https://www.tigrisdata.com/pricing/ ; https://pkg.go.dev/github.com/tigrisdata/storage-go

### 12.9 Tigris fallback backup-volume preset (conditional; not yet configured)

Only if the account holder is eligible under Tigris Subscription Agreement §22.12 and a dedicated private bucket is created, the intended FARAST volume preset is:

- role/drive_key: \`foreign_backup\`
- provider: \`tigris\`
- driver: S3-compatible
- endpoint: \`https://t3.storage.dev\`
- region: \`auto\`
- \`use_path_style_endpoint\`: \`false\` (virtual-hosted style)
- credentials: bucket-scoped Access Key ID + Secret Access Key, stored only in the server-side encrypted credential field
- bucket ACL/public access: private; no public domain or CORS
- local storage ceiling: 4 GiB (below the 5 GB free allowance)
- only one active Tigris target at a time; the app rejects multiple active Tigris volumes to keep Iran source-read accounting global
- monthly local operation ceilings: 8,000 Class A and 80,000 Class B (below 10,000 / 100,000 free)
- monthly Iran-primary source-read ceiling: 5 GiB; per-run ceiling: 1 GiB; count HEAD+GET as two operations per new source object
- retain verified orphan objects for 35 days to resume interrupted baseline runs
- no Infrequent Access or Archive tier; Standard only

This preset is not configured. No Tigris account, bucket, token or network request has been created. Tigris is not eligible for a user located in or a national of a U.S.-embargoed country under §22.12; do not bypass this restriction. Do not enter credentials until legal eligibility is independently confirmed and PR #767 passes all required checks and restore tests. Google Drive is excluded for FARAST application/database backups unless Google grants express prior written consent under its Drive API terms.

### 13.1 Existing code touchpoints audited for the knowledge-bundle migration

The current SQL payload consumers/writers that must be switched together are:

- app/Jobs/ProcessProductDocument.php: currently writes chunks, facts, and pages rows and later checks their existence to decide processing/audio state.
- app/Services/ProductKnowledgeService.php: reads document chunks and facts for AI context and content-generation context.
- app/Jobs/GenerateProductDocumentAudio.php: reads chunks in order to generate the audio timeline.
- app/Http/Controllers/StoreController.php: reads page summaries and chunks for reader previews/timing, and fetches one page's HTML/text for the reader endpoint.
- app/Models/StoreProductDocument.php: exposes the three Eloquent relationships; retain them for legacy fallback until migration is complete.
- app/Models/StoreProductDocumentArtifact.php: existing artifact table can hold a versioned knowledge_bundle_manifest pointer and metadata; no parallel artifact subsystem is needed.
- app/Models/StorageManagedFile.php / StorageManager: use managed-file IDs for shards so StorageTransferService can move staged files to the Iran-primary volume without stale paths in the manifest.

Tests to update/extend include ProcessProductDocumentStorageTest, GenerateProductDocumentAudioStorageTest, StoreReaderAccessTest, RecoverStaleProductDocumentsTest, RetryOfflineProductDocumentsTest, ProductDocumentAudioServiceTest, and StoreProductDocumentPageBuilderTest.

Rollout must be staged: add the bundle reader with SQL fallback first; test all consumer paths; add a dry-run migration command; publish and verify a manifest/shards on Iran-primary; only then delete the SQL payload rows. New ingestion must follow the same rule: keep SQL authoritative if bundle storage is only local-staged or incomplete. Never purge SQL rows while the manifest or any required shard is missing, unverified, or outside the Iran-primary volume.

The manifest should contain only document/source/version metadata and shard references (managed-file IDs, content SHA-256, encrypted/compressed sizes, type and range). Each shard is compressed JSON encrypted with the knowledge key-purpose domain; page shards are addressable by page range, chunk shards by chunk-index range, and facts can be loaded separately. No user profiles, conversations, audience traits or unapproved user experiences are included.



## 14. Verified repository update — 2026-12-12

This addendum preserves the historical 2026-11-28 audit above and records the subsequent repository state. The historical findings and provider research are not silently rewritten.

- Current `main` is `2ab840182c147fdff87575ca19a26d1f5389a553`.
- PR #826 (backup source-read preflight and bounded transient upload/verification retries) was merged into `main` on 2026-12-12 after its exact head `782ef91ee0560634987b9a6a6c17b39ea5d0f32d` completed FARAST CI, Phase 3 Commerce Tests and Phase 4 Agent successfully. The Laravel job, reader-browser regression, MySQL integrity and other non-conditional jobs all succeeded; `voice-model-smoke` was skipped by its configured condition.
- PR #829 (initial-inventory gate and conservative Arvan capacity ceiling) was merged into `main` on 2026-12-12 from PR head `7623810f0d4032b1be03b99f903dc053addc9978`. It prevents normal knowledge writes until the first inventory is explicitly verified and applies the 4.5 GB internal runtime ceiling. Its exact head passed required CI before merge.
- PR #830 (Arvan request/transfer hard stops) was merged into `main` on 2026-12-12 at `4a923ec52f96d27e62c52a7a8be8bd87a84041ad`.
- PR #831 (monthly reserved-download visibility in the admin storage dashboard) was merged into `main` on 2026-12-12 at `2ab840182c147fdff87575ca19a26d1f5389a553`. Its Laravel, reader-browser regression, MySQL integrity, admin E2E, contract, Phase 3 and Phase 4 checks passed; the conditional voice-model smoke was skipped. Its exact PR head passed FARAST CI, Phase 3 Commerce Tests and Phase 4 Agent; the post-merge push workflows also completed successfully. It enforces an 8,000-request monthly ceiling across credential fingerprints (ordinary operations stop at 7,500, leaving 500 DELETE slots), a 16 GB combined monthly transfer ceiling, pre-reserved bounded GETs for private knowledge bundles, streaming Content-Length reconciliation, and fail-closed handling of unknown downloads. Scheduled Arvan checks are skipped until an administrator records the first verified inventory. No provider request was sent during implementation.
- The merged preflight resolves staging-disk identifiers to registered S3 volumes before treating staged files as remote S3. Local `storage_volume:<id>` staging is not treated as a remote S3 source, and `iran_primary` staging retains its separate full-read opt-in. Transient upload and HEAD verification retries are bounded to three attempts and reuse the same archive, object key and capacity reservation. This is a backup safety/reliability correction; it does not enable incremental backups or connect a provider.
- PR #767 remains an unmerged draft at head `06d579e961e46f0f306a78ad30ef85090d8b67bf`. Compared with current `main`, it is 57 commits behind and 238 commits ahead, and GitHub reports the PR as not mergeable. Its changes overlap the same backup service, S3 adapter, preflight tests, storage manager and restore path changed by later work. It must be rebased/reconciled against this current main and the merged #826 safeguards; copying or merging its stale branch wholesale would risk overwriting current fixes.
- PR #767's incremental feature remains disabled by default. Its only implemented external backup target is the conditional Tigris Standard path. Tigris must not be activated unless the account holder is independently confirmed eligible under the provider's current terms. No provider account, bucket, credential or network request was created as part of this repository update.
- PR #764 remains a documentation-only draft based on an older main. This refreshed audit is based on the current main instead; the original historical audit remains intact for traceability.
- No Arvan credentials were read or written. No Arvan/Tigris S3 request, inventory, upload, download or deletion was performed. No knowledge rows were migrated or deleted. Arvan remains reserved for the private Iran-resident AI knowledge primary, not external backup storage.

### Remaining gates

1. Reconcile PR #767's incremental writer, encrypted manifest, usage ledgers, capacity reservations and restore path against current main without losing the #826 source-read guards and retry semantics. Keep the feature disabled until all required checks and restore tests pass.
2. Complete the storage-operation and byte-accounting audit against the current main, including actual request ledger coverage, capacity reservation release paths, and multi-zone cost treatment. Local ledger figures must not be represented as provider billing guarantees.
3. Complete the Arvan-side code gates and confirm the exact active endpoint and bucket settings before any live connection. Only after those gates should a single controlled provider connectivity test be considered; never run bulk migration or delete SQL knowledge rows before end-to-end bundle consumer and restore verification.


### 15. Code-level usage and capacity accounting review — 2026-12-12

A read-only pass over the merged `main` implementation confirmed these behaviors:

- `S3CompatibleAdapter::request()` calls `StorageOperationLedger::recordRequest()` before network I/O. If the monthly usage table or the initial request-counter write is unavailable, the S3 request is not sent. The ledger identifies a volume/connection/month and counts HEAD, GET, LIST (GET on the bucket root), PUT, POST, DELETE, other requests, multipart sub-requests, failed requests and upload bytes.
- Because the ledger is invoked inside the common S3 request method, multipart initiation, each uploaded part, completion and abort are individually counted. Each retry re-enters that method and is counted as another provider request. The merged #826 retry wrapper therefore does not hide repeated S3 attempts from the request counter.
- For ordinary S3 volumes, GET responses with a valid Content-Length add that value to download bytes; responses without a usable length increment `unknown_downloads`. A response-accounting database error is reported but does not fail the already completed provider request. The dedicated Arvan knowledge volume now has stricter handling: it reserves the expected response size before GET, uses streaming responses, reconciles Content-Length before reading the body, charges failed GETs at the full reservation as a conservative worst case, and blocks further GETs for the month when the response length is unknown or exceeds the reservation. If the accounting update itself fails, the reservation remains held so later GETs cannot spend that allowance again.
- Upload byte accounting uses Content-Length when available, otherwise the body string/resource size. The Arvan request path fails closed before network I/O when a non-empty upload body has no measurable size. Other S3 providers may still record zero upload bytes for streaming bodies without a discoverable length, even though the request counter increments.
- Backup destination capacity uses a transactional reservation with volume row locking, byte/object ceilings, connection fingerprint, expiry and cleanup-pending handling. A successful verified upload commits bytes and object count; failure attempts remote cleanup and retains a cleanup-pending reservation if deletion cannot be confirmed. Retention decrements local usage only after remote deletion succeeds.

**Remaining accounting gaps before claiming complete cost control:**

1. The ledger is a local request/transfer instrument, not a provider invoice or guaranteed hard quota. Failed GET/PUT attempts and provider-side billing semantics may differ from the local byte totals.
2. The current ledger schema and admin summary do not calculate multi-zone storage billing as `stored bytes × active zones`. The configured Arvan bucket is Multi-zone OFF; keep it that way. If any future volume is multi-zone, the UI and cost projection must show the zone multiplier explicitly rather than treating logical object bytes as billed bytes.
3. Unknown-length or oversized Arvan GET responses fail closed before their body is consumed; the month is marked as uncertain and further Arvan GETs stop. The Arvan upload path also rejects non-empty bodies whose size cannot be determined. Other providers retain the less strict legacy unknown/zero byte behavior. The admin usage summary now includes held download reservations alongside completed upload/download totals, making an accounting-failed or still-in-flight reservation visible.
4. The current implementation does not independently reconcile the local ledger against Arvan's account billing dashboard or requests made outside FARAST. Provider metrics/invoices must be checked before any real migration or sustained traffic.

No live request, provider inventory, credential access or bucket change was performed during this code review.


### 16. Incremental-backup candidate review — PR #767 (2026-12-12)

PR #767 was reviewed at head `06d579e961e46f0f306a78ad30ef85090d8b67bf`. Its design has useful capabilities worth preserving (Sodium secretstream encryption, keyed content-addressed blobs, chunked core snapshots, authenticated manifests, reference-aware retention and a v3 restore path), but it is not safe to merge or cherry-pick wholesale onto current `main`:

- The branch is 57 commits behind current main and changes 26 files, including the backup service, storage manager, S3 adapter, restore command, admin storage controller and storage migrations. Current main has since gained substantial storage changes, including the AI knowledge-bundle write path, transactional upload reservations, the shared S3 request ledger and the #826 backup-source preflight/retry protections. Replacing these files with the old branch would lose current functionality and safeguards.
- The candidate's `storage_backup_usage_periods.uploaded_bytes` field is initialized but never incremented by `reserveBackupUsage()`. Its candidate-specific monthly report therefore cannot truthfully report uploaded bytes. Current main's shared S3 request ledger is a separate source and must be integrated rather than replaced or treated as interchangeable.
- The candidate counts expected operations at backup call sites. This can be conservative, but it is not a substitute for the shared request ledger, which observes actual requests and retries. The integration must reconcile both: pre-reserve budget before a possible paid request, then record every actual S3 request—including retry, HEAD, GET, multipart initiate/parts/complete/abort and DELETE—without double-counting the same request as both a budget reservation and a provider operation.
- Its current 4 GiB destination cap is below the adapter's 5 GiB multipart threshold, so ordinary configured uploads should stay single-PUT; however, that relationship must be enforced even if volume limits or environment overrides change. If multipart becomes possible, each multipart API call must be budgeted before dispatch.
- The candidate counts DELETE attempts against Class A even though the current Tigris pricing page classifies DELETE/CANCEL as free. This is conservative (it can stop early) rather than a direct overspend risk, but it makes its Class A usage figure differ from billable provider usage and must be labelled as a safety counter or corrected in the integrated accounting model.
- The candidate's current default caps (4 GiB, 8,000 Class A and 80,000 Class B) sit below the published Tigris free allowances (5 GiB Standard storage, 10,000 Class A and 100,000 Class B per month). These are application guardrails, not provider-enforced hard limits. Tigris states that the free allowance applies before metered usage, that no card is required to start, and that usage above the allowance is charged at published rates. Source: https://www.tigrisdata.com/pricing/ (checked 2026-12-12). No Tigris account or bucket is configured.
- The candidate's documented Tigris free-tier target is a separate external-backup proposal. It does not replace Arvan as the Iran-resident private AI knowledge primary, and it must not receive product files or user uploads outside the explicitly scoped encrypted backup objects.

**Disposition:** keep PR #767 as a draft/reference implementation. Do not merge it, close it as obsolete, or copy its storage files over current main. The next implementation should be a single new branch from current main that ports the incremental data model and writer/restore behavior in small, test-backed units, reuses current main's S3 adapter and ledger, preserves #826 preflight/retry behavior, adds uploaded-byte accounting and verifies a full v3 restore round trip. Keep `FARAST_BACKUP_INCREMENTAL=false` and all provider access disabled until the final head passes required CI and a separately approved non-sensitive provider drill.


### 17. Arvan private knowledge-primary code review — current main

The current `main` storage path was reviewed read-only against the stated Arvan boundary:

- The only approved Arvan drive is `iran_primary`, labelled as the AI knowledge repository. The admin controller rejects Arvan endpoints on operational or backup drives and restricts the Iran-primary bucket to `farast-knowledge-ir`. It also blocks registration while legacy product objects remain on that drive and reuses an existing failed/incomplete Arvan registration rather than creating a duplicate.
- The storage policy routes only a validated, private `ai-knowledge-bundle` from `StoreProductDocument` to `iran_primary`. Product assets, public files and ordinary critical/non-critical files do not get routed there by the normal policy. The publisher checks source-file state and checksum, the current product-supervisor approval ID and snapshot, the allowlisted bundle schema, evidence-backed facts, completed extraction/semantic review, and rejects raw/unapproved payload fields before encryption and storage.
- Knowledge bundles use a separate `FARAST_KNOWLEDGE_ENCRYPTION_KEY` with Sodium secretbox; the key is required in the local environment and is not stored in the database or Git. The local cache configuration is bounded and explicitly ciphertext-only/disposable. SQL keeps the managed-file record and pointer/metadata; the bundle bytes are sent through the selected S3 volume.
- Internal publication guardrails are 8 MiB per bundle, 2 GiB per month and 5,000 bundle records per month by default. These counters are based on FARAST-managed records, not Arvan's provider billing meter. The general S3 request ledger separately records actual HEAD/GET/LIST/PUT/POST/DELETE and multipart requests plus transfer bytes for registered S3 volumes.
- The dedicated bucket now also has an independent shared-operation stop: at most 8,000 S3 requests per UTC month across all credential fingerprints, with non-DELETE requests blocked from 7,500 onward and a 500-request DELETE cleanup reserve; combined upload/download bytes are capped at 16,000,000,000 per month. The GET path accepts only active, private, managed AI knowledge bundles up to 8 MiB, a small health probe, or bounded inventory pages. Every actual S3 attempt, including retries and multipart sub-requests, enters the shared ledger before network I/O.
- The admin storage page distinguishes provider-reported Arvan metrics from locally listed object sizes and shows request/transfer counters as local measurements, not an invoice. The code reviewed does not yet apply an explicit multi-zone multiplier to storage cost projections. This is acceptable for the existing bucket only while Multi-zone remains OFF; do not enable it until the billing model and UI are updated.
- The code review confirms the bundle publication/write gate and storage policy, but does not by itself prove an end-to-end live Arvan round trip or every downstream knowledge retrieval/consumer path. Those remain release gates. No credentials were read, and no provider API call was made in this review.

**Arvan readiness disposition:** source-level policy and write-path safeguards are present on current main, but live connectivity, private object read-back, cache/decrypt/consumer round-trip, provider usage reconciliation and restore verification remain unconfirmed. Do not mark the Arvan connection healthy or start publishing production knowledge until those gates pass. Never move original product files, user uploads, public images or downloads into this bucket.
