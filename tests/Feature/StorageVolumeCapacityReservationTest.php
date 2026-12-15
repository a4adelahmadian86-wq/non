<?php

namespace Tests\Feature;

use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Services\Storage\S3CompatibleAdapter;
use App\Services\Storage\FilesIrAdapter;
use App\Services\Storage\StorageManager;
use App\Services\Storage\StorageTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class StorageVolumeCapacityReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_managed_upload_consumes_its_reservation_atomically(): void
    {
        $volume = $this->volume('foreign_primary', capacity: 1024, fileLimit: 10);
        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));

        $stored = $storage->storeContents(
            'abc',
            'reservation-check.txt',
            'text/plain',
            StorageManager::NON_CRITICAL,
            'tests'
        );

        $this->assertSame('active', $stored['status']);
        $this->assertSame($volume->id, $stored['volume_id']);
        $this->assertSame(3, (int) $volume->fresh()->used_bytes);
        $this->assertSame(1, (int) $volume->fresh()->object_count);
        $this->assertDatabaseCount('storage_volume_reservations', 0);
        $this->assertTrue($storage->exists($stored['disk'], $stored['path']));

        $storage->delete($stored['disk'], $stored['path']);
        $this->assertSame(0, (int) $volume->fresh()->used_bytes);
        $this->assertSame(0, (int) $volume->fresh()->object_count);
    }

    public function test_in_flight_reservations_count_bytes_and_object_slots_before_transfer(): void
    {
        $volume = $this->volume('foreign_primary', capacity: 100, fileLimit: 1);
        $first = $this->managedFile('staging/first.bin', 70, 'foreign_primary');
        $second = $this->managedFile('staging/second.bin', 20, 'foreign_primary');
        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));

        $reservation = $storage->reserveManagedFileTransfer($volume, $first);
        $blocked = $storage->reserveManagedFileTransfer($volume, $second);

        $this->assertIsString($reservation);
        $this->assertNull($blocked);
        $this->assertDatabaseHas('storage_volume_reservations', [
            'reservation_key' => $reservation,
            'storage_volume_id' => $volume->id,
            'bytes' => 70,
            'objects' => 1,
            'status' => 'active',
        ]);

        $storage->commitManagedFileTransferReservation($reservation, $volume, $first->file_key, 70);

        $this->assertSame(70, (int) $volume->fresh()->used_bytes);
        $this->assertSame(1, (int) $volume->fresh()->object_count);
        $this->assertDatabaseMissing('storage_volume_reservations', ['reservation_key' => $reservation]);
        $this->assertNull($storage->reserveManagedFileTransfer($volume->fresh(), $second));
    }

    public function test_cleaning_reservations_remain_counted_even_when_their_old_expiry_has_passed(): void
    {
        $volume = $this->volume('foreign_primary', capacity: 100, fileLimit: 10);
        $candidate = $this->managedFile('staging/new.bin', 30, 'foreign_primary');

        DB::table('storage_volume_reservations')->insert([
            'storage_volume_id' => $volume->id,
            'reservation_key' => (string) \Illuminate\Support\Str::uuid(),
            'object_key' => 'staging/uncertain.bin',
            'bytes' => 80,
            'objects' => 1,
            'status' => 'cleaning',
            'expires_at' => now()->subHour(),
            'metadata' => json_encode(['purpose' => 'managed_file_upload'], JSON_THROW_ON_ERROR),
            'created_at' => now()->subMinutes(11),
            'updated_at' => now(),
        ]);

        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));

        $this->assertNull($storage->reserveManagedFileTransfer($volume, $candidate));
        $this->assertDatabaseHas('storage_volume_reservations', [
            'storage_volume_id' => $volume->id,
            'status' => 'cleaning',
            'bytes' => 80,
        ]);
    }

    public function test_failed_remote_cleanup_keeps_capacity_reserved_until_deletion_is_confirmed(): void
    {
        $volume = $this->volume('foreign_primary', capacity: 100, fileLimit: 10, driver: 's3');
        $first = $this->managedFile('staging/remote-first.bin', 80, 'foreign_primary');
        $second = $this->managedFile('staging/remote-second.bin', 30, 'foreign_primary');

        $s3 = Mockery::mock(S3CompatibleAdapter::class);
        $s3->shouldReceive('delete')
            ->twice()
            ->with(Mockery::type(StorageVolume::class), 'staging/remote-first.bin')
            ->andThrow(new RuntimeException('simulated remote delete failure'));

        $storage = new StorageManager($s3);
        $reservation = $storage->reserveManagedFileTransfer($volume, $first);
        $this->assertIsString($reservation);

        $storage->rollbackManagedFileTransfer($reservation, $volume, $first->file_key);

        $this->assertDatabaseHas('storage_volume_reservations', [
            'reservation_key' => $reservation,
            'status' => 'cleanup_pending',
            'expires_at' => null,
            'bytes' => 80,
        ]);
        $this->assertNull($storage->reserveManagedFileTransfer($volume, $second));
    }

    public function test_expired_reservation_cannot_be_committed(): void
    {
        $volume = $this->volume('foreign_primary', capacity: 100, fileLimit: 10);
        $file = $this->managedFile('staging/expired.bin', 20, 'foreign_primary');
        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));
        $reservation = $storage->reserveManagedFileTransfer($volume, $file);

        $this->assertIsString($reservation);
        DB::table('storage_volume_reservations')
            ->where('reservation_key', $reservation)
            ->update(['expires_at' => now()->subSecond()]);

        try {
            $storage->commitManagedFileTransferReservation($reservation, $volume, $file->file_key, 20);
            $this->fail('An expired reservation must not be committed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('منقضی', $exception->getMessage());
        }

        $this->assertDatabaseHas('storage_volume_reservations', [
            'reservation_key' => $reservation,
            'status' => 'active',
        ]);
    }

    public function test_transfer_worker_reserves_and_commits_capacity_for_the_remote_destination(): void
    {
        $volume = $this->volume('foreign_primary', capacity: 1024, fileLimit: 10);
        $key = 'staging/transfer-reservation.bin';
        $contents = 'atomic transfer payload';
        Storage::disk('private')->put($key, $contents);
        $file = StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'foreign_primary',
            'file_key' => $key,
            'file_key_hash' => hash('sha256', $key),
            'original_name' => 'transfer-reservation.bin',
            'mime' => 'application/octet-stream',
            'size_bytes' => strlen($contents),
            'checksum' => hash('sha256', $contents),
            'classification' => StorageManager::NON_CRITICAL,
            'source_module' => 'tests',
            'source_type' => null,
            'source_id' => null,
            'product_id' => null,
            'visibility' => 'private',
            'status' => 'pending_transfer',
            'metadata' => ['staging_disk' => 'private', 'target_drive' => 'foreign_primary'],
        ]);

        $s3 = Mockery::mock(S3CompatibleAdapter::class);
        $storage = new StorageManager($s3);
        $transfers = new StorageTransferService($s3, $storage);

        $this->assertSame(1, $transfers->transferPending(10));
        $this->assertSame('active', $file->fresh()->status);
        $this->assertSame($volume->id, $file->fresh()->storage_volume_id);
        $this->assertSame(strlen($contents), (int) $volume->fresh()->used_bytes);
        $this->assertSame(1, (int) $volume->fresh()->object_count);
        $this->assertDatabaseCount('storage_volume_reservations', 0);
        $this->assertTrue($storage->exists($storage->volumeDisk($volume), $key));

        $storage->delete($storage->volumeDisk($volume), $key);
    }

    public function test_filesir_account_quota_limits_product_volume_reservations(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Files.ir product workspace',
            'provider' => 'files.ir',
            'driver' => 'filesir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'bucket' => '123',
            'credentials' => ['api_key' => 'test-key', 'workspace_id' => 123],
            'metadata' => ['provider_total_bytes' => 100, 'inventory_checked_at' => now()->toIso8601String()],
            'capacity_bytes' => null,
            'used_bytes' => 80,
            'object_count' => 0,
            'file_limit' => 10,
            'max_file_bytes' => 100,
            'priority' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'capabilities' => ['read' => true, 'write' => true, 'delete' => true],
        ]);
        $tooLarge = $this->managedFile('staging/filesir-too-large.bin', 30, 'iran_product_primary');
        $fits = $this->managedFile('staging/filesir-fits.bin', 20, 'iran_product_primary');
        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));

        $this->assertNull($storage->reserveManagedFileTransfer($volume, $tooLarge));
        $reservation = $storage->reserveManagedFileTransfer($volume, $fits);

        $this->assertIsString($reservation);
        $this->assertDatabaseHas('storage_volume_reservations', [
            'reservation_key' => $reservation,
            'storage_volume_id' => $volume->id,
            'bytes' => 20,
            'status' => 'active',
        ]);
    }


    public function test_storage_manager_routes_product_file_writes_reads_and_deletes_through_filesir(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Files.ir product workspace',
            'provider' => 'files.ir',
            'driver' => 'filesir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'bucket' => '123',
            'credentials' => ['api_key' => 'test-key', 'workspace_id' => 123],
            'metadata' => ['provider_total_bytes' => 1024, 'inventory_checked_at' => now()->toIso8601String()],
            'capacity_bytes' => null,
            'used_bytes' => 0,
            'object_count' => 0,
            'file_limit' => 10,
            'max_file_bytes' => 1024,
            'priority' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'capabilities' => ['read' => true, 'write' => true, 'delete' => true],
        ]);

        $filesIr = Mockery::mock(FilesIrAdapter::class);
        $filesIr->shouldReceive('putFile')->once()->with(
            Mockery::type(StorageVolume::class),
            Mockery::type('string'),
            Mockery::type('string')
        );
        $filesIr->shouldReceive('verifyUploadedObject')->once()->with(
            Mockery::type(StorageVolume::class),
            Mockery::type('string'),
            hash('sha256', 'product-file'),
            strlen('product-file')
        );
        $filesIr->shouldReceive('exists')->once()->with(
            Mockery::type(StorageVolume::class),
            Mockery::type('string')
        )->andReturn(true);
        $filesIr->shouldReceive('delete')->once()->with(
            Mockery::type(StorageVolume::class),
            Mockery::type('string')
        );

        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class), $filesIr);
        $stored = $storage->storeContents(
            'product-file',
            'manual.pdf',
            'application/pdf',
            StorageManager::CRITICAL,
            'products',
            null,
            null,
            null,
            'private'
        );

        $this->assertSame('iran_product_primary', StorageManagedFile::findOrFail($stored['managed_file_id'])->drive_key);
        $this->assertSame($volume->id, $stored['volume_id']);
        $this->assertSame('active', $stored['status']);
        $this->assertTrue($storage->exists($storage->volumeDisk($volume), $stored['path']));

        $storage->delete($storage->volumeDisk($volume), $stored['path']);
        $this->assertSame(0, (int) $volume->fresh()->used_bytes);
        $this->assertSame(0, (int) $volume->fresh()->object_count);
    }


    public function test_product_quarantine_adoption_routes_the_file_through_filesir_managed_storage(): void
    {
        Storage::fake('private');
        $contents = 'approved product upload';
        $privatePath = 'product-quarantine/approved/manual.pdf';
        Storage::disk('private')->put($privatePath, $contents);

        $volume = StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Files.ir product workspace',
            'provider' => 'files.ir',
            'driver' => 'filesir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'bucket' => '123',
            'credentials' => ['api_key' => 'test-key', 'workspace_id' => 123],
            'metadata' => [
                'provider_total_bytes' => 1000000,
                'provider_remaining_bytes' => 999900,
                'inventory_checked_at' => now()->toIso8601String(),
            ],
            'capacity_bytes' => null,
            'used_bytes' => 100,
            'object_count' => 0,
            'file_limit' => 100,
            'max_file_bytes' => 10000,
            'priority' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'capabilities' => ['read' => true, 'write' => true, 'delete' => true],
        ]);

        $filesIr = Mockery::mock(FilesIrAdapter::class);
        $filesIr->shouldReceive('putFile')->once()->with(
            Mockery::type(StorageVolume::class),
            Mockery::type('string'),
            Mockery::type('string')
        );
        $filesIr->shouldReceive('verifyUploadedObject')->once()->with(
            Mockery::type(StorageVolume::class),
            Mockery::type('string'),
            hash('sha256', $contents),
            strlen($contents)
        );

        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class), $filesIr);
        $stored = $storage->adoptExistingPrivate(
            $privatePath,
            'manual.pdf',
            'application/pdf',
            strlen($contents),
            'products',
            \App\Models\StoreProductFile::class
        );

        $managed = StorageManagedFile::findOrFail($stored['managed_file_id']);
        $this->assertSame('iran_product_primary', $managed->drive_key);
        $this->assertSame($volume->id, $managed->storage_volume_id);
        $this->assertSame('active', $managed->status);
    }

    public function test_filesir_blocks_new_reservations_when_quota_snapshot_is_stale(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Files.ir product workspace',
            'provider' => 'files.ir',
            'driver' => 'filesir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'bucket' => '123',
            'credentials' => ['api_key' => 'test-key', 'workspace_id' => 123],
            'metadata' => [
                'provider_total_bytes' => 1000,
                'inventory_error' => 'quota endpoint unavailable',
            ],
            'capacity_bytes' => null,
            'used_bytes' => 100,
            'object_count' => 0,
            'file_limit' => 10,
            'max_file_bytes' => 100,
            'priority' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'capabilities' => ['read' => true, 'write' => true, 'delete' => true],
        ]);
        $file = $this->managedFile('staging/filesir-stale-quota.bin', 20, 'iran_product_primary');
        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));

        $this->assertNull($storage->reserveManagedFileTransfer($volume, $file));
        $this->assertDatabaseCount('storage_volume_reservations', 0);
    }


    public function test_filesir_manual_capacity_allows_reservations_for_unlimited_provider_accounts(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Files.ir unlimited account with manual cap',
            'provider' => 'files.ir',
            'driver' => 'filesir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'bucket' => '123',
            'credentials' => ['api_key' => 'test-key', 'workspace_id' => 123],
            'metadata' => [
                'inventory_checked_at' => now()->toIso8601String(),
                'provider_total_bytes' => null,
                'provider_remaining_bytes' => null,
            ],
            'capacity_bytes' => 1000,
            'used_bytes' => 100,
            'object_count' => 0,
            'file_limit' => 10,
            'max_file_bytes' => 100,
            'priority' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'capabilities' => ['read' => true, 'write' => true, 'delete' => true],
        ]);
        $file = $this->managedFile('staging/filesir-manual-cap.bin', 20, 'iran_product_primary');
        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));

        $reservation = $storage->reserveManagedFileTransfer($volume, $file);

        $this->assertIsString($reservation);
        $this->assertDatabaseHas('storage_volume_reservations', [
            'storage_volume_id' => $volume->id,
            'reservation_key' => $reservation,
            'bytes' => 20,
        ]);
    }

    public function test_filesir_blocks_new_reservations_when_provider_quota_is_missing_and_no_manual_cap_exists(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Files.ir product workspace',
            'provider' => 'files.ir',
            'driver' => 'filesir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'bucket' => '123',
            'credentials' => ['api_key' => 'test-key', 'workspace_id' => 123],
            'metadata' => ['inventory_checked_at' => now()->toIso8601String()],
            'capacity_bytes' => null,
            'used_bytes' => 0,
            'object_count' => 0,
            'file_limit' => 10,
            'max_file_bytes' => 100,
            'priority' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'capabilities' => ['read' => true, 'write' => true, 'delete' => true],
        ]);
        $file = $this->managedFile('staging/filesir-unknown-quota.bin', 20, 'iran_product_primary');
        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));

        $this->assertNull($storage->reserveManagedFileTransfer($volume, $file));
        $this->assertDatabaseCount('storage_volume_reservations', 0);
    }

    private function volume(
        string $drive,
        int $capacity,
        int $fileLimit,
        string $driver = 'local'
    ): StorageVolume {
        return StorageVolume::create([
            'drive_key' => $drive,
            'name' => 'Reservation test volume',
            'provider' => $driver === 's3' ? 'arvan' : 'local',
            'driver' => $driver,
            'region' => $driver === 's3' ? 'ir-central1' : null,
            'endpoint' => $driver === 's3' ? 'https://s3.ir-central1.arvanstorage.ir' : null,
            'bucket' => $driver === 's3' ? 'reservation-test-bucket' : null,
            'credentials' => [],
            'capacity_bytes' => $capacity,
            'used_bytes' => 0,
            'object_count' => 0,
            'file_limit' => $fileLimit,
            'max_file_bytes' => $capacity,
            'priority' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'capabilities' => ['read' => true, 'write' => true, 'delete' => true],
        ]);
    }

    private function managedFile(string $key, int $bytes, string $drive): StorageManagedFile
    {
        $contents = str_repeat('x', $bytes);

        return StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => $drive,
            'file_key' => $key,
            'file_key_hash' => hash('sha256', $key),
            'original_name' => basename($key),
            'mime' => 'application/octet-stream',
            'size_bytes' => $bytes,
            'checksum' => hash('sha256', $contents),
            'classification' => StorageManager::NON_CRITICAL,
            'source_module' => 'tests',
            'source_type' => null,
            'source_id' => null,
            'product_id' => null,
            'visibility' => 'private',
            'status' => 'pending_transfer',
            'metadata' => ['staging_disk' => 'private', 'target_drive' => $drive],
        ]);
    }

    public function test_stale_reservation_never_deletes_from_a_reconfigured_bucket_and_keeps_capacity_blocked(): void
    {
        $volume = $this->volume('foreign_primary', capacity: 100, fileLimit: 10, driver: 's3');
        $first = $this->managedFile('staging/old-bucket-object.bin', 80, 'foreign_primary');
        $second = $this->managedFile('staging/new-bucket-object.bin', 30, 'foreign_primary');

        $s3 = Mockery::mock(S3CompatibleAdapter::class);
        $s3->shouldNotReceive('delete');
        $storage = new StorageManager($s3);
        $reservation = $storage->reserveManagedFileTransfer($volume, $first);
        $this->assertIsString($reservation);

        DB::table('storage_volume_reservations')
            ->where('reservation_key', $reservation)
            ->update(['status' => 'cleanup_pending', 'expires_at' => null]);

        $volume->update([
            'endpoint' => 'https://replacement.example.test',
            'bucket' => 'replacement-bucket',
            'credentials' => ['key' => 'replacement-key', 'secret' => 'replacement-secret'],
        ]);

        $storage->cleanupStaleUploadReservations(10, $volume->id);

        $this->assertDatabaseHas('storage_volume_reservations', [
            'reservation_key' => $reservation,
            'status' => 'cleanup_pending',
            'bytes' => 80,
        ]);
        $this->assertNull($storage->reserveManagedFileTransfer($volume->fresh(), $second));
    }



    public function test_zero_byte_objects_reserve_an_object_slot_without_fabricating_byte_usage(): void
    {
        $volume = $this->volume('foreign_primary', capacity: 100, fileLimit: 1);
        $file = $this->managedFile('staging/empty.bin', 0, 'foreign_primary');
        $storage = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));

        $reservation = $storage->reserveManagedFileTransfer($volume, $file);

        $this->assertIsString($reservation);
        $storage->commitManagedFileTransferReservation($reservation, $volume, $file->file_key, 0);

        $this->assertSame(0, (int) $volume->fresh()->used_bytes);
        $this->assertSame(1, (int) $volume->fresh()->object_count);
        $this->assertDatabaseCount('storage_volume_reservations', 0);
    }


}
