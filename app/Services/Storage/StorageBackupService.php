<?php

namespace App\Services\Storage;

use App\Models\StorageBackupRun;
use App\Models\StorageBackupObject;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use RuntimeException;
use ZipArchive;

class StorageBackupService
{
    public function __construct(private readonly StorageManager $storage) {}

    public function reconcileRestoredRun(StorageBackupRun $run): void
    {
        $target = StorageVolume::query()->findOrFail($run->storage_volume_id);
        $disk = $this->storage->volumeDisk($target);

        // A database snapshot is taken before retention runs. Reconcile any older
        // run rows whose remote manifests were pruned after that snapshot.
        $olderRuns = StorageBackupRun::query()
            ->where('storage_volume_id', $target->id)
            ->where('source_name', 'application')
            ->where('status', 'completed')
            ->whereNotNull('object_key')
            ->where('id', '!=', $run->id)
            ->orderBy('id')
            ->get();

        foreach ($olderRuns as $olderRun) {
            try {
                $this->reserveBackupUsage($target, 'class_b');
                $exists = $this->storage->exists($disk, $olderRun->object_key);
            } catch (\Throwable $exception) {
                // Reconciliation is best-effort after a successful restore. Do not
                // turn a transient HEAD failure into a failed database recovery.
                report($exception);
                continue;
            }
            if ($exists) {
                continue;
            }

            $oldObjects = $olderRun->backupObjects()->get();
            DB::transaction(function () use ($target, $olderRun): void {
                $lockedVolume = StorageVolume::query()->lockForUpdate()->find($target->id);
                $lockedRun = StorageBackupRun::query()->lockForUpdate()->find($olderRun->id);
                if (! $lockedVolume || ! $lockedRun || $lockedRun->status !== 'completed') {
                    return;
                }

                $metadata = (array) $lockedRun->metadata;
                $metadata['pruned_after_restore_reconciliation'] = now()->toIso8601String();
                $lockedRun->backupObjects()->detach();
                $lockedVolume->update([
                    'used_bytes' => max(0, (int) $lockedVolume->used_bytes - (int) $lockedRun->size_bytes),
                    'object_count' => max(0, (int) $lockedVolume->object_count - 1),
                ]);
                $lockedRun->update([
                    'status' => 'pruned',
                    'object_key' => null,
                    'metadata' => $metadata,
                ]);
            });

            foreach ($oldObjects as $oldObject) {
                if ($oldObject->runs()->exists()) {
                    continue;
                }
                try {
                    $this->reserveBackupUsage($target, 'class_a');
                    $this->storage->delete($disk, $oldObject->object_key);
                    DB::transaction(function () use ($target, $oldObject): void {
                        $lockedObject = StorageBackupObject::query()->lockForUpdate()->find($oldObject->id);
                        if (! $lockedObject || $lockedObject->runs()->exists()) {
                            return;
                        }
                        $lockedVolume = StorageVolume::query()->lockForUpdate()->find($target->id);
                        if ($lockedVolume) {
                            $lockedVolume->update([
                                'used_bytes' => max(0, (int) $lockedVolume->used_bytes - (int) $lockedObject->encrypted_size_bytes),
                                'object_count' => max(0, (int) $lockedVolume->object_count - 1),
                            ]);
                        }
                        $lockedObject->delete();
                    });
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        }

        // Enforce the configured retention for this restored run and remove
        // unreferenced objects left by interrupted snapshots.
        $this->pruneOldBackups($target, $run->fresh());
        $this->pruneOrphanBackupObjects($target);
    }

    public function materializeIncrementalManifest(
        StorageBackupRun $run,
        string $encryptedManifestPath,
        string $work,
        string $extracted
    ): array {
        $target = $run->volume;
        if (! $target || ! $run->object_key) {
            throw new RuntimeException('مقصد یا مسیر Manifest بکاپ افزایشی موجود نیست.');
        }

        $backupKey = (string) config('storage_management.backup.encryption_key', '');
        $metadata = (array) $run->metadata;
        $plainSize = (int) ($metadata['manifest_plaintext_size'] ?? -1);
        $plainSha = (string) ($metadata['manifest_plaintext_sha256'] ?? '');
        if ($plainSize < 1 || ! preg_match('/^[a-f0-9]{64}$/i', $plainSha)) {
            throw new RuntimeException('مشخصات Manifest رمزنگاری‌شده بکاپ افزایشی ناقص است.');
        }

        $manifestPath = $work.'/incremental-manifest.json';
        app(StorageBackupObjectCipher::class)->decryptFile(
            $encryptedManifestPath,
            $manifestPath,
            $backupKey,
            $plainSize,
            $plainSha
        );

        try {
            $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('Manifest بکاپ افزایشی JSON معتبر نیست.', 0, $exception);
        }

        if (! is_array($manifest)
            || (int) ($manifest['format_version'] ?? 0) !== 3
            || ! in_array((string) ($manifest['database_driver'] ?? ''), ['sqlite', 'mysql', 'mariadb', 'pgsql'], true)
            || ! is_array($manifest['core'] ?? null)
            || ! is_array($manifest['managed_entries'] ?? null)
            || (int) ($manifest['entry_count'] ?? -1) !== count($manifest['managed_entries'])
                + (is_array($manifest['core']['chunks'] ?? null) ? count($manifest['core']['chunks']) : 1)) {
            throw new RuntimeException('ساختار Manifest بکاپ افزایشی ناقص یا ناسازگار است.');
        }

        $inventory = [
            'core' => $manifest['core'],
            'managed_entries' => $manifest['managed_entries'],
            'database_driver' => $manifest['database_driver'],
        ];
        $expectedHmac = hash_hmac(
            'sha256',
            json_encode($inventory, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $this->manifestHmacKey($backupKey)
        );
        if (! hash_equals($expectedHmac, (string) ($manifest['inventory_hmac'] ?? ''))) {
            throw new RuntimeException('امضای موجودی Manifest بکاپ افزایشی معتبر نیست.');
        }

        $validateObject = function (mixed $object) use ($backupKey): array {
            if (! is_array($object)
                || ! is_int($object['id'] ?? null)
                || $object['id'] < 1
                || ! is_string($object['object_key'] ?? null)
                || ! preg_match('#^objects/[a-f0-9]{2}/[a-f0-9]{64}\.enc$#i', $object['object_key'])
                || ! is_int($object['size_bytes'] ?? null)
                || $object['size_bytes'] < 0
                || ! is_int($object['encrypted_size_bytes'] ?? null)
                || $object['encrypted_size_bytes'] < 1
                || ! is_string($object['sha256'] ?? null)
                || ! preg_match('/^[a-f0-9]{64}$/i', $object['sha256'])
                || ! is_string($object['key_fingerprint'] ?? null)
                || ! preg_match('/^[a-f0-9]{64}$/i', $object['key_fingerprint'])) {
                throw new RuntimeException('مرجع یکی از Blobهای بکاپ افزایشی نامعتبر است.');
            }

            return $object;
        };

        $targetDisk = $this->storage->volumeDisk($target);
        $coreArchivePath = $work.'/core.zip';

        if (isset($manifest['core']['chunks'])) {
            $coreDescriptor = $manifest['core'];
            if (($coreDescriptor['format'] ?? null) !== 'chunked-v1'
                || ! is_int($coreDescriptor['size_bytes'] ?? null)
                || $coreDescriptor['size_bytes'] < 1
                || ! is_string($coreDescriptor['sha256'] ?? null)
                || ! preg_match('/^[a-f0-9]{64}$/i', $coreDescriptor['sha256'])
                || ! is_int($coreDescriptor['chunk_size_bytes'] ?? null)
                || $coreDescriptor['chunk_size_bytes'] < 1048576
                || $coreDescriptor['chunk_size_bytes'] > 67108864
                || ! is_array($coreDescriptor['chunks'])
                || $coreDescriptor['chunks'] === []) {
                throw new RuntimeException('ساختار قطعه‌های آرشیو هسته بکاپ افزایشی نامعتبر است.');
            }

            $output = @fopen($coreArchivePath, 'wb');
            if (! is_resource($output)) {
                throw new RuntimeException('ساخت فایل بازسازی آرشیو هسته بکاپ ناموفق بود.');
            }
            $coreHash = hash_init('sha256');
            $coreBytes = 0;
            try {
                foreach (array_values($coreDescriptor['chunks']) as $index => $chunkData) {
                    $chunk = $validateObject($chunkData);
                    if ($chunk['size_bytes'] < 1 || $chunk['size_bytes'] > $coreDescriptor['chunk_size_bytes']
                        || ($index < count($coreDescriptor['chunks']) - 1 && $chunk['size_bytes'] !== $coreDescriptor['chunk_size_bytes'])) {
                        throw new RuntimeException('اندازه یکی از قطعه‌های آرشیو هسته بکاپ نامعتبر است.');
                    }

                    $encryptedPath = $work.'/core-chunk-'.$index.'.enc';
                    $plainPath = $work.'/core-chunk-'.$index.'.plain';
                    $this->reserveBackupUsage($target, 'class_b', 1, 0, (int) $chunk['encrypted_size_bytes']);
                    $this->storage->downloadTo($targetDisk, $chunk['object_key'], $encryptedPath);
                    if (@filesize($encryptedPath) !== $chunk['encrypted_size_bytes']) {
                        throw new RuntimeException('اندازه قطعه رمزنگاری‌شده هسته بکاپ با Manifest مطابقت ندارد.');
                    }
                    app(StorageBackupObjectCipher::class)->decryptFile(
                        $encryptedPath,
                        $plainPath,
                        $backupKey,
                        $chunk['size_bytes'],
                        $chunk['sha256']
                    );

                    $input = @fopen($plainPath, 'rb');
                    if (! is_resource($input)) {
                        throw new RuntimeException('خواندن قطعه رمزگشایی‌شده هسته بکاپ ناموفق بود.');
                    }
                    try {
                        if (stream_copy_to_stream($input, $output) !== $chunk['size_bytes']) {
                            throw new RuntimeException('بازسازی جریانی آرشیو هسته بکاپ ناقص بود.');
                        }
                    } finally {
                        fclose($input);
                    }
                    if (! hash_update_file($coreHash, $plainPath)) {
                        throw new RuntimeException('محاسبه Checksum آرشیو هسته بکاپ ناموفق بود.');
                    }
                    $coreBytes += $chunk['size_bytes'];
                    @unlink($encryptedPath);
                    @unlink($plainPath);
                }
                fflush($output);
                if (function_exists('fsync')) @fsync($output);
            } finally {
                fclose($output);
            }

            $actualCoreSha = hash_final($coreHash);
            if ($coreBytes !== $coreDescriptor['size_bytes']
                || ! hash_equals(strtolower($coreDescriptor['sha256']), $actualCoreSha)) {
                throw new RuntimeException('اندازه یا SHA-256 آرشیو بازسازی‌شده هسته با Manifest مطابقت ندارد.');
            }
        } else {
            $core = $validateObject($manifest['core']);
            $coreEncryptedPath = $work.'/core.zip.enc';
            $this->reserveBackupUsage($target, 'class_b', 1, 0, (int) $core['encrypted_size_bytes']);
            $this->storage->downloadTo($targetDisk, $core['object_key'], $coreEncryptedPath);
            if (@filesize($coreEncryptedPath) !== $core['encrypted_size_bytes']) {
                throw new RuntimeException('اندازه Blob اصلی بکاپ افزایشی با Manifest مطابقت ندارد.');
            }
            app(StorageBackupObjectCipher::class)->decryptFile(
                $coreEncryptedPath,
                $coreArchivePath,
                $backupKey,
                $core['size_bytes'],
                $core['sha256']
            );
        }
        $this->verifyArchive($coreArchivePath);

        $zip = new ZipArchive();
        if ($zip->open($coreArchivePath) !== true || ! $zip->setPassword($backupKey)) {
            throw new RuntimeException('آرشیو اصلی بکاپ افزایشی قابل باز کردن یا رمزگشایی نیست.');
        }
        $coreManifestJson = $zip->getFromName('manifest.json');
        $coreManifest = is_string($coreManifestJson)
            ? json_decode($coreManifestJson, true)
            : null;
        if (! is_array($coreManifest)
            || (int) ($coreManifest['format_version'] ?? 0) !== 2
            || (string) ($coreManifest['database_driver'] ?? '') !== (string) $manifest['database_driver']) {
            $zip->close();
            throw new RuntimeException('Manifest داخلی آرشیو اصلی با Manifest افزایشی هم‌خوانی ندارد.');
        }
        $seen = [];
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                $this->assertSafeBackupEntryPath($name);
                if (isset($seen[$name])) {
                    throw new RuntimeException('مسیر تکراری در آرشیو اصلی بکاپ افزایشی شناسایی شد.');
                }
                $seen[$name] = true;

                $operatingSystem = 0;
                $externalAttributes = 0;
                if ($zip->getExternalAttributesIndex($index, $operatingSystem, $externalAttributes)) {
                    $unixFileType = ($externalAttributes >> 16) & 0170000;
                    if ($operatingSystem === ZipArchive::OPSYS_UNIX
                        && ! in_array($unixFileType, [0, 0100000, 0040000], true)) {
                        throw new RuntimeException('نوع فایل ویژه یا پیوند نمادین در آرشیو اصلی بکاپ مجاز نیست.');
                    }
                }
            }

            if (! isset($seen['database/database.sql'])) {
                throw new RuntimeException('خروجی دیتابیس در آرشیو اصلی بکاپ افزایشی موجود نیست.');
            }
            if (! is_dir($extracted) && ! mkdir($extracted, 0700, true) && ! is_dir($extracted)) {
                throw new RuntimeException('ساخت مسیر استخراج بکاپ افزایشی ناموفق بود.');
            }
            if (! $zip->extractTo($extracted)) {
                throw new RuntimeException('استخراج آرشیو اصلی بکاپ افزایشی ناموفق بود.');
            }
        } finally {
            $zip->close();
        }

        $seenManaged = [];
        foreach ($manifest['managed_entries'] as $entryPath => $objectData) {
            if (! is_string($entryPath)) {
                throw new RuntimeException('مسیر یکی از فایل‌های مدیریت‌شده در Manifest معتبر نیست.');
            }
            $this->assertSafeBackupEntryPath($entryPath);
            if (! str_starts_with($entryPath, 'managed/') && ! str_starts_with($entryPath, 'managed-staging/')) {
                throw new RuntimeException('Manifest بکاپ شامل مسیر مدیریت‌شده خارج از فضای مجاز است.');
            }
            if (isset($seenManaged[$entryPath]) || isset($seen[$entryPath])) {
                throw new RuntimeException('مسیر تکراری در موجودی بکاپ افزایشی شناسایی شد.');
            }
            $seenManaged[$entryPath] = true;
            $object = $validateObject($objectData);

            $encryptedPath = $work.'/managed-'.$object['id'].'.enc';
            $cachedPlainPath = $work.'/managed-plain-'.$object['id'];
            $targetPath = $extracted.'/'.$entryPath;
            $directory = dirname($targetPath);
            if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
                throw new RuntimeException('ساخت پوشه بازیابی فایل مدیریت‌شده ناموفق بود.');
            }

            if (! is_file($cachedPlainPath)) {
                $this->reserveBackupUsage($target, 'class_b', 1, 0, (int) $object['encrypted_size_bytes']);
                $this->storage->downloadTo($targetDisk, $object['object_key'], $encryptedPath);
                if (@filesize($encryptedPath) !== $object['encrypted_size_bytes']) {
                    throw new RuntimeException('اندازه یکی از Blobهای مدیریت‌شده با Manifest مطابقت ندارد.');
                }
                app(StorageBackupObjectCipher::class)->decryptFile(
                    $encryptedPath,
                    $cachedPlainPath,
                    $backupKey,
                    $object['size_bytes'],
                    $object['sha256']
                );
            }
            if (! copy($cachedPlainPath, $targetPath)) {
                throw new RuntimeException('کپی فایل مدیریت‌شده از Cache بازیابی ناموفق بود.');
            }
        }

        return $manifest;
    }

