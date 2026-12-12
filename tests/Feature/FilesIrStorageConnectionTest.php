<?php

namespace Tests\Feature;

use App\Models\StorageVolume;
use App\Services\Storage\FilesIrAdapter;
use App\Services\Storage\S3CompatibleAdapter;
use App\Services\StorageConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FilesIrStorageConnectionTest extends TestCase
{
    use RefreshDatabase;

    private function volume(): StorageVolume
    {
        return StorageVolume::create([
            'drive_key' => 'foreign_primary',
            'name' => 'Files.ir connection test',
            'provider' => 'files.ir',
            'driver' => 'files_ir',
            'region' => 'global',
            'endpoint' => 'https://my.files.ir/api/v1',
            'credentials' => ['token' => 'test-token', 'workspace_id' => 12, 'parent_id' => 0],
            'capacity_bytes' => null,
            'used_bytes' => 0,
            'object_count' => 0,
            'priority' => 1,
            'is_active' => true,
            'status' => 'unverified',
        ]);
    }

    public function test_files_ir_physical_identity_is_shared_by_workspace_not_parent_folder(): void
    {
        $first = new StorageVolume([
            'driver' => 'files_ir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'credentials' => ['workspace_id' => 12, 'parent_id' => 10],
        ]);
        $sameWorkspaceDifferentFolder = new StorageVolume([
            'driver' => 'files_ir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'credentials' => ['workspace_id' => 12, 'parent_id' => 99],
        ]);
        $differentWorkspace = new StorageVolume([
            'driver' => 'files_ir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'credentials' => ['workspace_id' => 13, 'parent_id' => 10],
        ]);

        $this->assertSame($first->physicalConnectionKey(), $sameWorkspaceDifferentFolder->physicalConnectionKey());
        $this->assertNotSame($first->physicalConnectionKey(), $differentWorkspace->physicalConnectionKey());
    }

    public function test_files_ir_health_requires_probe_and_quota_and_records_complete_inventory(): void
    {
        $adapter = new class extends FilesIrAdapter {
            public function probe(StorageVolume $volume): array
            {
                return ['read' => true, 'write' => true, 'delete' => true];
            }

            public function spaceUsage(StorageVolume $volume): array
            {
                return ['used_bytes' => 120, 'capacity_bytes' => 1000, 'remaining_bytes' => 880];
            }

            public function inventory(StorageVolume $volume): array
            {
                return ['used_bytes' => 999, 'object_count' => 3, 'source' => 'files_ir_file_entries', 'complete' => true];
            }
        };

        $volume = $this->volume();
        $result = (new StorageConnectionService(new S3CompatibleAdapter(), $adapter))->verify($volume, true, false, true);
        $volume->refresh();

        $this->assertSame(['read' => true, 'write' => true, 'delete' => true, 'inventory_refreshed' => true, 'inventory_error' => null], $result);
        $this->assertSame('healthy', $volume->status);
        $this->assertSame(1000, $volume->capacity_bytes);
        $this->assertSame(120, $volume->used_bytes);
        $this->assertSame(3, $volume->object_count);
        $this->assertTrue((bool) data_get($volume->capabilities, 'list'));
        $this->assertSame('files_ir_file_entries', data_get($volume->metadata, 'inventory_source'));
    }

    public function test_scheduled_files_ir_health_check_reuses_verified_write_capabilities_without_uploading(): void
    {
        $adapter = new class extends FilesIrAdapter {
            public function probe(StorageVolume $volume): array
            {
                throw new \RuntimeException('scheduled check must not perform a write probe');
            }

            public function spaceUsage(StorageVolume $volume): array
            {
                return ['used_bytes' => 120, 'capacity_bytes' => 1000, 'remaining_bytes' => 880];
            }

            public function inventory(StorageVolume $volume): array
            {
                return ['used_bytes' => 120, 'object_count' => 3, 'source' => 'files_ir_file_entries', 'complete' => true];
            }
        };

        $volume = $this->volume();
        $volume->update(['capabilities' => ['read' => true, 'write' => true, 'delete' => true]]);
        $result = (new StorageConnectionService(new S3CompatibleAdapter(), $adapter))->verify($volume, true, false, false);

        $this->assertSame(['read' => true, 'write' => true, 'delete' => true, 'inventory_refreshed' => true, 'inventory_error' => null], $result);
        $this->assertSame('healthy', $volume->fresh()->status);
    }

    public function test_truncated_files_ir_listing_does_not_claim_list_capability_or_complete_inventory(): void
    {
        $adapter = new class extends FilesIrAdapter {
            public function probe(StorageVolume $volume): array
            {
                return ['read' => true, 'write' => true, 'delete' => true];
            }

            public function spaceUsage(StorageVolume $volume): array
            {
                return ['used_bytes' => 120, 'capacity_bytes' => 1000, 'remaining_bytes' => 880];
            }

            public function inventory(StorageVolume $volume): array
            {
                return ['used_bytes' => 120, 'object_count' => 1000, 'source' => 'files_ir_file_entries', 'complete' => false];
            }
        };

        $volume = $this->volume();
        (new StorageConnectionService(new S3CompatibleAdapter(), $adapter))->verify($volume, true, false, true);
        $volume->refresh();

        $this->assertSame('healthy', $volume->status, 'The authenticated quota and read/write/delete probe remain authoritative.');
        $this->assertFalse((bool) data_get($volume->capabilities, 'list'));
        $this->assertNotEmpty(data_get($volume->metadata, 'inventory_error'));
        $this->assertSame(120, $volume->used_bytes);
    }
}
