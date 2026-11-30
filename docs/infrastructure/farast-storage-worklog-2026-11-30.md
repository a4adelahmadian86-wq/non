# FARAST storage and knowledge-base worklog — 2026-11-30

## Repository baseline

- Repository: a4adelahmadian86-wq/non
- Branch under review: main
- Main SHA observed during this work: 19871c971388f337e3363532271d76dbcf69f5ff
- All new work described below is on draft PR branches. No Production deployment or live database write was performed.

## Already merged into main

| PR | Result | Scope |
|---|---|---|
| #761 | Merged | Internal storage quota guards and lower-cost health-check scheduling. It is not a hard provider billing meter. |
| #762 | Merged | Arvan Object Storage documentation: bucket privacy, region readiness, Base limits, versioning, Object Lock and safe defaults. |
| #766 | Merged | Reject Arvan as a backup destination, preflight backup targets before reading sources, block full snapshots from reading iran_primary by default, and bound old-backup retention. |

## Draft PR #767 — external incremental backups

- Branch: feat/incremental-backup-manifests-2026-11-28
- Head: 72eb5873ca08a243d06df76c96f490a3aeff496a
- All required GitHub checks completed successfully; voice-model-smoke was skipped by its configured branch condition.
- Implements encrypted content-addressed backup objects, immutable manifests, restore support, and conservative monthly operation/source-read budgets.
- External destination is restricted to Tigris Standard; Arvan is explicitly excluded from backups.
- Tigris currently advertises 5 GiB free Standard storage, 10,000 Class A requests, 100,000 Class B requests and no egress fees; its pricing page says no card is required to start. Requests/storage beyond the allowance are metered, so FARAST local caps remain below the published limits.
- Official pricing: https://www.tigrisdata.com/pricing/
- No Tigris account, bucket, key or backup has been created. The feature remains disabled by default and the PR remains unmerged pending a real external backup and restore drill.

## Draft PR #769 — Arvan primary storage cost and safety

- Branch: feat/arvan-primary-storage-cost-safety-2026-11-30
- Latest head at this worklog: 855a47f781e2802568293e0e592fbc75cfbbac4c
- Restricts the iran_primary drive to the exact Arvan Standard Simin or Shahriar endpoint and matching signing region.
- Sets internal defaults of 4.5 GB total capacity and 4 GiB maximum object size. These are application-side safety ceilings, not provider-reported metering.
- Requires private-bucket-compatible virtual-host addressing.
- Uses a single authenticated bucket HEAD for preflight and manual/routine health checks; it does not upload/delete a probe object or enumerate the bucket.
- Adds SHA-256 object metadata and verifies uploaded object size/checksum via HEAD rather than downloading the entire object after every upload.
- Adds a regression test and connection setup documentation.
- GitHub Actions for the latest head were still running at the time this worklog was written; do not call CI green until every required check completes.
- No Arvan bucket was created, no key was used, no endpoint was probed, and no object was uploaded.

## Important database boundary

Arvan Object Storage is not a MySQL database server. The current main branch already routes product source files and generated artifacts through StorageManager, but the semantic knowledge rows are still stored in MySQL:

- document chunks,
- evidence-backed facts,
- reader pages,
- processing and review metadata.

Known direct consumers include ProductKnowledgeService, StoreController's reader/page path, and GenerateProductDocumentAudio. Moving only the files drive to Arvan does not move these knowledge tables.

The next migration must use versioned per-document knowledge bundles with source SHA-256, schema version, review/completeness metadata, chunks, facts and pages. The safe sequence is dual-write, verify, switch all consumers with MySQL fallback, complete restore/corruption/outage tests, and only then consider controlled deletion of old rows. No knowledge rows have been migrated or deleted.

## Arvan account readiness gate

The account panel previously showed the exact Standard endpoints for Simin and Shahriar as still provisioning/collecting. No API call should be attempted until the selected endpoint is marked active/ready.

Recommended profile once ready:
- Standard tier, Simin (preferred) or Shahriar only if Simin remains unavailable.
- Private bucket, suggested name farast-knowledge-ir (global uniqueness is not guaranteed).
- Versioning OFF initially; Object Lock OFF; retention blank; Multi-zone OFF initially; no lifecycle deletion; no public ACL; no CDN/CORS/static website.
- Enter credentials only in the protected FARAST admin storage form. Never put them in Git, issue comments or chat.

The exact JSON template and endpoint-region restrictions are in arvan-object-storage-free-tier.md.

## What has not happened

- No main-branch changes from PR #767 or #769.
- No Production deployment, live Laravel database mutation, environment change or service restart.
- No Arvan/Tigris account or bucket provisioning.
- No credentials stored in Git or sent through chat.
- No source knowledge rows migrated, overwritten or deleted.
- No live provider upload/download/list/delete or endpoint probe.
- No paid service activated.

## Next user action

The only external action currently blocking the Arvan connection is in the Arvan panel: wait until the chosen Standard endpoint is active, then create the private bucket using the safe settings above. Do not send the access/secret key in chat. Once the bucket exists, submit its connection through the administrator-only FARAST storage form using the JSON template in the Arvan guide; then the application-side connection can be validated without a full inventory scan.

## Account update — 2026-11-30

- User confirms the private bucket `farast-knowledge-ir` exists.
- User confirms its bucket region is `ir-thr-at1` (Simin / Iran Central).
- User-provided bucket URL: `https://farast-knowledge-ir.s3.ir-central1.arvanstorage.ir`.
- S3 client endpoint/signing pair for Standard/Simin: `https://s3.ir-thr-at1.arvanstorage.ir` / `ir-thr-at1`.
- Rclone's ArvanCloud provider config specifies `force_path_style: true`; the PR implementation and regression fixture are being aligned to path-style addressing.
- No S3 credentials have been used and no authenticated bucket check, object transfer, listing, or deletion has yet occurred. Connection remains unverified until the protected admin form performs the authenticated bucket HEAD check.
- Multi-zone remains OFF; no additional Arvan feature or paid service is enabled.
