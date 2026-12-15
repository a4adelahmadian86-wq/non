<?php

namespace App\Services\Storage;

use App\Models\StorageVolume;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Files.ir is a REST drive API, not an S3 endpoint.
 *
 * API contract is intentionally isolated here. The documented /uploads,
 * /file-entries/{id}, /file-entries/delete, /user/space-usage and
 * /me/workspaces endpoints are used; no undocumented chunk protocol is assumed.
 */
class FilesIrAdapter
{
    public function __construct(private readonly ?Client $clientOverride = null) {}

    private function client(StorageVolume $volume): Client
    {
        $credentials = (array) $volume->credentials;
        $token = trim((string) ($credentials['api_key'] ?? ''));
        $base = rtrim((string) ($volume->endpoint ?: 'https://my.files.ir/api/v1'), '/');
        $parsed = parse_url($base);

        if ($token === '' || ! is_array($parsed)
            || strtolower((string) ($parsed['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parsed['host'] ?? '')) !== 'my.files.ir'
            || (isset($parsed['port']) && (int) $parsed['port'] !== 443)
            || rtrim((string) ($parsed['path'] ?? ''), '/') !== '/api/v1'
            || isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['query']) || isset($parsed['fragment'])) {
            throw new RuntimeException('تنظیمات امن Files.ir ناقص یا نامعتبر است؛ HTTPS، دامنه رسمی API و API Key را بررسی کنید.');
        }

        if ($this->clientOverride !== null) return $this->clientOverride;

        return new Client([
            'base_uri' => $base.'/',
            'connect_timeout' => max(1, (int) config('storage_management.health.connect_timeout', 8)),
            'timeout' => max(10, (int) config('storage_management.health.request_timeout', 300)),
            'http_errors' => false,
            'verify' => true,
            'allow_redirects' => false,
            'headers' => [
                'Authorization' => 'Bearer '.$token,
                'Accept' => 'application/json, application/octet-stream',
            ],
        ]);
    }

    /**
     * Verify that the configured API key can access the selected workspace.
     * This is intentionally read-only and suitable for scheduled health checks.
     */
    public function probe(StorageVolume $volume): array
    {
        $response = $this->request($volume, 'GET', 'me/workspaces');
        $body = $response->getBody();
        $payload = json_decode((string) $body, true);
        $body->close();

        if (! is_array($payload)) {
            throw new RuntimeException('پاسخ فهرست Workspaceهای Files.ir قابل تفسیر نیست.');
        }

        $expectedId = $this->workspaceId($volume);
        $workspace = $payload['workspace'] ?? null;
        $workspaces = $payload['workspaces'] ?? $payload['data'] ?? [];
        if (! is_array($workspaces)) $workspaces = [];
        if (is_array($workspace) && (string) ($workspace['id'] ?? '') === (string) $expectedId) {
            return ['account_access' => true, 'workspace_access' => true];
        }

        foreach ($workspaces as $candidate) {
            if (is_array($candidate) && (string) ($candidate['id'] ?? '') === (string) $expectedId) {
                return ['account_access' => true, 'workspace_access' => true];
            }
        }

        throw new RuntimeException('Workspace انتخاب‌شده در فهرست Workspaceهای قابل دسترس این API Key وجود ندارد.');
    }

    /**
     * Explicit admin-only write/read/delete verification. The probe object is
     * uniquely named and removed through the same managed object ledger.
     */
    public function probeWriteAccess(StorageVolume $volume): array
    {
        $access = $this->probe($volume);
        $key = '.farast-health/'.bin2hex(random_bytes(16)).'.txt';
        $payload = 'farast-storage-probe:'.bin2hex(random_bytes(16));
        $temporary = tempnam(sys_get_temp_dir(), 'farast-filesir-probe');

        if ($temporary === false) {
            throw new RuntimeException('ساخت فایل موقت برای آزمون Files.ir ممکن نشد.');
        }

        try {
            if (file_put_contents($temporary, $payload, LOCK_EX) === false) {
                throw new RuntimeException('نوشتن محتوای آزمایشی Files.ir ممکن نشد.');
            }

            $this->putFile($volume, $key, $temporary);
            $checksum = hash('sha256', $payload);
            $this->verifyUploadedObject($volume, $key, $checksum, strlen($payload));
            $this->delete($volume, $key);

            return $access + ['write' => true, 'read' => true, 'delete' => true];
        } catch (Throwable $exception) {
            try {
                $this->delete($volume, $key);
            } catch (Throwable $cleanupException) {
                report($cleanupException);
                throw new RuntimeException('آزمون Files.ir شکست خورد و پاک‌سازی فایل آزمایشی نیز تأیید نشد.', 0, $exception);
            }

            throw $exception;
        } finally {
            @unlink($temporary);
        }
    }

    private function workspaceId(StorageVolume $volume): int
    {
        $id = filter_var($volume->bucket, FILTER_VALIDATE_INT);
        if ($id === false || $id < 0) {
            throw new RuntimeException('شناسه Workspace در تنظیمات Files.ir معتبر نیست.');
        }

        return (int) $id;
    }

    private function request(StorageVolume $volume, string $method, string $path, array $options = [])
    {
        $credentials = (array) $volume->credentials;
        $options['allow_redirects'] = false;
        $options['headers'] = array_merge([
            'Authorization' => 'Bearer '.trim((string) ($credentials['api_key'] ?? '')),
            'Accept' => 'application/json, application/octet-stream',
        ], (array) ($options['headers'] ?? []));

        try {
            $response = $this->client($volume)->request($method, ltrim($path, '/'), $options);
        } catch (GuzzleException $exception) {
            $detail = $exception->getMessage();
            $apiKey = trim((string) data_get($volume->credentials, 'api_key', ''));
            if ($apiKey !== '') $detail = str_replace($apiKey, '[redacted]', $detail);
            throw new RuntimeException('ارتباط با Files.ir برقرار نشد: '.$detail, 0, $exception);
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            $bodyStream = $response->getBody();
            $body = (string) $bodyStream;
            $bodyStream->close();
            $detail = '';
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                $detail = (string) ($decoded['message'] ?? $decoded['error'] ?? '');
            }
            $apiKey = trim((string) data_get($volume->credentials, 'api_key', ''));
            if ($apiKey !== '') $detail = str_replace($apiKey, '[redacted]', $detail);
            throw new RuntimeException('Files.ir پاسخ HTTP '.$status.' برگرداند.'.($detail !== '' ? ' '.$detail : ''));
        }

        return $response;
    }

    private function objectRow(StorageVolume $volume, string $key): object
    {
        $key = StoragePath::normalizeObjectKey($key);
        $row = DB::table('storage_volume_objects')
            ->where('storage_volume_id', $volume->id)
            ->where('object_key_hash', hash('sha256', $key))
            ->first();

        if (! $row || ! hash_equals((string) $row->object_key, $key)) {
            throw new RuntimeException('شناسه فایل Files.ir برای این کلید در دفتر ثبت ذخیره‌سازی پیدا نشد.');
        }

        return $row;
    }


    private function findUploadedEntry(StorageVolume $volume, string $key, int $expectedSize): ?array
    {
        try {
            $response = $this->request($volume, 'GET', 'drive/file-entries', [
                'query' => [
                    'query' => basename($key),
                    'workspaceId' => $this->workspaceId($volume),
                    'perPage' => 50,
                ],
            ]);
            $responseBody = $response->getBody();
            $entries = json_decode((string) $responseBody, true);
            $responseBody->close();
            if (! is_array($entries)) return null;

            $matches = [];
            foreach ($entries as $entry) {
                if (! is_array($entry)
                    || ! is_numeric($entry['id'] ?? null)
                    || (string) ($entry['name'] ?? '') !== basename($key)
                    || (int) ($entry['file_size'] ?? -1) !== $expectedSize) {
                    continue;
                }

                // Some API responses expose a relative path. When present, it
                // must agree with the requested key; basename + size alone is
                // not sufficient to distinguish files in different folders.
                $remotePath = $entry['relativePath'] ?? $entry['relative_path'] ?? $entry['path'] ?? null;
                if (is_string($remotePath) && trim($remotePath) !== ''
                    && trim($remotePath, '/') !== ltrim($key, '/')) {
                    continue;
                }

                $matches[] = $entry;
            }

            // A timed-out upload can be reconciled only when the listing yields
            // exactly one candidate. Never bind a managed key to an arbitrary
            // same-name, same-size object from another directory.
            return count($matches) === 1 ? $matches[0] : null;
        } catch (Throwable $exception) {
            report($exception);
        }

        return null;
    }

    public function putFile(StorageVolume $volume, string $key, string $localPath): void
    {
        $key = StoragePath::normalizeObjectKey($key);
        if (! is_file($localPath) || is_link($localPath)) {
            throw new RuntimeException('فایل مبدأ معتبر برای آپلود Files.ir وجود ندارد.');
        }

        $hash = hash('sha256', $key);
        if (DB::table('storage_volume_objects')->where('storage_volume_id', $volume->id)->where('object_key_hash', $hash)->exists()) {
            throw new RuntimeException('این کلید قبلاً در نگاشت Files.ir ثبت شده است؛ کلید جدید بسازید.');
        }

        $stream = fopen($localPath, 'rb');
        if (! is_resource($stream)) {
            throw new RuntimeException('فایل مبدأ برای آپلود Files.ir قابل خواندن نیست.');
        }

        $expectedSize = (int) filesize($localPath);
        $entry = null;
        $uploadFailure = null;
        try {
            $response = $this->request($volume, 'POST', 'uploads', [
                'timeout' => max(300, (int) config('storage_management.filesir.upload_timeout', 1800)),
                'multipart' => [
                    ['name' => 'file', 'contents' => $stream, 'filename' => basename($key)],
                    ['name' => 'workspaceId', 'contents' => (string) $this->workspaceId($volume)],
                    ['name' => 'relativePath', 'contents' => ltrim($key, '/')],
                ],
            ]);
            $responseBody = $response->getBody();
            $payload = json_decode((string) $responseBody, true);
            $responseBody->close();
            $entry = is_array($payload) ? ($payload['fileEntry'] ?? null) : null;
        } catch (Throwable $exception) {
            $uploadFailure = $exception;
        } finally {
            fclose($stream);
        }

        $entryId = is_array($entry) ? filter_var($entry['id'] ?? null, FILTER_VALIDATE_INT) : false;
        $remoteSize = is_array($entry) ? filter_var($entry['file_size'] ?? null, FILTER_VALIDATE_INT) : false;
        if (! is_array($entry) || $entryId === false || $entryId < 1
            || ($remoteSize !== false && $remoteSize !== $expectedSize)) {
            $entry = $this->findUploadedEntry($volume, $key, $expectedSize);
            $entryId = is_array($entry) ? filter_var($entry['id'] ?? null, FILTER_VALIDATE_INT) : false;
            $remoteSize = is_array($entry) ? filter_var($entry['file_size'] ?? null, FILTER_VALIDATE_INT) : false;
        }

        if (! is_array($entry) || $entryId === false || $entryId < 1
            || ($remoteSize !== false && $remoteSize !== $expectedSize)) {
            if ($uploadFailure !== null) throw $uploadFailure;
            throw new RuntimeException('پاسخ آپلود Files.ir فاقد شناسه معتبر یا اندازه منطبق فایل است.');
        }

        try {
            DB::table('storage_volume_objects')->insert([
                'storage_volume_id' => $volume->id,
                'object_key' => $key,
                'object_key_hash' => $hash,
                'remote_entry_id' => (string) $entryId,
                'size_bytes' => $expectedSize,
                'checksum' => hash_file('sha256', $localPath),
                'metadata' => json_encode([
                    'workspace_id' => $this->workspaceId($volume),
                    'remote_name' => (string) ($entry['name'] ?? basename($key)),
                    'remote_mime' => (string) ($entry['mime'] ?? 'application/octet-stream'),
                    'created_at' => $entry['created_at'] ?? null,
                ], JSON_UNESCAPED_SLASHES),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            try {
                $deleteResponse = $this->request($volume, 'POST', 'file-entries/delete', ['json' => ['entryIds' => [(string) $entryId], 'deleteForever' => true]]);
                $deleteResponse->getBody()->close();
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }
            throw $exception;
        }
    }

    public function verifyUploadedObject(StorageVolume $volume, string $key, string $expectedChecksum, int $expectedSize): void
    {
        $row = $this->objectRow($volume, $key);
        if ((int) $row->size_bytes !== $expectedSize) {
            throw new RuntimeException('اندازه ثبت‌شده فایل Files.ir با فایل مبدأ مطابقت ندارد.');
        }

        $temporary = tempnam(sys_get_temp_dir(), 'farast-filesir-verify');
        if (! is_string($temporary)) {
            throw new RuntimeException('ساخت فایل موقت برای تأیید Files.ir ناموفق بود.');
        }

        try {
            $this->downloadEntryTo($volume, (string) $row->remote_entry_id, $temporary);
            $actualSize = @filesize($temporary);
            $actualChecksum = @hash_file('sha256', $temporary);
            if ($actualSize !== $expectedSize || ! is_string($actualChecksum)
                || ! hash_equals(strtolower($expectedChecksum), strtolower($actualChecksum))) {
                throw new RuntimeException('تأیید کامل اندازه و SHA-256 فایل آپلودشده در Files.ir ناموفق بود.');
            }
        } finally {
            @unlink($temporary);
        }
    }

    private function downloadEntryTo(StorageVolume $volume, string $entryId, string $target, ?string $range = null): array
    {
        if (is_link($target)) throw new RuntimeException('مسیر مقصد دریافت فایل Files.ir پیوند نمادین است و ایمن نیست.');
        if (! ctype_digit($entryId) || (int) $entryId < 1) {
            throw new RuntimeException('شناسه فایل دوردست Files.ir نامعتبر است.');
        }

        $headers = [];
        if ($range !== null) {
            $headers['Range'] = $range;
        }

        $response = $this->request($volume, 'GET', 'file-entries/'.$entryId, [
            'headers' => $headers,
            'stream' => true,
            'timeout' => max(300, (int) config('storage_management.filesir.transfer_timeout', 1800)),
        ]);
        $body = $response->getBody();
        $output = fopen($target, $range === null ? 'wb' : 'c+b');
        if (! is_resource($output)) {
            $body->close();
            throw new RuntimeException('فایل مقصد برای دریافت Files.ir باز نشد.');
        }

        $bodyDetached = false;
        try {
            if ($range !== null && $response->getStatusCode() === 206) {
                [$expectedStart, $expectedEnd] = $this->parseRange($range);
                $contentRange = $response->getHeaderLine('Content-Range');
                if (! preg_match('/^bytes (\d+)-(\d+)\/(\d+|\*)$/', $contentRange, $rangeParts)
                    || (int) $rangeParts[1] !== $expectedStart
                    || (int) $rangeParts[2] !== $expectedEnd) {
                    throw new RuntimeException('پاسخ Range فایلز با محدوده درخواستی مطابقت ندارد.');
                }
                ftruncate($output, 0);
                rewind($output);
            } elseif ($range !== null && $response->getStatusCode() === 200) {
                // Range is not guaranteed by the published API. Stream and seek locally.
                [$start] = $this->parseRange($range);
                $skip = $start;
                while ($skip > 0 && ! $body->eof()) {
                    $chunk = $body->read(min(65536, $skip));
                    if ($chunk === '') break;
                    $skip -= strlen($chunk);
                }
                if ($skip !== 0) {
                    throw new RuntimeException('پاسخ Files.ir برای محدوده درخواستی کوتاه‌تر از انتظار بود.');
                }
            }

            $input = $body->detach();
            $bodyDetached = true;
            if (! is_resource($input)) {
                throw new RuntimeException('جریان فایل دریافتی از Files.ir معتبر نیست.');
            }
            try {
                $copied = stream_copy_to_stream($input, $output);
                if ($copied === false) {
                    throw new RuntimeException('جریان دریافت فایل از Files.ir ناقص بود.');
                }
            } finally {
                fclose($input);
            }
        } finally {
            if (! $bodyDetached) $body->close();
            fclose($output);
        }

        return ['status' => $response->getStatusCode(), 'bytes' => is_file($target) ? (int) filesize($target) : 0];
    }

    private function parseRange(string $range): array
    {
        if (! preg_match('/^bytes=(\d+)-(\d+)$/', $range, $matches)) {
            throw new RuntimeException('محدوده دریافت فایل نامعتبر است.');
        }

        return [(int) $matches[1], (int) $matches[2]];
    }

    public function exists(StorageVolume $volume, string $key): bool
    {
        try {
            $row = $this->objectRow($volume, $key);
        } catch (RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'در دفتر ثبت ذخیره‌سازی پیدا نشد')) return false;
            throw $exception;
        }

        // Use the documented binary GET endpoint; HEAD is not part of the published contract.
        try {
            $response = $this->request($volume, 'GET', 'file-entries/'.rawurlencode((string) $row->remote_entry_id), [
                'headers' => ['Range' => 'bytes=0-0'],
                'stream' => true,
            ]);
        } catch (RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'HTTP 404')) return false;
            if (str_contains($exception->getMessage(), 'HTTP 416') && (int) $row->size_bytes === 0) return true;
            throw $exception;
        }

