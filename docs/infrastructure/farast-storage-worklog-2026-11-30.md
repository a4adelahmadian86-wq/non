# FARAST storage and knowledge-base worklog — 2026-11-30

## Repository baseline

- Repository: a4adelahmadian86-wq/non
- Target branch: main
- Main SHA observed during this work: 19871c971388f337e3363532271d76dbcf69f5ff
- All work in this worklog is isolated to pull-request branches. No Production deployment or live database write was performed.

## Already merged into main

| PR | Result | Scope |
|---|---|---|
| #761 | Merged | Internal storage quota guards and lower-cost health-check scheduling. These are not provider-side billing meters. |
| #762 | Merged | Arvan Object Storage documentation and safe configuration guidance. |
| #766 | Merged | Reject Arvan as a backup destination, preflight backup targets, avoid reading iran_primary for full snapshots by default, and bound old-backup retention. |

## Draft PR #767 — external incremental backups

- Branch: feat/incremental-backup-manifests-2026-11-28
- Head recorded during this work: 72eb5873ca08a243d06df76c96f490a3aeff496a
- Required GitHub checks were reported successful; voice-model-smoke was skipped by its configured branch condition.
- Implements encrypted content-addressed backup objects, immutable manifests and restore support, with conservative operation/source-read budgets.
- External destination is restricted to Tigris Standard; Arvan is explicitly excluded from backups.
- No Tigris account, bucket, key or backup has been created. The feature remains disabled by default and separate from the Arvan primary-storage connection.

## Draft PR #769 — Arvan primary storage cost and safety

- Branch: feat/arvan-primary-storage-cost-safety-2026-11-30
- Head SHA with successful CI: 8f110b6d292f18b7aec312f00d008e14f43bd99f
- All three workflow runs for that exact SHA completed successfully: FARAST CI #8138, FARAST Phase 4 Agent #7319, and FARAST Phase 3 Commerce Tests #4755. The voice-model-smoke job was skipped by workflow conditions; all other listed FARAST CI jobs succeeded.
- Restricts iran_primary to the exact Arvan Standard Simin or Shahriar endpoint and matching signing region.
- Enforces path-style addressing (use_path_style_endpoint=true), as specified by the ArvanCloud provider configuration.
- Sets application-side ceilings of 4.5 GB total capacity and 4 GiB maximum object size. These are not provider-reported usage or billing limits.
- Sets the iran_primary health check interval to exactly 1440 minutes (once daily).
- Uses one authenticated bucket-level HEAD for preflight/manual/routine checks; it does not create, upload, download, delete or list probe objects.
- Adds SHA-256 metadata and Content-MD5 on S3 writes, then verifies object size and SHA-256 metadata through HEAD rather than downloading the whole object again.
- PR #769 was merged into main on 2026-11-30 via squash commit `32c865f6a82b4af8614e2ae4db73da47a2d52703`.
- The final documentation-only admin-view wording correction was commit `399950e4b4774809fabe791fdf761f714ea38ce5`; the three passing CI runs below apply to the code-bearing PR head `8f110b6d292f18b7aec312f00d008e14f43bd99f`, not to the later docs-only commits or merge commit. No workflow runs/status checks have been reported for the merge SHA.
- The merged code is confirmed present on main. This is a Git merge only; no Production deployment, live database write, environment change, or service restart has been performed.
- No S3 credentials have been used; no authenticated S3 request or object transfer has been performed. The authenticated bucket HEAD remains the next connection gate.

## Confirmed Arvan account facts

- User confirms the private bucket farast-knowledge-ir exists.
- User confirms bucket region ir-thr-at1 (Simin / Iran Central).
- User-provided bucket URL: https://farast-knowledge-ir.s3.ir-central1.arvanstorage.ir
- S3 API endpoint for the client: https://s3.ir-thr-at1.arvanstorage.ir
- S3 signing region: ir-thr-at1
- Path-style addressing: true.
- Multi-zone remains OFF. Keep the bucket private. Do not enable Object Lock, Versioning, lifecycle deletion, public ACL, CDN, CORS, static website hosting or paid add-ons in this phase.
- Access Key and Secret Key must be entered only through the protected administrator storage form after deployment; never put them in chat, screenshots, issue comments or Git.

## Important database boundary

Arvan Object Storage is a blob store, not a MySQL database or query engine. The current main branch already routes product source files and generated artifacts through StorageManager, but semantic knowledge rows remain in MySQL:

- document chunks,
- evidence-backed facts,
- reader pages,
- processing and review metadata.

Known direct consumers include ProductKnowledgeService, StoreController's reader/page path, and GenerateProductDocumentAudio. Moving the storage drive to Arvan does not move these knowledge rows.

The later migration must use versioned per-document knowledge bundles with source SHA-256, schema version, review/completeness metadata, chunks, facts and pages. Retain a compact searchable MySQL catalogue/index. The safe sequence is dual-write, verify, switch every consumer with MySQL fallback, complete restore/corruption/outage tests, and only then consider controlled deletion of old rows. No knowledge rows have been migrated or deleted.

## Safety and remaining steps

- PR #769 must remain draft until deployed code performs the authenticated bucket HEAD check through the protected admin form.
- A successful HEAD confirms bucket access only; it does not prove write permission. The first real upload must be separately authorized and verified.
- The 4.5 GB FARAST application cap does not hard-cap provider-side monthly egress, request charges or other billing.
- No Production deployment, live Laravel database mutation, environment change, service restart, authenticated provider request, object upload/download/list/delete, or knowledge-row migration/deletion has been performed.
- No paid service has been activated.
