<?php

namespace App\Services;

use App\Models\StoreProductFile;
use App\Services\Storage\StorageManager;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** Keep the bytes being served identical to the bytes that passed verification. */
final class StoreFileSnapshot
{
    private function __construct(private ?string $path) {}

    public static function identity(StoreProductFile $file): array
    {
        return $file->only(['id', 'product_id', 'version', 'disk', 'path', 'sha256', 'size_bytes', 'mime', 'original_name']);
    }

    /** Probe remote objects without downloading entire books on each checkout. */
    public static function available(StorageManager $storage, StoreProductFile $file): bool
    {
        $disk = $file->disk ?: 'private';
        try {
            if (! $storage->exists($disk, $file->path)) {
                return false;
            }
            $bytes = $storage->size($disk, $file->path);
            if ($bytes <= 0 || ($file->size_bytes > 0 && $file->size_bytes !== $bytes)) {
                return false;
            }
            if ($file->sha256 && config("filesystems.disks.$disk.driver") === 'local') {
                $digest = Storage::disk($disk)->checksum($file->path, ['checksum_algo' => 'sha256']);

                return is_string($digest) && hash_equals($file->sha256, $digest);
            }

            return true;
        } catch (\Exception $error) {
            report($error);

            return false;
        }
    }

    public static function prepare(StorageManager $storage, StoreProductFile $file): self
    {
        $disk = $file->disk ?: 'private';
        abort_unless($storage->exists($disk, $file->path), 404, 'فایل پیدا نشد.');
        $path = tempnam(sys_get_temp_dir(), 'farast-store-');
        abort_if($path === false, 503, 'آماده‌سازی فایل ممکن نشد.');
        $copy = new self($path);
        try {
            $storage->downloadTo($disk, $file->path, $path);
            clearstatcache(true, $path);
            if ($file->sha256) {
                $digest = hash_file('sha256', $path);
                abort_unless(is_string($digest) && hash_equals($file->sha256, $digest), 409, 'محتوای فایل پس از اسکن یا ثبت سفارش تغییر کرده است.');
            } elseif ($file->size_bytes > 0) {
                abort_unless(filesize($path) === $file->size_bytes, 409, 'اندازه فایل با نسخه خریداری‌شده مطابقت ندارد.');
            }

            return $copy;
        } catch (\Throwable $error) {
            $copy->discard();
            throw $error;
        }
    }

    public function size(): int
    {
        return filesize($this->path);
    }

    public static function attachment(StoreProductFile $file): string
    {
        $name = trim(preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', '-', $file->original_name ?: basename($file->path)) ?? '');
        $name = in_array($name, ['', '.', '..'], true) ? 'download' : $name;
        $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '-', Str::ascii($name)) ?: 'download';

        return HeaderUtils::makeDisposition('attachment', $name, $fallback);
    }

    public function send(): void
    {
        try {
            readfile($this->path);
        } finally {
            $this->discard();
        }
    }

    public function discard(): void
    {
        if ($this->path !== null) {
            @unlink($this->path);
            $this->path = null;
        }
    }

    public function __destruct()
    {
        $this->discard();
    }
}
