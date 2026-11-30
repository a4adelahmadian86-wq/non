<?php

namespace App\Services\Storage;

use App\Models\StorageManagedFile;
use App\Models\StorageBackupRun;
use App\Models\StorageVolume;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class StorageManager
{
    public const CRITICAL = 'critical';
    public const NON_CRITICAL = 'non_critical';

    public function __construct(private readonly S3CompatibleAdapter $s3) {}

    public function storeUploadedFile(
        UploadedFile $file,
        string $classification,
        string $sourceModule,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?int $productId = null,
        string $visibility = 'private'
    ): array {
        if (! in_array($classification, [self::CRITICAL, self::NON_CRITICAL], true)) {
            throw new \InvalidArgumentException('طبقه‌بندی فایل برای تعیین محل نگهداری معتبر نیست.');
        }
        $drive = $classification === self::CRITICAL ? 'iran_primary' : 'foreign_primary';
        $key = trim($sourceModule, '/').'/'.now()->format('Y/m').'/'.Str::uuid().'-'.Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)).'.'.strtolower($file->getClientOriginalExtension());
        $checksum = hash_file('sha256', $file->getRealPath());
        $volumes = $this->selectVolumes($drive, (int) $file->getSize());

        // Fail over only within the policy-selected drive. A critical file can
        // never spill into a foreign region, and a non-critical file cannot
        // consume the Iranian primary pool.
        foreach ($volumes as $volume) {
            $reservationKey = $this->reserveVolumeUpload($volume, $key, (int) $file->getSize());
            if ($reservationKey === null) {
                continue;
            }

            try {
                $this->writeToVolume($volume, $key, $file->getRealPath(), $checksum);
                $this->verifyWrittenObject($volume, $key, $checksum, (int) $file->getSize());

                return $this->commitVolumeUploadReservation(
                    $reservationKey,
                    $volume,
                    $key,
                    $file,
                    $checksum,
                    $classification,
                    $sourceModule,
                    $sourceType,
                    $sourceId,
                    $productId,
                    $visibility
                );
            } catch (\Throwable $exception) {
                $this->rollbackVolumeUploadReservation($reservationKey, $volume, $key);
                $volume->forceFill([
                    'status' => 'error',
                    'last_checked_at' => now(),
                    'metadata' => array_merge((array) $volume->metadata, ['last_error' => mb_substr($exception->getMessage(), 0, 400)]),
                ])->save();
                report($exception);
            }
        }

        // Safe local staging keeps the upload available while a target volume is unavailable.
        // Critical content is never routed to a foreign volume; non-critical content waits for foreign replication.
        if (! Storage::disk('private')->putFileAs(dirname($key), $file, basename($key))) {
            throw new RuntimeException('ذخیره موقت فایل در فضای امن محلی ناموفق بود.');
        }
        return $this->register(null, $key, $file, $checksum, $classification, $sourceModule, $sourceType, $sourceId, $productId, $visibility, 'pending_transfer', [
            'staging_disk' => 'private',
            'target_drive' => $drive,
        ]);
    }

    public function storeContents(
        string $contents,
        string $originalName,
        string $mime,
        string $classification,
        string $sourceModule,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?int $productId = null,
        string $visibility = 'private'
    ): array {
        $originalName = basename(str_replace('\\', '/', trim($originalName)));
        if ($originalName === '' || $originalName === '.' || $originalName === '..') {
            throw new RuntimeException('نام فایل برای ذخیره‌سازی معتبر نیست.');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'farast-storage-content-');
        if (! is_string($temporaryPath)) {
            throw new RuntimeException('ساخت فایل موقت برای ذخیره محتوا ناموفق بود.');
        }

        try {
            $written = file_put_contents($temporaryPath, $contents, LOCK_EX);
            if (! is_int($written) || $written !== strlen($contents)) {
                throw new RuntimeException('نوشتن کامل محتوای فایل موقت ناموفق بود.');
            }

            $upload = new UploadedFile(
                $temporaryPath,
                $originalName,
                $mime !== '' ? $mime : 'application/octet-stream',
                UPLOAD_ERR_OK,
                true
            );

            return $this->storeUploadedFile(
                $upload,
                $classification,
                $sourceModule,
                $sourceType,
                $sourceId,
                $productId,
                $visibility
            );
        } finally {
            @unlink($temporaryPath);
        }
    }

    public function adoptExistingPrivate(
        string $path,
        string $originalName,
        string $mime,
        int $size,
        string $sourceModule,
        string $sourceType,
        ?int $sourceId = null,
        ?int $productId = null,
        string $classification = self::NON_CRITICAL
    ): array {
        $disk = Storage::disk('private');
        if (! $disk->exists($path)) throw new RuntimeException('فایل موقت برای انتقال وجود ندارد.');
        $absolute = $disk->path($path);
        $upload = new UploadedFile($absolute, $originalName, $mime ?: null, UPLOAD_ERR_OK, true);
        $stored = $this->storeUploadedFile($upload, $classification, $sourceModule, $sourceType, $sourceId, $productId, 'private');
        return $stored;
    }

    public function bindReference(int $managedFileId, string $sourceType, int $sourceId, ?int $productId = null): void
    {
        $file = StorageManagedFile::findOrFail($managedFileId);
        $metadata = (array) $file->metadata;
        $metadata['reference_pending'] = false;
        $file->update([
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'product_id' => $productId ?? $file->product_id,
            'metadata' => $metadata,
        ]);
    }

    public function exists(string $disk, string $path): bool
    {
        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::find((int) substr($disk, 15));
            if (! $volume) return false;
            return $volume->driver === 'local'
                ? is_file($this->localVolumePath($volume, $path))
                : $this->s3->exists($volume, $path);
        }
        return Storage::disk($disk ?: 'private')->exists($path);
    }

    public function get(string $disk, string $path): string
    {
        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::findOrFail((int) substr($disk, 15));
            if ($volume->driver === 'local') {
                $contents = @file_get_contents($this->localVolumePath($volume, $path));
                if ($contents === false) throw new RuntimeException('فایل در فضای ذخیره‌سازی موجود نیست.');
                return $contents;
            }
            return $this->s3->getContents($volume, $path);
        }
        return Storage::disk($disk ?: 'private')->get($path);
    }

    public function delete(string $disk, string $path): void
    {
        $volumeId = str_starts_with($disk, 'storage_volume:') ? (int) substr($disk, 15) : null;
        if ($volumeId) $path = StoragePath::normalizeObjectKey($path);
        $managed = StorageManagedFile::query()
            ->when($volumeId, fn ($q) => $q->where('storage_volume_id', $volumeId), fn ($q) => $q->whereNull('storage_volume_id'))
            ->where('file_key', $path)
            ->whereNotIn('status', ['deleted'])
            ->first();

        $snapshotInProgress = StorageBackupRun::query()
            ->where('source_name', 'snapshot_lock')
            ->where('status', 'running')
            ->where('started_at', '>=', now()->subHours(8))
            ->exists();

        if ($managed && $snapshotInProgress) {
            $metadata = (array) $managed->metadata;
            $metadata['delete_after_snapshot'] = true;
            $managed->update(['status' => 'delete_pending', 'metadata' => $metadata]);
            return;
        }

        if ($volumeId) {
            $volume = StorageVolume::find($volumeId);
            if ($volume) {
                if ($volume->driver === 'local') {
                    $localPath = $this->localVolumePath($volume, $path);
                    if (is_file($localPath) && ! @unlink($localPath)) {
                        throw new RuntimeException('حذف فایل از فضای محلی ناموفق بود.');
                    }
                } else {
                    $this->s3->delete($volume, $path);
                }
            }
        } else {
            $sourceDisk = Storage::disk($disk ?: 'private');
            if ($sourceDisk->exists($path) && ! $sourceDisk->delete($path)) {
                throw new RuntimeException('حذف فایل از فضای خصوصی ناموفق بود.');
            }
        }

        if ($managed) {
            DB::transaction(function () use ($managed, $volumeId): void {
                $locked = StorageManagedFile::query()->lockForUpdate()->find($managed->id);
                if (! $locked || $locked->status === 'deleted') return;
                if ($volumeId) {
                    DB::table('storage_volumes')->where('id', $volumeId)->update([
                        'used_bytes' => DB::raw('CASE WHEN used_bytes >= '.(int) $locked->size_bytes.' THEN used_bytes - '.(int) $locked->size_bytes.' ELSE 0 END'),
                        'object_count' => DB::raw('CASE WHEN object_count > 0 THEN object_count - 1 ELSE 0 END'),
                    ]);
                }
                $locked->update(['status' => 'deleted']);
            });
        }
    }

    public function reserveManagedFileTransfer(StorageVolume $volume, StorageManagedFile $file): ?string
    {
        return $this->reserveVolumeUpload($volume, (string) $file->file_key, (int) $file->size_bytes);
    }

    public function verifyManagedUpload(StorageVolume $volume, string $key, string $checksum, int $size): void
    {
        $this->verifyWrittenObject($volume, $key, $checksum, $size);
    }

    public function commitManagedFileTransfer(
        string $reservationKey,
        StorageVolume $volume,
        StorageManagedFile $file,
        callable $syncReference
    ): void {
        DB::transaction(function () use ($reservationKey, $volume, $file, $syncReference): void {
            $reservation = DB::table('storage_volume_reservations')
                ->where('reservation_key', $reservationKey)
                ->lockForUpdate()
                ->first();
            if (! $reservation
                || (int) $reservation->storage_volume_id !== (int) $volume->id
                || $reservation->status !== 'active'
                || (string) $reservation->object_key !== (string) $file->file_key) {
                throw new RuntimeException('رزرو ظرفیت انتقال فایل منقضی یا نامعتبر شده است.');
            }

            $lockedVolume = StorageVolume::query()->lockForUpdate()->findOrFail($volume->id);
            $lockedFile = StorageManagedFile::query()->lockForUpdate()->findOrFail($file->id);
            if ($lockedFile->status !== 'transferring' || $lockedFile->storage_volume_id !== null) {
                throw new RuntimeException('وضعیت فایل هنگام ثبت انتقال تغییر کرده است.');
            }

            $newDisk = $this->volumeDisk($lockedVolume);
            $metadata = (array) $lockedFile->metadata;
            $metadata['disk'] = $newDisk;
            $metadata['transferred_at'] = now()->toIso8601String();
            $metadata['transfer_error'] = null;
            $lockedFile->update([
                'storage_volume_id' => $lockedVolume->id,
                'status' => 'active',
                'metadata' => $metadata,
            ]);

            $syncReference($lockedFile->fresh(), $newDisk);
            $lockedVolume->increment('used_bytes', (int) $lockedFile->size_bytes);
            $lockedVolume->increment('object_count');
            DB::table('storage_volume_reservations')->where('id', $reservation->id)->delete();
        }, 3);
    }

    public function rollbackManagedFileTransfer(string $reservationKey, StorageVolume $volume, string $key): void
    {
        $this->rollbackVolumeUploadReservation($reservationKey, $volume, $key);
    }

    public function cleanupDeferredDeletes(int $limit = 100): int
    {
        if (StorageBackupRun::query()->where('source_name', 'snapshot_lock')->where('status', 'running')->where('started_at', '>=', now()->subHours(8))->exists()) return 0;
        $limit = max(1, $limit);
        $reservationCount = $this->cleanupStaleUploadReservations($limit);
        $files = StorageManagedFile::query()->where('status', 'delete_pending')->orderBy('id')->limit($limit)->get();
        foreach ($files as $file) {
            $disk = (string) data_get($file->metadata, 'disk', $file->storage_volume_id ? 'storage_volume:'.$file->storage_volume_id : 'private');
            $this->delete($disk, $file->file_key);
        }
        return $files->count() + $reservationCount;
    }

    public function downloadTo(string $disk, string $path, string $target): void
    {
        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::findOrFail((int) substr($disk, 15));
            if ($volume->driver === 'local') {
                $source = $this->localVolumePath($volume, $path);
                if (! is_file($source) || ! copy($source, $target)) throw new RuntimeException('دریافت فایل از فضای محلی ناموفق بود.');
                return;
            }
            $this->s3->downloadTo($volume, $path, $target);
            return;
        }

        $stream = Storage::disk($disk ?: 'private')->readStream($path);
        if (! is_resource($stream)) throw new RuntimeException('جریان فایل برای پشتیبان‌گیری در دسترس نیست.');
        $output = fopen($target, 'wb');
        try {
            if (stream_copy_to_stream($stream, $output) === false) throw new RuntimeException('ذخیره جریان فایل ناموفق بود.');
        } finally {
            fclose($stream);
            fclose($output);
        }
    }

    public function size(string $disk, string $path): int
    {
        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::findOrFail((int) substr($disk, 15));
            if ($volume->driver === 'local') {
                $size = @filesize($this->localVolumePath($volume, $path));
                if (! is_int($size) || $size < 0) throw new RuntimeException('اندازه فایل در فضای محلی دریافت نشد.');
                return $size;
            }
            return $this->s3->size($volume, $path);
        }
        return (int) Storage::disk($disk ?: 'private')->size($path);
    }

    public function streamRange(string $disk, string $path, int $start, int $length, $output): void
    {
        if ($start < 0 || $length < 1 || ! is_resource($output)) {
            throw new RuntimeException('محدوده دریافت فایل نامعتبر است.');
        }

        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::findOrFail((int) substr($disk, 15));
            if ($volume->driver !== 'local') {
                $this->s3->streamRange($volume, $path, $start, $length, $output);
                return;
            }
            $source = @fopen($this->localVolumePath($volume, $path), 'rb');
        } else {
            $source = Storage::disk($disk ?: 'private')->readStream($path);
        }

        if (! is_resource($source)) throw new RuntimeException('جریان فایل برای دریافت بخشی از سند در دسترس نیست.');
        try {
            $skip = $start;
            while ($skip > 0 && ! feof($source)) {
                $chunk = fread($source, min(65536, $skip));
                if (! is_string($chunk) || $chunk === '') break;
                $skip -= strlen($chunk);
            }
            if ($skip !== 0) throw new RuntimeException('پرش به محدوده درخواستی فایل ناموفق بود.');

            $remaining = $length;
            while ($remaining > 0 && ! feof($source)) {
                $chunk = fread($source, min(65536, $remaining));
                if (! is_string($chunk) || $chunk === '') break;
                $written = 0;
                $chunkLength = strlen($chunk);
                while ($written < $chunkLength) {
                    $count = fwrite($output, substr($chunk, $written));
                    if ($count === false || $count === 0) throw new RuntimeException('ارسال بخشی از سند ناموفق بود.');
                    $written += $count;
                }
                if (function_exists('flush')) {
                    flush();
                }
                $remaining -= $chunkLength;
            }
            if ($remaining !== 0) throw new RuntimeException('دریافت بخشی از سند ناقص بود.');
        } finally {
            fclose($source);
        }
    }

    public function uploadBackup(StorageVolume $volume, string $key, string $localPath): void
    {
        $this->writeToVolume($volume, StoragePath::normalizeObjectKey($key), $localPath);
    }

    public function volumeDisk(StorageVolume $volume): string
    {
        return 'storage_volume:'.$volume->id;
    }

    private function reserveVolumeUpload(StorageVolume $candidate, string $key, int $bytes): ?string
    {
        if ($bytes < 1) {
            throw new RuntimeException('اندازه فایل برای رزرو فضای ذخیره‌سازی معتبر نیست.');
        }

        $this->cleanupStaleUploadReservations(25, $candidate->id);

        return DB::transaction(function () use ($candidate, $key, $bytes): ?string {
            $volume = StorageVolume::query()->lockForUpdate()->find($candidate->id);
            if (! $volume || ! $volume->is_active || $volume->status !== 'healthy') {
                return null;
            }
            if ($volume->max_file_bytes !== null && $bytes > (int) $volume->max_file_bytes) {
                return null;
            }

            $reserved = DB::table('storage_volume_reservations')
                ->where('storage_volume_id', $volume->id)
                ->whereIn('status', ['active', 'cleanup_pending', 'cleaning'])
                ->where(function ($query): void {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                });
            $reservedBytes = (int) (clone $reserved)->sum('bytes');
            $reservedObjects = (int) (clone $reserved)->sum('objects');

            if ($volume->capacity_bytes !== null
                && ((int) $volume->used_bytes + $reservedBytes + $bytes) > (int) $volume->capacity_bytes) {
                return null;
            }
            if ($volume->file_limit !== null
                && ((int) $volume->object_count + $reservedObjects + 1) > (int) $volume->file_limit) {
                return null;
            }

            $reservationKey = (string) Str::uuid();
            DB::table('storage_volume_reservations')->insert([
                'storage_volume_id' => $volume->id,
                'reservation_key' => $reservationKey,
                'object_key' => $key,
                'bytes' => $bytes,
                'objects' => 1,
                'status' => 'active',
                'expires_at' => now()->addHours(48),
                'metadata' => json_encode(['purpose' => 'managed_file_upload'], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $reservationKey;
        }, 3);
    }

    private function commitVolumeUploadReservation(
        string $reservationKey,
        StorageVolume $volume,
        string $key,
        UploadedFile $file,
        string $checksum,
        string $classification,
        string $sourceModule,
        ?string $sourceType,
        ?int $sourceId,
        ?int $productId,
        string $visibility
    ): array {
        return DB::transaction(function () use (
            $reservationKey,
            $volume,
            $key,
            $file,
            $checksum,
            $classification,
            $sourceModule,
            $sourceType,
            $sourceId,
            $productId,
            $visibility
        ): array {
            $reservation = DB::table('storage_volume_reservations')
                ->where('reservation_key', $reservationKey)
                ->lockForUpdate()
                ->first();
            if (! $reservation
                || (int) $reservation->storage_volume_id !== (int) $volume->id
                || $reservation->status !== 'active'
                || $reservation->object_key !== $key) {
                throw new RuntimeException('رزرو ظرفیت آپلود منقضی یا نامعتبر شده است؛ فایل برای جلوگیری از مصرف بیش از سقف حذف خواهد شد.');
            }

            $lockedVolume = StorageVolume::query()->lockForUpdate()->findOrFail($volume->id);
            $disk = $this->volumeDisk($lockedVolume);
            $record = StorageManagedFile::create([
                'storage_volume_id' => $lockedVolume->id,
                'drive_key' => $classification === self::CRITICAL ? 'iran_primary' : 'foreign_primary',
                'file_key' => $key,
                'file_key_hash' => hash('sha256', $key),
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getMimeType(),
                'size_bytes' => (int) $file->getSize(),
                'checksum' => $checksum,
                'classification' => $classification,
                'source_module' => $sourceModule,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'product_id' => $productId,
                'visibility' => $visibility,
                'status' => 'active',
                'metadata' => [
                    'disk' => $disk,
                    'original_extension' => $file->getClientOriginalExtension(),
                    'reference_pending' => true,
                ],
            ]);

            $lockedVolume->increment('used_bytes', (int) $file->getSize());
            $lockedVolume->increment('object_count');
            DB::table('storage_volume_reservations')->where('id', $reservation->id)->delete();

            return [
                'managed_file_id' => $record->id,
                'disk' => $disk,
                'path' => $key,
                'volume_id' => $lockedVolume->id,
                'size_bytes' => (int) $file->getSize(),
                'mime' => $file->getMimeType(),
                'sha256' => $checksum,
                'status' => 'active',
            ];
        }, 3);
    }

    private function rollbackVolumeUploadReservation(string $reservationKey, StorageVolume $volume, string $key): void
    {
        try {
            if ($volume->driver === 'local') {
                $localPath = $this->localVolumePath($volume, $key);
                if (is_file($localPath) && ! @unlink($localPath)) {
                    throw new RuntimeException('حذف فایل ناقص از فضای محلی ناموفق بود.');
                }
            } else {
                $this->s3->delete($volume, $key);
            }
            DB::table('storage_volume_reservations')->where('reservation_key', $reservationKey)->delete();
        } catch (\Throwable $exception) {
            DB::table('storage_volume_reservations')
                ->where('reservation_key', $reservationKey)
                ->update([
                    'status' => 'cleanup_pending',
                    'expires_at' => null,
                    'metadata' => json_encode([
                        'purpose' => 'managed_file_upload',
                        'cleanup_error' => mb_substr($exception->getMessage(), 0, 400),
                    ], JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            report($exception);
        }
    }

    public function cleanupStaleUploadReservations(int $limit = 100, ?int $volumeId = null): int
    {
        $query = DB::table('storage_volume_reservations')
            ->where(function ($builder): void {
                $builder->where('status', 'cleanup_pending')
                    ->orWhere(function ($active): void {
                        $active->where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<=', now());
                    })
                    ->orWhere(function ($staleCleaning): void {
                        $staleCleaning->where('status', 'cleaning')->where('updated_at', '<=', now()->subMinutes(10));
                    });
            })
            ->orderBy('id')
            ->limit(max(1, min(500, $limit)));
        if ($volumeId !== null) {
            $query->where('storage_volume_id', $volumeId);
        }

        $candidateIds = $query->pluck('id');
        $cleaned = 0;
        foreach ($candidateIds as $candidateId) {
            $reservation = DB::transaction(function () use ($candidateId): ?object {
                $locked = DB::table('storage_volume_reservations')->where('id', $candidateId)->lockForUpdate()->first();
                if (! $locked) return null;

                $eligible = $locked->status === 'cleanup_pending'
                    || ($locked->status === 'active' && $locked->expires_at !== null && now()->greaterThanOrEqualTo($locked->expires_at))
                    || ($locked->status === 'cleaning' && $locked->updated_at !== null && now()->subMinutes(10)->greaterThanOrEqualTo($locked->updated_at));
                if (! $eligible) return null;

                DB::table('storage_volume_reservations')->where('id', $candidateId)->update([
                    'status' => 'cleaning',
                    'updated_at' => now(),
                ]);

                return $locked;
            }, 3);

            if (! $reservation) continue;

            try {
                $volume = StorageVolume::query()->find((int) $reservation->storage_volume_id);
                if (! $volume) {
                    DB::table('storage_volume_reservations')->where('id', $candidateId)->delete();
                    $cleaned++;
                    continue;
                }

                if ($volume->driver === 'local') {
                    $localPath = $this->localVolumePath($volume, $reservation->object_key);
                    if (is_file($localPath) && ! @unlink($localPath)) {
                        throw new RuntimeException('حذف فایل رزرو منقضی‌شده از فضای محلی ناموفق بود.');
                    }
                } else {
                    $this->s3->delete($volume, $reservation->object_key);
                }

                DB::table('storage_volume_reservations')
                    ->where('id', $candidateId)
                    ->where('status', 'cleaning')
                    ->delete();
                $cleaned++;
            } catch (\Throwable $exception) {
                DB::table('storage_volume_reservations')
                    ->where('id', $candidateId)
                    ->where('status', 'cleaning')
                    ->update([
                        'status' => 'cleanup_pending',
                        'expires_at' => null,
                        'metadata' => json_encode([
                            'purpose' => 'managed_file_upload',
                            'cleanup_error' => mb_substr($exception->getMessage(), 0, 400),
                        ], JSON_THROW_ON_ERROR),
                        'updated_at' => now(),
                    ]);
                report($exception);
            }
        }

        return $cleaned;
    }

    private function selectVolumes(string $drive, int $bytes)
    {
        return StorageVolume::query()
            ->where('drive_key', $drive)
            ->where('is_active', true)
            ->where('status', 'healthy')
            ->where(fn ($q) => $q->whereNull('capacity_bytes')->orWhereRaw('(capacity_bytes - used_bytes) >= ?', [$bytes]))
            ->where(fn ($q) => $q->whereNull('max_file_bytes')->orWhere('max_file_bytes', '>=', $bytes))
            ->where(fn ($q) => $q->whereNull('file_limit')->orWhereRaw('object_count < file_limit'))
            ->orderBy('priority')
            ->orderBy('used_bytes')
            ->get();
    }

    private function localVolumePath(StorageVolume $volume, string $key): string
    {
        return StoragePath::localVolumePath($volume, $key);
    }

    private function writeToVolume(StorageVolume $volume, string $key, string $localPath, ?string $sha256 = null): void
    {
        if ($volume->driver === 'local') {
            $target = $this->localVolumePath($volume, $key);
            if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0750, true) && ! is_dir(dirname($target))) {
                throw new RuntimeException('ساخت مسیر فایل روی فضای محلی هاست ناموفق بود.');
            }
            $temporary = dirname($target).'/.farast-upload-'.Str::uuid().'.tmp';
            try {
                if (! copy($localPath, $temporary)) throw new RuntimeException('کپی فایل موقت روی فضای محلی هاست ناموفق بود.');
                if (! rename($temporary, $target)) throw new RuntimeException('ثبت اتمیک فایل روی فضای محلی هاست ناموفق بود.');
            } finally {
                if (is_file($temporary)) @unlink($temporary);
            }
            return;
        }
        if ($volume->driver !== 's3') throw new RuntimeException('آداپتور این نوع سرویس هنوز نصب نشده است.');
        $this->s3->putFile($volume, $key, $localPath, $sha256);
    }

    private function verifyWrittenObject(StorageVolume $volume, string $key, string $expectedChecksum, int $expectedSize): void
    {
        if ($volume->driver === 's3') {
            // The S3 PUT includes our SHA-256 as object metadata. A single HEAD
            // verifies stored length and signed metadata without reading the full
            // object back and paying source egress a second time.
            $remote = $this->s3->headObject($volume, $key);
            if ((int) $remote['size_bytes'] !== $expectedSize
                || ! hash_equals($expectedChecksum, (string) $remote['sha256'])) {
                throw new RuntimeException('اندازه یا SHA-256 ثبت‌شده در Metadata فایل پس از آپلود با نسخه اصلی مطابقت ندارد.');
            }

            return;
        }

        $temporary = tempnam(sys_get_temp_dir(), 'farast-storage-verify');
        if (! is_string($temporary)) {
            throw new RuntimeException('ساخت فایل موقت برای تأیید صحت آپلود ناموفق بود.');
        }

        try {
            $this->downloadTo($this->volumeDisk($volume), $key, $temporary);
            $actualChecksum = hash_file('sha256', $temporary);
            if (! is_string($actualChecksum)
                || ! hash_equals($expectedChecksum, $actualChecksum)
                || @filesize($temporary) !== $expectedSize) {
                throw new RuntimeException('Checksum یا اندازه فایل ذخیره‌شده با فایل اصلی مطابقت ندارد.');
            }
        } finally {
            @unlink($temporary);
        }
    }

    private function register(
        ?StorageVolume $volume,
        string $key,
        UploadedFile $file,
        string $checksum,
        string $classification,
        string $sourceModule,
        ?string $sourceType,
        ?int $sourceId,
        ?int $productId,
        string $visibility,
        string $status,
        array $metadata = []
    ): array {
        return DB::transaction(function () use ($volume, $key, $file, $checksum, $classification, $sourceModule, $sourceType, $sourceId, $productId, $visibility, $status, $metadata): array {
            $disk = $volume ? $this->volumeDisk($volume) : 'private';
            $record = StorageManagedFile::create([
                'storage_volume_id' => $volume?->id,
                'drive_key' => $classification === self::CRITICAL ? 'iran_primary' : 'foreign_primary',
                'file_key' => $key,
                'file_key_hash' => hash('sha256', $key),
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getMimeType(),
                'size_bytes' => (int) $file->getSize(),
                'checksum' => $checksum,
                'classification' => $classification,
                'source_module' => $sourceModule,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'product_id' => $productId,
                'visibility' => $visibility,
                'status' => $status,
                'metadata' => array_merge($metadata, ['disk' => $disk, 'original_extension' => $file->getClientOriginalExtension(), 'reference_pending' => true]),
            ]);

            if ($volume) {
                $volume->increment('used_bytes', (int) $file->getSize());
                $volume->increment('object_count');
            }

            return [
                'managed_file_id' => $record->id,
                'disk' => $disk,
                'path' => $key,
                'volume_id' => $volume?->id,
                'size_bytes' => (int) $file->getSize(),
                'mime' => $file->getMimeType(),
                'sha256' => $checksum,
                'status' => $status,
            ];
        });
    }
}