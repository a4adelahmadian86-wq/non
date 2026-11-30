<?php

namespace Tests\Feature;

use App\Models\StorageVolume;
use App\Services\Storage\S3CompatibleAdapter;
use App\Services\Storage\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class StorageVolumeCapacityReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_capacity_and_object_limit_include_in_flight_upload_reservations(): void
    {
        $volume = StorageVolume::forceCreate([
            'drive_key' => 'iran_primary',
            'name' => 'Atomic capacity fixture',
            'provider' => 'local',
            'driver' => 'local',
            'capacity_bytes' => 100,
            'used_bytes' => 0,
            'object_count' => 0,
            'file_limit' => 1,
            'max_file_bytes' => 100,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $manager = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));
        $reserve = new ReflectionMethod($manager, 'reserveVolumeUpload');
        $reserve->setAccessible(true);

        $first = $reserve->invoke($manager, $volume, 'products/first.pdf', 70);
        $this->assertIsString($first);
        $this->assertSame(1, DB::table('storage_volume_reservations')->where('storage_volume_id', $volume->id)->count());

        $second = $reserve->invoke($manager, $volume, 'products/second.pdf', 40);
        $this->assertNull($second, 'A second upload must not pass while the first reservation occupies the only file slot.');

        $rollback = new ReflectionMethod($manager, 'rollbackVolumeUploadReservation');
        $rollback->setAccessible(true);
        $rollback->invoke($manager, $first, $volume, 'products/first.pdf');

        $this->assertSame(0, DB::table('storage_volume_reservations')->where('storage_volume_id', $volume->id)->count());
        $third = $reserve->invoke($manager, $volume, 'products/third.pdf', 40);
        $this->assertIsString($third);

        $temporary = tempnam(sys_get_temp_dir(), 'farast-reservation-test-');
        file_put_contents($temporary, str_repeat('x', 40));
        $upload = new UploadedFile($temporary, 'third.pdf', 'application/pdf', UPLOAD_ERR_OK, true);
        $commit = new ReflectionMethod($manager, 'commitVolumeUploadReservation');
        $commit->setAccessible(true);
        $result = $commit->invoke(
            $manager,
            $third,
            $volume,
            'products/third.pdf',
            $upload,
            hash('sha256', str_repeat('x', 40)),
            StorageManager::CRITICAL,
            'products',
            'product',
            null,
            null,
            'private'
        );
        @unlink($temporary);

        $this->assertSame('active', $result['status']);
        $this->assertSame(40, (int) $volume->fresh()->used_bytes);
        $this->assertSame(1, (int) $volume->fresh()->object_count);
        $this->assertDatabaseMissing('storage_volume_reservations', ['reservation_key' => $third]);
    }

    public function test_failed_remote_cleanup_keeps_capacity_reserved(): void
    {
        $volume = StorageVolume::forceCreate([
            'drive_key' => 'iran_primary',
            'name' => 'Cleanup-pending reservation fixture',
            'provider' => 's3',
            'driver' => 's3',
            'capacity_bytes' => 100,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        DB::table('storage_volume_reservations')->insert([
            'storage_volume_id' => $volume->id,
            'reservation_key' => (string) \Illuminate\Support\Str::uuid(),
            'object_key' => 'products/uncertain.pdf',
            'bytes' => 80,
            'objects' => 1,
            'status' => 'cleanup_pending',
            'expires_at' => null,
            'metadata' => json_encode(['purpose' => 'managed_file_upload']),
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        $s3 = Mockery::mock(S3CompatibleAdapter::class);
        $s3->shouldReceive('delete')->once()->with(Mockery::type(StorageVolume::class), 'products/uncertain.pdf')
            ->andThrow(new \RuntimeException('remote delete unavailable'));
        $manager = new StorageManager($s3);
        $reserve = new ReflectionMethod($manager, 'reserveVolumeUpload');
        $reserve->setAccessible(true);

        $newReservation = $reserve->invoke($manager, $volume, 'products/new.pdf', 40);

        $this->assertNull($newReservation);
        $this->assertDatabaseHas('storage_volume_reservations', [
            'storage_volume_id' => $volume->id,
            'object_key' => 'products/uncertain.pdf',
            'status' => 'cleanup_pending',
            'bytes' => 80,
        ]);
    }

    public function test_expired_upload_reservation_is_deleted_before_capacity_is_reused(): void
    {
        $volume = StorageVolume::forceCreate([
            'drive_key' => 'iran_primary',
            'name' => 'Expired reservation fixture',
            'provider' => 'local',
            'driver' => 'local',
            'capacity_bytes' => 100,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        DB::table('storage_volume_reservations')->insert([
            'storage_volume_id' => $volume->id,
            'reservation_key' => (string) \Illuminate\Support\Str::uuid(),
            'object_key' => 'products/stale.pdf',
            'bytes' => 80,
            'objects' => 1,
            'status' => 'active',
            'expires_at' => now()->subHour(),
            'metadata' => json_encode(['purpose' => 'managed_file_upload']),
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);

        $manager = new StorageManager(Mockery::mock(S3CompatibleAdapter::class));
        $this->assertSame(1, $manager->cleanupStaleUploadReservations(10, $volume->id));
        $this->assertDatabaseMissing('storage_volume_reservations', ['storage_volume_id' => $volume->id]);
    }
}
