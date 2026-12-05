# FARAST storage and knowledge-base worklog — 2026-11-30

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
| #769 | Merged | Arvan primary-storage endpoint validation, path-style addressing, reduced-cost HEAD-only health checks, bounded application quotas, and HEAD metadata upload verification. |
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
- Region shown by the user's Arvan panel as active Standard: `ir-central1` (Iran Central Standard).
- User-provided bucket URL: `https://farast-knowledge-ir.s3.ir-central1.arvanstorage.ir`.
- S3 API endpoint from the active Standard endpoint list: `https://s3.ir-central1.arvanstorage.ir`.
- Signing region candidate: `ir-central1`; the exact signing/endpoint combination remains unverified until an authenticated, read-only bucket-level HEAD succeeds.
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



## Cloudflare Knowledge Gateway audit — 2026-12-03

- Existing implementation found at `services/cloudflare-knowledge-gateway`; do not create a duplicate gateway.
- The Worker uses Cloudflare AI Search built-in storage, multilingual `@cf/baai/bge-m3` embeddings and hybrid vector/keyword search. Its README documents a free allowance of 10 GB-month storage, 5 million ingestion tokens/month, 1,000 semantic queries/month and 1,000 full-text queries/month. This is not sufficient as the sole long-term store for the user's tens-of-GB target and is subject to provider availability.
- Its intended content is limited to reviewer-approved, published product metadata, public sample pages and anonymized/reviewer-approved public experiences. Purchased/full document content and private user profiles, behavior observations and private memories are explicitly excluded.
- The Laravel `ProductKnowledgeService` still loads product chunks/facts through existing Eloquent document relations. No active Laravel-to-gateway connection was verified in this audit. The Worker README's tests use a mocked AI Search binding; they do not prove a real Cloudflare account, live index, credentials, or deployment.
- Workflow `.github/workflows/cloudflare-knowledge-gateway.yml` has tests and dry-run validation on relevant changes. Deployment is manual and requires GitHub repository secrets `CLOUDFLARE_ACCOUNT_ID` and `CLOUDFLARE_API_TOKEN`, then two Worker secret variables. No such secret values were accessed or checked, and no deployment/setup request was made.
- Decision: keep MySQL as the source of truth, Arvan private Object Storage as the planned durable Iranian blob store, and treat Cloudflare AI Search only as an optional rebuildable public retrieval index after its actual account quota, privacy, connectivity and Laravel fallback behavior are verified. Never place private profiles or purchased full content in this index.

## Reviewed knowledge-bundle publication — 2026-12-04

A follow-up implementation branch now adds an incremental publication path for derived product-document knowledge:

- `ProcessProductDocument` enqueues `PublishProductKnowledgeBundle` only after a document reaches completed processing and has chunks.
- The publisher independently verifies active/clean source file state, source SHA-256, complete extraction, semantic review completion, and document processing status before writing.
- The bundle is gzip-compressed, versioned JSON containing extracted chunks, evidence-backed facts, reader-page text/locators, and review metadata. Product metadata is included only when the current `ProductMetadataReviewGate` approves its persisted snapshot. Product binaries and product artifacts are not bundled.
- The dedicated `StorageManager::storeKnowledgeBundle` validates document/product/file identity, source checksum, processing/review completeness, bundle IDs/version, MIME/name policy and size bounds before selecting the Iran knowledge drive.
- The transfer worker recognizes only the dedicated knowledge-bundle source identity and filename as eligible for `iran_primary`; product assets remain foreign. It synchronizes the document's bundle reference after transfer.
- The document retains a compact bundle pointer in `structure_json`; the MySQL chunks/facts/pages remain untouched and current consumers still read them from MySQL. This is dual-write preparation, not a read-path migration.
- Admin registration now rejects Arvan on operational/backup drives and blocks a new Iran knowledge connection while active legacy product objects remain assigned to `iran_primary`.

The code is being validated on a branch against local test volumes. No Arvan credentials, authenticated S3 request, production release, real object upload, real restore, or semantic-row deletion has occurred. Do not connect the production Arvan bucket until this branch passes CI, the live legacy-object inventory is verified, and the controlled host release is completed.

## Explicitly not done

- No Production deployment or host configuration change.
- No live Laravel database migration/write or service restart.
- No S3 credentials entered or authenticated provider request made.
- No Arvan object upload/download/list/delete.
- No Tigris account/bucket/credential or backup created.
- No semantic knowledge-row migration or deletion.
- No paid infrastructure activated.


