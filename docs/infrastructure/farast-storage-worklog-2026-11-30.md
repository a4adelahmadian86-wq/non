# FARAST storage and knowledge-base worklog — 2026-11-30

## Current repository state

- Repository: `a4adelahmadian86-wq/non`
- Authoritative branch: `main`
- Main HEAD verified immediately before this documentation-only follow-up: `7121803102c79c3bd50204f5125ddab709be245e`.
- PR #769 merged by squash as `32c865f6a82b4af8614e2ae4db73da47a2d52703`.
- PR #770 merged by squash as `329d68801188d398daaf46ebdd19b075797a0c5d`.
- PR #771 merged by squash as `7121803102c79c3bd50204f5125ddab709be245e` (documentation-only deployment-gate correction).
- This worklog is documentation only. No Production deployment, live DB write, environment mutation, service restart, or authenticated Arvan request has been performed.

## Merged storage work

| PR | State | Scope |
|---|---|---|
| #761 | Merged | Internal storage quota guards and lower-cost health-check scheduling. These are application controls, not provider billing meters. |
| #762 | Merged | Arvan Object Storage documentation and safe configuration guidance. |
| #766 | Merged | Reject Arvan as a backup destination, preflight backup targets, avoid reading iran_primary for full snapshots by default, and bound old-backup retention. |
| #769 | Merged | Arvan primary-storage endpoint validation, path-style addressing, reduced-cost HEAD-only health checks, bounded application quotas, and HEAD metadata upload verification. |
| #770 | Merged | Documentation correction recording the actual #769 merge and CI evidence. |

### PR #769 CI evidence

- Code-bearing PR head: `8f110b6d292f18b7aec312f00d008e14f43bd99f`.
- Three workflows succeeded on that exact PR head: FARAST CI #8138, FARAST Phase 4 Agent #7319, and FARAST Phase 3 Commerce Tests #4755.
- The configured voice-model-smoke job was skipped.
- These results apply to the code-bearing PR head, not the later docs-only commits or merge commit. No workflow runs/status checks were reported for merge SHA `32c865f6a82b4af8614e2ae4db73da47a2d52703` or current main HEAD `7121803102c79c3bd50204f5125ddab709be245e`.
- The merged code is present on main. A Git merge is not a Production deployment.

## Separate draft PR #767 — incremental encrypted backups

- PR #767 remains OPEN and DRAFT; it is not merged.
- Current PR head observed: `06d579e961e46f0f306a78ad30ef85090d8b67bf`.
- Its implementation head had successful required code checks; the configured voice-model-smoke job was skipped. Later follow-up commits are documented in the PR.
- It implements content-addressed encrypted backup objects, immutable manifests and restore support, with conservative operation/source-read budgets.
- External backup target is restricted to Tigris Standard; Arvan is explicitly excluded.
- `FARAST_BACKUP_INCREMENTAL` defaults to false. No Tigris account, bucket, key, production backup, or restore drill has been created/performed.
- Do not merge or enable this feature until the provider setup and a real isolated restore drill are completed and reviewed.

## Confirmed Arvan bucket configuration

- User-confirmed private bucket: `farast-knowledge-ir`.
- Region: `ir-thr-at1` (Simin / Iran Central).
- User-provided bucket URL: `https://farast-knowledge-ir.s3.ir-central1.arvanstorage.ir`.
- S3 API endpoint: `https://s3.ir-thr-at1.arvanstorage.ir`.
- Signing region: `ir-thr-at1`.
- Path-style addressing: `true`.
- Multi-Zone: OFF. Keep the bucket private.
- Do not enable Object Lock, Versioning, lifecycle deletion, public ACL, CDN, CORS, static website hosting, or paid add-ons in this phase.
- Access Key and Secret Key must be entered only in the protected FARAST administrator storage form after the application release is deployed. Never put credentials in chat, screenshots, issue comments, Git, or worklogs.

### Cost and safety behavior in merged code

- `iran_primary` is restricted to supported Arvan Standard endpoint/region combinations.
- S3 path-style addressing is enforced.
- Application-side capacity ceiling: 4.5 GB; maximum object size: 4 GiB. These do not cap provider-side egress, request charges, or other billing.
- `iran_primary` routine health check interval: 1440 minutes (daily).
- Preflight/manual/routine connection verification uses one authenticated bucket-level HEAD; it does not create, upload, download, delete, or list probe objects.
- Uploaded object verification uses HEAD metadata/size rather than downloading the object again.
- No S3 credential has been used. No authenticated HEAD, upload, download, list, or delete has been performed. Bucket access and write permission remain unverified.

## Deployment gate — current blocker

- `DEPLOY.md` identifies the main Laravel application as running on a shared host outside Render. It says updates are received from GitHub `main` by an Update Bot.
- The same deployment guide explicitly says the Update Bot's code, workflow, and destination settings are not present in this repository. It also says the actual Laravel production host, production domain, and live database cannot be identified from repository files alone.
- `.github/workflows/release.yml` is a manually dispatched version/tag + GitHub Release workflow. It validates successful test workflows for the exact main SHA and creates a GitHub Release; it does **not** deploy the Laravel app or run production migrations.
- The repository's `render.yaml` describes auxiliary Python services, not the main Laravel app. The connected Railway workspace query returned no accessible projects. No workflow runs were returned for the documentation-only PR #771 merge SHA. Neither is an authorized substitute for the existing shared host.
- Therefore, do not trigger a new hosting service, point production traffic elsewhere, run migrations, or claim deployment based only on the Git merge.
- The next operational step requires access to the existing shared-host control panel or its Update Bot interface so the exact main SHA can be released under the controlled procedure in `DEPLOY.md`. The user must provide that access point at the next handoff; do not request passwords, tokens, or secret values in chat.
- Before a live release: take and verify database + storage backups; stage the exact release SHA and required PDF.js assets; preserve the existing `.env` and shared `storage/`; pause scheduler and queue workers gracefully; inspect migration status and review migrations; run migrations only after backup verification; rebuild caches; resume workers/scheduler; run `farast:health-check`, `storage:check-volumes --limit=100`, queue/scheduler checks, and external HTTP smoke checks. Keep rollback controlled; never run destructive rollback blindly.

## Knowledge database boundary

Arvan Object Storage is a blob store, not a MySQL database or query engine. The current app already routes product source files and generated artifacts through the managed storage abstraction, but semantic knowledge remains in MySQL:

- document chunks,
- evidence-backed facts,
- reader pages,
- processing and review metadata.

Known direct consumers include ProductKnowledgeService, StoreController's reader/page path, and GenerateProductDocumentAudio. Moving the file-storage drive to Arvan does not move these knowledge rows.

The later migration must use immutable, versioned per-document knowledge bundles containing source SHA-256, schema version, review/completeness metadata, chunks, facts, and pages. Retain a compact searchable MySQL catalogue/index. Safe order: dual-write, verify, switch every consumer with MySQL fallback, complete restore/corruption/outage/retry/rollback tests, and only then consider separately controlled deletion of old rows. No semantic knowledge rows have been migrated or deleted.

## Explicitly not done

- No Production deployment or host configuration change.
- No live Laravel database migration/write or service restart.
- No S3 credentials entered or authenticated provider request made.
- No Arvan object upload/download/list/delete.
- No Tigris account/bucket/credential or backup created.
- No semantic knowledge-row migration or deletion.
- No paid infrastructure activated.
