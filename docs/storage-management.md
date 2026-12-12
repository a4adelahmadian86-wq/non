# FARAST Storage Core

## Application contract

Application modules must use `App\\Services\\Storage\\StorageManager`; they must not select a provider, region, bucket, or drive themselves. Storage Core, its routing/transfer/backup/health logic, the queue and scheduler are first-party FARAST code. The only remote storage dependency is the host API endpoint and credentials explicitly entered by the administrator.

- Only validated, encrypted, derived AI knowledge bundles may route to `iran_primary`.
- Product downloads, original product files, covers, gallery images, previews and generated product assets route to `foreign_primary`; they must never be copied to the Arvan knowledge bucket.
- Other application modules use the classification and source metadata rules enforced by `StorageManager`; callers must not choose a drive directly.
- If no healthy target is available, files are staged on the private local disk and registered as `pending_transfer`.
- `storage:transfer-pending` moves staged files after a healthy target is available.
- Backups are written to `foreign_backup`; `iran_backup` is an optional second destination.

## Initial module routing policy

| Application asset | Classification | Logical drive | Retention |
| --- | --- | --- | --- |
| Approved, encrypted, derived AI knowledge bundles | critical + validated knowledge bundle | iran_primary (Arvan only) | Versioned; retain while referenced by the approved knowledge catalogue |
| Product downloads, original product files, covers, gallery images, previews and generated product assets | product asset | foreign_primary | Until the owning product/file is removed |
| User editor files and persistent editor image assets | non_critical | foreign_primary | Indefinite |
| Ticket and support attachments | non_critical | foreign_primary | Indefinite unless explicitly removed with the owning record |
| Internal messenger attachments | non_critical | foreign_primary | Indefinite unless explicitly removed with the owning message |
| Weekly application/database archives | backup | foreign_backup | Keep the newest configured verified snapshots; default 1, bounded 1–10 |
| Optional second backup copy | backup | iran_backup | Enabled only by configuration |

Uploads that need security inspection may briefly enter the private local quarantine disk. This disk is internal staging on the FARAST application host, not an additional logical drive or a storage provider. The module then hands the file to StorageManager; only StorageManager chooses the drive and host. A staged file remains available locally until the transfer worker confirms the remote copy and updates its source reference. The staging disk is not used as a permanent success state. Direct S3 uploads are verified with one metadata-only HEAD check of the stored size and FARAST SHA-256 metadata before they are registered as active; local-volume writes are checked against the local file checksum. Local-volume writes use a temporary sibling file and an atomic rename. Object keys reject traversal, empty path segments, null bytes, backslashes, and symlinked local path components. Transfer workers claim staged rows in a short database transaction, record attempts, and recover abandoned claims after the transfer lease expires. Restored objects retain a reference to their previous remote object until the new copy is verified; the old copy is then deleted and its volume inventory decremented. Failed orphan cleanup remains visible and is retried, and a volume cannot be removed while such an orphan is still registered.

## S3-compatible host connection JSON

```json
{
  "driver": "s3",
  "region": "eu-central-1",
  "endpoint": "https://s3.example.com",
  "bucket": "farast-files",
  "credentials": {
    "key": "ACCESS_KEY",
    "secret": "SECRET_KEY",
    "use_path_style_endpoint": true
  }
}
```

Use a separate API credential with only the required bucket permissions. The endpoint must use HTTPS and certificate verification remains enabled. FARAST sends S3-compatible API requests directly to this exact administrator-supplied endpoint; it does not proxy through a storage SaaS, external gateway, hosted file-management service, or another intermediary. The HTTP client is a PHP library running inside FARAST, not a remote service. The current built-in remote protocol is S3-compatible API; a host exposing a different proprietary API needs a first-party adapter implemented inside FARAST against that host's published API contract. Do not enter arbitrary API credentials and assume protocol compatibility.

## Provider quota safety

S3-compatible APIs generally do not expose the provider's commercial plan limits. The storage-volume connection JSON therefore accepts optional administrator-configured safety values:

- `capacity_bytes`: an internal upper bound used by FARAST when selecting a volume. It is not a provider-reported quota.
- `file_limit` and `max_file_bytes`: optional internal object-count and per-file limits.
- `health_check_interval_minutes`: 5–1440 minutes. The scheduled checker still runs every five minutes, but skips a healthy volume until its configured interval has elapsed. Failed checks use exponential backoff based on this interval, capped at 24 hours; a successful check clears the failure state.

