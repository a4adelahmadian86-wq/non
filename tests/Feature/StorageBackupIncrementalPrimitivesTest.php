<?php

namespace Tests\Feature;

use App\Models\StorageBackupObject;
use App\Models\StorageVolume;
use App\Services\Storage\StorageBackupService;
use App\Services\Storage\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class StorageBackupIncrementalPrimitivesTest extends TestCase
{
    use RefreshDatabase;

    private array $temporaryPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryPaths as $path) {
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_content_addressed_backup_blob_is_uploaded_once_and_reused(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            $this->markTestSkipped('Sodium secretstream is not available in this PHP runtime.');
        }

        config([
            'storage_management.backup.encryption_key' => str_repeat('backup-key-', 8),
            'storage_management.backup.max_target_storage_bytes' => 4 * 1024 * 1024,
            'storage_management.backup.max_class_a_ops_per_month' => 8000,
            'storage_management.backup.max_class_b_ops_per_month' => 80000,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Tigris test volume',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 4 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $work = $this->temporaryDirectory();
        $source = $work.'/source.txt';
        file_put_contents($source, 'sensitive FARAST backup payload');

        $remoteObjects = [];
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->andReturn('storage_volume:'.$volume->id);
        $storage->shouldNotReceive('exists');
        $storage->shouldReceive('uploadBackup')->once()->andReturnUsing(
            function (StorageVolume $target, string $key, string $localPath) use (&$remoteObjects): void {
                $remoteObjects[$key] = file_get_contents($localPath);
            }
        );
        $storage->shouldReceive('size')->once()->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects): int {
                return strlen($remoteObjects[$key] ?? '');
            }
        );
        $storage->shouldReceive('downloadTo')->once()->andReturnUsing(
            function (string $disk, string $key, string $targetPath) use (&$remoteObjects): void {
                file_put_contents($targetPath, $remoteObjects[$key] ?? '');
            }
        );

        $service = new StorageBackupService($storage);
        $method = new ReflectionMethod($service, 'storeBackupObject');
        $method->setAccessible(true);

        $first = $method->invoke($service, $volume, $source, str_repeat('backup-key-', 8), $work, ['source_kind' => 'test']);
        $second = $method->invoke($service, $volume, $source, str_repeat('backup-key-', 8), $work, ['source_kind' => 'test']);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, count($remoteObjects));
        $this->assertSame(1, StorageBackupObject::query()->count());
        $this->assertSame(1, (int) $volume->fresh()->object_count);
        $this->assertStringNotContainsString('sensitive FARAST backup payload', reset($remoteObjects));
        $this->assertStringNotContainsString(hash('sha256', 'sensitive FARAST backup payload'), $first->object_key);
    }

    public function test_deduplication_does_not_reuse_ciphertext_after_backup_key_rotation(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            $this->markTestSkipped('Sodium secretstream is not available in this PHP runtime.');
        }

        config([
            'storage_management.backup.max_target_storage_bytes' => 4 * 1024 * 1024,
            'storage_management.backup.max_class_a_ops_per_month' => 8000,
            'storage_management.backup.max_class_b_ops_per_month' => 80000,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Tigris key rotation fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 4 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $work = $this->temporaryDirectory();
        $source = $work.'/source.txt';
        file_put_contents($source, 'same plaintext must be encrypted again under a rotated key');

        $remoteObjects = [];
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->andReturn('storage_volume:'.$volume->id);
        $storage->shouldReceive('uploadBackup')->twice()->andReturnUsing(
            function (StorageVolume $target, string $key, string $localPath) use (&$remoteObjects): void {
                $remoteObjects[$key] = file_get_contents($localPath);
            }
        );
        $storage->shouldReceive('size')->twice()->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects): int {
                return strlen($remoteObjects[$key] ?? '');
            }
        );
        $storage->shouldReceive('downloadTo')->twice()->andReturnUsing(
            function (string $disk, string $key, string $targetPath) use (&$remoteObjects): void {
                file_put_contents($targetPath, $remoteObjects[$key] ?? '');
            }
        );

        $service = new StorageBackupService($storage);
        $method = new ReflectionMethod($service, 'storeBackupObject');
        $method->setAccessible(true);
        $firstKey = str_repeat('first-backup-key-', 3);
        $secondKey = str_repeat('second-backup-key-', 3);

        $first = $method->invoke($service, $volume, $source, $firstKey, $work, ['source_kind' => 'test']);
        $second = $method->invoke($service, $volume, $source, $secondKey, $work, ['source_kind' => 'test']);

        $this->assertNotSame($first->id, $second->id);
        $this->assertNotSame($first->key_fingerprint, $second->key_fingerprint);
        $this->assertNotSame($first->object_key, $second->object_key);
        $this->assertSame(2, count($remoteObjects));
        $this->assertSame(2, StorageBackupObject::query()->count());
        $this->assertSame(2, (int) $volume->fresh()->object_count);
    }

    public function test_partial_remote_upload_is_deleted_and_never_registered(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            $this->markTestSkipped('Sodium secretstream is not available in this PHP runtime.');
        }

        config([
            'storage_management.backup.max_target_storage_bytes' => 4 * 1024 * 1024,
            'storage_management.backup.max_class_a_ops_per_month' => 8000,
            'storage_management.backup.max_class_b_ops_per_month' => 80000,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Partial upload fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 4 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $work = $this->temporaryDirectory();
        $source = $work.'/source.txt';
        file_put_contents($source, 'partial remote uploads must never be left as untracked backup blobs');

        $remoteObjects = [];
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->once()->andReturn('backup-target');
        $storage->shouldReceive('uploadBackup')->once()->andReturnUsing(
            function (StorageVolume $target, string $key, string $localPath) use (&$remoteObjects): void {
                $remoteObjects[$key] = 'partial-object-bytes';
                throw new RuntimeException('simulated connection reset after partial upload');
            }
        );
        $storage->shouldReceive('delete')->once()->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects): bool {
                unset($remoteObjects[$key]);
                return true;
            }
        );
        $storage->shouldNotReceive('size');
        $storage->shouldNotReceive('downloadTo');

        $service = new StorageBackupService($storage);
        $method = new ReflectionMethod($service, 'storeBackupObject');
        $method->setAccessible(true);

        try {
            $method->invoke($service, $volume, $source, str_repeat('partial-upload-key-', 3), $work, ['source_kind' => 'test']);
            $this->fail('A partial upload must fail and be cleaned up.');
        } catch (\ReflectionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('simulated connection reset', $exception->getMessage());
        }

        $this->assertSame([], $remoteObjects);
        $this->assertSame(0, StorageBackupObject::query()->count());
        $this->assertSame(0, (int) $volume->fresh()->used_bytes);
        $this->assertSame(0, (int) $volume->fresh()->object_count);
    }

    public function test_recent_orphaned_blobs_are_kept_for_resumable_retries_then_pruned_after_grace(): void
    {
        config(['storage_management.backup.orphan_grace_days' => 35]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Orphan grace fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 4 * 1024 * 1024,
            'used_bytes' => 256,
            'object_count' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $object = StorageBackupObject::create([
            'storage_volume_id' => $volume->id,
            'sha256' => str_repeat('d', 64),
            'key_fingerprint' => str_repeat('e', 64),
            'size_bytes' => 200,
            'object_key' => 'objects/ab/'.str_repeat('f', 64).'.enc',
            'encrypted_size_bytes' => 256,
            'status' => 'verified',
            'verified_at' => now(),
            'metadata' => ['source_kind' => 'interrupted_baseline'],
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->once()->andReturn('backup-target');
        $storage->shouldReceive('delete')->once()->with('backup-target', $object->object_key)->andReturn(true);
        $service = new StorageBackupService($storage);
        $method = new ReflectionMethod($service, 'pruneOrphanBackupObjects');
        $method->setAccessible(true);

        $method->invoke($service, $volume);
        $this->assertDatabaseHas('storage_backup_objects', ['id' => $object->id]);

        Carbon::setTestNow(now()->addDays(36));
        try {
            $method->invoke($service, $volume);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertDatabaseMissing('storage_backup_objects', ['id' => $object->id]);
        $this->assertSame(0, (int) $volume->fresh()->used_bytes);
        $this->assertSame(0, (int) $volume->fresh()->object_count);
    }

    public function test_large_core_snapshot_is_split_into_reusable_encrypted_chunks(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            $this->markTestSkipped('Sodium secretstream is not available in this PHP runtime.');
        }

        $backupKey = str_repeat('chunked-core-test-key-', 3);
        config([
            'storage_management.backup.encryption_key' => $backupKey,
            'storage_management.backup.max_target_storage_bytes' => 32 * 1024 * 1024,
            'storage_management.backup.max_class_a_ops_per_month' => 8000,
            'storage_management.backup.max_class_b_ops_per_month' => 80000,
            'storage_management.backup.max_iran_ops_per_month' => 7000,
            'storage_management.backup.max_iran_source_read_bytes_per_month' => 5 * 1024 * 1024 * 1024,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Chunked core fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 32 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $work = $this->temporaryDirectory();
        $source = $work.'/large-core.zip';
        $stream = fopen($source, 'wb');
        fwrite($stream, str_repeat('A', 8 * 1024 * 1024));
        fwrite($stream, str_repeat('B', 1024));
        fclose($stream);
        $expectedSize = filesize($source);
        $expectedSha = hash_file('sha256', $source);

        $remoteObjects = [];
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->andReturn('storage_volume:'.$volume->id);
        $storage->shouldReceive('uploadBackup')->twice()->andReturnUsing(
            function (StorageVolume $target, string $key, string $localPath) use (&$remoteObjects): void {
                $remoteObjects[$key] = file_get_contents($localPath);
            }
        );
        $storage->shouldReceive('size')->twice()->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects): int {
                return strlen($remoteObjects[$key] ?? '');
            }
        );
        $storage->shouldReceive('downloadTo')->twice()->andReturnUsing(
            function (string $disk, string $key, string $destination) use (&$remoteObjects): void {
                file_put_contents($destination, $remoteObjects[$key] ?? '');
            }
        );

        $service = new StorageBackupService($storage);
        $method = new ReflectionMethod($service, 'storeCoreBackupObjects');
        $method->setAccessible(true);
        $objectIds = [];
        $arguments = [$volume, $source, $backupKey, $work, &$objectIds];
        $descriptor = $method->invokeArgs($service, $arguments);

        $this->assertSame('chunked-v1', $descriptor['format']);
        $this->assertSame($expectedSize, $descriptor['size_bytes']);
        $this->assertSame($expectedSha, $descriptor['sha256']);
        $this->assertSame(8388608, $descriptor['chunk_size_bytes']);
        $this->assertCount(2, $descriptor['chunks']);
        $this->assertCount(2, $objectIds);
        $this->assertCount(2, $remoteObjects);
        $this->assertSame(2, (int) $volume->fresh()->object_count);
    }

    public function test_monthly_tigris_operation_budget_stops_before_overage(): void
    {
        config([
            'storage_management.backup.max_class_a_ops_per_month' => 1,
            'storage_management.backup.max_class_b_ops_per_month' => 10,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Tigris budget fixture',
            'driver' => 'local',
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $service = new StorageBackupService(Mockery::mock(StorageManager::class));
        $method = new ReflectionMethod($service, 'reserveBackupUsage');
        $method->setAccessible(true);
        $method->invoke($service, $volume, 'class_a');

        try {
            $method->invoke($service, $volume, 'class_a');
            $this->fail('The second Class A operation must be blocked before exceeding the configured budget.');
        } catch (\ReflectionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('سقف امن عملیات ماهانه', $exception->getMessage());
        }

        $this->assertDatabaseHas('storage_backup_usage_periods', [
            'storage_volume_id' => $volume->id,
            'class_a_operations' => 1,
        ]);
    }

    public function test_monthly_iran_source_read_budget_is_reserved_before_download(): void
    {
        config([
            'storage_management.backup.max_iran_ops_per_month' => 10,
            'storage_management.backup.max_iran_source_read_bytes_per_month' => 1024,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Tigris source budget fixture',
            'driver' => 'local',
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $service = new StorageBackupService(Mockery::mock(StorageManager::class));
        $method = new ReflectionMethod($service, 'reserveBackupUsage');
        $method->setAccessible(true);
        $method->invoke($service, $volume, 'source_read', 1, 1024);

        try {
            $method->invoke($service, $volume, 'source_read', 1, 1);
            $this->fail('Iran source bytes must be blocked before exceeding the monthly budget.');
        } catch (\ReflectionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('ترافیک خواندن ماهانه از مبدأ ایران', $exception->getMessage());
        }

        $this->assertDatabaseHas('storage_backup_usage_periods', [
            'storage_volume_id' => $volume->id,
            'source_read_operations' => 1,
            'source_read_bytes' => 1024,
            'class_b_operations' => 0,
        ]);
    }


    public function test_missing_referenced_blob_is_marked_for_budgeted_rehydration_without_downloading_in_lookup(): void
    {
        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Tigris missing-object fixture',
            'driver' => 'local',
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $backupKey = str_repeat('backup-key-', 8);
        $object = StorageBackupObject::create([
            'storage_volume_id' => $volume->id,
            'sha256' => str_repeat('a', 64),
            'key_fingerprint' => hash_hmac('sha256', 'farast-backup-object-key-id-v1', $backupKey),
            'size_bytes' => 128,
            'object_key' => 'objects/aa/'.str_repeat('b', 64).'.enc',
            'encrypted_size_bytes' => 160,
            'status' => 'verified',
            'verified_at' => now()->subDays(31),
            'metadata' => [],
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->once()->andReturn('storage_volume:'.$volume->id);
        $storage->shouldReceive('exists')->once()->andReturn(false);
        $storage->shouldNotReceive('downloadTo');

        $service = new StorageBackupService($storage);
        $method = new ReflectionMethod($service, 'findReusableBackupObject');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($service, $volume, str_repeat('a', 64), $backupKey));
        $this->assertSame('missing', $object->fresh()->status);
    }

    public function test_core_archive_can_exclude_managed_staging_files_that_are_manifested_separately(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive is not available in this PHP runtime.');
        }

        $directory = $this->temporaryDirectory();
        $sourceDirectory = $directory.'/source';
        mkdir($sourceDirectory, 0700, true);
        file_put_contents($sourceDirectory.'/staged.txt', 'staged managed file');
        file_put_contents($sourceDirectory.'/ordinary.txt', 'ordinary private file');

        $archivePath = $directory.'/core.zip';
        $zip = new \ZipArchive();
        $this->assertSame(true, $zip->open($archivePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $this->assertTrue($zip->setPassword('fixture-password'));
        $entries = [];
        $service = new StorageBackupService(Mockery::mock(StorageManager::class));
        $method = new ReflectionMethod($service, 'addDirectory');
        $method->setAccessible(true);
        $arguments = [$zip, $sourceDirectory, 'private', &$entries, ['staged.txt' => true]];
        $method->invokeArgs($service, $arguments);
        $this->assertTrue($zip->close());

        $verify = new \ZipArchive();
        $this->assertSame(true, $verify->open($archivePath));
        $this->assertFalse($verify->locateName('private/staged.txt') !== false);
        $this->assertNotFalse($verify->locateName('private/ordinary.txt'));
        $verify->close();
    }

    public function test_remote_backup_read_is_reserved_before_restore_or_verification_download(): void
    {
        config([
            'storage_management.backup.max_class_b_ops_per_month' => 10,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Tigris read budget fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $service = new StorageBackupService(Mockery::mock(StorageManager::class));
        $service->reserveExternalBackupRead($volume, 2);

        $this->assertDatabaseHas('storage_backup_usage_periods', [
            'storage_volume_id' => $volume->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'class_b_operations' => 2,
        ]);
    }

    public function test_remote_backup_read_reservation_leaves_domestic_volume_restore_compatible(): void
    {
        $volume = StorageVolume::forceCreate([
            'drive_key' => 'iran_backup',
            'name' => 'Domestic legacy backup fixture',
            'provider' => 'arvan',
            'driver' => 'local',
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $service = new StorageBackupService(Mockery::mock(StorageManager::class));
        $service->reserveExternalBackupRead($volume);

        $this->assertDatabaseMissing('storage_backup_usage_periods', [
            'storage_volume_id' => $volume->id,
            'period_start' => now()->startOfMonth()->toDateString(),
        ]);
    }

    public function test_external_backup_download_bytes_are_metered_for_audit(): void
    {
        config([
            'storage_management.backup.max_class_b_ops_per_month' => 100,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Tigris egress budget fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $service = new StorageBackupService(Mockery::mock(StorageManager::class));
        $service->reserveExternalBackupRead($volume, 1, 80);
        $service->reserveExternalBackupRead($volume, 1, 21);

        $this->assertDatabaseHas('storage_backup_usage_periods', [
            'storage_volume_id' => $volume->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'class_b_operations' => 2,
            'downloaded_bytes' => 101,
        ]);
    }

    public function test_failed_run_core_blob_is_deleted_and_capacity_released_when_unreferenced(): void
    {
        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Core cleanup fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 1024 * 1024,
            'used_bytes' => 500,
            'object_count' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $object = StorageBackupObject::create([
            'storage_volume_id' => $volume->id,
            'sha256' => hash('sha256', 'core snapshot'),
            'key_fingerprint' => hash('sha256', 'backup key'),
            'size_bytes' => 400,
            'object_key' => 'objects/ab/core-snapshot.enc',
            'encrypted_size_bytes' => 500,
            'status' => 'verified',
            'verified_at' => now(),
            'metadata' => ['source_kind' => 'local_snapshot_core'],
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->once()->andReturn('storage_volume:'.$volume->id);
        $storage->shouldReceive('delete')->once()->with('storage_volume:'.$volume->id, $object->object_key);
        $service = new StorageBackupService($storage);
        $method = new ReflectionMethod($service, 'cleanupUnreferencedBackupObject');
        $method->setAccessible(true);
        $method->invoke($service, $volume, $object);

        $this->assertDatabaseMissing('storage_backup_objects', ['id' => $object->id]);
        $this->assertSame(0, (int) $volume->fresh()->used_bytes);
        $this->assertSame(0, (int) $volume->fresh()->object_count);
    }

    public function test_failed_core_blob_delete_keeps_capacity_reserved_and_blocks_reuse(): void
    {
        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Core cleanup failure fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 1024 * 1024,
            'used_bytes' => 500,
            'object_count' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $object = StorageBackupObject::create([
            'storage_volume_id' => $volume->id,
            'sha256' => hash('sha256', 'core snapshot failed'),
            'key_fingerprint' => hash('sha256', 'backup key'),
            'size_bytes' => 400,
            'object_key' => 'objects/ab/core-snapshot-failed.enc',
            'encrypted_size_bytes' => 500,
            'status' => 'verified',
            'verified_at' => now(),
            'metadata' => ['source_kind' => 'local_snapshot_core'],
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->once()->andReturn('storage_volume:'.$volume->id);
        $storage->shouldReceive('delete')->once()->andThrow(new RuntimeException('simulated cleanup failure'));
        $service = new StorageBackupService($storage);
        $method = new ReflectionMethod($service, 'cleanupUnreferencedBackupObject');
        $method->setAccessible(true);
        $method->invoke($service, $volume, $object);

        $this->assertSame('cleanup_pending', $object->fresh()->status);
        $this->assertTrue((bool) data_get($object->fresh()->metadata, 'cleanup_pending'));
        $this->assertSame(500, (int) $volume->fresh()->used_bytes);
        $this->assertSame(1, (int) $volume->fresh()->object_count);
    }

    public function test_missing_managed_blob_is_rehydrated_from_source_and_reuses_reserved_row(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            $this->markTestSkipped('Sodium secretstream is not available in this PHP runtime.');
        }

        config([
            'storage_management.backup.encryption_key' => str_repeat('backup-key-', 8),
            'storage_management.backup.max_target_storage_bytes' => 4 * 1024 * 1024,
            'storage_management.backup.max_class_a_ops_per_month' => 8000,
            'storage_management.backup.max_class_b_ops_per_month' => 80000,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Missing blob rehydration fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 4 * 1024 * 1024,
            'used_bytes' => 500,
            'object_count' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $payload = 'recoverable managed source content';
        $checksum = hash('sha256', $payload);
        $backupKey = str_repeat('backup-key-', 8);
        $object = StorageBackupObject::create([
            'storage_volume_id' => $volume->id,
            'sha256' => $checksum,
            'key_fingerprint' => hash_hmac('sha256', 'farast-backup-object-key-id-v1', $backupKey),
            'size_bytes' => strlen($payload),
            'object_key' => 'objects/ab/missing-managed-blob.enc',
            'encrypted_size_bytes' => 500,
            'status' => 'verified',
            'verified_at' => now()->subDays(31),
            'metadata' => ['source_kind' => 'managed_remote'],
        ]);

        $work = $this->temporaryDirectory();
        $source = $work.'/source.txt';
        file_put_contents($source, $payload);
        $remoteObjects = [];
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->andReturn('storage_volume:'.$volume->id);
        $storage->shouldReceive('exists')->once()->andReturn(false);
        $storage->shouldReceive('uploadBackup')->once()->andReturnUsing(
            function (StorageVolume $target, string $key, string $localPath) use (&$remoteObjects): void {
                $remoteObjects[$key] = file_get_contents($localPath);
            }
        );
        $storage->shouldReceive('size')->once()->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects): int {
                return strlen($remoteObjects[$key] ?? '');
            }
        );
        $storage->shouldReceive('downloadTo')->once()->andReturnUsing(
            function (string $disk, string $key, string $destination) use (&$remoteObjects): void {
                file_put_contents($destination, $remoteObjects[$key] ?? '');
            }
        );

        $service = new StorageBackupService($storage);
        $find = new ReflectionMethod($service, 'findReusableBackupObject');
        $find->setAccessible(true);
        $this->assertNull($find->invoke($service, $volume, $checksum, $backupKey));
        $this->assertSame('missing', $object->fresh()->status);

        $store = new ReflectionMethod($service, 'storeBackupObject');
        $store->setAccessible(true);
        $restored = $store->invoke($service, $volume, $source, $backupKey, $work, ['source_kind' => 'managed_remote'], false);

        $this->assertSame($object->id, $restored->id);
        $this->assertSame('verified', $restored->status);
        $this->assertSame(1, (int) $volume->fresh()->object_count);
        $this->assertSame((int) $restored->encrypted_size_bytes, (int) $volume->fresh()->used_bytes);
        $this->assertCount(1, $remoteObjects);
    }

    public function test_stale_uploading_blob_is_marked_missing_for_safe_rehydration(): void
    {
        $backupKey = str_repeat('backup-key-', 8);
        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Stale upload recovery fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 1024 * 1024,
            'used_bytes' => 500,
            'object_count' => 1,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $object = StorageBackupObject::create([
            'storage_volume_id' => $volume->id,
            'sha256' => hash('sha256', 'stale uploading payload'),
            'key_fingerprint' => hash_hmac('sha256', 'farast-backup-object-key-id-v1', $backupKey),
            'size_bytes' => 20,
            'object_key' => 'objects/ab/stale-upload.enc',
            'encrypted_size_bytes' => 500,
            'status' => 'uploading',
            'verified_at' => null,
            'metadata' => ['upload_started_at' => now()->subDays(2)->toIso8601String()],
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $service = new StorageBackupService($storage);
        $method = new ReflectionMethod($service, 'findReusableBackupObject');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($service, $volume, $object->sha256, $backupKey));
        $this->assertSame('missing', $object->fresh()->status);
        $this->assertNotNull(data_get($object->fresh()->metadata, 'stale_upload_recovery_at'));
        $this->assertNull($method->invoke($service, $volume, $object->sha256, $backupKey));
        $storage->shouldNotHaveReceived('exists');
    }

    private function temporaryDirectory(): string
    {
        $path = sys_get_temp_dir().'/farast-backup-incremental-'.bin2hex(random_bytes(8));
        if (! mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new RuntimeException('Could not create temporary test directory.');
        }
        $this->temporaryPaths[] = $path;

        return $path;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
