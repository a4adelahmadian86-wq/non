# FARAST storage and knowledge-base worklog — 2026-11-30

## Authoritative data-boundary correction — 2026-12-03

- User clarification is authoritative: Arvan is **not** FARAST hosting and must not store product files.
- The private Arvan bucket is reserved exclusively for versioned, derived AI-knowledge bundles (approved chunks/facts/pages/summaries and their integrity metadata). Original product uploads, paid/downloadable files, product images/covers, reader/sample PDFs and generated product audio remain outside Arvan.
- Direct code audit found the previous generic policy sent every `StorageManager::CRITICAL` upload to `iran_primary`; product source uploads, product covers/images and generated reader/sample/audio artifacts use that path. This was an architectural bug, even though no authenticated Arvan request or upload had been performed.
- The corrective branch separates three data domains: validated AI knowledge bundles alone use `iran_primary`; product assets and public assets use `foreign_primary`; private critical non-product files remain on the existing local private disk (`local_private`) and are not sent to any remote provider. Non-critical managed files retain the foreign path. Product files are routed away from Arvan even when marked `critical`.
- The explicit `StorageManager::storeKnowledgeBundle` method accepts only a private, versioned gzip-JSON bundle tied to an existing, active, clean product source file with matching SHA-256 and completed extraction/reviewer checks; every included fact must be `evidence_backed` and tied to the same source checksum. The admin controller rejects Arvan endpoints on operational/product and backup drives, and refuses to connect Arvan while any non-deleted product asset record remains on `iran_primary`.
- The transfer worker also re-evaluates the data domain of old pending rows before sending them: legacy product rows are retargeted to `foreign_primary`, legacy private critical rows stay local, and only valid knowledge-bundle rows may transfer to `iran_primary`. Legacy local staged product images remain viewable during retargeting; files already on a remote Iranian volume are not automatically moved by this change. Regression tests cover these routes.
- `storeKnowledgeBundle` is only the isolated storage entry point at this stage. It is not yet wired into `ProcessProductDocument` or `ProductKnowledgeService`; no knowledge bundles have been written, and MySQL chunks/facts/pages remain the active source.
- Existing MySQL knowledge rows remain untouched. No product file or knowledge row has been migrated. No Production deployment or live S3 request has occurred.

## Current repository state

- Repository: `a4adelahmadian86-wq/non`
- Authoritative branch: `main`
- Current main HEAD verified on 2026-12-03: `21e1114cbc49107ea7dd0c26418241ce0a710adf`.
- PR #769 merged by squash as `32c865f6a82b4af8614e2ae4db73da47a2d52703`.
- PR #770 merged by squash as `329d68801188d398daaf46ebdd19b075797a0c5d`.
- PR #771 merged by squash as `7121803102c79c3bd50204f5125ddab709be245e` (documentation-only deployment-gate correction).
- PR #772 merged by squash as `21e1114cbc49107ea7dd0c26418241ce0a710adf` (documentation-only baseline/worklog correction).
- This worklog is documentation only. No Production deployment, live DB write, environment mutation, service restart, or authenticated Arvan request has been performed.

## Merged storage work

| PR | State | Scope |
|---|---|---|
| #761 | Merged | Internal storage quota guards and lower-cost health-check scheduling. These are application controls, not provider billing meters. |
| #762 | Merged | Arvan Object Storage documentation and safe configuration guidance. |
| #766 | Merged | Reject Arvan as a backup destination, preflight backup targets, avoid reading iran_primary for full snapshots by default, and bound old-backup retention. |
| #769 | Merged | Arvan endpoint validation and lower-cost HEAD-only health checks for the reserved Iranian knowledge volume; no authenticated provider request or product-file upload was performed. |
| #770 | Merged | Documentation correction recording the actual #769 merge and CI evidence. |

### PR #769 CI evidence

- Code-bearing PR head: `8f110b6d292f18b7aec312f00d008e14f43bd99f`.
- Three workflows succeeded on that exact PR head: FARAST CI #8138, FARAST Phase 4 Agent #7319, and FARAST Phase 3 Commerce Tests #4755.
- The configured voice-model-smoke job was skipped.
- The original three PR-head results applied to the code-bearing PR head. Subsequent push workflows were later verified on current main SHA `21e1114cbc49107ea7dd0c26418241ce0a710adf`; see the dated current-main verification below.
- The merged code is present on main. A Git merge is not a Production deployment.



