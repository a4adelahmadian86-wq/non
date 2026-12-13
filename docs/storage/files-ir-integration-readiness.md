# Files.ir storage integration readiness

## Decision

Files.ir must be implemented as a dedicated provider adapter. It is not an S3-compatible endpoint and must not be registered with the S3 driver.

This document records the repository integration points and the API evidence available on 2026-12-13. It is an engineering gate, not a claim that the provider is already integrated.

## Official documentation status

The supplied official API documentation URL, `https://my.files.ir/api-docs`, currently serves a JavaScript-only shell to non-browser retrieval. The official knowledge-base URL did not yield readable API specifications in the inspection session.

A public third-party WordPress integration repository contains a Swagger document and an uploader implementation. These are useful leads but are not an authoritative Files.ir contract. In particular, its `/uploads-new/*` session protocol must not be treated as officially supported until Files.ir confirms it.

## Candidate API surface (third-party evidence only)

The third-party Swagger describes:

- API base: `https://my.files.ir/api/v1`
- Bearer token authentication.
- `POST /uploads` multipart upload with `file`, optional `parentId`, `workspaceId`, and `relativePath`.
- `GET /me/workspaces` for workspace discovery.
- `GET /user/space-usage` for byte-based usage and quota.
- `GET /drive/file-entries` for file-entry listing.
- `GET /file-entries/{entryId}` for binary download.
- `POST /file-entries/delete` for trash/permanent-delete operations. Permanent deletion is documented as applying only to entries already in trash.

The same third-party repository's separate uploader-v2 implementation describes a session-based protocol:

- `POST /uploads-new/init`
- A server-selected upload mode: `single`, `tus`, `s3-single`, or `s3-multipart`
- Mode-specific transfer and completion endpoints
- `DELETE /uploads-new/{sessionId}` for best-effort session cleanup

The session-based protocol is particularly relevant to resumable large-file uploads, but its routes and response contract are not present in the third-party Swagger file and are not confirmed by official documentation.

## Existing FARAST integration points

The current storage core is S3/local-specific in all of these paths:

- `app/Services/Storage/StorageManager.php`: managed upload, object verification, exists/get/delete/download/size/range, upload reservation, stale-reservation cleanup, and backup upload.
- `app/Services/StorageConnectionService.php`: connection probe, write/read/delete verification, and inventory snapshots.
- `app/Services/Storage/StorageTransferService.php`: staging transfer, remote write verification, stale destination cleanup, and orphaned-source cleanup.
- `app/Http/Controllers/AdminStorageController.php`: provider validation, encrypted credential persistence, connection verification, volume listing, and deletion safeguards.
- `app/Models/StorageVolume.php`: physical-connection identity currently treats non-S3 volumes as independent rows.
- `resources/views/admin/storage/index.blade.php`: storage UI currently describes and accepts S3-compatible endpoints only.

The `StorageVolume.credentials` model cast is already `encrypted:array`; a Files.ir bearer token should use this existing encrypted credential path rather than a new plaintext setting.

## Required provider contract before enabling production writes

1. Official confirmation of the API base URL, bearer-token format, and supported API version.
2. Official confirmation of resumable upload protocol, maximum single-upload size, part-size limits, retry semantics, session expiry, and abort behavior.
3. Official confirmation of the final upload response shape and stable file-entry identifier.
4. Official confirmation of binary download behavior, especially HTTP Range support and whether byte ranges return `206 Partial Content`.
5. Official confirmation of trash and permanent-delete behavior, including idempotency and recovery after partial failure.
6. Official confirmation of workspace ownership, workspace quota semantics, and whether `space-usage` is account-wide or workspace-specific.
7. Official confirmation of listing pagination and whether the listing API is complete enough for inventory reconciliation.

## Implementation constraints

- Store the remote file-entry ID in managed-file metadata; never substitute it for FARAST's stable logical object key.
- Do not claim range support unless it is verified. If the provider lacks Range support, the adapter must use a bounded, safe full-download fallback or expose that limitation explicitly.
- Treat provider quota and object inventory as separate facts. Do not invent object counts from the local managed-file table.
- Keep provider health separate from inventory/list permission, matching the existing S3 connection model.
- A failed upload must be recoverable: the reservation cleanup record must retain enough remote identity to remove an orphaned provider object.
- A successful delete must handle the documented two-stage trash/permanent-delete semantics without silently leaving objects in trash.
- Do not route product assets into the Iran AI-knowledge drive. The existing policy reserves `iran_primary` for validated knowledge bundles; product storage classification requires a separate explicit policy decision.
- Do not enable the provider in the admin UI until upload, checksum verification, download, range behavior, delete, transfer recovery, and quota behavior have automated contract tests.

## Current status

No Files.ir credentials have been supplied to the application, no live API request has been verified, and no Files.ir driver is enabled. This document deliberately prevents the candidate third-party protocol from being mistaken for a production-ready provider contract.
