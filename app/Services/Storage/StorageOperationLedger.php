<?php

namespace App\Services\Storage;

use App\Models\StorageVolume;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class StorageOperationLedger
{
    private const TABLE = 'storage_volume_usage_monthly';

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

        DB::table(self::TABLE)->insertOrIgnore(array_merge($identity, [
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
            'unknown_downloads' => 0, 'created_at' => now(), 'updated_at' => now(),
            'last_request_at' => now(),
        ]));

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
        $uploadBytes = in_array($method, ['PUT', 'POST'], true) ? $this->requestBodyBytes($body, $headers) : 0;
        if ($uploadBytes > 0) {
            $updates['upload_bytes'] = DB::raw('upload_bytes + '.$uploadBytes);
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
        ];
    }

    public function recordResponse(array $token, ResponseInterface $response): void
    {
        if (($token['method'] ?? null) !== 'GET') return;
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
    }

    public function recordFailure(array $token): void
    {
        try {
            DB::table(self::TABLE)
                ->where('storage_volume_id', $token['storage_volume_id'])
                ->where('usage_month', $token['usage_month'])
                ->where('connection_fingerprint', $token['connection_fingerprint'])
                ->increment('failed_requests', 1, ['updated_at' => now()]);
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
