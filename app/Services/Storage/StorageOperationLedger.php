<?php

namespace App\Services\Storage;

use App\Exceptions\StorageOperationBudgetExceededException;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class StorageOperationLedger
{
    private const TABLE = 'storage_volume_usage_monthly';

    private const ARVAN_REQUEST_LIMIT = 8000;
    private const ARVAN_CLEANUP_RESERVE = 500;
    private const ARVAN_MONTHLY_TRANSFER_LIMIT_BYTES = 16_000_000_000;
    private const ARVAN_MAX_BUNDLE_BYTES = 8 * 1024 * 1024;
    private const ARVAN_MAX_LIST_RESPONSE_BYTES = 4 * 1024 * 1024;

    public function recordRequest(StorageVolume $volume, string $method, string $key, array $query, mixed $body, array $headers): array
    {
        if (! $volume->exists || ! is_numeric($volume->getKey())) {
            throw new RuntimeException('ثبت عملیات S3 بدون شناسه پایدار حجم ذخیره‌سازی مجاز نیست.');
        }
        if (! Schema::hasTable(self::TABLE)) {
            throw new RuntimeException('دفتر ثبت مصرف S3 نصب نشده است؛ برای جلوگیری از درخواست ثبت‌نشده، عملیات راه دور متوقف شد. ابتدا مهاجرت‌های پایگاه داده را اجرا کنید.');
        }

        $method = strtoupper($method);
        $month = now()->utc()->format('Y-m');
        $fingerprint = $this->connectionFingerprint($volume);
        $endpoint = (string) ($volume->endpoint ?: data_get($volume->credentials, 'endpoint', ''));
        $endpointHost = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        $identity = [
            'storage_volume_id' => (int) $volume->getKey(),
            'usage_month' => $month,
            'connection_fingerprint' => $fingerprint,
        ];
        $isArvan = $this->isArvanKnowledgeVolume($volume);
        if ($isArvan && ! Schema::hasColumn(self::TABLE, 'reserved_download_bytes')) {
            throw new StorageOperationBudgetExceededException('مهاجرت سقف انتقال آروان نصب نشده است؛ درخواست S3 ارسال نشد.');
        }
        $expectedDownloadBytes = $isArvan && $method === 'GET'
            ? $this->expectedArvanDownloadBytes($volume, $key, $query, $headers)
            : 0;
        $uploadBytes = in_array($method, ['PUT', 'POST'], true) ? $this->requestBodyBytes($body, $headers) : 0;

        if ($isArvan && in_array($method, ['PUT', 'POST'], true)
            && $body !== null && $uploadBytes === 0
            && ! (is_string($body) && $body === '')) {
            throw new StorageOperationBudgetExceededException('اندازه بدنه درخواست آروان قابل محاسبه نیست؛ برای جلوگیری از عبور از سقف انتقال، درخواست ارسال نشد.');
        }

        $write = function () use (
            $volume, $method, $key, $query, $month, $fingerprint, $endpointHost,
            $identity, $isArvan, $expectedDownloadBytes, $uploadBytes
        ): array {
            $initialRow = [
                'volume_name' => mb_substr((string) $volume->name, 0, 191),
                'drive_key' => mb_substr((string) $volume->drive_key, 0, 64),
                'provider' => mb_substr(strtolower((string) $volume->provider), 0, 64),
                'endpoint_host' => mb_substr($endpointHost, 0, 255),
                'bucket' => mb_substr((string) $volume->bucket, 0, 255),
                'region' => mb_substr((string) $volume->region, 0, 64),
                'request_count' => 0, 'head_requests' => 0, 'get_requests' => 0,
                'list_requests' => 0, 'put_requests' => 0, 'post_requests' => 0,
                'delete_requests' => 0, 'other_requests' => 0, 'multipart_requests' => 0,
                'failed_requests' => 0, 'upload_bytes' => 0, 'download_bytes' => 0,
                'unknown_downloads' => 0,
                'created_at' => now(), 'updated_at' => now(), 'last_request_at' => now(),
            ];
            if (Schema::hasColumn(self::TABLE, 'reserved_download_bytes')) {
                $initialRow['reserved_download_bytes'] = 0;
            }
            DB::table(self::TABLE)->insertOrIgnore(array_merge($identity, $initialRow));

            if ($isArvan) {
                $rows = DB::table(self::TABLE)
                    ->where('drive_key', 'iran_primary')
                    ->where('provider', 'arvan')
                    ->where('bucket', 'farast-knowledge-ir')
                    ->where('usage_month', $month)
                    ->lockForUpdate()
                    ->get();

                $requestCount = (int) $rows->sum('request_count');
                $downloadedBytes = (int) $rows->sum('download_bytes');
                $reservedBytes = (int) $rows->sum('reserved_download_bytes');
                $uploadedBytes = (int) $rows->sum('upload_bytes');
                $unknownDownloads = (int) $rows->sum('unknown_downloads');

                if ($requestCount >= self::ARVAN_REQUEST_LIMIT
                    || ($requestCount >= self::ARVAN_REQUEST_LIMIT - self::ARVAN_CLEANUP_RESERVE && $method !== 'DELETE')) {
                    throw new StorageOperationBudgetExceededException('سقف داخلی FARAST برای درخواست‌های ماهانه آروان رسیده است؛ درخواست جدید پیش از ارسال متوقف شد. فقط پاک‌سازی DELETE تا سقف نهایی مجاز می‌ماند.');
                }

                if ($method === 'GET' && $unknownDownloads > 0) {
                    throw new StorageOperationBudgetExceededException('حجم یکی از دریافت‌های قبلی آروان نامشخص است؛ دریافت جدید تا رفع ابهام مصرف متوقف شد.');
                }

                if ($method !== 'DELETE'
                    && ($uploadedBytes + $downloadedBytes + $reservedBytes + $uploadBytes + $expectedDownloadBytes) > self::ARVAN_MONTHLY_TRANSFER_LIMIT_BYTES) {
                    throw new StorageOperationBudgetExceededException('سقف داخلی انتقال ماهانه آروان (۱۶ گیگابایت) پر شده است؛ درخواست پیش از ارسال متوقف شد.');
                }
            }

            $methodColumn = match ($method) {
                'HEAD' => 'head_requests', 'GET' => 'get_requests', 'PUT' => 'put_requests',
                'POST' => 'post_requests', 'DELETE' => 'delete_requests',
                default => 'other_requests',
            };
            $updates = [
                'request_count' => DB::raw('request_count + 1'),
                $methodColumn => DB::raw($methodColumn.' + 1'),
                'updated_at' => now(),
                'last_request_at' => now(),
            ];
            if ($method === 'GET' && $key === '') {
                $updates['list_requests'] = DB::raw('list_requests + 1');
            }
            if (array_key_exists('uploads', $query) || array_key_exists('uploadId', $query)) {
                $updates['multipart_requests'] = DB::raw('multipart_requests + 1');
            }
            if ($uploadBytes > 0) {
                $updates['upload_bytes'] = DB::raw('upload_bytes + '.$uploadBytes);
            }
            if ($expectedDownloadBytes > 0) {
                $updates['reserved_download_bytes'] = DB::raw('reserved_download_bytes + '.$expectedDownloadBytes);
            }
            $updated = DB::table(self::TABLE)->where($identity)->update($updates);
            if ($updated !== 1) {
                throw new RuntimeException('ثبت شمارنده عملیات S3 در دفتر مصرف ناموفق بود؛ درخواست راه دور ارسال نشد.');
            }

            return [
                'storage_volume_id' => (int) $volume->getKey(),
                'usage_month' => $month,
                'connection_fingerprint' => $fingerprint,
                'method' => $method,
                'arvan_budgeted' => $isArvan,
                'expected_download_bytes' => $expectedDownloadBytes,
            ];
        };

        if ($isArvan) {
            return DB::transaction(function () use ($volume, $write): array {
                // Serialize all requests for this dedicated bucket, including
                // requests made after credential rotation.
                DB::table('storage_volumes')
                    ->where('drive_key', 'iran_primary')
                    ->where('provider', 'arvan')
                    ->where('bucket', 'farast-knowledge-ir')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                return $write();
            });
        }

        return $write();
    }

    public function recordResponse(array $token, ResponseInterface $response): array
    {
        if (($token['method'] ?? null) !== 'GET') return $token;

        if (($token['arvan_budgeted'] ?? false) === true) {
            $expected = max(0, (int) ($token['expected_download_bytes'] ?? 0));
            $length = filter_var($response->getHeaderLine('Content-Length'), FILTER_VALIDATE_INT);
            $identity = [
                'storage_volume_id' => $token['storage_volume_id'],
                'usage_month' => $token['usage_month'],
                'connection_fingerprint' => $token['connection_fingerprint'],
            ];

            try {
                if ($expected < 1 || $length === false || $length < 0 || $length > $expected) {
                    $observed = $length !== false && $length >= 0 ? (int) $length : $expected;
                    DB::table(self::TABLE)->where($identity)->update([
                        'reserved_download_bytes' => DB::raw('CASE WHEN reserved_download_bytes >= '.$expected.' THEN reserved_download_bytes - '.$expected.' ELSE 0 END'),
                        'download_bytes' => DB::raw('download_bytes + '.$observed),
                        'unknown_downloads' => DB::raw('unknown_downloads + 1'),
                        'failed_requests' => DB::raw('failed_requests + 1'),
                        'updated_at' => now(),
                    ]);

                    throw new StorageOperationBudgetExceededException('پاسخ دریافت آروان اندازه قابل اتکا یا محدود به رزرو مصرف نداشت؛ بدنه پاسخ خوانده نشد و دریافت‌های بعدی متوقف می‌شوند.');
                }

                DB::table(self::TABLE)->where($identity)->update([
                    'reserved_download_bytes' => DB::raw('CASE WHEN reserved_download_bytes >= '.$expected.' THEN reserved_download_bytes - '.$expected.' ELSE 0 END'),
                    'download_bytes' => DB::raw('download_bytes + '.(int) $length),
                    'updated_at' => now(),
                ]);

                return array_merge($token, ['expected_download_bytes' => 0]);
            } catch (StorageOperationBudgetExceededException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                // Keep the reservation in place if accounting cannot be completed.
                // The next request then fails closed instead of spending untracked egress.
                report($exception);
                return $token;
            }
        }

        try {
            $length = filter_var($response->getHeaderLine('Content-Length'), FILTER_VALIDATE_INT);
            $query = DB::table(self::TABLE)
                ->where('storage_volume_id', $token['storage_volume_id'])
                ->where('usage_month', $token['usage_month'])
                ->where('connection_fingerprint', $token['connection_fingerprint']);
            if ($length !== false && $length >= 0) {
                $query->increment('download_bytes', (int) $length, ['updated_at' => now()]);
            } else {
                $query->increment('unknown_downloads', 1, ['updated_at' => now()]);
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return $token;
    }

    public function recordFailure(array $token): void
    {
        try {
            $identity = [
                'storage_volume_id' => $token['storage_volume_id'],
                'usage_month' => $token['usage_month'],
                'connection_fingerprint' => $token['connection_fingerprint'],
            ];
            $updates = [
                'failed_requests' => DB::raw('failed_requests + 1'),
                'updated_at' => now(),
            ];
            $reserved = max(0, (int) ($token['expected_download_bytes'] ?? 0));
            if (($token['arvan_budgeted'] ?? false) === true && $reserved > 0) {
                // A failed stream may already have transferred data; charge the
                // full reservation rather than assuming zero egress.
                $updates['reserved_download_bytes'] = DB::raw('CASE WHEN reserved_download_bytes >= '.$reserved.' THEN reserved_download_bytes - '.$reserved.' ELSE 0 END');
                $updates['download_bytes'] = DB::raw('download_bytes + '.$reserved);
            }
            DB::table(self::TABLE)->where($identity)->update($updates);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function requestBodyBytes(mixed $body, array $headers): int
    {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'content-length') {
                $length = filter_var($value, FILTER_VALIDATE_INT);
                if ($length !== false && $length >= 0) return (int) $length;
            }
        }
        if (is_string($body)) return strlen($body);
        if (is_resource($body)) {
            $stat = @fstat($body);
            $position = @ftell($body);
            if (is_array($stat) && isset($stat['size']) && is_int($position) && $stat['size'] >= $position) {
                return (int) ($stat['size'] - $position);
            }
        }
        return 0;
    }

    private function isArvanKnowledgeVolume(StorageVolume $volume): bool
    {
        return $volume->drive_key === 'iran_primary'
            && strtolower((string) $volume->provider) === 'arvan'
            && $volume->bucket === 'farast-knowledge-ir';
    }

    private function expectedArvanDownloadBytes(StorageVolume $volume, string $key, array $query, array $headers): int
    {
        if ($key === '' && array_key_exists('list-type', $query)) {
            return self::ARVAN_MAX_LIST_RESPONSE_BYTES;
        }
        if (str_starts_with($key, '.farast-health/')) {
            return 1024;
        }

        $managed = StorageManagedFile::query()
            ->where('storage_volume_id', $volume->getKey())
            ->where('drive_key', 'iran_primary')
            ->where('file_key', $key)
            ->where('source_module', 'ai-knowledge-bundle')
            ->where('visibility', 'private')
            ->where('status', 'active')
            ->first();

        $size = $managed ? (int) $managed->size_bytes : 0;
        if ($size < 1 || $size > self::ARVAN_MAX_BUNDLE_BYTES) {
            throw new StorageOperationBudgetExceededException('دریافت آروان فقط برای بسته دانش خصوصی ثبت‌شده با اندازه حداکثر ۸ مگابایت مجاز است.');
        }

        $range = null;
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'range') {
                $range = trim((string) $value);
                break;
            }
        }
        if ($range === null) return $size;

        if (! preg_match('/^bytes=(\\d+)-(\\d*)$/i', $range, $matches)) {
            throw new StorageOperationBudgetExceededException('محدوده دریافت آروان قابل محاسبه نیست؛ درخواست ارسال نشد.');
        }
        $start = (int) $matches[1];
        $end = $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1);
        if ($start >= $size || $end < $start) {
            throw new StorageOperationBudgetExceededException('محدوده دریافت آروان خارج از اندازه بسته دانش است.');
        }

        return $end - $start + 1;
    }

    private function connectionFingerprint(StorageVolume $volume): string
    {
        $credentials = (array) $volume->credentials;
        ksort($credentials);
        $identity = [
            'drive_key' => (string) $volume->drive_key,
            'driver' => (string) $volume->driver,
            'provider' => strtolower((string) $volume->provider),
            'region' => strtolower((string) $volume->region),
            'endpoint' => strtolower(rtrim(trim((string) $volume->endpoint), '/')),
            'bucket' => strtolower(trim((string) $volume->bucket)),
            'credentials_sha256' => hash('sha256', json_encode($credentials, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ];
        return hash('sha256', json_encode($identity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
