<?php

namespace Tests\Unit;

use App\Models\StorageVolume;
use App\Services\Storage\S3CompatibleAdapter;
use RuntimeException;
use Tests\TestCase;

class S3CompatibleAdapterProbeTest extends TestCase
{
    public function test_write_probe_verifies_round_trip_and_deletes_its_temporary_object(): void
    {
        $adapter = new class extends S3CompatibleAdapter {
            public array $events = [];
            public string $stored = '';
            public ?string $versionId = 'version-123';

            public function putProbeContents(StorageVolume $volume, string $key, string $contents): ?string
            {
                $this->events[] = ['put', $key];
                $this->stored = $contents;
                return $this->versionId;
            }

            public function getContents(StorageVolume $volume, string $key): string
            {
                $this->events[] = ['get', $key];
                return $this->stored;
            }

            public function deleteProbeContents(StorageVolume $volume, string $key, ?string $versionId): void
            {
                $this->events[] = ['delete', $key, $versionId];
                $this->stored = '';
            }
        };

        $result = $adapter->probeWriteAccess(new StorageVolume());

        $this->assertSame(['bucket_access' => true, 'write' => true, 'read' => true, 'delete' => true], $result);
        $this->assertSame(['put', 'get', 'delete'], array_column($adapter->events, 0));
        $this->assertSame($adapter->events[0][1], $adapter->events[1][1]);
        $this->assertSame($adapter->events[0][1], $adapter->events[2][1]);
        $this->assertSame('version-123', $adapter->events[2][2]);
        $this->assertStringStartsWith('.farast-health/', $adapter->events[0][1]);
        $this->assertSame('', $adapter->stored);
    }

    public function test_write_probe_attempts_cleanup_when_read_back_does_not_match(): void
    {
        $adapter = new class extends S3CompatibleAdapter {
            public array $events = [];

            public function putProbeContents(StorageVolume $volume, string $key, string $contents): ?string
            {
                $this->events[] = 'put';
                return null;
            }

            public function getContents(StorageVolume $volume, string $key): string
            {
                $this->events[] = 'get';
                return 'different payload';
            }

            public function deleteProbeContents(StorageVolume $volume, string $key, ?string $versionId): void
            {
                $this->events[] = 'delete';
            }
        };

        try {
            $adapter->probeWriteAccess(new StorageVolume());
            $this->fail('A mismatched read-back must fail the connection probe.');
        } catch (RuntimeException $exception) {
            $this->assertSame('آزمون خواندن پس از نوشتن در باکت ناموفق بود.', $exception->getMessage());
            $this->assertSame(['put', 'get', 'delete'], $adapter->events);
        }
    }

    public function test_write_probe_fails_when_temporary_object_cannot_be_deleted(): void
    {
        $adapter = new class extends S3CompatibleAdapter {
            public string $stored = '';

            public function putProbeContents(StorageVolume $volume, string $key, string $contents): ?string
            {
                $this->stored = $contents;
                return null;
            }

            public function getContents(StorageVolume $volume, string $key): string
            {
                return $this->stored;
            }

            public function deleteProbeContents(StorageVolume $volume, string $key, ?string $versionId): void
            {
                throw new RuntimeException('delete denied');
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('حذف فایل آزمایشی از باکت ناموفق بود؛ مجوز حذف را بررسی کنید.');
        $adapter->probeWriteAccess(new StorageVolume());
    }
}