Do not hardcode a provider plan quota or assume a free-tier allowance from an old document or screenshot. Plan limits, billing meters and current account entitlements must be read from the Arvan panel and its official account reports. `capacity_bytes`, `file_limit` and `max_file_bytes` are FARAST-side safety guards only; they are not Arvan quota values and do not guarantee that provider charges cannot occur.

For the approved Arvan knowledge volume, scheduled health checks are deliberately limited to an authenticated bucket-level `HEAD` request and are enforced at a maximum frequency of once per 24 hours. They do not create, download, list or delete objects. A manual connection preflight separately performs a tiny temporary PUT/GET/DELETE permission test and attempts cleanup; use it only when registering or explicitly re-verifying a connection. Full inventory refresh is a separate explicit action and may enumerate objects or use provider bucket metrics; it is not part of routine health checks.

The read-only Arvan Management API usage-report task requests the storage, traffic, operations and usage-rate reports once daily. Successful complete reports are cached for 20 hours; recent partial failures are throttled for six hours unless an administrator explicitly forces a refresh. These four report requests are distinct from S3 health checks and inventory operations. Provider reports and the Arvan panel remain authoritative for billing and account usage.

Every S3 API request sent by FARAST's first-party adapter is counted in a durable monthly, per-volume ledger before network I/O. It records HEAD/GET/LIST/PUT/POST/DELETE and multipart request counts, attempted upload bytes, GET response bytes when Content-Length is available, failed attempts, and unknown response sizes. Connection fingerprints separate changed buckets or credentials without storing secrets. If the ledger migration is missing or cannot record an attempt, the adapter stops before sending the S3 request. The admin page labels these figures as local observations, not provider invoices. The ledger cannot see manual/external requests, provider-side replication or lifecycle activity, hidden provider billing rules, or traffic generated outside this adapter; it is not a provider quota and does not guarantee a PAYG hard stop.


Arvan's [published Object Storage limits](https://docs.arvancloud.ir/fa/object-storage/limits/) state that request count and traffic have no technical service ceiling; the separate [pricing page](https://www.arvancloud.ir/fa/pricing/cloud-storage) lists Base-plan free allowances and PAYG overage. The current public page shows 5 GB storage, 20 GB download traffic, and 100,000 read plus 100,000 write requests free; this is not proof of the package currently active on a specific account. The [Quota Management guide](https://docs.arvancloud.ir/fa/accounts/iam/quota) describes global/workspace spending controls, but does not prove they hard-stop every Object Storage PAYG dimension. Confirm those controls in the account panel. FARAST cannot configure provider quotas or wallet caps through its current read-only Management API integration.

Approved knowledge-bundle reads use a host-local cache of the encrypted object bytes only. The default cache budget is 128 MiB with a 24-hour expiry; it is stored under Laravel's non-public framework cache directory (outside the private/public/remote-archive backup roots), written atomically with restrictive file permissions, checksum-verified on every hit, and pruned by age/least-recent use. Decrypted knowledge is not persisted by this cache. The reader still revalidates the MySQL pointer, source checksum, active private volume, and current AI-review approval before using cached bytes. A cache miss, expiry, cache eviction, or another application host can still cause an Arvan GET; this reduces repeated reads but is not a provider-side traffic or billing hard stop. The cache is disposable and Arvan remains the authoritative object store.

Example connection fields:

```json
{
  "capacity_bytes": 4500000000,
  "health_check_interval_minutes": 1440,
  "credentials": {
    "key": "ACCESS_KEY",
    "secret": "SECRET_KEY",
    "use_path_style_endpoint": true
  }
}
```

## Required environment

- `FARAST_BACKUP_ENCRYPTION_KEY`: a dedicated high-entropy secret, kept outside the database and backup files.
- `FARAST_ENABLE_IRAN_BACKUP` defaults to `false`; keep `iran_backup` disabled unless a separate, reviewed recovery policy explicitly requires it. Never use the Arvan knowledge bucket as a backup destination.
- Configure at least one healthy volume in `foreign_backup` before enabling the weekly backup schedule.

## Operational commands

