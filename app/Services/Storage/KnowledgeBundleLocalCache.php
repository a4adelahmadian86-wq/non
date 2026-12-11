<?php

namespace App\Services\Storage;

use Closure;
use RuntimeException;
use Throwable;

/**
 * A bounded, host-local cache for encrypted knowledge objects.
 *
 * Only ciphertext is persisted. Approval, source, volume, and object metadata
 * are revalidated by ProductKnowledgeBundleReader on every read.
 */
class KnowledgeBundleLocalCache
{
    public function get(string $identity, string $expectedSha256, Closure $loader): string
    {
        $expectedSha256 = strtolower(trim($expectedSha256));
        if (! preg_match('/^[a-f0-9]{64}$/', $expectedSha256)) {
            return $this->loadVerified($expectedSha256, $loader);
        }

        $directory = (string) config('storage_management.knowledge.local_cache.directory');
        if (! $this->ensureDirectory($directory)) {
            return $this->loadVerified($expectedSha256, $loader);
        }

        $cachePath = $directory.'/'.hash('sha256', $identity."\0".$expectedSha256).'.bin';
        if ($cached = $this->readCached($cachePath, $expectedSha256)) {
            return $cached;
        }

        // Cache misses are serialized with one host-local lock. Cache hits remain lock-free.
        // This avoids duplicate S3 downloads without requiring Redis or another dependency.
        $lockPath = $directory.'/.cache.lock';
        if (is_link($lockPath)) {
            return $this->loadVerified($expectedSha256, $loader);
        }
        $lockHandle = @fopen($lockPath, 'c');
        if (! is_resource($lockHandle)) {
            return $this->loadVerified($expectedSha256, $loader);
        }

        @chmod($lockPath, 0600);
        if (! @flock($lockHandle, LOCK_EX)) {
            fclose($lockHandle);
            return $this->loadVerified($expectedSha256, $loader);
        }

        try {
            if ($cached = $this->readCached($cachePath, $expectedSha256)) {
                return $cached;
            }

            $payload = $this->loadVerified($expectedSha256, $loader);
            $this->writeCached($cachePath, $payload);
            $this->prune($directory);

            return $payload;
        } finally {
            @flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function loadVerified(string $expectedSha256, Closure $loader): string
    {
        $payload = $loader();
        if (! is_string($payload) || ! hash_equals($expectedSha256, hash('sha256', $payload))) {
            throw new RuntimeException('checksum بسته دانش دریافتی با مقدار ثبت‌شده مطابقت ندارد.');
        }

        return $payload;
    }

    private function ensureDirectory(string $directory): bool
    {
        if ($directory === '' || is_link($directory)) {
            return false;
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            return false;
        }

        if (! is_dir($directory) || ! is_writable($directory) || is_link($directory)) {
            return false;
        }
        @chmod($directory, 0700);

        return true;
    }

    private function readCached(string $path, string $expectedSha256): ?string
    {
        if (! is_file($path) || is_link($path)) {
            return null;
        }

        $ttl = max(300, min(604800, (int) config('storage_management.knowledge.local_cache.ttl_seconds', 86400)));
        $modifiedAt = @filemtime($path);
        if (! is_int($modifiedAt) || $modifiedAt < time() - $ttl) {
            @unlink($path);
            return null;
        }

        $maxBytes = max(1, (int) config('storage_management.knowledge.local_cache.max_bytes', 134217728));
        $size = @filesize($path);
        if (! is_int($size) || $size > $maxBytes) {
            @unlink($path);
            return null;
        }

        $payload = @file_get_contents($path);
        if (! is_string($payload) || ! hash_equals($expectedSha256, hash('sha256', $payload))) {
            @unlink($path);
            return null;
        }

        @touch($path);

        return $payload;
    }

    private function writeCached(string $path, string $payload): void
    {
        $maxBytes = max(1, (int) config('storage_management.knowledge.local_cache.max_bytes', 134217728));
        if (strlen($payload) > $maxBytes) {
            return;
        }

        $directory = dirname($path);
        $temporary = @tempnam($directory, '.knowledge-cache-');
        if (! is_string($temporary)) {
            return;
        }

        try {
            $written = @file_put_contents($temporary, $payload, LOCK_EX);
            if (! is_int($written) || $written !== strlen($payload)) {
                return;
            }
            @chmod($temporary, 0600);
            if (! @rename($temporary, $path)) {
                return;
            }
            @chmod($path, 0600);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function prune(string $directory): void
    {
        try {
            $maxBytes = max(1, (int) config('storage_management.knowledge.local_cache.max_bytes', 134217728));
            $ttl = max(300, min(604800, (int) config('storage_management.knowledge.local_cache.ttl_seconds', 86400)));
            $files = [];
            $totalBytes = 0;

            foreach (glob($directory.'/*.bin') ?: [] as $path) {
                if (! is_file($path) || is_link($path)) {
                    continue;
                }
                $modifiedAt = @filemtime($path);
                $size = @filesize($path);
                if (! is_int($modifiedAt) || ! is_int($size) || $modifiedAt < time() - $ttl) {
                    @unlink($path);
                    continue;
                }
                $files[] = ['path' => $path, 'modified_at' => $modifiedAt, 'size' => $size];
                $totalBytes += $size;
            }

            usort($files, static fn (array $a, array $b): int => $a['modified_at'] <=> $b['modified_at']);
            foreach ($files as $file) {
                if ($totalBytes <= $maxBytes) {
                    break;
                }
                if (@unlink($file['path'])) {
                    $totalBytes -= $file['size'];
                }
            }
        } catch (Throwable) {
            // Cache maintenance is best-effort; the encrypted source remains authoritative.
        }
    }
}
