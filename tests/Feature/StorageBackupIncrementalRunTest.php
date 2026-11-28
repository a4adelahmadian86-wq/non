<?php

namespace Tests\Feature;

use App\Models\StorageBackupObject;
use App\Models\StorageBackupRun;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Services\Storage\StorageBackupService;
use App\Services\Storage\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class StorageBackupIncrementalRunTest extends TestCase
{
    use RefreshDatabase;

    private array $temporaryPaths = [];
    private ?string $originalDefaultConnection = null;

    protected function tearDown(): void
    {
        if ($this->originalDefaultConnection !== null) {
            DB::setDefaultConnection($this->originalDefaultConnection);
            DB::purge('backup_test');
        }

        foreach ($this->temporaryPaths as $path) {
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_baseline_unchanged_and_changed_runs_only_read_new_managed_content(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push') || ! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('Sodium secretstream and ZipArchive are required.');
        }

        $this->switchToFileBackedDatabase();

        $backupKey = str_repeat('incremental-run-test-key-', 3);
        config([
            'storage_management.backup.encryption_key' => $backupKey,
            'storage_management.backup.max_target_storage_bytes' => 4 * 1024 * 1024 * 1024,
            'storage_management.backup.max_class_a_ops_per_month' => 8000,
            'storage_management.backup.max_class_b_ops_per_month' => 80000,
            'storage_management.backup.max_iran_ops_per_month' => 7000,
            'storage_management.backup.max_iran_source_read_bytes_per_month' => 5 * 1024 * 1024 * 1024,
            'storage_management.backup.max_iran_source_read_bytes_per_run' => 1024 * 1024 * 1024,
            'storage_management.backup.keep_latest' => 1,
        ]);

        $sourceVolume = StorageVolume::forceCreate([
            'drive_key' => 'iran_primary',
            'name' => 'Iran source fixture',
            'driver' => 'local',
            'capacity_bytes' => 64 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $targetVolume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Tigris backup fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 4 * 1024 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $work = $this->temporaryDirectory();
        $sourcePath = $work.'/managed-source.bin';
        $firstPayload = 'FARAST knowledge payload version one';
        file_put_contents($sourcePath, $firstPayload);
        $fileKey = 'knowledge/products/42/content.json';
        $sourcePaths = [$fileKey => $sourcePath];
        $managedFile = StorageManagedFile::create([
            'storage_volume_id' => $sourceVolume->id,
            'drive_key' => 'iran_primary',
            'file_key' => $fileKey,
            'file_key_hash' => hash('sha256', $fileKey),
            'original_name' => 'content.json',
            'mime' => 'application/json',
            'size_bytes' => strlen($firstPayload),
            'checksum' => hash('sha256', $firstPayload),
            'classification' => 'critical',
            'source_module' => 'product_knowledge',
            'source_type' => 'fixture',
            'source_id' => 42,
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => [],
        ]);
        $deletedPayload = 'this source was deleted before the snapshot';
        $deletedFileKey = 'knowledge/products/42/deleted.json';
        StorageManagedFile::create([
            'storage_volume_id' => $sourceVolume->id,
            'drive_key' => 'iran_primary',
            'file_key' => $deletedFileKey,
            'file_key_hash' => hash('sha256', $deletedFileKey),
            'original_name' => 'deleted.json',
            'mime' => 'application/json',
            'size_bytes' => strlen($deletedPayload),
            'checksum' => hash('sha256', $deletedPayload),
            'classification' => 'critical',
            'source_module' => 'product_knowledge',
            'source_type' => 'fixture',
            'source_id' => 43,
            'visibility' => 'private',
            'status' => 'deleted',
            'metadata' => [],
        ]);

        $remoteObjects = [];
        $sourceReadCount = 0;
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->andReturn('backup-target');
        $storage->shouldReceive('exists')->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects): bool {
                return $disk === 'backup-target' && array_key_exists($key, $remoteObjects);
            }
        );
        $storage->shouldReceive('uploadBackup')->andReturnUsing(
            function (StorageVolume $volume, string $key, string $localPath) use (&$remoteObjects): void {
                $bytes = file_get_contents($localPath);
                if (! is_string($bytes)) {
                    throw new RuntimeException('Could not read local encrypted backup object.');
                }
                $remoteObjects[$key] = $bytes;
            }
        );
        $storage->shouldReceive('size')->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects, $sourceVolume, &$sourcePaths): int {
                if ($disk === 'storage_volume:'.$sourceVolume->id) {
                    return isset($sourcePaths[$key]) ? (int) filesize($sourcePaths[$key]) : 0;
                }

                return strlen($remoteObjects[$key] ?? '');
            }
        );
        $storage->shouldReceive('downloadTo')->andReturnUsing(
            function (string $disk, string $key, string $destination) use ($sourceVolume, &$sourcePaths, &$sourceReadCount, &$remoteObjects): void {
                if ($disk === 'storage_volume:'.$sourceVolume->id) {
                    $sourceReadCount++;
                    if (! isset($sourcePaths[$key]) || ! copy($sourcePaths[$key], $destination)) {
                        throw new RuntimeException('Could not read Iran-primary source fixture.');
                    }
                    return;
                }
                if ($disk === 'backup-target' && isset($remoteObjects[$key])) {
                    if (file_put_contents($destination, $remoteObjects[$key]) === false) {
                        throw new RuntimeException('Could not read remote backup fixture.');
                    }
                    return;
                }
                throw new RuntimeException('Requested backup fixture object does not exist.');
            }
        );
        $storage->shouldReceive('delete')->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects): bool {
                unset($remoteObjects[$key]);
                return true;
            }
        );

        $service = new StorageBackupService($storage);
        $runMethod = new \ReflectionMethod($service, 'runIncrementalLocked');
        $runMethod->setAccessible(true);
        $execute = fn (): array => $runMethod->invoke($service, 'weekly', collect([$targetVolume]));

        $firstResult = $execute()[0];
        $this->assertSame('completed', $firstResult['status']);
        $this->assertSame(1, $sourceReadCount);
        $this->assertSame(strlen($firstPayload), $firstResult['source_read_bytes']);
        $this->assertSame(0, StorageBackupObject::query()->where('storage_volume_id', $targetVolume->id)->where('sha256', hash('sha256', $deletedPayload))->count(), 'Deleted managed files must not be copied into a new snapshot.');
        $firstManagedObject = StorageBackupObject::query()
            ->where('storage_volume_id', $targetVolume->id)
            ->where('sha256', hash('sha256', $firstPayload))
            ->firstOrFail();

        $secondResult = $execute()[0];
        $this->assertSame('completed', $secondResult['status']);
        $this->assertSame(1, $sourceReadCount, 'An unchanged managed object must be reused without another Iran-primary read.');
        $this->assertSame(0, $secondResult['source_read_bytes']);
        $this->assertSame((int) $firstManagedObject->id, (int) StorageBackupObject::query()
            ->where('storage_volume_id', $targetVolume->id)
            ->where('sha256', hash('sha256', $firstPayload))
            ->value('id'));

        $newPayload = 'A second document added after the initial baseline';
        $newSourcePath = $work.'/new-managed-source.bin';
        file_put_contents($newSourcePath, $newPayload);
        $newFileKey = 'knowledge/products/42/new-content.json';
        $sourcePaths[$newFileKey] = $newSourcePath;
        $newManagedFile = StorageManagedFile::create([
            'storage_volume_id' => $sourceVolume->id,
            'drive_key' => 'iran_primary',
            'file_key' => $newFileKey,
            'file_key_hash' => hash('sha256', $newFileKey),
            'original_name' => 'new-content.json',
            'mime' => 'application/json',
            'size_bytes' => strlen($newPayload),
            'checksum' => hash('sha256', $newPayload),
            'classification' => 'critical',
            'source_module' => 'product_knowledge',
            'source_type' => 'fixture',
            'source_id' => 44,
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => [],
        ]);

        $thirdResult = $execute()[0];
        $this->assertSame('completed', $thirdResult['status']);
        $this->assertSame(2, $sourceReadCount, 'A newly added managed object must be read exactly once.');
        $this->assertSame(strlen($newPayload), $thirdResult['source_read_bytes']);
        $this->assertSame(1, StorageBackupObject::query()
            ->where('storage_volume_id', $targetVolume->id)
            ->where('sha256', hash('sha256', $newPayload))
            ->count());

        $secondPayload = 'FARAST knowledge payload version two - changed';
        file_put_contents($sourcePath, $secondPayload);
        clearstatcache(true, $sourcePath);
        $managedFile->update([
            'size_bytes' => strlen($secondPayload),
            'checksum' => hash('sha256', $secondPayload),
        ]);

        $fourthResult = $execute()[0];
        $this->assertSame('completed', $fourthResult['status']);
        $this->assertSame(3, $sourceReadCount, 'A changed managed object must be read exactly once, while the new object is reused.');
        $this->assertSame(strlen($secondPayload), $fourthResult['source_read_bytes']);
        $this->assertDatabaseHas('storage_backup_usage_periods', [
            'storage_volume_id' => $targetVolume->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'source_read_operations' => 6,
            'source_read_bytes' => strlen($firstPayload) + strlen($newPayload) + strlen($secondPayload),
        ]);
        $this->assertSame(1, StorageBackupObject::query()
            ->where('storage_volume_id', $targetVolume->id)
            ->where('sha256', hash('sha256', $secondPayload))
            ->count());
        $this->assertSame(1, StorageBackupObject::query()
            ->where('storage_volume_id', $targetVolume->id)
            ->where('sha256', hash('sha256', $newPayload))
            ->count(), 'A newly added object must remain referenced by the latest manifest.');
        $this->assertSame(0, StorageBackupObject::query()
            ->where('storage_volume_id', $targetVolume->id)
            ->where('sha256', hash('sha256', $firstPayload))
            ->count(), 'The superseded managed blob should be pruned after its last manifest reference is removed.');
        $this->assertSame(1, StorageBackupRun::query()
            ->where('storage_volume_id', $targetVolume->id)
            ->where('source_name', 'application')
            ->where('status', 'completed')
            ->count(), 'Retention should leave only the newest completed backup manifest.');
        $this->assertDatabaseHas('storage_managed_files', ['id' => $managedFile->id]);
        $this->assertDatabaseHas('storage_managed_files', ['id' => $newManagedFile->id]);
    }

    public function test_missing_source_checksum_fails_before_any_iran_head_or_get(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push') || ! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('Sodium secretstream and ZipArchive are required.');
        }

        $this->switchToFileBackedDatabase();
        config([
            'storage_management.backup.encryption_key' => str_repeat('missing-checksum-key-', 3),
            'storage_management.backup.max_target_storage_bytes' => 4 * 1024 * 1024 * 1024,
            'storage_management.backup.max_class_a_ops_per_month' => 8000,
            'storage_management.backup.max_class_b_ops_per_month' => 80000,
            'storage_management.backup.max_iran_ops_per_month' => 7000,
            'storage_management.backup.max_iran_source_read_bytes_per_month' => 5 * 1024 * 1024 * 1024,
            'storage_management.backup.max_iran_source_read_bytes_per_run' => 4 * 1024 * 1024 * 1024,
        ]);

        $sourceVolume = StorageVolume::forceCreate([
            'drive_key' => 'iran_primary',
            'name' => 'Missing checksum source',
            'driver' => 'local',
            'capacity_bytes' => 64 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $targetVolume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Missing checksum Tigris target',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 4 * 1024 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        StorageManagedFile::create([
            'storage_volume_id' => $sourceVolume->id,
            'drive_key' => 'iran_primary',
            'file_key' => 'knowledge/missing-checksum.json',
            'file_key_hash' => hash('sha256', 'knowledge/missing-checksum.json'),
            'original_name' => 'missing-checksum.json',
            'mime' => 'application/json',
            'size_bytes' => 123,
            'checksum' => '',
            'classification' => 'critical',
            'source_module' => 'product_knowledge',
            'source_type' => 'fixture',
            'source_id' => 99,
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => [],
        ]);

        $remoteObjects = [];
        $sourceHeadCount = 0;
        $sourceGetCount = 0;
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->andReturn('backup-target');
        $storage->shouldReceive('uploadBackup')->andReturnUsing(
            function (StorageVolume $volume, string $key, string $localPath) use (&$remoteObjects): void {
                $remoteObjects[$key] = file_get_contents($localPath);
            }
        );
        $storage->shouldReceive('size')->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects, &$sourceHeadCount, $sourceVolume): int {
                if ($disk === 'storage_volume:'.$sourceVolume->id) {
                    $sourceHeadCount++;
                    return 123;
                }

                return strlen($remoteObjects[$key] ?? '');
            }
        );
        $storage->shouldReceive('downloadTo')->andReturnUsing(
            function (string $disk, string $key, string $destination) use (&$remoteObjects, &$sourceGetCount, $sourceVolume): void {
                if ($disk === 'storage_volume:'.$sourceVolume->id) {
                    $sourceGetCount++;
                    throw new RuntimeException('Iran source GET must not occur without a checksum.');
                }
                if (! isset($remoteObjects[$key]) || file_put_contents($destination, $remoteObjects[$key]) === false) {
                    throw new RuntimeException('Expected local backup fixture object is missing.');
                }
            }
        );
        $storage->shouldReceive('delete')->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects): bool {
                unset($remoteObjects[$key]);
                return true;
            }
        );

        $service = new StorageBackupService($storage);
        $runMethod = new \ReflectionMethod($service, 'runIncrementalLocked');
        $runMethod->setAccessible(true);

        try {
            $runMethod->invoke($service, 'weekly', collect([$targetVolume]));
            $this->fail('A managed file without a checksum must fail closed.');
        } catch (\ReflectionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('SHA-256', $exception->getMessage());
        }

        $this->assertSame(0, $sourceHeadCount, 'No metered HEAD request may occur when the SQL checksum is missing.');
        $this->assertSame(0, $sourceGetCount, 'No metered GET may occur when the SQL checksum is missing.');
    }

    public function test_source_head_size_mismatch_stops_before_metered_get(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push') || ! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('Sodium secretstream and ZipArchive are required.');
        }

        $this->switchToFileBackedDatabase();
        config([
            'storage_management.backup.encryption_key' => str_repeat('size-preflight-key-', 3),
            'storage_management.backup.max_target_storage_bytes' => 4 * 1024 * 1024 * 1024,
            'storage_management.backup.max_class_a_ops_per_month' => 8000,
            'storage_management.backup.max_class_b_ops_per_month' => 80000,
            'storage_management.backup.max_iran_ops_per_month' => 7000,
            'storage_management.backup.max_iran_source_read_bytes_per_month' => 5 * 1024 * 1024 * 1024,
            'storage_management.backup.max_iran_source_read_bytes_per_run' => 4 * 1024 * 1024 * 1024,
        ]);

        $sourceVolume = StorageVolume::forceCreate([
            'drive_key' => 'iran_primary',
            'name' => 'Stale size source',
            'driver' => 'local',
            'capacity_bytes' => 64 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        $targetVolume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Stale size Tigris target',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 4 * 1024 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);
        StorageManagedFile::create([
            'storage_volume_id' => $sourceVolume->id,
            'drive_key' => 'iran_primary',
            'file_key' => 'knowledge/stale-size.json',
            'file_key_hash' => hash('sha256', 'knowledge/stale-size.json'),
            'original_name' => 'stale-size.json',
            'mime' => 'application/json',
            'size_bytes' => 3,
            'checksum' => hash('sha256', 'abc'),
            'classification' => 'critical',
            'source_module' => 'product_knowledge',
            'source_type' => 'fixture',
            'source_id' => 100,
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => [],
        ]);

        $remoteObjects = [];
        $sourceHeadCount = 0;
        $sourceGetCount = 0;
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->andReturn('backup-target');
        $storage->shouldReceive('uploadBackup')->andReturnUsing(
            function (StorageVolume $volume, string $key, string $localPath) use (&$remoteObjects): void {
                $remoteObjects[$key] = file_get_contents($localPath);
            }
        );
        $storage->shouldReceive('size')->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects, &$sourceHeadCount, $sourceVolume): int {
                if ($disk === 'storage_volume:'.$sourceVolume->id) {
                    $sourceHeadCount++;
                    return 4;
                }

                return strlen($remoteObjects[$key] ?? '');
            }
        );
        $storage->shouldReceive('downloadTo')->andReturnUsing(
            function (string $disk, string $key, string $destination) use (&$remoteObjects, &$sourceGetCount, $sourceVolume): void {
                if ($disk === 'storage_volume:'.$sourceVolume->id) {
                    $sourceGetCount++;
                    throw new RuntimeException('Iran source GET must not occur after a size mismatch.');
                }
                if (! isset($remoteObjects[$key]) || file_put_contents($destination, $remoteObjects[$key]) === false) {
                    throw new RuntimeException('Expected local backup fixture object is missing.');
                }
            }
        );
        $storage->shouldReceive('delete')->andReturnUsing(
            function (string $disk, string $key) use (&$remoteObjects): bool {
                unset($remoteObjects[$key]);
                return true;
            }
        );

        $service = new StorageBackupService($storage);
        $runMethod = new \ReflectionMethod($service, 'runIncrementalLocked');
        $runMethod->setAccessible(true);

        try {
            $runMethod->invoke($service, 'weekly', collect([$targetVolume]));
            $this->fail('A stale source size must stop the backup before GET.');
        } catch (\ReflectionException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('اندازه واقعی فایل', $exception->getMessage());
        }

        $this->assertSame(1, $sourceHeadCount, 'Exactly one HEAD size preflight is expected.');
        $this->assertSame(0, $sourceGetCount, 'A stale size must prevent the metered GET.');
    }

    private function switchToFileBackedDatabase(): void
    {
        $this->originalDefaultConnection = config('database.default');
        $databasePath = $this->temporaryDirectory().'/backup-test.sqlite';
        touch($databasePath);

        $sqliteConfig = config('database.connections.sqlite');
        $sqliteConfig['database'] = $databasePath;
        config(['database.connections.backup_test' => $sqliteConfig]);
        DB::purge('backup_test');
        DB::setDefaultConnection('backup_test');

        $exitCode = Artisan::call('migrate', ['--database' => 'backup_test', '--force' => true]);
        if ($exitCode !== 0) {
            throw new RuntimeException('Could not migrate the file-backed backup integration database: '.Artisan::output());
        }
    }

    private function temporaryDirectory(): string
    {
        $path = sys_get_temp_dir().'/farast-incremental-run-'.bin2hex(random_bytes(8));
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