- `php artisan storage:transfer-pending --limit=100`
- `php artisan storage:backup-weekly`
- `php artisan storage:check-volumes`
- `php artisan storage:cleanup-deferred-deletes`
- `php artisan storage:cleanup-upload-reservations --limit=100`
- `php artisan storage:verify-backup <run-id>`
- `php artisan storage:restore-backup <run-id> --confirm` (destructive recovery; leaves the site in maintenance mode)
- `php artisan queue:work backups --queue=backups --timeout=14400 --tries=1` (optional dedicated long-running worker; the built-in scheduled worker also processes this database queue when `QUEUE_SCHEDULED_WORKER=true`)

The Laravel scheduler must be running. When `QUEUE_SCHEDULED_WORKER=true` (the default), FARAST launches a separate worker for the database-backed `backups` queue every minute; the worker exits when idle and supports long-running backup jobs. A dedicated continuously running worker may be used instead. The `backups` queue is a dedicated queue on FARAST's own database connection; no external queue service is required. Weekly backups are encrypted with ZIP AES-256 and verified locally before upload; S3 destinations are checked with one metadata-only HEAD for size and SHA-256 metadata, not a second full archive download. Within one backup run, upload and HEAD verification each receive up to three total attempts (two retries) only for connection failures and HTTP 408, 425, 429, or any 5xx response; a provider `Retry-After` header is honored up to 60 seconds, otherwise delays are exponential (1 then 2 seconds). Every retry reuses the same encrypted archive, object key, and capacity reservation, so it does not rebuild the archive or reread source objects. The queue job remains one attempt by design; final failures are recorded in backup history for administrator review. The default retention keeps the newest verified backup per destination/type (FARAST_BACKUP_KEEP_LATEST=1, bounded 1–10); older copies are pruned only after a replacement is verified. Failed remote deletion leaves the old backup record and usage counters intact and is retried as pending cleanup. Full reads from iran_primary are disabled by default, and full reads from other remote S3 sources also require explicit opt-in with FARAST_BACKUP_ALLOW_UNBUDGETED_REMOTE_FULL_READS=true; do not enable either for routine Arvan backups. A manual backup request is queued and appears in the backup history. The verification command checks the remote checksum, encrypted manifest, and database stream. Restore first verifies the archive, restores the database and local files, and re-stages remote managed objects so `StorageManager` can return only approved AI knowledge bundles to the Iranian knowledge drive and route product assets and other operational files to their permitted destinations. It intentionally leaves maintenance mode enabled; inspect the recovered application, then run `php artisan up`. Keep the original Laravel `APP_KEY` and `FARAST_BACKUP_ENCRYPTION_KEY` safely available for disaster recovery.
The service performs this preflight using SQL metadata only, before archive creation or any source download. It checks active managed objects on non-`iran_primary` S3 volumes and pending, failed, or delete-pending staging rows that reference a registered S3 volume. Staging rows on `iran_primary` remain covered by the separate Iran-specific opt-in; local `storage_volume:*` staging disks are not misclassified as remote S3 sources. When the relevant opt-in is absent, no remote source object is read. The admin storage page now presents the local monthly S3 ledger both as a drive aggregate and separately on each registered volume card; these figures remain local instrumentation, not provider billing or a hard quota.

## International outage readiness

Iranian file storage protects file reads and writes only when the application can still reach that Iranian endpoint. To keep the whole site available during an international outage, the application runtime, primary database, session/cache/queue services, DNS resolution, authentication dependencies, and any required CDN or payment integrations must also be reachable through domestic infrastructure or have a tested local fallback. Storage Core does not by itself make an overseas application server or an external dependency used by another application module available.

## Safety notes

Do not delete source files until the destination upload, checksum validation, and database reference update have succeeded. Do not route approved AI knowledge bundles to a foreign drive as a fallback. Product assets are intentionally stored outside the Arvan knowledge bucket. Provider capacity and object-count limits are not inferred when the provider does not report them.


**Important:** registering a new S3 volume now checks connectivity without listing its objects. This is intentional to avoid a potentially expensive full inventory scan. Use this path only for a new/empty bucket. If the bucket already contains objects, run the explicit admin verification/inventory action before enabling it for uploads; otherwise the internal `used_bytes` and `object_count` estimates will not include those pre-existing objects.
