<?php

namespace App\Services;

use App\Models\StorageVolume;
use App\Services\Storage\S3CompatibleAdapter;
use Illuminate\Support\Carbon;
use RuntimeException;

class StorageConnectionService
{
    public function __construct(private readonly S3CompatibleAdapter $s3) {}

    /**
     * Verify a volume. Scheduled callers can set $skipInventory to avoid
     * inventory requests; Arvan may return native bucket metrics via HEAD.
     */
    public function verify(StorageVolume $volume, bool $refreshInventory = false, bool $skipInventory = false, bool $verifyWriteAccess = false): array
    {
        $inventory = null;
        $inventoryError = null;
        $lastInventoryAttempt = data_get($volume->metadata, 'inventory_attempted_at');
        $shouldRefreshInventory = ! $skipInventory && (
            $refreshInventory
            || ! $lastInventoryAttempt
            || Carbon::parse($lastInventoryAttempt)->lt(now()->subHours(6))
        );

        if ($volume->driver === 's3') {
            $result = $verifyWriteAccess
                ? $this->s3->probeWriteAccess($volume)
                : ($shouldRefreshInventory ? ['bucket_access' => true] : $this->s3->probe($volume));
            if ($shouldRefreshInventory) {
                try {
                    $inventory = $this->s3->inventory($volume);
                } catch (\Throwable $exception) {
                    $inventoryError = mb_substr($exception->getMessage(), 0, 400);
                    if ($refreshInventory) {
                        throw new RuntimeException('اتصال برقرار شد اما مجوز یا دریافت فهرست اشیای باکت ناموفق بود: '.$inventoryError, 0, $exception);
                    }
                }
            }
        } elseif ($volume->driver === 'local') {
            $root = storage_path('app/storage-volumes/'.$volume->id);
            if (is_link($root)) {
                throw new RuntimeException('مسیر ریشه فضای ذخیره‌سازی محلی پیوند نمادین است و ایمن نیست.');
            }
            if (! is_dir($root) && ! mkdir($root, 0750, true) && ! is_dir($root)) {
                throw new RuntimeException('ایجاد مسیر فضای ذخیره‌سازی محلی ممکن نشد.');
            }
            $probe = $root.'/.farast-health-'.bin2hex(random_bytes(12)).'.txt';
            $payload = 'farast-storage-probe:'.now()->toIso8601String();
            if (file_put_contents($probe, $payload, LOCK_EX) === false) throw new RuntimeException('نوشتن فایل آزمایشی ناموفق بود.');
            try {
                if (file_get_contents($probe) !== $payload) throw new RuntimeException('آزمون خواندن فایل ناموفق بود.');
            } finally {
                @unlink($probe);
            }
            $result = ['read' => true, 'write' => true, 'delete' => true];
            if ($shouldRefreshInventory) $inventory = $this->localInventory($root);
        } else {
            throw new RuntimeException('درایور این سرویس هنوز پشتیبانی نمی‌شود.');
        }

        $capabilities = array_merge((array) $volume->capabilities, $result);
        $metadata = (array) $volume->metadata;
        if ($shouldRefreshInventory) {
            $metadata['inventory_attempted_at'] = now()->toIso8601String();
            if ($inventory !== null) {
                $source = $inventory['source'] ?? 's3_list_objects_v2';
                $capabilities['list'] = in_array($source, ['s3_list_objects_v2', 'local_filesystem'], true);
                $capabilities['bucket_metrics'] = $source === 'arvan_bucket_metrics';
                $metadata['inventory_checked_at'] = now()->toIso8601String();
                $metadata['inventory_source'] = $source;
                $metadata['inventory_snapshot_used_bytes'] = (int) $inventory['used_bytes'];
                $metadata['inventory_snapshot_object_count'] = (int) $inventory['object_count'];
                unset($metadata['inventory_error']);
            } else {
                $capabilities['list'] = false;
                $capabilities['bucket_metrics'] = false;
                $metadata['inventory_error'] = $inventoryError ?: 'فهرست موجودی باکت دریافت نشد.';
                unset($metadata['inventory_source']);
            }
        }

        // A completed verification supersedes a previous connection error.
        // Keep the inventory error separate: it is recorded above and can still
        // make this volume unhealthy when a refresh was requested.
        if ($inventoryError === null) {
            unset($metadata['last_error'], $metadata['health_check_failures'], $metadata['health_check_next_at']);
        }

        $volume->forceFill([
            'status' => $shouldRefreshInventory && $inventoryError !== null ? 'error' : 'healthy',
            'last_checked_at' => now(),
            'last_success_at' => now(),
            'capabilities' => $capabilities,
            'used_bytes' => $inventory['used_bytes'] ?? $volume->used_bytes,
            'object_count' => $inventory['object_count'] ?? $volume->object_count,
            'metadata' => $metadata,
        ])->save();

        return $result;
    }

