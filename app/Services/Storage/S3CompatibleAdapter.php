<?php

namespace App\Services\Storage;

use App\Models\StorageVolume;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

class S3CompatibleAdapter
{
    public function putFile(StorageVolume $volume, string $key, string $localPath): void
    {
        $size = (int) filesize($localPath);
        if ($size > 5 * 1024 * 1024 * 1024) {
            $this->multipartUpload($volume, $key, $localPath, $size);
            return;
        }

        $stream = fopen($localPath, 'rb');
        if (! is_resource($stream)) throw new RuntimeException('فایل مبدأ برای آپلود قابل خواندن نیست.');
        try {
            $this->request($volume, 'PUT', $key, [], $stream, 'UNSIGNED-PAYLOAD', [
                'Content-Length' => (string) $size,
                'Content-MD5' => base64_encode(md5_file($localPath, true)),
                'Content-Type' => mime_content_type($localPath) ?: 'application/octet-stream',
                'x-amz-meta-farast-sha256' => hash_file('sha256', $localPath),
            ]);
        } finally {
            fclose($stream);
        }
    }

    private function multipartUpload(StorageVolume $volume, string $key, string $localPath, int $size): void
    {
        $init = $this->request($volume, 'POST', $key, ['uploads' => ''], null, hash('sha256', ''), [
            'x-amz-meta-farast-sha256' => hash_file('sha256', $localPath),
        ]);
        $xml = simplexml_load_string((string) $init->getBody(), \SimpleXMLElement::class, LIBXML_NONET);
        $uploadId = $xml ? (string) ($xml->UploadId ?? '') : '';
        if ($uploadId === '') throw new RuntimeException('شناسه آپلود چندبخشی از سرویس‌دهنده دریافت نشد.');

        $stream = fopen($localPath, 'rb');
        if (! is_resource($stream)) throw new RuntimeException('فایل مبدأ برای آپلود چندبخشی قابل خواندن نیست.');
        $parts = [];
        $partSize = 64 * 1024 * 1024;
        try {
            $partNumber = 1;
            while (! feof($stream)) {
                if ($partNumber > 10000) throw new RuntimeException('تعداد بخش‌های آپلود از سقف S3 بیشتر شد.');
                $part = fread($stream, $partSize);
                if (! is_string($part) || $part === '') break;
                $partStream = fopen('php://temp', 'w+b');
                fwrite($partStream, $part);
                rewind($partStream);
                $response = $this->request($volume, 'PUT', $key, [
                    'partNumber' => (string) $partNumber,
                    'uploadId' => $uploadId,
                ], $partStream, 'UNSIGNED-PAYLOAD', [
                    'Content-Length' => (string) strlen($part),
                    'Content-MD5' => base64_encode(md5($part, true)),
                ]);
                fclose($partStream);
                $etag = trim((string) $response->getHeaderLine('ETag'), '"');
                if ($etag === '') throw new RuntimeException('ETag بخش آپلودشده دریافت نشد.');
                $parts[] = ['number' => $partNumber, 'etag' => $etag];
                $partNumber++;
            }
            if ($parts === []) throw new RuntimeException('فایل بکاپ خالی است.');
            $completion = '<CompleteMultipartUpload>'.implode('', array_map(
                fn ($part) => '<Part><PartNumber>'.$part['number'].'</PartNumber><ETag>'.htmlspecialchars('"'.$part['etag'].'"', ENT_XML1).'</ETag></Part>',
                $parts
            )).'</CompleteMultipartUpload>';
            $this->request($volume, 'POST', $key, ['uploadId' => $uploadId], $completion, hash('sha256', $completion), ['Content-Type' => 'application/xml']);
        } catch (\Throwable $exception) {
            try {
                $this->request($volume, 'DELETE', $key, ['uploadId' => $uploadId]);
            } catch (\Throwable $abortException) {
                report($abortException);
            }
            throw $exception;
        } finally {
            fclose($stream);
        }
    }

    public function putContents(StorageVolume $volume, string $key, string $contents): void
    {
        $this->request($volume, 'PUT', $key, [], $contents, hash('sha256', $contents));
    }