        $status = $response->getStatusCode();
        $response->getBody()->close();

        return $status === 200 || $status === 206;
    }

    public function getContents(StorageVolume $volume, string $key): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'farast-filesir-read');
        if (! is_string($temporary)) throw new RuntimeException('ساخت فایل موقت برای دریافت Files.ir ناموفق بود.');
        try {
            $this->downloadTo($volume, $key, $temporary);
            $contents = file_get_contents($temporary);
            if ($contents === false) throw new RuntimeException('خواندن فایل دریافتی از Files.ir ناموفق بود.');
            return $contents;
        } finally {
            @unlink($temporary);
        }
    }

    public function downloadTo(StorageVolume $volume, string $key, string $target): void
    {
        $row = $this->objectRow($volume, $key);
        $this->downloadEntryTo($volume, (string) $row->remote_entry_id, $target);
    }

    public function size(StorageVolume $volume, string $key): int
    {
        return (int) $this->objectRow($volume, $key)->size_bytes;
    }

    public function streamRange(StorageVolume $volume, string $key, int $start, int $length, $output): void
    {
        if ($start < 0 || $length < 1 || ! is_resource($output)) {
            throw new RuntimeException('محدوده دریافت فایل نامعتبر است.');
        }

        $row = $this->objectRow($volume, $key);
        $end = min((int) $row->size_bytes - 1, $start + $length - 1);
        if ($start > $end) throw new RuntimeException('محدوده دریافت خارج از اندازه فایل است.');

        $temporary = tempnam(sys_get_temp_dir(), 'farast-filesir-range');
        if (! is_string($temporary)) throw new RuntimeException('ساخت فایل موقت محدوده Files.ir ناموفق بود.');
        try {
            $result = $this->downloadEntryTo($volume, (string) $row->remote_entry_id, $temporary, 'bytes='.$start.'-'.$end);
            $input = fopen($temporary, 'rb');
            if (! is_resource($input)) throw new RuntimeException('جریان فایل موقت محدوده Files.ir باز نشد.');
            try {
                $remaining = $end - $start + 1;
                while ($remaining > 0 && ! feof($input)) {
                    $chunk = fread($input, min(65536, $remaining));
                    if (! is_string($chunk) || $chunk === '') break;
                    $written = fwrite($output, $chunk);
                    if ($written !== strlen($chunk)) throw new RuntimeException('ارسال محدوده فایل Files.ir ناقص بود.');
                    $remaining -= strlen($chunk);
                }
                if ($remaining !== 0) throw new RuntimeException('دریافت محدوده فایل Files.ir ناقص بود.');
            } finally {
                fclose($input);
            }
        } finally {
            @unlink($temporary);
        }
    }

    public function delete(StorageVolume $volume, string $key): void
    {
        try {
            $row = $this->objectRow($volume, $key);
        } catch (RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'در دفتر ثبت ذخیره‌سازی پیدا نشد')) return;
            throw $exception;
        }

        try {
            $response = $this->request($volume, 'POST', 'file-entries/delete', [
                'json' => ['entryIds' => [(string) $row->remote_entry_id], 'deleteForever' => true],
            ]);
            $response->getBody()->close();
        } catch (RuntimeException $exception) {
            if (! str_contains($exception->getMessage(), 'HTTP 404')) throw $exception;
        }

        DB::table('storage_volume_objects')->where('id', $row->id)->delete();
    }

    public function inventory(StorageVolume $volume): array
    {
        $usage = $this->request($volume, 'GET', 'user/space-usage');
        $usageBody = $usage->getBody();
        $payload = json_decode((string) $usageBody, true);
        $usageBody->close();
        if (! is_array($payload) || ! is_numeric($payload['used'] ?? null)) {
            throw new RuntimeException('مصرف حساب Files.ir قابل دریافت یا تفسیر نیست.');
        }

        return [
            'used_bytes' => max(0, (int) $payload['used']),
            'provider_total_bytes' => is_numeric($payload['available'] ?? null) ? max(0, (int) $payload['available']) : null,
            'provider_remaining_bytes' => is_numeric($payload['remaining'] ?? null) ? max(0, (int) $payload['remaining']) : null,
            // The public API's space-usage endpoint does not expose a provider-wide object count.
            // Report only FARAST's mapped entries; the UI labels this source accordingly.
            'object_count' => (int) DB::table('storage_volume_objects')->where('storage_volume_id', $volume->id)->count(),
            'source' => 'filesir_account_usage_managed_index',
        ];
    }
}
