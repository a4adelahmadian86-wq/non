<?php

namespace App\Services\Storage;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class StorageTransientRetry
{
    private const MAX_ATTEMPTS = 3;

    private const MAX_RETRY_AFTER_SECONDS = 60;


    public function __construct(private readonly ?Closure $sleeper = null)
    {
    }

    public function run(callable $operation, string $operationName = 'storage operation'): mixed
    {
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                return $operation();
            } catch (Throwable $exception) {
                if ($attempt >= self::MAX_ATTEMPTS || ! $this->isTransient($exception)) {
                    throw $exception;
                }

                $delay = $this->retryAfterSeconds($exception)
                    ?? min(self::MAX_RETRY_AFTER_SECONDS, 2 ** ($attempt - 1));

                Log::warning('Transient storage operation failed; retrying the same operation.', [
                    'operation' => $operationName,
                    'attempt' => $attempt,
                    'max_attempts' => self::MAX_ATTEMPTS,
                    'delay_seconds' => $delay,
                    'status_code' => $this->statusCode($exception),
                    'exception_class' => $exception::class,
                ]);

                if ($delay > 0) {
                    if ($this->sleeper !== null) {
                        ($this->sleeper)($delay);
                    } else {
                        sleep($delay);
                    }
                }
            }
        }

        throw new RuntimeException('عملیات ذخیره‌سازی پس از تلاش‌های محدود تکمیل نشد.');
    }

    private function isTransient(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof StorageHttpException) {
                return $this->isRetryableStatus($current->statusCode());
            }

            if ($current instanceof ConnectException) {
                return true;
            }

            if ($current instanceof RequestException) {
                return ! $current->hasResponse()
                    || $this->isRetryableStatus($current->getResponse()->getStatusCode());
            }
        }

        return false;
    }

    private function isRetryableStatus(int $statusCode): bool
    {
        return in_array($statusCode, [408, 425, 429], true)
            || ($statusCode >= 500 && $statusCode <= 599);
    }

    private function retryAfterSeconds(Throwable $exception): ?int
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if (! $current instanceof StorageHttpException) {
                continue;
            }

            $header = trim((string) $current->retryAfterHeader());
            if ($header === '') {
                return null;
            }

            if (is_numeric($header)) {
                return min(self::MAX_RETRY_AFTER_SECONDS, max(0, (int) ceil((float) $header)));
            }

            $timestamp = strtotime($header);
            if ($timestamp === false) {
                return null;
            }

            return min(self::MAX_RETRY_AFTER_SECONDS, max(0, $timestamp - time()));
        }

        return null;
    }

    private function statusCode(Throwable $exception): ?int
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof StorageHttpException) {
                return $current->statusCode();
            }

            if ($current instanceof RequestException && $current->hasResponse()) {
                return $current->getResponse()->getStatusCode();
            }
        }

        return null;
    }
}