    private function assertSafeBackupEntryPath(mixed $name): void
    {
        if (! is_string($name)
            || $name === ''
            || strlen($name) > 4096
            || str_starts_with($name, '/')
            || preg_match('/^[A-Za-z]:/', $name)
            || str_contains($name, '\\')
            || preg_match('#(^|/)\.\.?(/|$)#', $name)
            || str_contains($name, "\0")) {
            throw new RuntimeException('مسیر ناامن در Manifest یا آرشیو بکاپ شناسایی شد.');
        }
    }

    public function verifyArchive(string $archivePath): void
    {
        $backupKey = (string) config('storage_management.backup.encryption_key', '');
        if ($backupKey === '') {
            throw new RuntimeException('کلید رمزنگاری بکاپ برای بررسی آرشیو تنظیم نشده است.');
        }

        $this->assertArchiveReadable($archivePath, $backupKey);
    }

    public function runWeekly(string $backupType = 'weekly'): array
    {
        if (! in_array($backupType, ['weekly', 'manual'], true)) {
            throw new RuntimeException('نوع درخواست بکاپ پشتیبانی نمی‌شود.');
        }

        // Prevent concurrent snapshots from racing volume capacity accounting and uploads.
        // The worker hard timeout is four hours; the five-hour lease matches the stale-run recovery threshold.
        $lock = Cache::lock('farast:backup:execution', 18000);
        if (! $lock->get()) {
            throw new \RuntimeException('A backup operation is already running.');
        }

        try {
            return $this->runWeeklyLocked($backupType);
        } finally {
            $lock->release();
        }
    }

    private function runWeeklyLocked(string $backupType): array
    {
        // Never read every source object unless at least one backup destination is configured.
        // This preflight must happen before archive creation, because creating the archive downloads
        // all managed objects (including objects stored on metered/free-tier primary volumes).
        $targets = $this->availableBackupTargets();

        if ($targets->isEmpty()) {
            StorageBackupRun::create([
                'backup_type' => $backupType,
                'source_name' => 'application',
                'status' => 'failed',
                'error_message' => 'هیچ مقصد سالمی برای بکاپ پیکربندی نشده است؛ برای جلوگیری از مصرف ترافیک، آرشیو ساخته نشد.',
                'completed_at' => now(),
                'metadata' => ['archive_skipped' => true, 'reason' => 'no_healthy_destination'],
            ]);

            throw new RuntimeException('هیچ مقصد سالمی برای بکاپ پیکربندی نشده است؛ هیچ فایل مبدأ خوانده نشد.');
        }

        if ((bool) config('storage_management.backup.use_incremental_format', false)) {
            return $this->runIncrementalLocked($backupType, $targets);
        }

        if (! app()->environment('testing')
            && ! (bool) config('storage_management.backup.allow_legacy_full_external_backups', false)) {
            StorageBackupRun::create([
                'backup_type' => $backupType,
                'source_name' => 'application',
                'status' => 'failed',
                'error_message' => 'بکاپ کامل خارجی تا زمان فعال‌شدن فرمت افزایشی و کنترل سهمیه غیرفعال است.',
                'completed_at' => now(),
                'metadata' => ['archive_skipped' => true, 'reason' => 'incremental_format_required'],
            ]);

            throw new RuntimeException('برای جلوگیری از مصرف ناخواسته فضای رایگان، بکاپ کامل خارجی غیرفعال است؛ ابتدا فرمت افزایشی باید تأیید و فعال شود.');
        }

        $hasIranPrimarySources = StorageManagedFile::query()
            ->whereIn('status', ['active', 'delete_pending'])
            ->whereNotNull('storage_volume_id')
            ->whereHas('volume', fn ($query) => $query->where('drive_key', 'iran_primary'))
            ->exists();

        if ($hasIranPrimarySources && ! (bool) config('storage_management.backup.allow_iran_primary_full_source_reads', false)) {
            StorageBackupRun::create([
                'backup_type' => $backupType,
                'source_name' => 'application',
                'status' => 'failed',
                'error_message' => 'بکاپ کامل از iran_primary به‌صورت پیش‌فرض غیرفعال است تا ترافیک رایگان آروان مصرف نشود؛ ابتدا بکاپ افزایشی یا مجوز صریح لازم است.',
                'completed_at' => now(),
                'metadata' => ['archive_skipped' => true, 'reason' => 'iran_primary_full_read_disabled'],
            ]);

            throw new RuntimeException('بکاپ کامل از iran_primary غیرفعال است؛ هیچ فایل مبدأ خوانده نشد.');
        }

        $hasUnbudgetedRemoteSources = StorageManagedFile::query()
            ->whereIn('status', ['active', 'delete_pending'])
            ->whereNotNull('storage_volume_id')
            ->whereHas('volume', fn ($query) => $query->where('driver', 's3')->where('drive_key', '!=', 'iran_primary'))
            ->exists();

        if ($hasUnbudgetedRemoteSources
            && ! (bool) config('storage_management.backup.allow_unbudgeted_remote_full_source_reads', false)) {
            StorageBackupRun::create([
                'backup_type' => $backupType,
                'source_name' => 'application',
                'status' => 'failed',
                'error_message' => 'بکاپ کامل از مبدأهای S3 تأییدنشده به‌صورت پیش‌فرض غیرفعال است تا هزینه ترافیک خارجی ایجاد نشود.',
                'completed_at' => now(),
                'metadata' => ['archive_skipped' => true, 'reason' => 'unbudgeted_remote_full_read_disabled'],
            ]);

            throw new RuntimeException('بکاپ کامل از مبدأ S3 تأییدنشده غیرفعال است؛ هیچ فایل مبدأ خوانده نشد.');
        }

        $backupKey = (string) config('storage_management.backup.encryption_key', '');
        if ($backupKey === '') throw new RuntimeException('برای بکاپ رمزنگاری‌شده، FARAST_BACKUP_ENCRYPTION_KEY باید تنظیم شود.');
        if (! class_exists(ZipArchive::class)) throw new RuntimeException('افزونه ZipArchive برای ساخت بکاپ لازم است.');

        $work = storage_path('app/backup-work/'.bin2hex(random_bytes(12)));
        if (! mkdir($work, 0700, true) && ! is_dir($work)) throw new RuntimeException('ساخت فضای موقت بکاپ ناموفق بود.');
        $archivePath = $work.'/farast-'.$backupType.'.zip';
        $results = [];
        $snapshotLock = StorageBackupRun::create([
            'backup_type' => $backupType,
            'source_name' => 'snapshot_lock',
            'status' => 'running',
            'started_at' => now(),
            'metadata' => ['lock_only' => true],
        ]);

        try {
            $this->createArchive($archivePath, $work, $backupKey);
            $snapshotLock->update(['status' => 'completed', 'completed_at' => now()]);
            $archiveSize = (int) filesize($archivePath);
            $targets = $targets->filter(function (StorageVolume $target) use ($archiveSize): bool {
                return ($target->capacity_bytes === null || ((int) $target->capacity_bytes - (int) $target->used_bytes) >= $archiveSize)
                    && ($target->max_file_bytes === null || (int) $target->max_file_bytes >= $archiveSize)
                    && ($target->file_limit === null || (int) $target->object_count < (int) $target->file_limit);
            })->values();

            if ($targets->isEmpty()) {
                StorageBackupRun::create([
                    'backup_type' => $backupType, 'source_name' => 'application',
                    'status' => 'failed',
                    'error_message' => 'فضای خالی یا محدودیت مقصد برای آرشیو کافی نیست؛ آرشیو ساخته شد اما به مقصدی ارسال نشد.',
                    'completed_at' => now(),
                    'metadata' => ['reason' => 'insufficient_destination_capacity'],
                ]);
                throw new RuntimeException('فضای خالی یا محدودیت هیچ مقصد بکاپی برای آرشیو کافی نیست.');
            }

            $checksum = hash_file('sha256', $archivePath);
            foreach ($targets as $target) {
                $run = StorageBackupRun::create([
                    'storage_volume_id' => $target->id,
                    'backup_type' => $backupType,
                    'source_name' => 'application',
                    'status' => 'running',
                    'started_at' => now(),
                    'size_bytes' => (int) filesize($archivePath),
                    'checksum' => $checksum,
                ]);
                $objectKey = $backupType.'/'.now()->format('Y/m/d').'/farast-'.now()->format('Ymd-His').'-'.$run->id.'.zip';
                try {
                    $this->storage->uploadBackup($target, $objectKey, $archivePath);
                    $targetDisk = $this->storage->volumeDisk($target);
                    if (! $this->storage->exists($targetDisk, $objectKey)) {
                        throw new RuntimeException('تأیید وجود فایل بکاپ در مقصد ناموفق بود.');
                    }
                    $verificationPath = $work.'/verify-'.$run->id;
                    $this->reserveBackupUsage($target, 'class_b', 1, 0, (int) filesize($archivePath));
                    $this->storage->downloadTo($targetDisk, $objectKey, $verificationPath);
                    $remoteChecksum = hash_file('sha256', $verificationPath);
                    if (! is_string($remoteChecksum) || ! hash_equals($checksum, $remoteChecksum)) {
                        throw new RuntimeException('Checksum نسخه پشتیبان پس از انتقال با فایل اصلی مطابقت ندارد.');
                    }
                    $this->assertArchiveReadable($verificationPath, $backupKey);
                    @unlink($verificationPath);
                    $run->update([
                        'status' => 'completed', 'object_key' => $objectKey,
                        'completed_at' => now(),
                        'metadata' => ['sha256' => $checksum, 'encrypted' => true, 'encryption' => 'Zip AES-256'],
                    ]);
                    $target->increment('used_bytes', (int) filesize($archivePath));
                    $target->increment('object_count');
                    $this->pruneOldBackups($target, $run);
                    $results[] = ['volume_id' => $target->id, 'status' => 'completed', 'object_key' => $objectKey];
                } catch (\Throwable $exception) {
                    try {
                        $this->reserveBackupUsage($target, 'class_a');
                        $this->storage->delete($this->storage->volumeDisk($target), $objectKey);
                    } catch (\Throwable $cleanupException) {
                        report($cleanupException);
                    }
                    $run->update(['status' => 'failed', 'object_key' => $objectKey, 'completed_at' => now(), 'error_message' => mb_substr($exception->getMessage(), 0, 1000)]);
                    $target->update(['status' => 'error', 'last_checked_at' => now()]);
                    $results[] = ['volume_id' => $target->id, 'status' => 'failed'];
                }
            }
            return $results;
        } catch (\Throwable $exception) {
            $snapshotLock->update(['status' => 'failed', 'completed_at' => now(), 'error_message' => mb_substr($exception->getMessage(), 0, 1000)]);
            throw $exception;
        } finally {
            $this->removeDirectory($work);
        }
    }

