<?php

namespace App\Services\Storage;

use App\Models\StorageVolume;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * Files.ir REST adapter.
 *
 * The provider's public OpenAPI contract documents multipart uploads and
 * binary downloads, but not resumable uploads or byte-range reads. This
 * adapter therefore makes no resumability/range guarantees.
 */
class FilesIrAdapter
{
    private readonly ClientInterface $client;

    public function __construct(?ClientInterface $client = null)
    {
        $this->client = $client ?? new Client([
            'connect_timeout' => max(1, (int) config('storage_management.health.connect_timeout', 8)),
            'timeout' => max(10, (int) config('storage_management.health.request_timeout', 300)),
            'http_errors' => false,
            'verify' => true,
            'allow_redirects' => false,
        ]);
    }

    public function putFile(StorageVolume $volume, string $key, string $localPath): void
    {
        $key = StoragePath::normalizeObjectKey($key);
        if (! is_file($localPath) || ! is_readable($localPath)) {
            throw new RuntimeException('فایل مبدأ برای ارسال به Files.ir قابل خواندن نیست.');
        }

        // Stable object keys make retries idempotent. If the previous request
        // reached Files.ir but its response was lost, verify and reuse that
        // exact object instead of creating a duplicate entry.
        $existing = $this->findEntry($volume, $key);
        if (! $existing && $this->findEntry($volume, $key, true)) {
            throw new RuntimeException('کلید مقصد Files.ir هنوز در زباله‌دان است؛ پیش از استفاده مجدد باید از پنل Files.ir بازیابی یا پاک‌سازی شود.');
        }
        if ($existing) {
            if ((int) ($existing['file_size'] ?? -1) !== (int) filesize($localPath)) {
                throw new RuntimeException('کلید مقصد Files.ir قبلاً با اندازه متفاوت استفاده شده است.');
            }
            $temporary = tempnam(sys_get_temp_dir(), 'farast-files-ir-idempotency-');
            if (! is_string($temporary)) throw new RuntimeException('ساخت فایل موقت برای بررسی آپلود تکراری ناموفق بود.');
            try {
                $this->downloadEntryTo($volume, $existing, $temporary);
                $sourceHash = hash_file('sha256', $localPath);
                $existingHash = hash_file('sha256', $temporary);
                if (! is_string($sourceHash) || ! is_string($existingHash) || ! hash_equals($sourceHash, $existingHash)) {
                    throw new RuntimeException('کلید مقصد Files.ir قبلاً با محتوای متفاوت استفاده شده است.');
                }
                return;
            } finally {
                @unlink($temporary);
            }
        }

        $stream = fopen($localPath, 'rb');
        if (! is_resource($stream)) {
            throw new RuntimeException('جریان فایل مبدأ برای Files.ir باز نشد.');
        }

        try {
            $credentials = $this->credentials($volume);
            $multipart = [[
                'name' => 'file',
                'contents' => $stream,
                'filename' => basename($key),
                'headers' => ['Content-Type' => mime_content_type($localPath) ?: 'application/octet-stream'],
            ], [
                'name' => 'relativePath',
                'contents' => '/'.$key,
            ]];

            if ($credentials['workspace_id'] > 0) {
                $multipart[] = ['name' => 'workspaceId', 'contents' => (string) $credentials['workspace_id']];
            }
            if ($credentials['parent_id'] > 0) {
                $multipart[] = ['name' => 'parentId', 'contents' => (string) $credentials['parent_id']];
            }

            $response = $this->request($volume, 'POST', '/uploads', ['multipart' => $multipart]);
            if ($response->getStatusCode() !== 201) {
                throw new RuntimeException('Files.ir فایل را با وضعیت مورد انتظار ایجاد نکرد.');
            }
            $payload = $this->json($response->getBody()->getContents());
            $entry = $payload['fileEntry'] ?? null;
            if (($payload['status'] ?? null) !== 'success'
                || ! is_array($entry)
                || (int) ($entry['id'] ?? 0) < 1
                || (int) ($entry['file_size'] ?? -1) !== (int) filesize($localPath)) {
                throw new RuntimeException('پاسخ ثبت فایل Files.ir ناقص است یا اندازه فایل مطابقت ندارد.');
            }
        } finally {
            fclose($stream);
        }
    }

