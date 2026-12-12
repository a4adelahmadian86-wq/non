<?php

namespace Tests\Unit;

use App\Services\Storage\StorageHttpException;
use App\Services\Storage\StorageTransientRetry;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Tests\TestCase;

class StorageTransientRetryTest extends TestCase
{
    public function test_retries_transient_http_failures_and_honors_retry_after(): void
    {
        $delays = [];
        $retry = new StorageTransientRetry(function (int $seconds) use (&$delays): void {
            $delays[] = $seconds;
        });
        $attempts = 0;

        $result = $retry->run(function () use (&$attempts): string {
            $attempts++;

            if ($attempts < 3) {
                throw new StorageHttpException(503, '2');
            }

            return 'verified';
        }, 'backup upload');

        $this->assertSame('verified', $result);
        $this->assertSame(3, $attempts);
        $this->assertSame([2, 2], $delays);
    }

    public function test_retries_wrapped_connection_failures_with_exponential_backoff(): void
    {
        $delays = [];
        $retry = new StorageTransientRetry(function (int $seconds) use (&$delays): void {
            $delays[] = $seconds;
        });
        $attempts = 0;
        $request = new Request('PUT', 'https://storage.example.test/object');

        $result = $retry->run(function () use (&$attempts, $request): bool {
            $attempts++;

            if ($attempts === 1) {
                throw new \RuntimeException(
                    'ارتباط با فضای ذخیره‌سازی برقرار نشد.',
                    0,
                    new ConnectException('Connection timed out.', $request)
                );
            }

            return true;
        }, 'backup upload');

        $this->assertTrue($result);
        $this->assertSame(2, $attempts);
        $this->assertSame([1], $delays);
    }

    public function test_does_not_retry_permanent_http_errors(): void
    {
        $delays = [];
        $retry = new StorageTransientRetry(function (int $seconds) use (&$delays): void {
            $delays[] = $seconds;
        });
        $attempts = 0;

        try {
            $retry->run(function () use (&$attempts): never {
                $attempts++;
                throw new StorageHttpException(403, '10');
            }, 'backup upload');

            $this->fail('Permanent HTTP errors must not be retried.');
        } catch (StorageHttpException $exception) {
            $this->assertSame(403, $exception->statusCode());
        }

        $this->assertSame(1, $attempts);
        $this->assertSame([], $delays);
    }

    public function test_stops_after_three_transient_attempts(): void
    {
        $retry = new StorageTransientRetry(static function (int $seconds): void {
        });
        $attempts = 0;

        try {
            $retry->run(function () use (&$attempts): never {
                $attempts++;
                throw new StorageHttpException(503, '0');
            }, 'backup verification');

            $this->fail('The retry policy must stop after three attempts.');
        } catch (StorageHttpException $exception) {
            $this->assertSame(503, $exception->statusCode());
        }

        $this->assertSame(3, $attempts);
    }
}