    /**
     * Upload a connection-probe object and return its exact S3 version ID when
     * bucket versioning is enabled, so cleanup removes the object version itself
     * instead of leaving a billable version behind a delete marker.
     */
    public function putProbeContents(StorageVolume $volume, string $key, string $contents): ?string
    {
        $response = $this->request($volume, 'PUT', $key, [], $contents, hash('sha256', $contents));
        $versionId = trim((string) $response->getHeaderLine('x-amz-version-id'));

        return $versionId !== '' ? $versionId : null;
    }

    public function deleteProbeContents(StorageVolume $volume, string $key, ?string $versionId): void
    {
        $query = $versionId !== null ? ['versionId' => $versionId] : [];
        $this->request($volume, 'DELETE', $key, $query);
    }

    public function getContents(StorageVolume $volume, string $key): string
    {
        $endpointHost = strtolower((string) parse_url((string) $volume->endpoint, PHP_URL_HOST));
        $options = $volume->drive_key === 'iran_primary'
            && strtolower((string) $volume->provider) === 'arvan'
            && str_ends_with($endpointHost, '.arvanstorage.ir')
            ? ['stream' => true]
            : [];

        return (string) $this->request($volume, 'GET', $key, [], null, 'UNSIGNED-PAYLOAD', [], $options)->getBody();
    }