    public function exists(StorageVolume $volume, string $key): bool
    {
        return $this->findEntry($volume, $key) !== null;
    }

    public function size(StorageVolume $volume, string $key): int
    {
        $entry = $this->findEntry($volume, $key);
        if (! $entry) {
            throw new RuntimeException('فایل موردنظر در Files.ir پیدا نشد.');
        }

        $size = filter_var($entry['file_size'] ?? null, FILTER_VALIDATE_INT);
        if ($size === false || $size < 0) {
            throw new RuntimeException('اندازه فایل از فهرست Files.ir قابل تأیید نیست.');
        }

        return $size;
    }

    public function downloadTo(StorageVolume $volume, string $key, string $target): void
    {
        $entry = $this->findEntry($volume, $key);
        if (! $entry) {
            throw new RuntimeException('فایل موردنظر برای دریافت از Files.ir پیدا نشد.');
        }

        $this->downloadEntryTo($volume, $entry, $target);
    }

    private function downloadEntryTo(StorageVolume $volume, array $entry, string $target): void
    {
        $targetStream = fopen($target, 'wb');
        if (! is_resource($targetStream)) {
            throw new RuntimeException('فایل مقصد برای دریافت از Files.ir باز نشد.');
        }

        try {
            $response = $this->request($volume, 'GET', '/file-entries/'.(int) $entry['id'], [
                'headers' => ['Accept' => 'application/octet-stream'],
            ]);
            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('دریافت فایل از Files.ir ناموفق بود.');
            }
            $body = $response->getBody();
            while (! $body->eof()) {
                $chunk = $body->read(65536);
                if ($chunk === '') break;
                $offset = 0;
                while ($offset < strlen($chunk)) {
                    $written = fwrite($targetStream, substr($chunk, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('نوشتن جریان دریافت‌شده از Files.ir روی فایل مقصد ناموفق بود.');
                    }
                    $offset += $written;
                }
            }
            fflush($targetStream);
        } finally {
            fclose($targetStream);
        }

        if (! is_file($target) || (int) filesize($target) !== (int) ($entry['file_size'] ?? -1)) {
            @unlink($target);
            throw new RuntimeException('اندازه فایل دریافت‌شده از Files.ir با فهرست سرویس‌دهنده مطابقت ندارد.');
        }
    }

