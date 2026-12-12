<?php

namespace App\Services\Storage;

use RuntimeException;

final class StorageHttpException extends RuntimeException
{
    public function __construct(
        private readonly int $statusCode,
        private readonly ?string $retryAfterHeader = null
    ) {
        parent::__construct('پاسخ نامعتبر از فضای ذخیره‌سازی: HTTP '.$statusCode);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function retryAfterHeader(): ?string
    {
        return $this->retryAfterHeader;
    }
}
