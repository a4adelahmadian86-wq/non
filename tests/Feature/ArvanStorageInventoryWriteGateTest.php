<?php

namespace Tests\Feature;

use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Services\Storage\S3CompatibleAdapter;
use App\Services\Storage\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArvanStorageInventoryWriteGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_arvan_knowledge_writes_fail_closed_until_a_valid_inventory_snapshot_exists(): void
    {
        $volume = $this->arvanVolume();
        $file = $this->managedFile();
        $storage = new StorageManager(\Mockery::mock(S3CompatibleAdapter::class));

        $this->assertNull($storage->reserveManagedFileTransfer($volume, $file));
        $this->assertDatabaseCount('storage_volume_reservations', 0);

        $volume->update(['metadata' => [
            'inventory_checked_at' => now()->toIso8601String(),
            'inventory_source' => 'arvan_bucket_metrics',
            'inventory_snapshot_used_bytes' => 0,
            'inventory_snapshot_object_count' => 0,
            'inventory_error' => 'AccessDenied',
        ]]);
        $this->assertNull($storage->reserveManagedFileTransfer($volume->fresh(), $file));
        $this->assertDatabaseCount('storage_volume_reservations', 0);

        $volume->update(['metadata' => [
            'inventory_checked_at' => now()->toIso8601String(),
            'inventory_source' => 'arvan_bucket_metrics',
            'inventory_snapshot_used_bytes' => 120,
            'inventory_snapshot_object_count' => 3,
        ]]);
        $volume->update(['used_bytes' => 120, 'object_count' => 3]);

        $reservation = $storage->reserveManagedFileTransfer($volume->fresh(), $file);

        $this->assertIsString($reservation);
        $this->assertDatabaseHas('storage_volume_reservations', [
            'reservation_key' => $reservation,
            'storage_volume_id' => $volume->id,
            'status' => 'active',
        ]);
    }

    public function test_arvan_write_gate_rejects_wrong_endpoint_region_or_bucket_even_with_inventory(): void
    {
        $volume = $this->arvanVolume();
        $volume->update(['metadata' => [
            'inventory_checked_at' => now()->toIso8601String(),
            'inventory_source' => 's3_list_objects_v2',
            'inventory_snapshot_used_bytes' => 0,
            'inventory_snapshot_object_count' => 0,
        ]]);
        $volume->update(['endpoint' => 'https://wrong.example.test']);

        $storage = new StorageManager(\Mockery::mock(S3CompatibleAdapter::class));
        $this->assertNull($storage->reserveManagedFileTransfer($volume->fresh(), $this->managedFile()));
        $this->assertDatabaseCount('storage_volume_reservations', 0);
    }

    public function test_new_arvan_volume_without_a_configured_cap_still_obeys_the_runtime_ceiling(): void
    {
        $volume = $this->arvanVolume(null);
        $volume->update([
            'used_bytes' => 4_500_000_000 - 16,
            'metadata' => [
                'inventory_checked_at' => now()->toIso8601String(),
                'inventory_source' => 'arvan_bucket_metrics',
                'inventory_snapshot_used_bytes' => 4_500_000_000 - 16,
                'inventory_snapshot_object_count' => 1,
            ],
        ]);

        $storage = new StorageManager(\\Mockery::mock(S3CompatibleAdapter::class));

        $this->assertNull($storage->reserveManagedFileTransfer($volume->fresh(), $this->managedFile()));
        $this->assertDatabaseCount('storage_volume_reservations', 0);
    }

    public function test_arvan_capacity_migration_sets_a_conservative_cap_and_preserves_lower_caps(): void
    {
        $uncapped = $this->arvanVolume(null);
        $lower = $this->arvanVolume(1_000_000_000);
        $higher = $this->arvanVolume(8_000_000_000);

        $migration = require database_path('migrations/2026_12_12_000001_set_conservative_arvan_knowledge_capacity.php');
        $migration->up();

        $this->assertSame(4_500_000_000, (int) $uncapped->fresh()->capacity_bytes);
        $this->assertSame(1_000_000_000, (int) $lower->fresh()->capacity_bytes);
        $this->assertSame(4_500_000_000, (int) $higher->fresh()->capacity_bytes);
    }

    private function arvanVolume(?int $capacity = 4_500_000_000): StorageVolume
    {
        return StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge test',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'capacity_bytes' => $capacity,
            'used_bytes' => 0,
            'object_count' => 0,
            'file_limit' => 5000,
            'max_file_bytes' => 8 * 1024 * 1024,
            'priority' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'capabilities' => ['read' => true, 'write' => true, 'delete' => true],
            'metadata' => [],
        ]);
    }

    private function managedFile(): StorageManagedFile
    {
        $key = 'ai-knowledge-bundle/2026/12/test.json.gz';

        return StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'iran_primary',
            'file_key' => $key,
            'file_key_hash' => hash('sha256', $key),
            'original_name' => 'test.json.gz',
            'mime' => 'application/vnd.farast.knowledge-bundle',
            'size_bytes' => 32,
            'checksum' => hash('sha256', 'knowledge-bundle'),
            'classification' => StorageManager::CRITICAL,
            'source_module' => 'ai-knowledge-bundle',
            'source_type' => \App\Models\StoreProductDocument::class,
            'source_id' => 1,
            'product_id' => 1,
            'visibility' => 'private',
            'status' => 'pending_transfer',
            'metadata' => ['staging_disk' => 'private', 'target_drive' => 'iran_primary'],
        ]);
    }
}
