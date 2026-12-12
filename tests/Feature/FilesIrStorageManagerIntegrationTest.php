<?php

namespace Tests\\Feature;

use App\\Models\\StorageVolume;
use App\\Services\\Storage\\FilesIrAdapter;
use App\\Services\\Storage\\S3CompatibleAdapter;
use App\\Services\\Storage\\StorageManager;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class FilesIrStorageManagerIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_managed_storage_manager_routes_files_ir_lifecycle_through_its_adapter(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'foreign_primary',
            'name' => 'Files.ir test volume',
            'provider' => 'files.ir',
            'driver' => 'files_ir',
            'region' => 'global',
            'endpoint' => 'https://my.files.ir/api/v1',
            'credentials' => ['token' => 'encrypted-test-token', 'workspace_id' => 12, 'parent_id' => 0],
            'capacity_bytes' => 100000,
            'used_bytes' => 20,
            'object_count' => 1,
            'priority' => 1,
            'is_active' => true,
            'status' => 'healthy',
        ]);

        $adapter = new class extends FilesIrAdapter {
            public array $events = [];
            public string $contents = '0123456789';

            public function exists(StorageVolume $volume, string $key): bool
            {
                $this->events[] = ['exists', $key];
                return true;
            }

            public function getContents(StorageVolume $volume, string $key): string
            {
                $this->events[] = ['get', $key];
                return $this->contents;
            }

            public function size(StorageVolume $volume, string $key): int
            {
                $this->events[] = ['size', $key];
                return strlen($this->contents);
            }

            public function downloadTo(StorageVolume $volume, string $key, string $target): void
            {
                $this->events[] = ['download', $key];
                file_put_contents($target, $this->contents);
            }

            public function delete(StorageVolume $volume, string $key): void
            {
                $this->events[] = ['delete', $key];
            }
        };

        $storage = new StorageManager(new S3CompatibleAdapter(), $adapter);
        $disk = $storage->volumeDisk($volume);

        $this->assertTrue($storage->exists($disk, 'products/sample.txt'));
        $this->assertSame('0123456789', $storage->get($disk, 'products/sample.txt'));
        $this->assertSame(10, $storage->size($disk, 'products/sample.txt'));

        $temporary = tempnam(sys_get_temp_dir(), 'files-ir-manager-');
        $output = fopen('php://temp', 'w+b');
        try {
            $storage->downloadTo($disk, 'products/sample.txt', $temporary);
            $this->assertSame('0123456789', file_get_contents($temporary));
            $storage->streamRange($disk, 'products/sample.txt', 3, 4, $output);
            rewind($output);
            $this->assertSame('3456', stream_get_contents($output));
        } finally {
            fclose($output);
            @unlink($temporary);
        }

        $storage->delete($disk, 'products/sample.txt');
        $this->assertSame(['exists', 'get', 'size', 'download', 'download', 'delete'], array_column($adapter->events, 0));
    }
}