    public function downloadTo(StorageVolume $volume, string $key, string $target): void
    {
        $response = $this->request($volume, 'GET', $key, [], null, 'UNSIGNED-PAYLOAD', [], ['stream' => true]);
        $input = $response->getBody()->detach();
        $output = fopen($target, 'wb');
        if (! is_resource($input) || ! is_resource($output)) {
            throw new RuntimeException('امکان ایجاد جریان دریافت فایل وجود ندارد.');
        }
        try {
            if (stream_copy_to_stream($input, $output) === false) {
                throw new RuntimeException('دریافت کامل فایل از فضای ذخیره‌سازی انجام نشد.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /**
     * Verify an upload using one metadata-only HEAD request. Downloading the
     * entire object after every upload doubles transfer and can consume the
     * source provider's free egress allowance.
     */
    public function verifyUploadedObject(StorageVolume $volume, string $key, string $expectedChecksum, int $expectedSize): void
    {
        $response = $this->request($volume, 'HEAD', $key);
        $actualSize = filter_var($response->getHeaderLine('Content-Length'), FILTER_VALIDATE_INT);
        $actualChecksum = strtolower(trim($response->getHeaderLine('x-amz-meta-farast-sha256')));
        if (! is_int($actualSize) || $actualSize !== $expectedSize
            || ! preg_match('/^[a-f0-9]{64}$/', $actualChecksum)
            || ! hash_equals(strtolower($expectedChecksum), $actualChecksum)) {
            throw new RuntimeException('اندازه یا checksum ثبت‌شده برای فایل آپلودشده با فایل مبدأ مطابقت ندارد.');
        }
    }

    /**
     * Low-cost connection check: verify authenticated bucket access without
     * creating, downloading, or deleting a probe object.
     */
    public function probe(StorageVolume $volume): array
    {
        $this->request($volume, 'HEAD', '');
        return ['bucket_access' => true];
    }

    /**
     * Verify the permissions required by FARAST before registering a knowledge
     * volume. The object is tiny, uniquely named, and deleted even when a
     * write/read verification fails. This is used only for explicit admin
     * connection checks, not scheduled health checks.
     */
    public function probeWriteAccess(StorageVolume $volume): array
    {
        $key = '.farast-health/'.bin2hex(random_bytes(16)).'.txt';
        $payload = 'farast-storage-probe:'.bin2hex(random_bytes(16));
        $versionId = null;
        $failure = null;

        try {
            $versionId = $this->putProbeContents($volume, $key, $payload);
            $actual = $this->getContents($volume, $key);
            if (! hash_equals($payload, $actual)) {
                throw new RuntimeException('آزمون خواندن پس از نوشتن در باکت ناموفق بود.');
            }
        } catch (\Throwable $exception) {
            $failure = $exception;
        }

        try {
            // DELETE is attempted even after an ambiguous PUT failure so a
            // successfully-created object is not knowingly left behind.
            $this->deleteProbeContents($volume, $key, $versionId);
        } catch (\Throwable $cleanupException) {
            if ($failure === null) {
                $failure = new RuntimeException('حذف فایل آزمایشی از باکت ناموفق بود؛ مجوز حذف را بررسی کنید. کلید باقی‌مانده: '.$key, 0, $cleanupException);
            } else {
                report($cleanupException);
                $failure = new RuntimeException($failure->getMessage().' پاک‌سازی فایل آزمایشی کامل نشد؛ کلید آن: '.$key, 0, $failure);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return ['bucket_access' => true, 'write' => true, 'read' => true, 'delete' => true];
    }

    public function size(StorageVolume $volume, string $key): int
    {
        $response = $this->request($volume, 'HEAD', $key);
        $length = filter_var($response->getHeaderLine('Content-Length'), FILTER_VALIDATE_INT);
        if (! is_int($length) || $length < 0) {
            throw new RuntimeException('اندازه فایل از فضای ذخیره‌سازی دریافت نشد.');
        }
        return $length;
    }

    public function streamRange(StorageVolume $volume, string $key, int $start, int $length, $output): void
    {
        if ($start < 0 || $length < 1 || ! is_resource($output)) {
            throw new RuntimeException('محدوده دریافت فایل نامعتبر است.');
        }
        $end = $start + $length - 1;
        $response = $this->request(
            $volume,
            'GET',
            $key,
            [],
            null,
            'UNSIGNED-PAYLOAD',
            ['Range' => 'bytes='.$start.'-'.$end],
            ['stream' => true]
        );
        $status = $response->getStatusCode();
        if (! in_array($status, [200, 206], true)) {
            throw new RuntimeException('پاسخ دریافت بخشی از فایل از فضای ذخیره‌سازی نامعتبر بود.');
        }
        $body = $response->getBody();
        if ($status === 206) {
            $contentRange = $response->getHeaderLine('Content-Range');
            if (! preg_match('/^bytes '.preg_quote((string) $start, '/').'-'.preg_quote((string) $end, '/').'\\/\\d+$/', $contentRange)) {
                throw new RuntimeException('محدوده پاسخ فضای ذخیره‌سازی با درخواست یکسان نیست.');
            }
        } else {
            // Some S3-compatible providers ignore Range. Fall back to a bounded
            // stream skip rather than buffering the entire object in memory.
            $skip = $start;
            while ($skip > 0 && ! $body->eof()) {
                $chunk = $body->read(min(65536, $skip));
                if ($chunk === '') break;
                $skip -= strlen($chunk);
            }
            if ($skip !== 0) throw new RuntimeException('پرش به محدوده درخواستی در فضای ذخیره‌سازی ناموفق بود.');
        }
        $remaining = $length;
        while ($remaining > 0 && ! $body->eof()) {
            $chunk = $body->read(min(65536, $remaining));
            if ($chunk === '') break;
            $written = 0;
            $chunkLength = strlen($chunk);
            while ($written < $chunkLength) {
                $count = fwrite($output, substr($chunk, $written));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('ارسال بخشی از فایل PDF ناموفق بود.');
                }
                $written += $count;
            }
            if (function_exists('flush')) {
                flush();
            }
            $remaining -= $chunkLength;
        }
        if ($remaining !== 0) {
            throw new RuntimeException('دریافت بخشی از فایل از فضای ذخیره‌سازی ناقص بود.');
        }
    }

    public function exists(StorageVolume $volume, string $key): bool
    {
        try {
            $this->request($volume, 'HEAD', $key);
            return true;
        } catch (RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'HTTP 404')) return false;
            throw $exception;
        }
    }

    public function delete(StorageVolume $volume, string $key): void
    {
        $this->request($volume, 'DELETE', $key);
    }

    public function inventory(StorageVolume $volume): array
    {
        $endpointHost = strtolower((string) parse_url((string) $volume->endpoint, PHP_URL_HOST));
        if (str_ends_with($endpointHost, '.arvanstorage.ir')) {
            // Arvan/Ceph exposes authoritative bucket-wide usage, including
            // retained versions, in HEAD bucket response headers when requested.
            try {
                $head = $this->request($volume, 'HEAD', '', ['read-stats' => 'true']);
                $providerBytes = filter_var($head->getHeaderLine('x-rgw-bytes-used'), FILTER_VALIDATE_INT);
                $providerObjects = filter_var($head->getHeaderLine('x-rgw-object-count'), FILTER_VALIDATE_INT);
                if ($providerBytes !== false && $providerBytes >= 0
                    && $providerObjects !== false && $providerObjects >= 0) {
                    return [
                        'object_count' => $providerObjects,
                        'used_bytes' => $providerBytes,
                        'source' => 'arvan_bucket_metrics',
                    ];
                }
            } catch (\Throwable) {
                // Older S3-compatible gateways may not expose the Ceph metrics;
                // use a complete object listing rather than inventing values.
            }
        }

        $count = 0;
        $bytes = 0;
        $token = null;
        $seenTokens = [];
        $completed = false;

        for ($page = 0; $page < 10000; $page++) {
            $query = ['list-type' => '2', 'max-keys' => '1000'];
            if ($token !== null) $query['continuation-token'] = $token;
            $options = str_ends_with($endpointHost, '.arvanstorage.ir') ? ['stream' => true] : [];
            $xml = (string) $this->request($volume, 'GET', '', $query, null, 'UNSIGNED-PAYLOAD', [], $options)->getBody();
            $document = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if ($document === false) throw new RuntimeException('پاسخ فهرست اشیای S3 قابل پردازش نیست.');

            foreach ($document->xpath('//*[local-name()="Contents"]') ?: [] as $object) {
                $size = filter_var((string) ($object->Size ?? ''), FILTER_VALIDATE_INT);
                if ($size === false || $size < 0) {
                    throw new RuntimeException('اندازه یکی از اشیای باکت در پاسخ S3 معتبر نیست؛ موجودی ناقص ثبت نشد.');
                }
                $count++;
                $bytes += $size;
            }

            $truncatedNodes = $document->xpath('//*[local-name()="IsTruncated"]');
            if (! $truncatedNodes || ! isset($truncatedNodes[0])) {
                throw new RuntimeException('پاسخ فهرست اشیای S3 وضعیت کامل‌بودن صفحه را اعلام نکرد؛ موجودی ناقص ثبت نشد.');
            }
            $truncated = strtolower((string) $truncatedNodes[0]);
            if (! in_array($truncated, ['true', 'false'], true)) {
                throw new RuntimeException('وضعیت صفحه‌بندی فهرست اشیای S3 معتبر نیست؛ موجودی ناقص ثبت نشد.');
            }
            $next = $document->xpath('//*[local-name()="NextContinuationToken"]');
            $nextToken = $next && isset($next[0]) ? (string) $next[0] : null;
            if ($truncated !== 'true') {
                $completed = true;
                break;
            }
            if ($nextToken === null || $nextToken === '' || isset($seenTokens[$nextToken])) {
                throw new RuntimeException('صفحه‌بندی فهرست اشیای S3 ناقص یا نامعتبر است؛ موجودی ناقص ثبت نشد.');
            }
            $seenTokens[$nextToken] = true;
            $token = $nextToken;
        }

        if (! $completed) {
            throw new RuntimeException('تعداد صفحات موجودی باکت از حد ایمن عبور کرد؛ مجموع ناقص به‌عنوان موجودی واقعی ثبت نشد.');
        }

        return ['object_count' => $count, 'used_bytes' => $bytes, 'source' => 's3_list_objects_v2'];
    }
    private function request(
        StorageVolume $volume,
        string $method,
        string $key,
        array $query = [],
        mixed $body = null,
        ?string $payloadHash = null,
        array $extraHeaders = [],
        array $options = []
    ) {
        if ($key !== '') $key = StoragePath::normalizeObjectKey($key);

        $credentials = (array) ($volume->credentials ?? []);
        $accessKey = (string) ($credentials['key'] ?? '');
        $secretKey = (string) ($credentials['secret'] ?? '');
        $bucket = (string) ($volume->bucket ?: ($credentials['bucket'] ?? ''));
        $endpoint = rtrim((string) ($volume->endpoint ?: ($credentials['endpoint'] ?? '')), '/');
        $region = (string) ($volume->region ?: ($credentials['region'] ?? 'us-east-1'));

        $parsedEndpoint = parse_url($endpoint);
        if ($accessKey === '' || $secretKey === '' || $bucket === ''
            || ! is_array($parsedEndpoint)
            || strtolower((string) ($parsedEndpoint['scheme'] ?? '')) !== 'https'
            || empty($parsedEndpoint['host'])
            || isset($parsedEndpoint['user'])
            || isset($parsedEndpoint['pass'])
            || isset($parsedEndpoint['query'])
            || isset($parsedEndpoint['fragment'])) {
            throw new RuntimeException('اطلاعات دسترسی یا Endpoint امن S3 ناقص یا نامعتبر است.');
        }

        $pathStyle = (bool) ($credentials['use_path_style_endpoint'] ?? true);
        $base = parse_url($endpoint);
        $scheme = $base['scheme'] ?? 'https';
        $host = $base['host'] ?? '';
        $port = isset($base['port']) ? ':'.$base['port'] : '';
        $basePath = rtrim($base['path'] ?? '', '/');
        $objectPath = implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
        if ($pathStyle) {
            $uriPath = $basePath.'/'.rawurlencode($bucket).'/'.$objectPath;
        } else {
            $host = $bucket.'.'.$host;
            $uriPath = $basePath.'/'.$objectPath;
        }
        $uriPath = '/'.ltrim($uriPath, '/');
        $queryPairs = [];
        foreach ($query as $name => $value) $queryPairs[(string) $name] = (string) $value;
        ksort($queryPairs);
        $canonicalQuery = implode('&', array_map(
            fn ($k, $v) => rawurlencode($k).'='.rawurlencode($v),
            array_keys($queryPairs),
            array_values($queryPairs)
        ));
        $url = $scheme.'://'.$host.$port.$uriPath.($canonicalQuery !== '' ? '?'.$canonicalQuery : '');
        $now = now()->utc();
        $amzDate = $now->format('Ymd\THis\Z');
        $date = $now->format('Ymd');
        $payloadHash ??= hash('sha256', (string) $body);
        $headers = [
            'host' => $host.$port,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        if (! empty($credentials['session_token'])) $headers['x-amz-security-token'] = $credentials['session_token'];
        foreach ($extraHeaders as $name => $value) $headers[strtolower($name)] = trim((string) $value);
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) $canonicalHeaders .= $name.':'.$value."\n";
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalRequest = $method."\n".$uriPath."\n".$canonicalQuery."\n".$canonicalHeaders."\n".$signedHeaders."\n".$payloadHash;
        $scope = $date.'/'.$region.'/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n".$amzDate."\n".$scope."\n".hash('sha256', $canonicalRequest);
        $dateKey = hash_hmac('sha256', $date, 'AWS4'.$secretKey, true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', 's3', $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential='.$accessKey.'/'.$scope.', SignedHeaders='.$signedHeaders.', Signature='.$signature;
        $headers['accept'] = '*/*';

        try {
            $connectTimeout = max(1, (int) config('storage_management.health.connect_timeout', 8));
            $requestTimeout = max($connectTimeout, (int) config('storage_management.health.request_timeout', 300));
            $client = new Client([
                'connect_timeout' => $connectTimeout,
                'timeout' => $requestTimeout,
                'http_errors' => false,
                'verify' => true,
                // A redirect would forward a signed request to a different host.
                'allow_redirects' => false,
            ]);
            // Persist the attempt before network I/O. If the ledger cannot record it,
            // no metered S3 request is sent without accounting.
            $usageToken = app(StorageOperationLedger::class)->recordRequest($volume, $method, $key, $query, $body, $extraHeaders);
            $response = $client->request($method, $url, array_merge($options, ['headers' => $headers, 'body' => $body]));
        } catch (GuzzleException $exception) {
            if (isset($usageToken)) app(StorageOperationLedger::class)->recordFailure($usageToken);
            throw new RuntimeException('ارتباط با فضای ذخیره‌سازی برقرار نشد: '.$exception->getMessage(), 0, $exception);
        }
        $status = $response->getStatusCode();
        // Count response bytes for successful and failed GET attempts alike.
        app(StorageOperationLedger::class)->recordResponse($usageToken, $response);
        // A response has settled the reservation. If ledger reconciliation itself
        // failed, the reserved bytes remain in the database and keep future reads
        // blocked; do not attempt to release them a second time on HTTP errors.
        $usageToken['expected_download_bytes'] = 0;
        if ($status < 200 || $status >= 300) {
            app(StorageOperationLedger::class)->recordFailure($usageToken);
            throw new StorageHttpException($status, $response->getHeaderLine('Retry-After') ?: null);
        }
        return $response;
    }
}