## Transfer-boundary hardening — 2026-12-04

- Replacement PR: https://github.com/a4adelahmadian86-wq/non/pull/778
- Work Item: https://github.com/a4adelahmadian86-wq/farast-control-plane/issues/152
- Fresh branch starts at main SHA \`3cdb4345e878b50deddd1f56c06b8d7233613986\`; the first implementation snapshot was rebuilt as a new commit on that branch. PR #777 remains a read-only reference until replacement validation is complete.
- The staged-transfer worker now checks the current StoreProductDocument, active/clean source file, matching source SHA, exact knowledge-bundle source identity, private/critical policy, document/version naming and publisher metadata before selecting \`iran_primary\`.
- A knowledge-bundle candidate that fails validation is left in local staging with \`transfer_error\`; it is not sent to either remote drive. Existing product assets still route to \`foreign_primary\` even if legacy classification says \`critical\`.
- Feature regression coverage now exercises a genuine versioned knowledge bundle staged locally and then transferred to Iran, plus an unvalidated candidate that must remain staged. The existing critical legacy product-asset redirect test remains in place.
- Exact PR head at this documentation update: \`5731436c34791e67640073cdc169e2cd1fa9f2b5\`. The Laravel feature test workflow and several contract/E2E checks have succeeded; the full Laravel browser job was still running when this note was written. Do not treat the whole CI suite as green until every required check is complete.
- No live Arvan credentials, authenticated S3 request, object upload/download/list/delete, production migration, data deletion, production read-path switch, deployment or merge has been performed.


## MySQL reservation and stale-publisher safeguards — 2026-12-04

- Cumulative review PR: https://github.com/a4adelahmadian86-wq/non/pull/782
- Work Item: https://github.com/a4adelahmadian86-wq/farast-control-plane/issues/152
- Follow-up branch: `work/GH-152-RUN-ARVAN-KB-MYSQL-2CONN-20261204-01`.
- `PublishProductKnowledgeBundleTest` now exercises the committed per-document reservation through a separately named, independent MySQL PDO connection. The test is included in the existing MySQL 8.4 audit workflow by its test-name filter; no workflow file or migration was added.
- A second regression expires the first publisher's claim, lets a newer publisher reuse and activate the already-staged immutable bundle, and then resumes the stale publisher. The stale cleanup now checks the current document pointer under compatible row locks and does not invalidate a managed object already referenced by the winning pointer.
- Verified on code commit `2bded2965ebe8313174fbfe077e00713dcdd0a0e`:
  - MySQL 8.4 audit: 95 passed, 557 assertions; `PublishProductKnowledgeBundleTest` passed.
  - Phase 3 Commerce: 1,036 passed, 5 skipped, 5,884 assertions.
  - Phase 4 Agent, Product Supervisor, Admin Product E2E, Voice Service and Document Audio checks passed.
  - The full FARAST CI's `reader-browser-regression` job was still running when this code-head result was recorded; overall CI must not be called green until it completes on the current PR head.
  - Explicit skips on that head included `voice-model-smoke`, `regression`, and Product AI content checks. Skipped checks are not passes.
- The MySQL test verifies cross-connection reservation visibility and stale-claim interleaving; it is not a parallel multi-process stress test.
- PR #782 is open and unmerged, ready for review (`draft=false`); it has not been merged. No production deployment, production migration, MySQL read-path switch, live Arvan authentication, S3 request, object upload/download/list/delete, or data deletion has occurred.

### Immutable architecture boundary

- Arvan is not the FARAST website host, Laravel host, model-processing host, SQL database, or vector-search engine.
- Arvan is reserved only for private, validated, derived AI knowledge bundles. Original product files, PDFs, course assets, images, covers, previews, generated audio, downloads and attachments remain outside Arvan.
- Private user files, profile/memory records and behavioral inferences remain outside product knowledge bundles.
- MySQL remains the operational source of truth and current read path. No migration or consumer cutover is part of this PR.


## Mandatory reviewer approval for derived knowledge publication — 2026-12-05

- Independent review of PR #782 found that the publisher treated completed provider batches as sufficient to publish document-derived knowledge. This was not equivalent to the product supervisor's explicit approval of the current combined product/document snapshot.
- A fresh follow-up branch was created from the previous PR head, without changing the previous branch or `main`: `work/GH-152-RUN-ARVAN-KB-REVIEWFIX-20261205-01`.
- `ProductMetadataReviewGate::checkKnowledge()` now requires a non-empty reviewer review ID, an approved verdict, the required content/policy review scope, the existing current metadata fingerprint, an exact current fingerprint of the combined review snapshot (including document knowledge), and a complete non-truncated review context with at least one source.
- `PublishProductKnowledgeBundle` enforces this gate itself, regardless of which caller dispatches the job. It checks before reserving publication and again before committing the bundle pointer. Provider completion alone is rejected; a changed document chunk invalidates the prior review fingerprint.
- `PublishProductKnowledgeBundleTest` now covers provider-completed/unapproved rejection, stale approval after document knowledge changes, successful publication after current approval, and the MySQL two-connection/stale-publisher interleaving.
- This remains code-only work. No real Arvan credentials, S3 calls, object uploads, production migrations, data deletion, consumer read-path cutover, deployment or merge have been performed.

## Legacy public product-image compatibility — 2026-12-05

- Follow-up review found that the tightened public managed-file controller could reject already-active product images whose legacy records still point to the old `iran_primary` key, even when their bytes remain on local private storage or a known non-Arvan volume.
- The public controller now keeps those legacy images readable only when the actual backing location is positively non-Arvan (local private storage, local volume, or a configured non-Arvan endpoint). It explicitly refuses legacy product-image records backed by an Arvan endpoint/provider.
- New product assets continue to route to `foreign_primary`; this compatibility exception is read-only and does not authorize new product writes to `iran_primary`.
- Regression tests cover both cases: active legacy non-Arvan product images remain HTTP 200, while active product-image records on the Arvan knowledge volume return 404.
- This preserves the user's boundary: Arvan stores private derived knowledge bundles only, never original product images or product files.

## Revalidate reviewer approval at the Arvan transfer boundary — 2026-12-05

- The review fingerprint and review ID are now copied into managed-file metadata when the publisher commits the knowledge-bundle pointer.
- The publisher's final pointer transaction compares the reviewer ID and combined product/document snapshot hash against the exact approval used to build the bundle. A newly approved but different snapshot cannot authorize an older in-flight bundle.
- `StorageManager::storeKnowledgeBundle` verifies the current review approval and the matching review ID/hash inside the dedicated knowledge-bundle storage boundary.
- The transfer worker checks that the current combined snapshot still has the same approved review ID/hash before selecting the Iran destination, then checks it again under the final transfer transaction locks. If the approval becomes stale while staged or while an object is being copied, the object is not activated in Arvan and remains recoverable in private staging.
- Regression coverage now includes a staged bundle whose document snapshot changes after approval; transfer is refused until the exact reviewed snapshot is restored. Existing source checksum, bundle pointer, product-asset and legacy-image tests remain in place.
- These checks run against local test volumes only. No live S3 request, Arvan object mutation, production migration, deployment or read-path cutover is authorized by this change.


## Final review-gate and Arvan endpoint clarification — 2026-12-05

- The publisher, `StorageManager::storeKnowledgeBundle`, and `StorageTransferService` all enforce current reviewer approval and its snapshot fingerprint. The transfer path revalidates after upload; source or pointer changes prevent commit.
- Review approval is rejected when the product/document knowledge context is incomplete, truncated, or has no reviewed content. Check-key ordering is normalized before snapshot fingerprints to remain stable across MySQL JSON serialization.
- `ManagedStoragePublicController` refuses public serving of product images backed by Arvan. Product files/images/previews/downloads remain in their existing product-storage system.
- Endpoint mapping corrected against the user's Arvan panel: active Standard region `ir-central1`; S3 API endpoint `https://s3.ir-central1.arvanstorage.ir`; bucket URL `https://farast-knowledge-ir.s3.ir-central1.arvanstorage.ir`. `ir-thr-at1` and `ir-tbz-sh1` are not accepted because the user reported them as still in progress/collecting. Signing region `ir-central1` remains a candidate until an authenticated, read-only bucket-level HEAD confirms the endpoint/signing combination. The application now also rejects noncanonical endpoint ports and URL paths; only the exact HTTPS API origin is accepted.
- Multi-Zone remains OFF. Bucket remains private. No credentials, S3 requests, uploads, downloads, object listings, production migration, read-path cutover, deployment, or merge were performed.
- PR #783 is the replacement review handoff for PR #782; PR #782 must not be merged independently because it lacks the current reviewer gate.
