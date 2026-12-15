<?php

namespace App\Services;

use App\Models\StorageVolume;
use App\Services\Storage\S3CompatibleAdapter;
use App\Services\Storage\FilesIrAdapter;
use Illuminate\Support\Carbon;
use RuntimeException;

class StorageConnectionService
{
    private readonly FilesIrAdapter $filesIr;

    public function __construct(private readonly S3CompatibleAdapter $s3, ?FilesIrAdapter $filesIr = null)
    {
        $this->filesIr = $filesIr ?? new FilesIrAdapter();
    }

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
            // Verify connectivity independently from optional inventory access.
            // A denied ListBucket/metrics request must not mark a working bucket offline.
            $result = $verifyWriteAccess
                ? $this->s3->probeWriteAccess($volume)
                : $this->s3->probe($volume);
            if ($shouldRefreshInventory) {
                try {
                    $inventory = $this->s3->inventory($volume);
                } catch (\Throwable $exception) {
                    $inventoryError = mb_substr($exception->getMessage(), 0, 400);
                }
            }
        } elseif ($volume->driver === 'files_ir') {
            if ($verifyWriteAccess) {
                $result = $this->filesIr->probe($volume);
            } else {
                // Scheduled health checks must not create billable test uploads.
                // Reuse the last successful full write/delete probe and verify
                // current authenticated read/quota access instead.
                $result = [
                    'read' => true,
                    'write' => (bool) data_get($volume->capabilities, 'write', false),
                    'delete' => (bool) data_get($volume->capabilities, 'delete', false),
                ];
                if (! $result['write'] || ! $result['delete']) {
                    throw new RuntimeException('برای فعال‌سازی Files.ir ابتدا آزمون کامل نوشتن و حذف را از پنل مدیریت اجرا کنید.');
                }
            }
            // Files.ir exposes an authoritative account quota endpoint. This is
            // required for health/capacity; the optional file listing supplies
            // object counts and must not be mistaken for a complete inventory
            // when the provider truncates its response.
            $usage = $this->filesIr->spaceUsage($volume);
            $inventory = [
                'used_bytes' => $usage['used_bytes'],
                'object_count' => $volume->object_count,
                'source' => 'files_ir_space_usage',
                'complete' => true,
            ];
            if ($shouldRefreshInventory) {
                try {
                    $listed = $this->filesIr->inventory($volume);
                    if (! ($listed['complete'] ?? false)) {
                        $inventoryError = 'فهرست Files.ir بیش از سقف صفحه‌بندی دریافت می‌شود و موجودی کامل نیست.';
                    } else {
                        $inventory = array_merge($listed, ['used_bytes' => $usage['used_bytes']]);
                    }
                } catch (\Throwable $exception) {
                    $inventoryError = mb_substr($exception->getMessage(), 0, 400);
                }
            }
            $volume->capacity_bytes = $usage['capacity_bytes'];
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
                $capabilities['list'] = in_array($source, ['s3_list_objects_v2', 'local_filesystem'], true)
                    || ($source === 'files_ir_file_entries' && (bool) ($inventory['complete'] ?? false));
                $capabilities['bucket_metrics'] = $source === 'arvan_bucket_metrics';
                $metadata['inventory_checked_at'] = now()->toIso8601String();
                $metadata['inventory_source'] = $source;
                $metadata['inventory_snapshot_used_bytes'] = (int) $inventory['used_bytes'];
                if (isset($inventory['object_count'])) {
                    $metadata['inventory_snapshot_object_count'] = (int) $inventory['object_count'];
                }
                if ($inventoryError !== null) {
                    $metadata['inventory_error'] = $inventoryError;
                } else {
                    unset($metadata['inventory_error']);
                }
            } else {
                $capabilities['list'] = false;
                $capabilities['bucket_metrics'] = false;
                $metadata['inventory_error'] = $inventoryError ?: 'فهرست موجودی باکت دریافت نشد.';
                unset($metadata['inventory_source']);
            }
        }

        // The connection probe succeeded. Inventory/list permission is tracked
        // independently and must never downgrade the verified connection health.
        unset($metadata['last_error'], $metadata['health_check_failures'], $metadata['health_check_next_at']);

        $volume->forceFill([
            'status' => 'healthy',
            'last_checked_at' => now(),
            'last_success_at' => now(),
            'capabilities' => $capabilities,
            'used_bytes' => $inventory['used_bytes'] ?? $volume->used_bytes,
            'object_count' => $inventory['object_count'] ?? $volume->object_count,
            'metadata' => $metadata,
        ])->save();

        if ($shouldRefreshInventory) {
            $result['inventory_refreshed'] = $inventory !== null;
            $result['inventory_error'] = $inventoryError;
        }

        return $result;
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