    /**
     * Refresh bucket inventory without changing connection health.
     *
     * Dashboard reads are observational: an inventory/ListBucket permission
     * failure must not overwrite a previously successful connection probe.
     */
    public function refreshInventorySnapshot(StorageVolume $volume): array
    {
        if ($volume->driver !== 's3') {
            throw new RuntimeException('به‌روزرسانی موجودی ارائه‌دهنده فقط برای اتصال‌های S3 پشتیبانی می‌شود.');
        }

        try {
            $inventory = $this->s3->inventory($volume);
        } catch (\\Throwable $exception) {
            // Merge into the latest row so a concurrent connection verification
            // cannot have its health metadata overwritten by this read-only task.
            $volume->refresh();
            $metadata = (array) $volume->metadata;
            $metadata['inventory_attempted_at'] = now()->toIso8601String();
            $metadata['inventory_error'] = mb_substr($exception->getMessage(), 0, 400);
            $volume->forceFill(['metadata' => $metadata])->save();
            throw $exception;
        }

        // Re-read after the network request and update only inventory fields.
        $volume->refresh();
        $metadata = (array) $volume->metadata;
        $source = $inventory['source'] ?? 's3_list_objects_v2';
        $metadata['inventory_attempted_at'] = now()->toIso8601String();
        $metadata['inventory_checked_at'] = now()->toIso8601String();
        $metadata['inventory_source'] = $source;
        $metadata['inventory_snapshot_used_bytes'] = (int) $inventory['used_bytes'];
        $metadata['inventory_snapshot_object_count'] = (int) $inventory['object_count'];
        unset($metadata['inventory_error']);

        $capabilities = (array) $volume->capabilities;
        $capabilities['list'] = $source === 's3_list_objects_v2';
        $capabilities['bucket_metrics'] = $source === 'arvan_bucket_metrics';

        $volume->forceFill([
            'used_bytes' => (int) $inventory['used_bytes'],
            'object_count' => (int) $inventory['object_count'],
            'capabilities' => $capabilities,
            'metadata' => $metadata,
            // Preserve status, last_checked_at, last_success_at and last_error.
        ])->save();

        return $inventory;
    }

    private function localInventory(string $root): array
    {
        $count = 0;
        $bytes = 0;
        if (! is_dir($root)) return ['object_count' => 0, 'used_bytes' => 0, 'source' => 'local_filesystem'];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->isLink()) continue;

            $name = $file->getFilename();
            $isTemporary = str_starts_with($name, '.farast-health-')
                || str_starts_with($name, '.farast-upload-')
                || str_starts_with($name, '.farast-transfer-');
            if ($isTemporary) {
                // A process can be terminated between creating and renaming a temp file.
                // Keep recent in-flight writes safe; reclaim abandoned artifacts after one hour.
                if ($file->getMTime() < now()->subHour()->timestamp) {
                    @unlink($file->getPathname());
                }
                continue;
            }

            $count++;
            $bytes += $file->getSize();
        }
        return ['object_count' => $count, 'used_bytes' => $bytes, 'source' => 'local_filesystem'];
    }
}
