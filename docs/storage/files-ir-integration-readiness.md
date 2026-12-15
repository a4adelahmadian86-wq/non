# Files.ir storage integration status

## Implemented in this change
- Dedicated REST storage driver; Files.ir is not treated as an S3-compatible endpoint.
- Strict HTTPS endpoint validation for the exact `my.files.ir` host and `/api/v1` path; non-standard ports, URL credentials, query strings, fragments, redirects, and lookalike hosts are rejected.
- Bearer authentication with API keys stored in the encrypted `StorageVolume.credentials` field. Provider error details and transport messages redact the configured API key.
- Workspace-scoped single-request multipart upload using `workspaceId` and `relativePath`; remote `fileEntry.id` is mapped to the stable FARAST object key in `storage_volume_objects`.
- SHA-256 and size verification by downloading the remote object after upload.
- Managed read, download, size, exists, range, delete, backup verification, transfer, rollback and stale-reservation cleanup paths.
- Storage health/write probes create, verify and delete a temporary object; quota snapshots are refreshed through the provider usage endpoint.
- The admin storage panel can register Files.ir only on `iran_product_primary`. Product assets route to this drive; `iran_primary` remains reserved for validated AI knowledge bundles, while foreign support/audience and backup destinations remain separate.
- Per-file limits and account-capacity reservations are enforced centrally. Stale or failed quota snapshots block new remote reservations; an unknown provider quota requires an explicit administrator capacity cap.
- Regression tests cover upload reconciliation, mapping, integrity, download/range fallback, deletion, quota snapshots, encrypted credentials, product quarantine adoption and safe volume deletion.

## Current verification boundary
The merged commit passed the post-merge FARAST CI workflow, including the full PHP test suite, MySQL integrity tests, admin product end-to-end tests, Product Supervisor contracts, voice/document smoke tests, and Reader browser regression. The tests use mocked Files.ir HTTP responses; they do not prove compatibility with a live Files.ir account. No real API key or production workspace was used. The driver remains opt-in and does not become active until an administrator registers a Files.ir volume and its connection/write probe succeeds.

## API contract evidence and limits
The route and field shapes were cross-checked against the third-party Swagger copy at [SaeedFard/Files.ir-Wordpress-Backup](https://github.com/SaeedFard/Files.ir-Wordpress-Backup/blob/main/swagger.yaml). This is not an official Files.ir publication and may be stale. The official Files.ir API docs supplied for the project did not expose a machine-readable contract during this implementation.

A separate public uploader implementation also mentions `POST /uploads-new/init` and server-selected modes `single`, `tus`, `s3-single`, and `s3-multipart`, with session completion/abort and signed-part operations. Those paths and mode payloads are not in the available Swagger copy. They are recorded as investigation leads only; this driver does not call them or assume their availability. Before implementing them, verify the official contract, session expiry/recovery, chunk sizing, signed-URL host policy, and whether bearer credentials must be omitted from external storage URLs.

The available Swagger copy declares `deleteForever` as a string, while a separate public Files.ir client sends a JSON boolean for the same field. The adapter follows the client implementation and sends a boolean; this discrepancy must be checked against the live API before production rollout.

Therefore the following still require confirmation against an authenticated non-production Files.ir workspace:
1. Current API base URL/version and token/workspace permissions.
2. Actual maximum single-request upload size and provider-side timeout behavior.
3. Download response headers and whether HTTP Range is honored; the adapter falls back to streaming and local seeking if Range is ignored.
4. Trash/permanent-delete idempotency and behavior after interrupted requests.
5. Account quota semantics, refresh cadence and whether usage is account-wide or workspace-scoped.
6. Whether a supported resumable/TUS/chunked upload protocol exists. No resumable protocol is assumed or claimed here.

## Baseline architecture gaps inspected before this change
The original baseline was `main` SHA `67d86007c602411d3303f503b1ba7ad6f49a9988`. At that point:
- `StorageManager` accepted only `s3` and `local` for reservations, write/verify, rollback, cleanup, download, size, range and backup paths.
- `StorageConnectionService` verified only `s3` and `local` drivers.
- `StorageTransferService` had explicit `s3`/`local` transfer and cleanup branches.
- `StorageVolume::physicalConnectionKey()` deduplicated S3 connections only.
- `AdminStorageController` and its view only exposed S3 connections.

This PR extends those integration points rather than adding a cosmetic provider selector. The new implementation is still gated on live provider verification before production activation.

## Storage policy guarantees
- Product files and media use the dedicated `iran_product_primary` drive.
- Validated AI knowledge bundles alone use `iran_primary`.
- Support attachments and audience/editor-created files remain on their configured non-Iran destinations.
- Weekly backup destinations remain separate from the Files.ir product source. Full remote-source snapshots remain gated by `FARAST_BACKUP_ALLOW_UNBUDGETED_REMOTE_FULL_READS`; this PR does not enable potentially metered egress by default.
- Existing local and S3 behavior remains covered by the repository regression suite.
