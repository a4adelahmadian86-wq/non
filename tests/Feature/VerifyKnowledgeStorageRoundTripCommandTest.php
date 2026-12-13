<?php

namespace Tests\Feature;

use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Services\Storage\S3CompatibleAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\TestCase;

class VerifyKnowledgeStorageRoundTripCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['storage_management.knowledge.encryption_key' => str_repeat('a', 64)]);
    }

    public function test_round_trip_verifies_encrypted_arvan_storage_and_removes_probe_object(): void
    {
        $volume = StorageVolume::query()->create([
            'drive_key' => 'iran_primary',
            'name' => 'FARAST AI Knowledge',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test-access-key', 'secret' => 'test-secret-key', 'use_path_style_endpoint' => true],
            'is_active' => true,
            'status' => 'healthy',
            'capabilities' => ['read', 'write', 'delete', 'bucket_access'],
            'metadata' => [
                'inventory_checked_at' => now()->toIso8601String(),
                'inventory_snapshot_used_bytes' => 0,
                'inventory_snapshot_object_count' => 0,
                'inventory_source' => 's3_list_objects_v2',
            ],
        ]);

        $stored = null;
        $objectKey = null;
        $s3 = Mockery::mock(S3CompatibleAdapter::class);
        $s3->shouldReceive('putProbeContents')->once()->withArgs(function ($actualVolume, $key, $payload) use ($volume, &$stored, &$objectKey) {
            $this->assertSame($volume->id, $actualVolume->id);
            $this->assertStringStartsWith('.farast-health/knowledge-roundtrip/', $key);
            $this->assertStringEndsWith('.enc', $key);
            $objectKey = $key;
            $stored = $payload;
            return true;
        })->andReturn('arvan-version-1');
        $s3->shouldReceive('getContents')->once()->withArgs(function ($actualVolume, $key) use ($volume, &$objectKey) {
            return $actualVolume->id === $volume->id && $key === $objectKey;
        })->andReturnUsing(function () use (&$stored) { return $stored; });
        $s3->shouldReceive('deleteProbeContents')->once()->withArgs(function ($actualVolume, $key, $versionId) use ($volume, &$objectKey) {
            return $actualVolume->id === $volume->id && $key === $objectKey && $versionId === 'arvan-version-1';
        });
        $s3->shouldReceive('exists')->once()->withArgs(function ($actualVolume, $key) use ($volume, &$objectKey) {
            return $actualVolume->id === $volume->id && $key === $objectKey;
        })->andReturnFalse();
        $this->app->instance(S3CompatibleAdapter::class, $s3);

        $this->assertSame(0, Artisan::call('farast:verify-knowledge-storage-roundtrip'));
        $this->assertNotEmpty($objectKey);
        $this->assertSame('FARAST-KB1'."\n", substr($stored, 0, strlen('FARAST-KB1'."\n")));
    }

    public function test_round_trip_fails_closed_when_the_expected_arvan_bucket_is_not_healthy(): void
    {
        StorageVolume::query()->create([
            'drive_key' => 'iran_primary',
            'name' => 'Other bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'different-bucket',
            'credentials' => ['key' => 'test-access-key', 'secret' => 'test-secret-key'],
            'is_active' => true,
            'status' => 'healthy',
        ]);

        $s3 = Mockery::mock(S3CompatibleAdapter::class);
        $s3->shouldNotReceive('putProbeContents');
        $this->app->instance(S3CompatibleAdapter::class, $s3);

        $this->assertSame(1, Artisan::call('farast:verify-knowledge-storage-roundtrip'));
    }

    public function test_round_trip_fails_closed_when_iran_primary_contains_legacy_product_objects(): void
    {
        $volume = StorageVolume::query()->create([
            'drive_key' => 'iran_primary',
            'name' => 'FARAST AI Knowledge',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test-access-key', 'secret' => 'test-secret-key'],
            'is_active' => true,
            'status' => 'healthy',
            'metadata' => [
                'inventory_checked_at' => now()->toIso8601String(),
                'inventory_snapshot_used_bytes' => 0,
                'inventory_snapshot_object_count' => 0,
                'inventory_source' => 's3_list_objects_v2',
            ],
        ]);
        StorageManagedFile::query()->create([
            'storage_volume_id' => $volume->id,
            'drive_key' => 'iran_primary',
            'file_key' => 'products/legacy-product.bin',
            'file_key_hash' => hash('sha256', 'products/legacy-product.bin'),
            'original_name' => 'legacy-product.bin',
            'mime' => 'application/octet-stream',
            'size_bytes' => 12,
            'checksum' => hash('sha256', 'legacy product'),
            'classification' => 'critical',
            'source_module' => 'products',
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => [],
        ]);

        $s3 = Mockery::mock(S3CompatibleAdapter::class);
        $s3->shouldNotReceive('putProbeContents');
        $this->app->instance(S3CompatibleAdapter::class, $s3);

        $this->assertSame(1, Artisan::call('farast:verify-knowledge-storage-roundtrip'));
    }

    public function test_round_trip_fails_when_the_independent_encryption_key_is_missing(): void
    {
        StorageVolume::query()->create([
            'drive_key' => 'iran_primary',
            'name' => 'FARAST AI Knowledge',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test-access-key', 'secret' => 'test-secret-key'],
            'is_active' => true,
            'status' => 'healthy',
            'metadata' => [
                'inventory_checked_at' => now()->toIso8601String(),
                'inventory_snapshot_used_bytes' => 0,
                'inventory_snapshot_object_count' => 0,
                'inventory_source' => 's3_list_objects_v2',
            ],
        ]);

        config(['storage_management.knowledge.encryption_key' => '']);

        $s3 = Mockery::mock(S3CompatibleAdapter::class);
        $s3->shouldNotReceive('putProbeContents');
        $this->app->instance(S3CompatibleAdapter::class, $s3);

        $this->assertSame(1, Artisan::call('farast:verify-knowledge-storage-roundtrip'));
    }
}