    private function runIncrementalLocked(string $backupType, $targets): array
    {
        $backupKey = (string) config('storage_management.backup.encryption_key', '');
        if (strlen($backupKey) < 32) {
            throw new RuntimeException('کلید رمزنگاری بکاپ باید حداقل ۳۲ بایت باشد.');
        }
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new RuntimeException('افزونه Sodium برای بکاپ افزایشی امن در دسترس نیست.');
        }
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('افزونه ZipArchive برای ساخت هسته بکاپ افزایشی لازم است.');
        }

        $target = $targets->first();
        if (! $target) {
            throw new RuntimeException('مقصد خارجی سالم برای بکاپ افزایشی وجود ندارد.');
        }

        // Validate source metadata before creating or uploading the core snapshot.
        // Invalid legacy rows must not consume external storage or source traffic.
        $this->preflightIncrementalManagedFiles();

        $work = storage_path('app/backup-work/'.bin2hex(random_bytes(12)));
        if (! mkdir($work, 0700, true) && ! is_dir($work)) {
            throw new RuntimeException('ساخت فضای موقت بکاپ افزایشی ناموفق بود.');
        }

        $startedAt = now();
        $snapshotLock = StorageBackupRun::create([
            'backup_type' => $backupType,
            'source_name' => 'snapshot_lock',
            'status' => 'running',
            'started_at' => $startedAt,
            'metadata' => ['lock_only' => true, 'format_version' => 3],
        ]);

        $uploadedManifestKey = null;
        try {
            $this->pruneOrphanBackupObjects($target);
            $this->pruneOrphanBackupManifests($target);
            $corePath = $work.'/farast-core.zip';
            $this->createArchive($corePath, $work, $backupKey, false);
            $coreObjectIds = [];
            $coreReference = $this->storeCoreBackupObjects($target, $corePath, $backupKey, $work, $coreObjectIds);
            $objectIds = $coreObjectIds;

            $entries = [];
            $sourceReadBytes = 0;
            $perRunSourceReadLimit = max(1, (int) config('storage_management.backup.max_iran_source_read_bytes_per_run', 1073741824));

            StorageManagedFile::query()
                ->whereIn('status', ['pending_transfer', 'transfer_error', 'delete_pending'])
                ->whereNull('storage_volume_id')
                ->orderBy('id')
                ->chunkById(100, function ($files) use ($target, $backupKey, $work, &$entries, &$objectIds, &$sourceReadBytes, $perRunSourceReadLimit): void {
                    foreach ($files as $file) {
                        $disk = (string) data_get($file->metadata, 'staging_disk', 'private');
                        $temporary = $work.'/staged-'.$file->id;
                        $this->storage->downloadTo($disk, $file->file_key, $temporary);
                        $object = $this->storeBackupObject($target, $temporary, $backupKey, $work, [
                            'source_kind' => 'local_staging',
                        ]);
                        $entry = 'managed-staging/'.$file->id.'/'.basename($file->file_key);
                        $entryReference = $this->backupObjectManifestEntry($object);
                        $entryReference['source_kind'] = 'local_staging';
                        $entryReference['source_file_id'] = (int) $file->id;
                        $entries[$entry] = $entryReference;
                        $objectIds[] = (int) $object->id;
                        @unlink($temporary);
                    }
                });

            StorageManagedFile::query()
                ->whereIn('status', ['active', 'delete_pending'])
                ->whereNotNull('storage_volume_id')
                ->with('volume')
                ->orderBy('id')
                ->chunkById(100, function ($files) use ($target, $backupKey, $work, &$entries, &$objectIds, &$sourceReadBytes, $perRunSourceReadLimit): void {
                    foreach ($files as $file) {
                        if (! $file->volume) {
                            throw new RuntimeException('فایل مدیریت‌شده به فضای ذخیره‌سازی معتبر متصل نیست: '.$file->id);
                        }

                        $checksum = strtolower((string) $file->checksum);
                        if (! preg_match('/^[a-f0-9]{64}$/', $checksum)) {
                            throw new RuntimeException('فایل مدیریت‌شده فاقد SHA-256 معتبر است؛ بکاپ بدون خواندن کامل مبدأ متوقف شد: '.$file->id);
                        }

                        $object = $this->findReusableBackupObject($target, $checksum, $backupKey);
                        if ($object && (int) $object->size_bytes !== (int) $file->size_bytes) {
                            throw new RuntimeException('اندازه Blob بازیافت‌شده با فراداده فایل مبدأ مطابقت ندارد؛ بکاپ بدون خواندن دوباره مبدأ متوقف شد: '.$file->id);
                        }
                        if (! $object) {
                            if ($file->volume->drive_key !== 'iran_primary') {
                                throw new RuntimeException('خواندن خودکار از فضای دوردست تأییدنشده غیرفعال است؛ برای جلوگیری از هزینه، فقط مبدأ ایران با سقف مصرف مشخص خوانده می‌شود.');
                            }
                            $size = max(0, (int) $file->size_bytes);
                            if ($file->volume->drive_key === 'iran_primary'
                                && $sourceReadBytes + $size > $perRunSourceReadLimit) {
                                throw new RuntimeException('سقف امن خواندن مبدأ ایران برای این نوبت یا ماه تکمیل شده است؛ ادامه بکاپ به اجرای بعدی موکول شد.');
                            }

                            $sourceDisk = 'storage_volume:'.$file->storage_volume_id;
                            // Charge only the HEAD request first. Do not reserve or read
                            // source bytes until the target can hold the encrypted object.
                            $this->reserveBackupUsage($target, 'source_read', 1, 0);
                            $remoteSize = $this->storage->size($sourceDisk, $file->file_key);
                            if ($remoteSize !== $size) {
                                throw new RuntimeException('اندازه واقعی فایل در مبدأ ایران با رکورد پایگاه داده مطابقت ندارد؛ پیش از دانلود متوقف شد: '.$file->id);
                            }

                            $encryptedUpperBound = app(StorageBackupObjectCipher::class)->encryptedSizeUpperBound($remoteSize);
                            $this->assertBackupTargetCapacity($target, $encryptedUpperBound);

                            // The capacity preflight has passed. Reserve the source GET
                            // and its exact byte budget before downloading any payload.
                            $this->reserveBackupUsage($target, 'source_read', 1, $remoteSize);
                            if ($file->volume->drive_key === 'iran_primary') {
                                $sourceReadBytes += $remoteSize;
                            }

                            $temporary = $work.'/managed-source-'.$file->id;
                            $this->storage->downloadTo($sourceDisk, $file->file_key, $temporary);
                            $actualSize = @filesize($temporary);
                            $actualChecksum = @hash_file('sha256', $temporary);
                            if (! is_int($actualSize) || $actualSize !== $size
                                || ! is_string($actualChecksum) || ! hash_equals($checksum, $actualChecksum)) {
                                @unlink($temporary);
                                throw new RuntimeException('اندازه یا SHA-256 فایل مبدأ با رکورد پایگاه داده مطابقت ندارد: '.$file->id);
                            }

                            $object = $this->storeBackupObject($target, $temporary, $backupKey, $work, [
                                'source_kind' => 'managed_remote',
                                'source_drive_key' => (string) $file->volume->drive_key,
                                'source_volume_id' => (int) $file->storage_volume_id,
                                'source_read_bytes' => $file->volume->drive_key === 'iran_primary' ? $size : 0,
                            ], false);
                            @unlink($temporary);
                        }

                        $safeKey = str_replace(['..', '\\'], '_', $file->file_key);
                        $entry = 'managed/'.$file->storage_volume_id.'/'.$safeKey;
                        $entryReference = $this->backupObjectManifestEntry($object);
                        $entryReference['source_kind'] = 'managed_remote';
                        $entryReference['source_file_id'] = (int) $file->id;
                        $entryReference['source_drive_key'] = (string) $file->volume->drive_key;
                        $entryReference['source_volume_id'] = (int) $file->storage_volume_id;
                        $entries[$entry] = $entryReference;
                        $objectIds[] = (int) $object->id;
                    }
                });

            $objectIds = array_values(array_unique($objectIds));
            ksort($entries, SORT_STRING);
            $manifest = [
                'format_version' => 3,
                'created_at' => now()->toIso8601String(),
                'application' => config('app.name'),
                'database_driver' => config('database.connections.'.config('database.default').'.driver', config('database.default')),
                'storage_policy' => 'farast-storage-core-v1',
                'core' => $coreReference,
                'managed_entries' => $entries,
                'entry_count' => count($entries) + (isset($coreReference['chunks']) ? count($coreReference['chunks']) : 1),
                'source_read_bytes' => $sourceReadBytes,
            ];
            $inventory = [
                'core' => $manifest['core'],
                'managed_entries' => $entries,
                'database_driver' => $manifest['database_driver'],
            ];
            $manifest['inventory_hmac'] = hash_hmac(
                'sha256',
                json_encode($inventory, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $this->manifestHmacKey($backupKey)
            );

            $manifestPlainPath = $work.'/manifest.json';
            $manifestEncryptedPath = $work.'/manifest.enc';
            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($manifestPlainPath, $manifestJson, LOCK_EX) !== strlen($manifestJson)) {
                throw new RuntimeException('نوشتن Manifest بکاپ افزایشی ناموفق بود.');
            }
            $manifestMeta = app(StorageBackupObjectCipher::class)->encryptFile($manifestPlainPath, $manifestEncryptedPath, $backupKey);
            $manifestChecksum = hash_file('sha256', $manifestEncryptedPath);
            if (! is_string($manifestChecksum)) {
                throw new RuntimeException('محاسبه Checksum Manifest بکاپ ناموفق بود.');
            }

            $uploadedManifestKey = 'manifests/'.$backupType.'/'.now()->format('Y/m/d').'/'.Str::uuid().'.enc';
            $manifestRun = DB::transaction(function () use ($target, $backupType, $startedAt, $uploadedManifestKey, $manifestMeta, $manifestChecksum, $manifest, $objectIds): StorageBackupRun {
                $lockedTarget = StorageVolume::query()->lockForUpdate()->findOrFail($target->id);
                $this->assertBackupTargetCapacity($lockedTarget, (int) $manifestMeta['encrypted_size_bytes']);
                $run = StorageBackupRun::create([
                    'storage_volume_id' => $lockedTarget->id,
                    'backup_type' => $backupType,
                    'source_name' => 'application',
                    'status' => 'uploading',
                    'object_key' => $uploadedManifestKey,
                    'size_bytes' => $manifestMeta['encrypted_size_bytes'],
                    'checksum' => $manifestChecksum,
                    'started_at' => $startedAt,
                    'metadata' => [
                        'format_version' => 3,
                        'manifest_plaintext_size' => $manifestMeta['size_bytes'],
                        'manifest_plaintext_sha256' => $manifestMeta['sha256'],
                        'encrypted' => true,
                        'encryption' => 'Sodium secretstream XChaCha20-Poly1305',
                        'object_count' => count($objectIds),
                        'source_read_bytes' => $manifest['source_read_bytes'],
                        'upload_state' => 'reserved',
                    ],
                ]);
                $lockedTarget->update([
                    'used_bytes' => (int) $lockedTarget->used_bytes + (int) $manifestMeta['encrypted_size_bytes'],
                    'object_count' => (int) $lockedTarget->object_count + 1,
                ]);

                return $run;
            });

            $manifestUploadAttempted = false;
            $this->reserveBackupUsage($target, 'class_a');
            $manifestUploadAttempted = true;
            $this->storage->uploadBackup($target, $uploadedManifestKey, $manifestEncryptedPath);

            $this->reserveBackupUsage($target, 'class_b');
            if ($this->storage->size($this->storage->volumeDisk($target), $uploadedManifestKey) !== $manifestMeta['encrypted_size_bytes']) {
                throw new RuntimeException('اندازه Manifest پس از انتقال با فایل محلی مطابقت ندارد.');
            }
            $remoteManifestPath = $work.'/manifest-remote.enc';
            $remoteManifestPlainPath = $work.'/manifest-remote.json';
            $this->reserveBackupUsage($target, 'class_b', 1, 0, (int) $manifestMeta['encrypted_size_bytes']);
            $this->storage->downloadTo($this->storage->volumeDisk($target), $uploadedManifestKey, $remoteManifestPath);
            if (! is_string(hash_file('sha256', $remoteManifestPath))
                || ! hash_equals($manifestChecksum, (string) hash_file('sha256', $remoteManifestPath))) {
                throw new RuntimeException('Checksum Manifest پس از دریافت مجدد از مقصد بکاپ مطابقت ندارد.');
            }
            app(StorageBackupObjectCipher::class)->decryptFile(
                $remoteManifestPath,
                $remoteManifestPlainPath,
                $backupKey,
                $manifestMeta['size_bytes'],
                $manifestMeta['sha256']
            );

            $run = DB::transaction(function () use ($manifestRun, $objectIds): StorageBackupRun {
                $lockedRun = StorageBackupRun::query()->lockForUpdate()->findOrFail($manifestRun->id);
                if ($lockedRun->status !== 'uploading') {
                    throw new RuntimeException('وضعیت رزرو Manifest هنگام تأیید آپلود تغییر کرده است.');
                }
                $metadata = (array) $lockedRun->metadata;
                $metadata['upload_state'] = 'verified';
                $lockedRun->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'metadata' => $metadata,
                ]);
                $lockedRun->backupObjects()->sync($objectIds);

                return $lockedRun->fresh();
            });

            $snapshotLock->update(['status' => 'completed', 'completed_at' => now()]);
            $this->pruneOldBackups($target, $run);

            return [[
                'volume_id' => $target->id,
                'status' => 'completed',
                'object_key' => $uploadedManifestKey,
                'format_version' => 3,
                'object_count' => count($objectIds),
                'source_read_bytes' => $sourceReadBytes,
            ]];
        } catch (\Throwable $exception) {
            $manifestDeleted = ! ($manifestUploadAttempted ?? false);
            if (is_string($uploadedManifestKey) && ($manifestUploadAttempted ?? false)) {
                try {
                    $this->reserveBackupUsage($target, 'class_a');
                    $this->storage->delete($this->storage->volumeDisk($target), $uploadedManifestKey);
                    $manifestDeleted = true;
                } catch (\Throwable $cleanupException) {
                    report($cleanupException);
                }
            }
            if (isset($manifestRun) && $manifestRun instanceof StorageBackupRun) {
                try {
                    DB::transaction(function () use ($target, $manifestRun, $manifestDeleted, $exception): void {
                        $lockedRun = StorageBackupRun::query()->lockForUpdate()->find($manifestRun->id);
                        if (! $lockedRun) {
                            return;
                        }
                        if ($manifestDeleted) {
                            $lockedTarget = StorageVolume::query()->lockForUpdate()->find($target->id);
                            if ($lockedTarget) {
                                $lockedTarget->update([
                                    'used_bytes' => max(0, (int) $lockedTarget->used_bytes - (int) $lockedRun->size_bytes),
                                    'object_count' => max(0, (int) $lockedTarget->object_count - 1),
                                ]);
                            }
                            $lockedRun->delete();

                            return;
                        }
                        $metadata = (array) $lockedRun->metadata;
                        $metadata['cleanup_pending'] = true;
                        $metadata['cleanup_failure_at'] = now()->toIso8601String();
                        $lockedRun->update([
                            'status' => 'failed',
                            'completed_at' => now(),
                            'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                            'metadata' => $metadata,
                        ]);
                    });
                } catch (\Throwable $recordException) {
                    report($recordException);
                }
            }
            if (isset($coreObjectIds) && is_array($coreObjectIds)) {
                foreach (array_unique($coreObjectIds) as $coreObjectId) {
                    $coreObject = StorageBackupObject::query()->find((int) $coreObjectId);
                    if ($coreObject) {
                        $this->cleanupUnreferencedBackupObject($target, $coreObject);
                    }
                }
            }
            $snapshotLock->update([
                'status' => 'failed',
                'completed_at' => now(),
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
            ]);
            throw $exception;
        } finally {
            $this->removeDirectory($work);
        }
    }

    private const CORE_CHUNK_BYTES = 8388608;

    /**
     * Store the local database/files snapshot as reusable encrypted chunks when it
     * is larger than one chunk. Small snapshots keep the original single-blob
     * representation for compact manifests and backwards-compatible restore.
     *
     * @param array<int> $objectIds Receives each stored chunk ID immediately, including partial runs.
     */
    private function storeCoreBackupObjects(
        StorageVolume $target,
        string $corePath,
        string $backupKey,
        string $work,
        array &$objectIds
    ): array {
        $size = @filesize($corePath);
        $checksum = @hash_file('sha256', $corePath);
        if (! is_int($size) || $size < 1 || ! is_string($checksum)) {
            throw new RuntimeException('اندازه یا SHA-256 آرشیو هسته بکاپ قابل محاسبه نیست.');
        }

        if ($size <= self::CORE_CHUNK_BYTES) {
            $object = $this->storeBackupObject($target, $corePath, $backupKey, $work, [
                'source_kind' => 'local_snapshot_core',
            ]);

            $objectIds[] = (int) $object->id;

            return $this->backupObjectManifestEntry($object);
        }

        $input = @fopen($corePath, 'rb');
        if (! is_resource($input)) {
            throw new RuntimeException('خواندن جریانی آرشیو هسته بکاپ ناموفق بود.');
        }

        $chunks = [];
        $totalBytes = 0;
        $wholeHash = hash_init('sha256');
        $index = 0;
        try {
            while (! feof($input)) {
                $buffer = '';
                while (strlen($buffer) < self::CORE_CHUNK_BYTES && ! feof($input)) {
                    $piece = fread($input, self::CORE_CHUNK_BYTES - strlen($buffer));
                    if (! is_string($piece)) {
                        throw new RuntimeException('خواندن یکی از قطعه‌های آرشیو هسته بکاپ ناموفق بود.');
                    }
                    if ($piece === '') {
                        if (feof($input)) {
                            break;
                        }
                        throw new RuntimeException('جریان آرشیو هسته بکاپ پیش از پایان متوقف شد.');
                    }
                    $buffer .= $piece;
                }

                if ($buffer === '') {
                    break;
                }

                $chunkPath = $work.'/core-chunk-'.$index.'.bin';
                if (file_put_contents($chunkPath, $buffer, LOCK_EX) !== strlen($buffer)) {
                    throw new RuntimeException('نوشتن قطعه موقت آرشیو هسته بکاپ ناموفق بود.');
                }
                hash_update($wholeHash, $buffer);
                $totalBytes += strlen($buffer);

                $object = $this->storeBackupObject($target, $chunkPath, $backupKey, $work, [
                    'source_kind' => 'local_snapshot_core_chunk',
                    'chunk_index' => $index,
                ]);
                $chunks[] = $this->backupObjectManifestEntry($object);
                $objectIds[] = (int) $object->id;
                @unlink($chunkPath);
                sodium_memzero($buffer);
                $index++;
            }
        } finally {
            fclose($input);
        }

        $actualChecksum = hash_final($wholeHash);
        if ($totalBytes !== $size || ! hash_equals($checksum, $actualChecksum) || $chunks === []) {
            throw new RuntimeException('مجموع قطعه‌های آرشیو هسته بکاپ با فایل اصلی مطابقت ندارد.');
        }

        return [
            'format' => 'chunked-v1',
            'size_bytes' => $size,
            'sha256' => $checksum,
            'chunk_size_bytes' => self::CORE_CHUNK_BYTES,
            'chunks' => $chunks,
        ];
    }

    private function findReusableBackupObject(StorageVolume $target, string $checksum, string $backupKey): ?StorageBackupObject
    {
        $object = StorageBackupObject::query()
            ->where('storage_volume_id', $target->id)
            ->where('sha256', $checksum)
            ->where('key_fingerprint', $this->backupKeyFingerprint($backupKey))
            ->first();

        if (! $object) {
            return null;
        }

        if (in_array($object->status, ['cleanup_pending', 'deletion_pending'], true)) {
            throw new RuntimeException('پاک‌سازی Blob قبلی هنوز تعیین تکلیف نشده است؛ برای جلوگیری از مصرف بیش از سقف، بکاپ متوقف شد.');
        }
        if ($object->status === 'missing'
            && (data_get($object->metadata, 'stale_upload_recovery_at') || data_get($object->metadata, 'remote_object_size_mismatch_at') || data_get($object->metadata, 'rehydration_failed_at'))) {
            return null;
        }

        if ($object->status === 'uploading') {
            $started = data_get($object->metadata, 'upload_started_at');
            $startedAt = is_string($started) ? \Illuminate\Support\Carbon::parse($started) : $object->created_at;
            if ($startedAt && $startedAt->greaterThan(now()->subHours(24))) {
                throw new RuntimeException('آپلود قبلی همین Blob هنوز تازه و نامشخص است؛ تا پایان مهلت بازیابی، آپلود تکراری انجام نمی‌شود.');
            }
            $metadata = (array) $object->metadata;
            $metadata['stale_upload_recovery_at'] = now()->toIso8601String();
            $object->update(['status' => 'missing', 'metadata' => $metadata]);

            return null;
        } elseif (! in_array($object->status, ['verified', 'missing'], true)) {
            throw new RuntimeException('وضعیت Blob ثبت‌شده برای این محتوا قابل اعتماد نیست؛ بکاپ متوقف شد.');
        }

        // Reconcile retained objects monthly. Missing rows are checked
        // immediately and may be safely rehydrated from their source,
        // subject to the explicit Iran read budgets in the caller.
        if ($object->status === 'verified' && $object->verified_at && $object->verified_at->greaterThan(now()->subDays(30))) {
            return $object;
        }

        $this->reserveBackupUsage($target, 'class_b');
        $targetDisk = $this->storage->volumeDisk($target);
        if (! $this->storage->exists($targetDisk, $object->object_key)) {
            $metadata = (array) $object->metadata;
            $metadata['remote_object_missing_at'] = now()->toIso8601String();
            $object->update(['status' => 'missing', 'metadata' => $metadata]);

            return null;
        }
        $this->reserveBackupUsage($target, 'class_b');
        if ($this->storage->size($targetDisk, $object->object_key) !== (int) $object->encrypted_size_bytes) {
            $metadata = (array) $object->metadata;
            $metadata['remote_object_size_mismatch_at'] = now()->toIso8601String();
            $object->update(['status' => 'missing', 'metadata' => $metadata]);

            return null;
        }

        $metadata = (array) $object->metadata;
        $metadata['last_remote_verification_at'] = now()->toIso8601String();
        $object->update([
            'status' => 'verified',
            'verified_at' => now(),
            'metadata' => $metadata,
        ]);

        return $object->fresh();
    }

    private function preflightIncrementalManagedFiles(): void
    {
        StorageManagedFile::query()
            ->whereIn('status', ['active', 'delete_pending'])
            ->whereNotNull('storage_volume_id')
            ->with('volume')
            ->orderBy('id')
            ->chunkById(500, function ($files): void {
                foreach ($files as $file) {
                    if (! $file->volume) {
                        throw new RuntimeException('فایل مدیریت‌شده به فضای ذخیره‌سازی معتبر متصل نیست: '.$file->id);
                    }

                    $checksum = strtolower((string) $file->checksum);
                    if (! preg_match('/^[a-f0-9]{64}$/', $checksum)) {
                        throw new RuntimeException('فایل مدیریت‌شده فاقد SHA-256 معتبر است؛ بکاپ بدون خواندن کامل مبدأ متوقف شد: '.$file->id);
                    }

                    if ((int) $file->size_bytes < 0 || trim((string) $file->file_key) === '') {
                        throw new RuntimeException('فراداده اندازه یا مسیر فایل مدیریت‌شده معتبر نیست؛ بکاپ پیش از آپلود متوقف شد: '.$file->id);
                    }
                }
            });
    }

    private function storeBackupObject(
        StorageVolume $target,
        string $sourcePath,
        string $backupKey,
        string $work,
        array $metadata,
        bool $allowReuse = true
    ): StorageBackupObject {
        $checksum = @hash_file('sha256', $sourcePath);
        $size = @filesize($sourcePath);
        if (! is_string($checksum) || ! is_int($size) || $size < 0) {
            throw new RuntimeException('محاسبه هویت فایل برای بکاپ افزایشی ناموفق بود.');
        }

        $existing = $allowReuse ? $this->findReusableBackupObject($target, $checksum, $backupKey) : null;
        if ($existing) {
            if ((int) $existing->size_bytes !== $size) {
                throw new RuntimeException('یک SHA-256 با اندازه متفاوت در مخزن بکاپ ثبت شده است.');
            }

            return $existing;
        }

        $encryptedPath = $work.'/blob-'.Str::uuid().'.enc';
        $remoteEncryptedPath = $work.'/blob-remote-'.Str::uuid().'.enc';
        $remotePlainPath = $work.'/blob-remote-'.Str::uuid().'.plain';
        $encryptedMeta = app(StorageBackupObjectCipher::class)->encryptFile($sourcePath, $encryptedPath, $backupKey);
        $opaqueId = hash_hmac('sha256', $checksum, $backupKey);
        $objectKey = 'objects/'.substr($opaqueId, 0, 2).'/'.$opaqueId.'.enc';

        // Reserve capacity and persist an uploading row BEFORE the remote PUT.
        // If the network result is ambiguous, the row and capacity reservation
        // remain visible and block a retry from silently exceeding the free tier.
        $hadExistingObject = false;
        $object = DB::transaction(function () use ($target, $checksum, $size, $objectKey, $encryptedMeta, $metadata, $backupKey, &$hadExistingObject): StorageBackupObject {
            $lockedTarget = StorageVolume::query()->lockForUpdate()->findOrFail($target->id);
            $this->assertBackupTargetCapacity($lockedTarget, (int) $encryptedMeta['encrypted_size_bytes']);
            $existing = StorageBackupObject::query()
                ->lockForUpdate()
                ->where('storage_volume_id', $lockedTarget->id)
                ->where('sha256', $checksum)
                ->where('key_fingerprint', $this->backupKeyFingerprint($backupKey))
                ->first();

            if ($existing) {
                $hadExistingObject = true;
                if (! in_array($existing->status, ['missing', 'uploading'], true)) {
                    throw new RuntimeException('برای این محتوا یک Blob قبلی با وضعیت نیازمند بررسی وجود دارد؛ بکاپ تا تعیین تکلیف آن متوقف شد.');
                }
                if ((int) $existing->size_bytes !== $size) {
                    throw new RuntimeException('اندازه محتوای بازیابی‌شده با Blob ثبت‌شده مطابقت ندارد.');
                }
                $deltaBytes = (int) $encryptedMeta['encrypted_size_bytes'] - (int) $existing->encrypted_size_bytes;
                if ($deltaBytes > 0) {
                    $this->assertBackupTargetCapacity($lockedTarget, $deltaBytes);
                }
                $lockedTarget->update([
                    'used_bytes' => max(0, (int) $lockedTarget->used_bytes + $deltaBytes),
                ]);
                $existing->update([
                    'object_key' => $objectKey,
                    'encrypted_size_bytes' => $encryptedMeta['encrypted_size_bytes'],
                    'status' => 'uploading',
                    'verified_at' => null,
                    'metadata' => array_merge((array) $existing->metadata, $metadata, [
                        'cipher' => 'sodium-secretstream-xchacha20poly1305-v1',
                        'upload_started_at' => now()->toIso8601String(),
                        'rehydrated_at' => now()->toIso8601String(),
                    ]),
                ]);

                return $existing->fresh();
            }

            $object = StorageBackupObject::create([
                'storage_volume_id' => $lockedTarget->id,
                'sha256' => $checksum,
                'key_fingerprint' => $this->backupKeyFingerprint($backupKey),
                'size_bytes' => $size,
                'object_key' => $objectKey,
                'encrypted_size_bytes' => $encryptedMeta['encrypted_size_bytes'],
                'status' => 'uploading',
                'verified_at' => null,
                'metadata' => array_merge($metadata, [
                    'cipher' => 'sodium-secretstream-xchacha20poly1305-v1',
                    'upload_started_at' => now()->toIso8601String(),
                ]),
            ]);
            $lockedTarget->update([
                'used_bytes' => (int) $lockedTarget->used_bytes + (int) $encryptedMeta['encrypted_size_bytes'],
                'object_count' => (int) $lockedTarget->object_count + 1,
            ]);

            return $object;
        });

        $uploadAttempted = false;
        try {
            $this->reserveBackupUsage($target, 'class_a');
            $uploadAttempted = true;
            $this->storage->uploadBackup($target, $objectKey, $encryptedPath);

            $this->reserveBackupUsage($target, 'class_b');
            $remoteSize = $this->storage->size($this->storage->volumeDisk($target), $objectKey);
            if ($remoteSize !== $encryptedMeta['encrypted_size_bytes']) {
                throw new RuntimeException('اندازه Blob بکاپ پس از انتقال با نسخه محلی مطابقت ندارد.');
            }

            $this->reserveBackupUsage($target, 'class_b', 1, 0, (int) $encryptedMeta['encrypted_size_bytes']);
            $this->storage->downloadTo($this->storage->volumeDisk($target), $objectKey, $remoteEncryptedPath);
            $localCipherSha = hash_file('sha256', $encryptedPath);
            $remoteCipherSha = hash_file('sha256', $remoteEncryptedPath);
            if (! is_string($localCipherSha) || ! is_string($remoteCipherSha) || ! hash_equals($localCipherSha, $remoteCipherSha)) {
                throw new RuntimeException('Checksum Blob پس از دریافت مجدد از مقصد بکاپ مطابقت ندارد.');
            }
            app(StorageBackupObjectCipher::class)->decryptFile(
                $remoteEncryptedPath,
                $remotePlainPath,
                $backupKey,
                $encryptedMeta['size_bytes'],
                $checksum
            );

            return DB::transaction(function () use ($object): StorageBackupObject {
                $lockedObject = StorageBackupObject::query()->lockForUpdate()->findOrFail($object->id);
                if ($lockedObject->status !== 'uploading') {
                    throw new RuntimeException('وضعیت رزرو Blob در زمان تأیید آپلود تغییر کرده است.');
                }
                $metadata = (array) $lockedObject->metadata;
                $metadata['upload_verified_at'] = now()->toIso8601String();
                $lockedObject->update([
                    'status' => 'verified',
                    'verified_at' => now(),
                    'metadata' => $metadata,
                ]);

                return $lockedObject->fresh();
            });
        } catch (\Throwable $uploadException) {
            $preserveExisting = $hadExistingObject && $object->runs()->exists();
            $remoteDeleted = ! $uploadAttempted && ! $hadExistingObject;
            if (! $preserveExisting && ($uploadAttempted || $hadExistingObject)) {
                try {
                    // Count a possible cleanup request before issuing it. If the
                    // free-tier budget is exhausted, keep the reservation and fail closed.
                    $this->reserveBackupUsage($target, 'class_a');
                    $this->storage->delete($this->storage->volumeDisk($target), $objectKey);
                    $remoteDeleted = true;
                } catch (\Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            try {
                DB::transaction(function () use ($target, $object, $remoteDeleted, $preserveExisting, $uploadException): void {
                    $lockedObject = StorageBackupObject::query()->lockForUpdate()->find($object->id);
                    if (! $lockedObject) {
                        return;
                    }

                    if ($preserveExisting) {
                        $metadata = (array) $lockedObject->metadata;
                        $metadata['rehydration_failed_at'] = now()->toIso8601String();
                        $metadata['last_upload_error'] = mb_substr($uploadException->getMessage(), 0, 500);
                        $lockedObject->update([
                            'status' => 'missing',
                            'verified_at' => null,
                            'metadata' => $metadata,
                        ]);

                        return;
                    }

                    if ($remoteDeleted) {
                        $lockedTarget = StorageVolume::query()->lockForUpdate()->find($target->id);
                        if ($lockedTarget) {
                            $lockedTarget->update([
                                'used_bytes' => max(0, (int) $lockedTarget->used_bytes - (int) $lockedObject->encrypted_size_bytes),
                                'object_count' => max(0, (int) $lockedTarget->object_count - 1),
                            ]);
                        }
                        $lockedObject->delete();

                        return;
                    }

                    $metadata = (array) $lockedObject->metadata;
                    $metadata['cleanup_pending'] = true;
                    $metadata['cleanup_failure_at'] = now()->toIso8601String();
                    $metadata['last_upload_error'] = mb_substr($uploadException->getMessage(), 0, 500);
                    $lockedObject->update([
                        'status' => 'cleanup_pending',
                        'metadata' => $metadata,
                    ]);
                });
            } catch (\Throwable $recordException) {
                report($recordException);
            }

            throw $uploadException;
        } finally {
            @unlink($encryptedPath);
            @unlink($remoteEncryptedPath);
            @unlink($remotePlainPath);
        }
    }

    private function assertBackupTargetCapacity(StorageVolume $target, int $additionalBytes): void
    {
        $configuredLimit = max(1, (int) config('storage_management.backup.max_target_storage_bytes', 4294967296));
        $providerLimit = $target->capacity_bytes !== null ? (int) $target->capacity_bytes : $configuredLimit;
        $hardLimit = min($configuredLimit, $providerLimit);
        $freshTarget = $target->fresh();
        $current = (int) $freshTarget->used_bytes;
        $maxObjectBytes = $freshTarget->max_file_bytes !== null
            ? min($hardLimit, (int) $freshTarget->max_file_bytes)
            : $hardLimit;
        if ($additionalBytes < 0 || $additionalBytes > $maxObjectBytes
            || $current + $additionalBytes > $hardLimit
            || ($freshTarget->file_limit !== null && (int) $freshTarget->object_count >= (int) $freshTarget->file_limit)) {
            throw new RuntimeException('سقف امن فضای بکاپ رایگان یا محدودیت تعداد فایل تکمیل شده است؛ برای جلوگیری از هزینه، آپلود جدید متوقف شد.');
        }
    }

    public function reserveExternalBackupRead(StorageVolume $volume, int $operationCount = 1, int $downloadBytes = 0): void
    {
        if ($volume->drive_key !== 'foreign_backup') {
            // Preserve restore/verification of legacy domestic backup volumes.
            return;
        }

        $this->reserveBackupUsage($volume, 'class_b', max(1, $operationCount), 0, max(0, $downloadBytes));
    }

    private function reserveBackupUsage(
        StorageVolume $volume,
        string $operationClass,
        int $operationCount = 1,
        int $sourceReadBytes = 0,
        int $targetDownloadBytes = 0
    ): void {
        if (! in_array($operationClass, ['class_a', 'class_b', 'source_read'], true)
            || $operationCount < 0 || $sourceReadBytes < 0 || $targetDownloadBytes < 0) {
            throw new RuntimeException('رزرو مصرف بکاپ نامعتبر است.');
        }

        $periodStart = now()->startOfMonth()->toDateString();
        DB::transaction(function () use ($volume, $operationClass, $operationCount, $sourceReadBytes, $targetDownloadBytes, $periodStart): void {
            DB::table('storage_backup_usage_periods')->insertOrIgnore([
                'storage_volume_id' => $volume->id,
                'period_start' => $periodStart,
                'class_a_operations' => 0,
                'class_b_operations' => 0,
                'source_read_bytes' => 0,
                'uploaded_bytes' => 0,
                'downloaded_bytes' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $usage = DB::table('storage_backup_usage_periods')
                ->where('storage_volume_id', $volume->id)
                ->where('period_start', $periodStart)
                ->lockForUpdate()
                ->first();
            if (! $usage) {
                throw new RuntimeException('دفتر ثبت مصرف ماهانه بکاپ در دسترس نیست.');
            }

            $nextA = (int) $usage->class_a_operations + ($operationClass === 'class_a' ? $operationCount : 0);
            $nextB = (int) $usage->class_b_operations + ($operationClass === 'class_b' ? $operationCount : 0);
            $nextSourceBytes = (int) $usage->source_read_bytes + $sourceReadBytes;
            $nextDownloadedBytes = (int) $usage->downloaded_bytes + $targetDownloadBytes;
            $nextSourceOperations = (int) $usage->source_read_operations + ($operationClass === 'source_read' ? $operationCount : 0);

            if ($volume->drive_key === 'foreign_backup') {
                $maxA = max(1, (int) config('storage_management.backup.max_class_a_ops_per_month', 8000));
                $maxB = max(1, (int) config('storage_management.backup.max_class_b_ops_per_month', 80000));
                if ($nextA > $maxA || $nextB > $maxB) {
                    throw new RuntimeException('سقف امن عملیات ماهانه فضای بکاپ خارجی تکمیل شده است؛ عملیات متوقف شد.');
                }
                $maxIranOps = max(1, (int) config('storage_management.backup.max_iran_ops_per_month', 7000));
                $maxIranBytes = max(1, (int) config('storage_management.backup.max_iran_source_read_bytes_per_month', 5368709120));
                if ($nextSourceOperations > $maxIranOps || $nextSourceBytes > $maxIranBytes) {
                    throw new RuntimeException('سقف امن عملیات یا ترافیک خواندن ماهانه از مبدأ ایران تکمیل شده است؛ عملیات متوقف شد.');
                }
            } elseif ($volume->drive_key === 'iran_primary') {
                $maxOps = max(1, (int) config('storage_management.backup.max_iran_ops_per_month', 7000));
                if ($nextA + $nextB > $maxOps) {
                    throw new RuntimeException('سقف امن عملیات ماهانه فضای اصلی ایران تکمیل شده است؛ عملیات متوقف شد.');
                }
                $maxSourceBytes = max(1, (int) config('storage_management.backup.max_iran_source_read_bytes_per_month', 5368709120));
                if ($nextSourceBytes > $maxSourceBytes) {
                    throw new RuntimeException('سقف امن ترافیک خواندن ماهانه از فضای اصلی ایران تکمیل شده است؛ عملیات متوقف شد.');
                }
            }

            DB::table('storage_backup_usage_periods')
                ->where('id', $usage->id)
                ->update([
                    'class_a_operations' => $nextA,
                    'class_b_operations' => $nextB,
                    'source_read_operations' => $nextSourceOperations,
                    'source_read_bytes' => $nextSourceBytes,
                    'downloaded_bytes' => $nextDownloadedBytes,
                    'updated_at' => now(),
                ]);
        });
    }

    private function backupKeyFingerprint(string $backupKey): string
    {
        return hash_hmac('sha256', 'farast-backup-object-key-id-v1', $backupKey);
    }

    private function manifestHmacKey(string $backupKey): string
    {
        return hash_hmac('sha256', 'farast-backup-manifest-auth-v1', $backupKey, true);
    }

    private function backupObjectManifestEntry(StorageBackupObject $object): array
    {
        return [
            'id' => (int) $object->id,
            'object_key' => (string) $object->object_key,
            'sha256' => (string) $object->sha256,
            'key_fingerprint' => (string) $object->key_fingerprint,
            'size_bytes' => (int) $object->size_bytes,
            'encrypted_size_bytes' => (int) $object->encrypted_size_bytes,
        ];
    }

    private function availableBackupTargets()
    {
        $targets = StorageVolume::query()
            ->where('drive_key', 'foreign_backup')
            ->where('is_active', true)
            ->where('status', 'healthy')
            ->where(fn ($q) => $q->whereNull('capacity_bytes')->orWhereColumn('capacity_bytes', '>', 'used_bytes'))
            ->where(fn ($q) => $q->whereNull('file_limit')->orWhereColumn('object_count', '<', 'file_limit'))
            ->orderBy('priority')
            ->get();

        if ((bool) config('storage_management.backup.enable_iran_replica', false)) {
            $targets = $targets->concat(StorageVolume::query()
                ->where('drive_key', 'iran_backup')
                ->where('is_active', true)
                ->where('status', 'healthy')
                ->where(fn ($q) => $q->whereNull('capacity_bytes')->orWhereColumn('capacity_bytes', '>', 'used_bytes'))
                ->where(fn ($q) => $q->whereNull('file_limit')->orWhereColumn('object_count', '<', 'file_limit'))
                ->orderBy('priority')
                ->get());
        }

        // Only the approved no-card Tigris Standard endpoint is eligible by default.
        // This prevents a misconfigured foreign_backup volume from silently enabling a billable provider.
        $approved = $targets
            ->filter(fn (StorageVolume $volume): bool => (app()->environment('testing') && $volume->driver === 'local') || $this->isApprovedTigrisTarget($volume))
            ->values();

        if ($approved->where('provider', 'tigris')->count() > 1) {
            throw new RuntimeException('برای جلوگیری از چندبرابر شدن خواندن مبدأ ایران و عبور از سهمیه رایگان، فقط یک مقصد Tigris باید فعال باشد.');
        }

        return $approved;
    }

    private function isApprovedTigrisTarget(StorageVolume $volume): bool
    {
        $endpoint = (string) ($volume->endpoint ?: data_get($volume->credentials, 'endpoint', ''));
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($endpoint, PHP_URL_SCHEME));
        $port = parse_url($endpoint, PHP_URL_PORT);
        $endpointPath = (string) parse_url($endpoint, PHP_URL_PATH);
        $region = strtolower((string) ($volume->region ?: data_get($volume->credentials, 'region', '')));
        $pathStyle = (bool) data_get($volume->credentials, 'use_path_style_endpoint', true);

        return strtolower((string) $volume->provider) === 'tigris'
            && $volume->drive_key === 'foreign_backup'
            && $volume->driver === 's3'
            && $scheme === 'https'
            && $host === 't3.storage.dev'
            && ($port === null || $port === 443)
            && in_array($endpointPath, ['', '/'], true)
            && $region === 'auto'
            && ! $pathStyle
            && ! $this->isArvanEndpoint($volume);
    }

    private function isArvanEndpoint(StorageVolume $volume): bool
    {
        $endpoint = (string) ($volume->endpoint ?: data_get($volume->credentials, 'endpoint', ''));
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));

        return $host === 'arvanstorage.ir' || str_ends_with($host, '.arvanstorage.ir');
    }

    private function pruneOrphanBackupManifests(StorageVolume $target): void
    {
        $grace = max(14, (int) config('storage_management.backup.orphan_grace_days', 35));
        $runs = StorageBackupRun::query()
            ->where('storage_volume_id', $target->id)
            ->where('source_name', 'application')
            ->whereIn('status', ['failed', 'uploading'])
            ->whereNotNull('object_key')
            ->where('created_at', '<', now()->subDays($grace))
            ->orderBy('id')
            ->get();

        foreach ($runs as $run) {
            if ($run->status === 'failed' && ! (bool) data_get($run->metadata, 'cleanup_pending', false)) {
                continue;
            }

            try {
                $this->reserveBackupUsage($target, 'class_a');
                $this->storage->delete($this->storage->volumeDisk($target), $run->object_key);
                DB::transaction(function () use ($target, $run): void {
                    $lockedRun = StorageBackupRun::query()->lockForUpdate()->find($run->id);
                    if (! $lockedRun || ! in_array($lockedRun->status, ['failed', 'uploading'], true) || ! $lockedRun->object_key) {
                        return;
                    }
                    $lockedTarget = StorageVolume::query()->lockForUpdate()->find($target->id);
                    if ($lockedTarget) {
                        $lockedTarget->update([
                            'used_bytes' => max(0, (int) $lockedTarget->used_bytes - (int) $lockedRun->size_bytes),
                            'object_count' => max(0, (int) $lockedTarget->object_count - 1),
                        ]);
                    }
                    $metadata = (array) $lockedRun->metadata;
                    $metadata['cleanup_pending'] = false;
                    $metadata['cleanup_completed_at'] = now()->toIso8601String();
                    $metadata['pruned_object_key'] = $lockedRun->object_key;
                    $lockedRun->backupObjects()->detach();
                    $lockedRun->update([
                        'status' => 'pruned',
                        'object_key' => null,
                        'metadata' => $metadata,
                    ]);
                });
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    private function cleanupUnreferencedBackupObject(StorageVolume $target, StorageBackupObject $object): void
    {
        try {
            $reserved = DB::transaction(function () use ($object): bool {
                $lockedObject = StorageBackupObject::query()->lockForUpdate()->find($object->id);
                if (! $lockedObject || $lockedObject->runs()->exists()) {
                    return false;
                }

                $metadata = (array) $lockedObject->metadata;
                $metadata['cleanup_pending'] = true;
                $metadata['cleanup_started_at'] = now()->toIso8601String();
                $lockedObject->update([
                    'status' => 'cleanup_pending',
                    'metadata' => $metadata,
                ]);

                return true;
            });
            if (! $reserved) {
                return;
            }

            $this->reserveBackupUsage($target, 'class_a');
            $this->storage->delete($this->storage->volumeDisk($target), $object->object_key);

            DB::transaction(function () use ($target, $object): void {
                $lockedObject = StorageBackupObject::query()->lockForUpdate()->find($object->id);
                if (! $lockedObject || $lockedObject->runs()->exists()) {
                    return;
                }
                $lockedVolume = StorageVolume::query()->lockForUpdate()->find($target->id);
                if ($lockedVolume) {
                    $lockedVolume->update([
                        'used_bytes' => max(0, (int) $lockedVolume->used_bytes - (int) $lockedObject->encrypted_size_bytes),
                        'object_count' => max(0, (int) $lockedVolume->object_count - 1),
                    ]);
                }
                $lockedObject->delete();
            });
        } catch (\Throwable $exception) {
            report($exception);
            try {
                $lockedObject = StorageBackupObject::query()->find($object->id);
                if ($lockedObject) {
                    $metadata = (array) $lockedObject->metadata;
                    $metadata['cleanup_pending'] = true;
                    $metadata['cleanup_failure_at'] = now()->toIso8601String();
                    $lockedObject->update([
                        'status' => 'cleanup_pending',
                        'metadata' => $metadata,
                    ]);
                }
            } catch (\Throwable $recordException) {
                report($recordException);
            }
        }
    }

    private function pruneOrphanBackupObjects(StorageVolume $target): void
    {
        $grace = max(14, (int) config('storage_management.backup.orphan_grace_days', 35));
        StorageBackupObject::query()
            ->where('storage_volume_id', $target->id)
            ->whereDoesntHave('runs')
            // Keep recent verified objects so a failed baseline resumes without
            // rereading the Iran source. Retry explicit cleanup-pending rows promptly.
            ->where(function ($query) use ($grace): void {
                $query->where('created_at', '<', now()->subDays($grace))
                    ->orWhere('status', 'cleanup_pending');
            })
            ->chunkById(100, function ($orphans) use ($target): void {
                foreach ($orphans as $orphan) {
                    try {
                        $this->reserveBackupUsage($target, 'class_a');
                        $this->storage->delete($this->storage->volumeDisk($target), $orphan->object_key);
                        DB::transaction(function () use ($target, $orphan): void {
                            $lockedObject = StorageBackupObject::query()->lockForUpdate()->find($orphan->id);
                            if (! $lockedObject || $lockedObject->runs()->exists()) {
                                return;
                            }
                            $lockedVolume = StorageVolume::query()->lockForUpdate()->find($target->id);
                            if ($lockedVolume) {
                                $lockedVolume->update([
                                    'used_bytes' => max(0, (int) $lockedVolume->used_bytes - (int) $lockedObject->encrypted_size_bytes),
                                    'object_count' => max(0, (int) $lockedVolume->object_count - 1),
                                ]);
                            }
                            $lockedObject->delete();
                        });
                    } catch (\Throwable $exception) {
                        report($exception);
                        try {
                            $metadata = (array) $orphan->metadata;
                            $metadata['cleanup_pending'] = true;
                            $metadata['cleanup_failure_at'] = now()->toIso8601String();
                            $orphan->update([
                                'status' => 'cleanup_pending',
                                'metadata' => $metadata,
                            ]);
                        } catch (\Throwable $recordException) {
                            report($recordException);
                        }
                    }
                }
            });
    }

    private function pruneOldBackups(StorageVolume $target, StorageBackupRun $currentRun): void
    {
        $keepLatest = max(1, min(10, (int) config('storage_management.backup.keep_latest', 1)));
        $oldRuns = StorageBackupRun::query()
            ->where('storage_volume_id', $target->id)
            ->where('source_name', 'application')
            ->where('backup_type', $currentRun->backup_type)
            ->where('status', 'completed')
            ->where('id', '!=', $currentRun->id)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->get()
            ->slice($keepLatest - 1);

        foreach ($oldRuns as $oldRun) {
            if (! $oldRun->object_key) {
                continue;
            }

            try {
                // Delete the old manifest first. Its referenced blobs remain protected by pivot rows.
                $this->reserveBackupUsage($target, 'class_a');
                $this->storage->delete($this->storage->volumeDisk($target), $oldRun->object_key);
                $oldObjects = $oldRun->backupObjects()->get();

                DB::transaction(function () use ($target, $oldRun): void {
                    $lockedVolume = StorageVolume::query()->lockForUpdate()->find($target->id);
                    $lockedRun = StorageBackupRun::query()->lockForUpdate()->find($oldRun->id);

                    if (! $lockedVolume || ! $lockedRun || $lockedRun->status !== 'completed') {
                        return;
                    }

                    $metadata = (array) $lockedRun->metadata;
                    $metadata['pruned_object_key'] = $lockedRun->object_key;
                    $metadata['pruned_at'] = now()->toIso8601String();

                    $lockedRun->backupObjects()->detach();
                    $lockedVolume->update([
                        'used_bytes' => max(0, (int) $lockedVolume->used_bytes - (int) $lockedRun->size_bytes),
                        'object_count' => max(0, (int) $lockedVolume->object_count - 1),
                    ]);
                    $lockedRun->update([
                        'status' => 'pruned',
                        'object_key' => null,
                        'metadata' => $metadata,
                    ]);
                });

                foreach ($oldObjects as $oldObject) {
                    if ($oldObject->runs()->exists()) {
                        continue;
                    }

                    try {
                        $this->reserveBackupUsage($target, 'class_a');
                        $this->storage->delete($this->storage->volumeDisk($target), $oldObject->object_key);
                        DB::transaction(function () use ($target, $oldObject): void {
                            $lockedObject = StorageBackupObject::query()->lockForUpdate()->find($oldObject->id);
                            if (! $lockedObject || $lockedObject->runs()->exists()) {
                                return;
                            }

                            $lockedVolume = StorageVolume::query()->lockForUpdate()->find($target->id);
                            if ($lockedVolume) {
                                $lockedVolume->update([
                                    'used_bytes' => max(0, (int) $lockedVolume->used_bytes - (int) $lockedObject->encrypted_size_bytes),
                                    'object_count' => max(0, (int) $lockedVolume->object_count - 1),
                                ]);
                            }
                            $lockedObject->delete();
                        });
                    } catch (\Throwable $blobException) {
                        report($blobException);
                        try {
                            $metadata = (array) $oldObject->metadata;
                            $metadata['cleanup_pending'] = true;
                            $oldObject->update(['metadata' => $metadata]);
                        } catch (\Throwable $recordException) {
                            report($recordException);
                        }
                        $this->markRetentionCleanupPending($currentRun);
                    }
                }
            } catch (\Throwable $exception) {
                report($exception);
                try {
                    $metadata = (array) $oldRun->metadata;
                    $metadata['retention_cleanup_pending'] = true;
                    $oldRun->update(['metadata' => $metadata]);
                } catch (\Throwable $recordException) {
                    report($recordException);
                }

                $this->markRetentionCleanupPending($currentRun);
            }
        }
    }

    private function markRetentionCleanupPending(StorageBackupRun $currentRun): void
    {
        try {
            $currentMetadata = (array) $currentRun->fresh()->metadata;
            $currentMetadata['retention_cleanup_pending'] = true;
            $currentRun->update([
                'metadata' => $currentMetadata,
                'error_message' => 'نسخه جدید بکاپ تأیید شد، اما پاک‌سازی داده‌های قدیمی نیازمند بررسی است.',
            ]);
        } catch (\Throwable $recordException) {
            report($recordException);
        }
    }

    private function assertArchiveReadable(string $archivePath, string $password): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archivePath) !== true) {
            throw new RuntimeException('آرشیو پشتیبان پس از انتقال قابل باز شدن نیست.');
        }

        try {
            if (! $zip->setPassword($password)) {
                throw new RuntimeException('تنظیم کلید رمزگشایی آرشیو پشتیبان ناموفق بود.');
            }

            $manifestJson = $zip->getFromName('manifest.json');
            try {
                $manifest = is_string($manifestJson)
                    ? json_decode($manifestJson, true, 512, JSON_THROW_ON_ERROR)
                    : null;
            } catch (\JsonException $exception) {
                throw new RuntimeException('Manifest رمزنگاری‌شده بکاپ JSON معتبر نیست.', 0, $exception);
            }

            $formatVersion = is_array($manifest) ? (int) ($manifest['format_version'] ?? 1) : 0;
            if (! is_array($manifest) || ! in_array($formatVersion, [1, 2], true) || empty($manifest['database_driver'])) {
                throw new RuntimeException('Manifest رمزنگاری‌شده بکاپ ناقص یا ناسازگار است.');
            }

            $entries = [];
            if ($formatVersion === 2) {
                $entries = $manifest['entries'] ?? null;
                if (
                    ! is_array($entries)
                    || count($entries) < 1
                    || (int) ($manifest['entry_count'] ?? -1) !== count($entries)
                ) {
                    throw new RuntimeException('موجودی فایل‌های بکاپ ناقص است.');
                }

                ksort($entries, SORT_STRING);
                $expectedHmac = hash_hmac('sha256', $this->canonicalizeEntries($entries), $password);
                if (! hash_equals($expectedHmac, (string) ($manifest['inventory_hmac'] ?? ''))) {
                    throw new RuntimeException('امضای موجودی فایل‌های بکاپ معتبر نیست.');
                }

                foreach ($entries as $entryName => $metadata) {
                    if (
                        ! is_string($entryName)
                        || $entryName === ''
                        || ! is_array($metadata)
                        || ! is_int($metadata['size_bytes'] ?? null)
                        || $metadata['size_bytes'] < 0
                        || ! is_string($metadata['sha256'] ?? null)
                        || ! preg_match('/^[a-f0-9]{64}$/i', $metadata['sha256'])
                    ) {
                        throw new RuntimeException('ساختار موجودی فایل‌های بکاپ نامعتبر است.');
                    }
                }
            }

            $seenNames = [];
            $seenEntries = [];
            $databaseBytes = null;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                $name = is_array($stat) ? (string) ($stat['name'] ?? '') : '';
                if ($name === '') {
                    throw new RuntimeException('آرشیو بکاپ شامل ورودی بدون نام است.');
                }
                if (isset($seenNames[$name])) {
                    throw new RuntimeException('آرشیو بکاپ شامل ورودی تکراری است: '.$name);
                }
                $seenNames[$name] = true;

                if (str_ends_with($name, '/')) {
                    continue;
                }

                if (($stat['encryption_method'] ?? null) !== ZipArchive::EM_AES_256) {
                    throw new RuntimeException('همه فایل‌های آرشیو بکاپ باید با AES-256 رمزنگاری شده باشند.');
                }

                if ($name === 'manifest.json') {
                    continue;
                }

                $expected = $formatVersion === 2 ? ($entries[$name] ?? null) : null;
                if ($formatVersion === 2 && ! is_array($expected)) {
                    throw new RuntimeException('فایلی خارج از موجودی رمزنگاری‌شده در آرشیو وجود دارد: '.$name);
                }

                $stream = $zip->getStream($name);
                if (! is_resource($stream)) {
                    throw new RuntimeException('یکی از فایل‌های رمزنگاری‌شده بکاپ قابل رمزگشایی نیست: '.$name);
                }

                $bytesRead = 0;
                $hash = hash_init('sha256');
                try {
                    while (! feof($stream)) {
                        $chunk = fread($stream, 1024 * 1024);
                        if ($chunk === false) {
                            throw new RuntimeException('خواندن کامل یکی از فایل‌های بکاپ ناموفق بود: '.$name);
                        }
                        if ($chunk === '') {
                            if (feof($stream)) {
                                break;
                            }
                            throw new RuntimeException('جریان یکی از فایل‌های بکاپ پیش از پایان متوقف شد: '.$name);
                        }
                        $bytesRead += strlen($chunk);
                        hash_update($hash, $chunk);
                    }
                } finally {
                    fclose($stream);
                }

                if ($bytesRead !== (int) ($stat['size'] ?? -1)) {
                    throw new RuntimeException('اندازه فایل رمزگشایی‌شده با ZIP مطابقت ندارد: '.$name);
                }

                if ($formatVersion === 2) {
                    $actualChecksum = hash_final($hash);
                    if (
                        $bytesRead !== $expected['size_bytes']
                        || ! hash_equals($expected['sha256'], $actualChecksum)
                    ) {
                        throw new RuntimeException('اندازه یا SHA-256 فایل رمزگشایی‌شده با موجودی بکاپ مطابقت ندارد: '.$name);
                    }
                    $seenEntries[$name] = true;
                }

                if ($name === 'database/database.sql') {
                    $databaseBytes = $bytesRead;
                }
            }

            if ($formatVersion === 2) {
                $expectedNames = array_keys($entries);
                $actualNames = array_keys($seenEntries);
                sort($expectedNames, SORT_STRING);
                sort($actualNames, SORT_STRING);
                if ($expectedNames !== $actualNames) {
                    throw new RuntimeException('موجودی فایل‌های بکاپ با محتوای واقعی آرشیو مطابقت ندارد.');
                }
            }

            if (! is_int($databaseBytes) || $databaseBytes < 1) {
                throw new RuntimeException('جریان کامل دیتابیس در آرشیو بکاپ موجود یا قابل رمزگشایی نیست.');
            }
        } finally {
            $zip->close();
        }
    }

    private function createArchive(string $archivePath, string $work, string $password, bool $includeManaged = true): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('ساخت فایل فشرده بکاپ ناموفق بود.');
        }
        if (! $zip->setPassword($password)) {
            $zip->close();
            throw new RuntimeException('تنظیم کلید رمزنگاری آرشیو بکاپ ناموفق بود.');
        }

        $manifest = [
            'format_version' => 2,
            'created_at' => now()->toIso8601String(),
            'application' => config('app.name'),
            'database_driver' => config('database.connections.'.config('database.default').'.driver', config('database.default')),
            'storage_policy' => 'farast-storage-core-v1',
        ];
        $entries = [];
        $stagingExclusions = $this->stagedLocalFileExclusions();

        $this->addDirectory($zip, storage_path('app/private'), 'private', $entries, $stagingExclusions['private']);
        $this->addDirectory($zip, storage_path('app/public'), 'public', $entries, $stagingExclusions['public']);
        $this->addDirectory($zip, storage_path('app/remote-archive'), 'legacy-remote-archive', $entries);
        $this->addDatabaseDump($zip, $work, $entries);

        if ($includeManaged) {
            $managedCount = 0;
            StorageManagedFile::query()->whereIn('status', ['pending_transfer', 'transfer_error', 'delete_pending'])->whereNull('storage_volume_id')->orderBy('id')->chunkById(100, function ($files) use ($zip, $work, &$managedCount, &$entries) {
                foreach ($files as $file) {
                    $disk = (string) data_get($file->metadata, 'staging_disk', 'private');
                    $temporary = $work.'/staged-'.$file->id;
                    $this->storage->downloadTo($disk, $file->file_key, $temporary);
                    $entry = 'managed-staging/'.$file->id.'/'.basename($file->file_key);
                    $this->addEncryptedFile($zip, $temporary, $entry, $entries);
                    $managedCount++;
                }
            });
            StorageManagedFile::query()->whereIn('status', ['active', 'delete_pending'])->whereNotNull('storage_volume_id')->with('volume')->orderBy('id')->chunkById(100, function ($files) use ($zip, $work, &$managedCount, &$entries) {
                foreach ($files as $file) {
                    if (! $file->volume) continue;
                    $temporary = $work.'/managed-'.$file->id;
                    $this->storage->downloadTo('storage_volume:'.$file->storage_volume_id, $file->file_key, $temporary);
                    $safeKey = str_replace(['..', '\\'], '_', $file->file_key);
                    $entry = 'managed/'.$file->storage_volume_id.'/'.$safeKey;
                    $this->addEncryptedFile($zip, $temporary, $entry, $entries);
                    $managedCount++;
                }
            });
    
            $manifest['managed_files_included'] = $managedCount;
        }
        ksort($entries, SORT_STRING);
        $manifest['entries'] = $entries;
        $manifest['entry_count'] = count($entries);
        $manifest['inventory_hmac'] = hash_hmac('sha256', $this->canonicalizeEntries($entries), $password);
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if (! $zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256)) {
            $zip->close();
            throw new RuntimeException('رمزنگاری Manifest بکاپ ناموفق بود.');
        }
        if (! $zip->close()) throw new RuntimeException('بستن آرشیو بکاپ ناموفق بود.');
    }

    private function stagedLocalFileExclusions(): array
    {
        $excluded = ['private' => [], 'public' => []];
        StorageManagedFile::query()
            ->whereIn('status', ['pending_transfer', 'transfer_error', 'delete_pending'])
            ->whereNull('storage_volume_id')
            ->get(['file_key', 'metadata'])
            ->each(function (StorageManagedFile $file) use (&$excluded): void {
                $disk = (string) data_get($file->metadata, 'staging_disk', 'private');
                if (! isset($excluded[$disk])) {
                    return;
                }

                $key = trim(str_replace('\\', '/', (string) $file->file_key), '/');
                if ($key !== '' && ! str_contains('/'.$key.'/', '/../') && ! str_contains('/'.$key.'/', '/./')) {
                    $excluded[$disk][$key] = true;
                }
            });

        return $excluded;
    }

    private function addDirectory(ZipArchive $zip, string $directory, string $prefix, array &$entries, array $excludedPaths = []): void
    {
        if (! is_dir($directory)) return;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isLink() || ! $file->isFile()) continue;
            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($directory))), '/');
            if (isset($excludedPaths[$relative])) {
                continue;
            }
            $this->addEncryptedFile($zip, $file->getPathname(), $prefix.'/'.$relative, $entries);
        }
    }

    private function addEncryptedFile(ZipArchive $zip, string $path, string $entry, array &$entries): void
    {
        $size = filesize($path);
        $checksum = hash_file('sha256', $path);
        if (! is_int($size) || $size < 0 || ! is_string($checksum)) {
            throw new RuntimeException('محاسبه اندازه یا Checksum فایل بکاپ ناموفق بود: '.$entry);
        }
        if (! $zip->addFile($path, $entry) || ! $zip->setEncryptionName($entry, ZipArchive::EM_AES_256)) {
            throw new RuntimeException('افزودن فایل رمزنگاری‌شده به بکاپ ناموفق بود: '.$entry);
        }

        $entries[$entry] = ['size_bytes' => $size, 'sha256' => $checksum];
    }

    private function addDatabaseDump(ZipArchive $zip, string $work, array &$entries): void
    {
        $connection = config('database.default');
        $config = config('database.connections.'.$connection, []);
        $driver = $config['driver'] ?? $connection;
        $dump = $work.'/database.sql';

        if ($driver === 'sqlite') {
            $database = (string) ($config['database'] ?? '');
            if ($database === '' || $database === ':memory:' || ! is_file($database) || ! copy($database, $dump)) {
                throw new RuntimeException('فایل پایگاه داده SQLite قابل کپی نیست.');
            }
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            $command = [
                'mysqldump',
                '--host='.(string) ($config['host'] ?? '127.0.0.1'),
                '--port='.(string) ($config['port'] ?? '3306'),
                '--user='.(string) ($config['username'] ?? ''),
                '--single-transaction', '--quick', '--routines', '--triggers',
                '--add-drop-table', '--default-character-set=utf8mb4',
                '--result-file='.$dump,
                (string) ($config['database'] ?? ''),
            ];
            $process = new Process($command, base_path(), ['MYSQL_PWD' => (string) ($config['password'] ?? '')]);
            $process->setTimeout(3600);
            $process->run();
            if (! $process->isSuccessful()) {
                throw new RuntimeException('تهیه خروجی MySQL ناموفق بود: '.mb_substr($process->getErrorOutput(), 0, 500));
            }
            if (! is_file($dump) || filesize($dump) === 0) {
                throw new RuntimeException('فایل خروجی MySQL خالی یا ایجادنشده است.');
            }
        } elseif ($driver === 'pgsql') {
            $command = [
                'pg_dump',
                '--host='.(string) ($config['host'] ?? '127.0.0.1'),
                '--port='.(string) ($config['port'] ?? '5432'),
                '--username='.(string) ($config['username'] ?? ''),
                '--format=plain', '--no-owner', '--no-privileges', '--clean', '--if-exists',
                '--file='.$dump,
                (string) ($config['database'] ?? ''),
            ];
            $process = new Process($command, base_path(), ['PGPASSWORD' => (string) ($config['password'] ?? '')]);
            $process->setTimeout(3600);
            $process->run();
            if (! $process->isSuccessful()) {
                throw new RuntimeException('تهیه خروجی PostgreSQL ناموفق بود: '.mb_substr($process->getErrorOutput(), 0, 500));
            }
            if (! is_file($dump) || filesize($dump) === 0) {
                throw new RuntimeException('فایل خروجی PostgreSQL خالی یا ایجادنشده است.');
            }
        } else {
            throw new RuntimeException('درایور پایگاه داده برای بکاپ پشتیبانی نشده است.');
        }

        $this->addEncryptedFile($zip, $dump, 'database/database.sql', $entries);
    }

    private function canonicalizeEntries(array $entries): string
    {
        ksort($entries, SORT_STRING);

        return json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) return;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        @rmdir($directory);
    }
}