### Current-main CI verification — 2026-12-03

- Current main SHA: `21e1114cbc49107ea7dd0c26418241ce0a710adf`.
- GitHub Actions push runs for this exact SHA: FARAST CI #46468440225, FARAST Phase 4 Agent #46468440190, and FARAST Phase 3 Commerce Tests #46468440135; all completed successfully.
- FARAST CI jobs on this SHA: `audit-mysql-integrity`, `document-audio-smoke`, `product-supervisor-contract-tests`, `laravel`, `voice-service-contract-tests`, `admin-product-e2e`, and `reader-browser-regression` all succeeded. `voice-model-smoke` was skipped by workflow conditions.
- Therefore the three primary workflows are now confirmed on the current main SHA. This does not constitute a Production deployment or live-host health check.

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

Arvan Object Storage is a blob store, not a MySQL database or query engine. Product source files and generated product artifacts are a separate storage domain and must never use Arvan. Semantic knowledge remains in MySQL:

- document chunks,
- evidence-backed facts,
- reader pages,
- processing and review metadata.

Known direct consumers include ProductKnowledgeService, StoreController's reader/page path, and GenerateProductDocumentAudio. Moving a generic product-file storage drive to Arvan would not move these knowledge rows and is explicitly prohibited. Only a dedicated knowledge-bundle writer may use the Arvan volume.

The later migration must use immutable, versioned per-document knowledge bundles containing source SHA-256, schema version, review/completeness metadata, chunks, facts, and pages. Retain a compact searchable MySQL catalogue/index. Safe order: dual-write, verify, switch every consumer with MySQL fallback, complete restore/corruption/outage/retry/rollback tests, and only then consider separately controlled deletion of old rows. No semantic knowledge rows have been migrated or deleted.



## Cloudflare Knowledge Gateway audit — 2026-12-03

- Existing implementation found at `services/cloudflare-knowledge-gateway`; do not create a duplicate gateway.
- The Worker uses Cloudflare AI Search built-in storage, multilingual `@cf/baai/bge-m3` embeddings and hybrid vector/keyword search. Its README documents a free allowance of 10 GB-month storage, 5 million ingestion tokens/month, 1,000 semantic queries/month and 1,000 full-text queries/month. This is not sufficient as the sole long-term store for the user's tens-of-GB target and is subject to provider availability.
- Its intended content is limited to reviewer-approved, published product metadata, public sample pages and anonymized/reviewer-approved public experiences. Purchased/full document content and private user profiles, behavior observations and private memories are explicitly excluded.
- The Laravel `ProductKnowledgeService` still loads product chunks/facts through existing Eloquent document relations. No active Laravel-to-gateway connection was verified in this audit. The Worker README's tests use a mocked AI Search binding; they do not prove a real Cloudflare account, live index, credentials, or deployment.
- Workflow `.github/workflows/cloudflare-knowledge-gateway.yml` has tests and dry-run validation on relevant changes. Deployment is manual and requires GitHub repository secrets `CLOUDFLARE_ACCOUNT_ID` and `CLOUDFLARE_API_TOKEN`, then two Worker secret variables. No such secret values were accessed or checked, and no deployment/setup request was made.
- Decision: keep MySQL for operational records, the compact knowledge catalogue/search fallback and private user knowledge; reserve Arvan private Object Storage exclusively for versioned derived AI-knowledge bundles. Product source files and product assets must never be stored in Arvan. Treat Cloudflare AI Search only as an optional rebuildable public retrieval index after its actual account quota, privacy, connectivity and Laravel fallback behavior are verified. Never place private profiles or purchased full content in this index.

## Explicitly not done

- No Production deployment or host configuration change.
- No live Laravel database migration/write or service restart.
- No S3 credentials entered or authenticated provider request made.
- No Arvan object upload/download/list/delete.
- No Tigris account/bucket/credential or backup created.
- No semantic knowledge-row migration or deletion.
- No paid infrastructure activated.