    public function getContents(StorageVolume $volume, string $key): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'farast-files-ir-');
        if (! is_string($temporary)) {
            throw new RuntimeException('ساخت فایل موقت برای دریافت از Files.ir ناموفق بود.');
        }

        try {
            $this->downloadTo($volume, $key, $temporary);
            $contents = file_get_contents($temporary);
            if (! is_string($contents)) {
                throw new RuntimeException('خواندن محتوای دریافت‌شده از Files.ir ناموفق بود.');
            }

            return $contents;
        } finally {
            @unlink($temporary);
        }
    }

    public function delete(StorageVolume $volume, string $key): void
    {
        $entry = $this->findEntry($volume, $key);
        $alreadyTrashed = false;
        if (! $entry) {
            $entry = $this->findEntry($volume, $key, true);
            $alreadyTrashed = $entry !== null;
        }
        if (! $entry) {
            return;
        }

        $id = (string) (int) $entry['id'];
        if (! $alreadyTrashed) {
            $trashed = $this->request($volume, 'POST', '/file-entries/delete', [
                'json' => ['entryIds' => [$id], 'deleteForever' => 'false'],
            ]);
            $trashPayload = $this->json($trashed->getBody()->getContents());
            if (($trashPayload['status'] ?? null) !== 'success') {
                throw new RuntimeException('انتقال فایل Files.ir به زباله‌دان ناموفق بود.');
            }
        }

        $deleted = $this->request($volume, 'POST', '/file-entries/delete', [
            'json' => ['entryIds' => [$id], 'deleteForever' => 'true'],
        ]);
        $deletePayload = $this->json($deleted->getBody()->getContents());
        if (($deletePayload['status'] ?? null) !== 'success') {
            throw new RuntimeException('حذف نهایی فایل از Files.ir تأیید نشد.');
        }
        if ($this->findEntry($volume, $key) !== null || $this->findEntry($volume, $key, true) !== null) {
            throw new RuntimeException('فایل پس از درخواست حذف هنوز در فضای Files.ir قابل مشاهده است.');
        }
    }

    public function spaceUsage(StorageVolume $volume): array
    {
        $response = $this->request($volume, 'GET', '/user/space-usage');
        $payload = $this->json($response->getBody()->getContents());
        if (($payload['status'] ?? null) !== 'success'
            || ! is_numeric($payload['used'] ?? null)
            || (isset($payload['available']) && $payload['available'] !== null && ! is_numeric($payload['available']))) {
            throw new RuntimeException('پاسخ سهمیه فضای Files.ir معتبر نیست.');
        }

        return [
            'used_bytes' => max(0, (int) $payload['used']),
            'capacity_bytes' => isset($payload['available']) ? max(0, (int) $payload['available']) : null,
            'remaining_bytes' => isset($payload['remaining']) ? max(0, (int) $payload['remaining']) : null,
        ];
    }

    public function inventory(StorageVolume $volume): array
    {
        $credentials = $this->credentials($volume);
        $response = $this->request($volume, 'GET', '/drive/file-entries', [
            'query' => [
                'workspaceId' => $credentials['workspace_id'],
                'perPage' => 1000,
            ],
        ]);
        $entries = $this->json($response->getBody()->getContents());
        if (! array_is_list($entries)) {
            throw new RuntimeException('ساختار فهرست فایل‌های Files.ir با قرارداد API مطابقت ندارد.');
        }

        $bytes = 0;
        $count = 0;
        foreach ($entries as $entry) {
            if (! is_array($entry)
                || (int) ($entry['workspace_id'] ?? 0) !== $credentials['workspace_id']
                || ($entry['type'] ?? null) === 'folder'
                || ! empty($entry['deleted_at'])) {
                continue;
            }
            $size = filter_var($entry['file_size'] ?? null, FILTER_VALIDATE_INT);
            if ($size === false || $size < 0) {
                throw new RuntimeException('فهرست Files.ir شامل اندازه نامعتبر است؛ موجودی ناقص اعلام نشد.');
            }
            $bytes += $size;
            $count++;
        }

        return [
            'used_bytes' => $bytes,
            'object_count' => $count,
            'source' => 'files_ir_file_entries',
            'complete' => count($entries) < 1000,
        ];
    }

    public function probe(StorageVolume $volume): array
    {
        $source = tempnam(sys_get_temp_dir(), 'farast-files-ir-probe-');
        $target = tempnam(sys_get_temp_dir(), 'farast-files-ir-probe-read-');
        if (! is_string($source) || ! is_string($target)) {
            throw new RuntimeException('ساخت فایل آزمایشی Files.ir ناموفق بود.');
        }

        $key = 'farast-health/'.bin2hex(random_bytes(16)).'.txt';
        $payload = 'farast-files-ir-probe:'.bin2hex(random_bytes(16));
        file_put_contents($source, $payload, LOCK_EX);

        try {
            $this->putFile($volume, $key, $source);
            $this->downloadTo($volume, $key, $target);
            if (! hash_equals(hash('sha256', $payload), (string) hash_file('sha256', $target))) {
                throw new RuntimeException('آزمون checksum خواندن و نوشتن Files.ir ناموفق بود.');
            }
            $this->delete($volume, $key);
            return ['read' => true, 'write' => true, 'delete' => true];
        } catch (\Throwable $exception) {
            try {
                $this->delete($volume, $key);
            } catch (\Throwable $cleanupException) {
                report($cleanupException);
            }
            throw $exception;
        } finally {
            @unlink($source);
            @unlink($target);
        }
    }

    private function findEntry(StorageVolume $volume, string $key, bool $includeDeleted = false): ?array
    {
        $key = StoragePath::normalizeObjectKey($key);
        $credentials = $this->credentials($volume);
        $response = $this->request($volume, 'GET', '/drive/file-entries', [
            'query' => [
                'workspaceId' => $credentials['workspace_id'],
                'perPage' => 1000,
                'query' => basename($key),
                'deletedOnly' => $includeDeleted,
            ],
        ]);
        $entries = $this->json($response->getBody()->getContents());
        if (! array_is_list($entries)) {
            throw new RuntimeException('پاسخ جست‌وجوی فایل در Files.ir معتبر نیست.');
        }

        foreach ($entries as $entry) {
            if (! is_array($entry)
                || (int) ($entry['id'] ?? 0) < 1
                || ($entry['name'] ?? null) !== basename($key)
                || ($entry['type'] ?? null) === 'folder'
                || (int) ($entry['workspace_id'] ?? 0) !== $credentials['workspace_id']
                || (! $includeDeleted && ! empty($entry['deleted_at']))
                || ($includeDeleted && empty($entry['deleted_at']))) {
                continue;
            }
            return $entry;
        }

        return null;
    }

    private function credentials(StorageVolume $volume): array
    {
        $credentials = (array) ($volume->credentials ?? []);
        $token = trim((string) ($credentials['token'] ?? ''));
        $workspaceId = filter_var($credentials['workspace_id'] ?? 0, FILTER_VALIDATE_INT);
        $parentId = filter_var($credentials['parent_id'] ?? 0, FILTER_VALIDATE_INT);
        if ($token === '' || $workspaceId === false || $workspaceId < 0 || $parentId === false || $parentId < 0) {
            throw new RuntimeException('توکن یا شناسه فضای کاری Files.ir در تنظیمات رمزنگاری‌شده Volume ناقص است.');
        }

        return ['token' => $token, 'workspace_id' => $workspaceId, 'parent_id' => $parentId];
    }

    private function request(StorageVolume $volume, string $method, string $path, array $options = [])
    {
        $credentials = $this->credentials($volume);
        $baseUrl = rtrim((string) ($volume->endpoint ?: config('storage_management.files_ir.endpoint')), '/');
        $parsed = parse_url($baseUrl);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        if (! is_array($parsed)
            || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https'
            || ! ($host === 'files.ir' || str_ends_with($host, '.files.ir'))
            || isset($parsed['user']) || isset($parsed['pass'])
            || isset($parsed['query']) || isset($parsed['fragment'])) {
            throw new RuntimeException('نشانی API فایلز باید HTTPS و متعلق به دامنه Files.ir باشد.');
        }

        $headers = array_merge([
            'Authorization' => 'Bearer '.$credentials['token'],
            'Accept' => 'application/json',
        ], (array) ($options['headers'] ?? []));
        unset($options['headers']);
        try {
            $response = $this->client->request($method, $baseUrl.'/'.ltrim($path, '/'), array_merge($options, [
                'headers' => $headers,
                'http_errors' => false,
                'allow_redirects' => false,
                'verify' => true,
            ]));
        } catch (GuzzleException $exception) {
            throw new RuntimeException('ارتباط امن با Files.ir برقرار نشد ('.class_basename($exception).').', 0, $exception);
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new StorageHttpException($status, $response->getHeaderLine('Retry-After') ?: null);
        }

        return $response;
    }

    private function json(string $body): array
    {
        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('پاسخ JSON سرویس Files.ir قابل خواندن نیست.', 0, $exception);
        }
        if (! is_array($payload)) {
            throw new RuntimeException('پاسخ سرویس Files.ir ساختار معتبری ندارد.');
        }

        return $payload;
    }
}
