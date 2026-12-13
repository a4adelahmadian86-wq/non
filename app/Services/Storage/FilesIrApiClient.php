<?php

namespace App\\Services\\Storage;

use Illuminate\\Http\\Client\\PendingRequest;
use Illuminate\\Http\\Client\\Response;
use Illuminate\\Support\\Facades\\Http;
use RuntimeException;
use Throwable;

/**
 * Isolated Files.ir API transport.
 *
 * The route map currently reflects the candidate REST contract found during
 * integration research. Keep this client out of the storage write path until
 * the provider's live OpenAPI contract and upload semantics are contract-tested.
 */
class FilesIrApiClient
{
    private const DEFAULT_BASE_URL = 'https://my.files.ir/api/v1';

    public function __construct(
        private readonly ?string $baseUrl = null,
        private readonly ?string $token = null,
        private readonly int $timeoutSeconds = 60,
    ) {}

    private function http(): PendingRequest
    {
        $base = rtrim((string) ($this->baseUrl ?: config('services.files_ir.base_url', self::DEFAULT_BASE_URL)), '/');
        $token = (string) ($this->token ?? config('services.files_ir.token', ''));

        if ($token === '') {
            throw new RuntimeException('توکن Files.ir در تنظیمات ذخیره‌سازی ثبت نشده است.');
        }

        if (! str_starts_with($base, 'https://')) {
            throw new RuntimeException('نشانی API مربوط به Files.ir باید HTTPS باشد.');
        }

        return Http::baseUrl($base)
            ->withToken($token)
            ->acceptJson()
            ->timeout(max(5, min(300, $this->timeoutSeconds)))
            ->connectTimeout(15)
            ->withOptions(['allow_redirects' => false]);
    }

    private function checked(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }

        // Do not include request headers, bearer credentials, or raw response
        // bodies in exception messages; provider errors may echo sensitive data.
        $status = $response->status();
        $requestId = $response->header('x-request-id') ?: $response->header('x-correlation-id');
        throw new RuntimeException('درخواست Files.ir ناموفق بود (HTTP '.$status.')'.($requestId ? '؛ شناسه پیگیری: '.$requestId : '').'.');
    }

    public function workspaces(): array
    {
        return $this->checked($this->http()->get('/me/workspaces'))->json() ?? [];
    }

    public function spaceUsage(): array
    {
        return $this->checked($this->http()->get('/user/space-usage'))->json() ?? [];
    }

    public function fileEntries(array $query = []): array
    {
        return $this->checked($this->http()->get('/drive/file-entries', $query))->json() ?? [];
    }

    /**
     * Candidate single-request upload endpoint. This is not a resumable upload
     * implementation; callers must enforce configured size limits until the
     * official session/TUS contract is verified.
     */
    public function upload(string $localPath, array $metadata = []): array
    {
        if (! is_file($localPath) || ! is_readable($localPath)) {
            throw new RuntimeException('فایل مبدأ برای ارسال به Files.ir قابل خواندن نیست.');
        }

        $stream = fopen($localPath, 'rb');
        if (! is_resource($stream)) {
            throw new RuntimeException('جریان فایل برای ارسال به Files.ir ایجاد نشد.');
        }

        try {
            $request = $this->http()->attach(
                'file',
                $stream,
                basename($localPath),
                ['Content-Type' => mime_content_type($localPath) ?: 'application/octet-stream']
            );

            return $this->checked($request->post('/uploads', $metadata))->json() ?? [];
        } finally {
            fclose($stream);
        }
    }

    public function download(string $entryId): Response
    {
        $entryId = trim($entryId);
        if ($entryId === '' || strlen($entryId) > 200) {
            throw new RuntimeException('شناسه فایل Files.ir معتبر نیست.');
        }

        return $this->checked($this->http()->get('/file-entries/'.rawurlencode($entryId)));
    }

    public function deleteEntries(array $payload): array
    {
        return $this->checked($this->http()->post('/file-entries/delete', $payload))->json() ?? [];
    }
}
