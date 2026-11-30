<?php

namespace Tests\Feature;

use App\Console\Commands\RestoreStorageBackup;
use App\Models\StorageBackupRun;
use App\Models\StorageVolume;
use App\Services\Storage\StorageBackupObjectCipher;
use App\Services\Storage\StorageBackupService;
use App\Services\Storage\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class StorageBackupIncrementalRestoreTest extends TestCase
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

    public function test_v3_manifest_materializes_and_authenticates_core_and_managed_blobs(): void
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push') || ! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('Sodium secretstream and ZipArchive are required.');
        }

        $backupKey = str_repeat('restore-test-key-', 4);
        config(['storage_management.backup.encryption_key' => $backupKey]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Tigris restore fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 16 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $work = $this->temporaryDirectory();
        $sql = "CREATE TABLE restore_probe (id INTEGER PRIMARY KEY);\nINSERT INTO restore_probe VALUES (7);\n";
        $filler = random_bytes(8 * 1024 * 1024 + 1024);
        $managed = 'restored FARAST managed object';
        $managedSource = $work.'/managed-source';
        file_put_contents($managedSource, $managed);

        $cipher = new StorageBackupObjectCipher();
        $managedEncrypted = $work.'/managed.enc';
        $managedMeta = $cipher->encryptFile($managedSource, $managedEncrypted, $backupKey);
        $managedKey = 'objects/ab/'.str_repeat('a', 64).'.enc';

        $databaseEntry = [
            'database/database.sql' => [
                'size_bytes' => strlen($sql),
                'sha256' => hash('sha256', $sql),
            ],
            'private/filler.bin' => [
                'size_bytes' => strlen($filler),
                'sha256' => hash('sha256', $filler),
            ],
        ];
        $coreManifest = [
            'format_version' => 2,
            'created_at' => now()->toIso8601String(),
            'application' => 'FARAST',
            'database_driver' => 'sqlite',
            'storage_policy' => 'farast-storage-core-v1',
            'managed_files_included' => 0,
            'entries' => $databaseEntry,
            'entry_count' => 2,
            'inventory_hmac' => hash_hmac(
                'sha256',
                json_encode($databaseEntry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $backupKey
            ),
        ];

        $coreZipPath = $work.'/core.zip';
        $zip = new ZipArchive();
        if ($zip->open($coreZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create core archive fixture.');
        }
        $zip->setPassword($backupKey);
        $zip->addFromString('database/database.sql', $sql);
        $zip->setEncryptionName('database/database.sql', ZipArchive::EM_AES_256);
        $zip->addFromString('private/filler.bin', $filler);
        $zip->setEncryptionName('private/filler.bin', ZipArchive::EM_AES_256);
        $zip->addFromString('manifest.json', json_encode($coreManifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256);
        $zip->close();

        $chunkSize = 4194304;
        $coreSize = filesize($coreZipPath);
        $coreSha = hash_file('sha256', $coreZipPath);
        $coreChunks = [];
        $coreRemoteFiles = [];
        $input = fopen($coreZipPath, 'rb');
        $chunkIndex = 0;
        while (! feof($input)) {
            $chunkBytes = fread($input, $chunkSize);
            if (! is_string($chunkBytes)) {
                throw new RuntimeException('Could not read core ZIP chunk fixture.');
            }
            if ($chunkBytes === '') {
                break;
            }
            $chunkPlain = $work.'/core-chunk-'.$chunkIndex.'.bin';
            file_put_contents($chunkPlain, $chunkBytes);
            $chunkEncrypted = $work.'/core-chunk-'.$chunkIndex.'.enc';
            $chunkMeta = $cipher->encryptFile($chunkPlain, $chunkEncrypted, $backupKey);
            $chunkKey = 'objects/ab/'.str_pad(dechex($chunkIndex + 1), 64, 'b', STR_PAD_LEFT).'.enc';
            $coreChunks[] = [
                'id' => $chunkIndex + 1,
                'object_key' => $chunkKey,
                'sha256' => $chunkMeta['sha256'],
                'key_fingerprint' => hash_hmac('sha256', 'farast-backup-object-key-id-v1', $backupKey),
                'size_bytes' => $chunkMeta['size_bytes'],
                'encrypted_size_bytes' => $chunkMeta['encrypted_size_bytes'],
            ];
            $coreRemoteFiles[$chunkKey] = $chunkEncrypted;
            $chunkIndex++;
        }
        fclose($input);
        $this->assertGreaterThan(1, count($coreChunks));

        $coreReference = [
            'format' => 'chunked-v1',
            'size_bytes' => $coreSize,
            'sha256' => $coreSha,
            'chunk_size_bytes' => $chunkSize,
            'chunks' => $coreChunks,
        ];
        $managedReference = [
            'id' => 2,
            'object_key' => $managedKey,
            'sha256' => $managedMeta['sha256'],
            'key_fingerprint' => hash_hmac('sha256', 'farast-backup-object-key-id-v1', $backupKey),
            'size_bytes' => $managedMeta['size_bytes'],
            'encrypted_size_bytes' => $managedMeta['encrypted_size_bytes'],
            'source_kind' => 'managed_remote',
            'source_file_id' => 42,
            'source_drive_key' => 'iran_primary',
            'source_volume_id' => 3,
        ];
        $inventory = [
            'core' => $coreReference,
            'managed_entries' => ['managed/3/products/probe.txt' => $managedReference],
            'database_driver' => 'sqlite',
        ];
        $manifest = [
            'format_version' => 3,
            'created_at' => now()->toIso8601String(),
            'application' => 'FARAST',
            'database_driver' => 'sqlite',
            'storage_policy' => 'farast-storage-core-v1',
            'core' => $coreReference,
            'managed_entries' => $inventory['managed_entries'],
            'entry_count' => count($coreChunks) + 1,
            'source_read_bytes' => strlen($managed),
            'inventory_hmac' => hash_hmac(
                'sha256',
                json_encode($inventory, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                hash_hmac('sha256', 'farast-backup-manifest-auth-v1', $backupKey, true)
            ),
        ];
        $manifestPlain = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $manifestPlainPath = $work.'/manifest.json';
        file_put_contents($manifestPlainPath, $manifestPlain);
        $manifestEncrypted = $work.'/manifest.enc';
        $manifestMeta = $cipher->encryptFile($manifestPlainPath, $manifestEncrypted, $backupKey);

        $run = new StorageBackupRun([
            'storage_volume_id' => $volume->id,
            'backup_type' => 'weekly',
            'source_name' => 'application',
            'status' => 'completed',
            'object_key' => 'manifests/weekly/probe.enc',
            'metadata' => [
                'format_version' => 3,
                'manifest_plaintext_size' => $manifestMeta['size_bytes'],
                'manifest_plaintext_sha256' => $manifestMeta['sha256'],
            ],
        ]);
        $run->setRelation('volume', $volume);

        $remoteDirectory = $work.'/remote';
        mkdir($remoteDirectory, 0700, true);
        $managedRemotePath = $remoteDirectory.'/managed.enc';
        copy($managedEncrypted, $managedRemotePath);
        $remote = [];
        foreach ($coreRemoteFiles as $key => $sourcePath) {
            $remotePath = $remoteDirectory.'/'.basename($sourcePath);
            copy($sourcePath, $remotePath);
            $remote[$key] = $remotePath;
        }
        $remote[$managedKey] = $managedRemotePath;
        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('volumeDisk')->once()->with($volume)->andReturn('storage_volume:'.$volume->id);
        $storage->shouldReceive('downloadTo')->times(count($coreChunks) + 1)->andReturnUsing(
            function (string $disk, string $key, string $target) use ($remote): void {
                if (! isset($remote[$key]) || ! copy($remote[$key], $target)) {
                    throw new RuntimeException('Fixture remote object is missing.');
                }
            }
        );

        $extracted = $work.'/extracted';
        $service = new StorageBackupService($storage);
        $result = $service->materializeIncrementalManifest($run, $manifestEncrypted, $work, $extracted);

        $this->assertSame(3, $result['format_version']);
        $this->assertSame($sql, file_get_contents($extracted.'/database/database.sql'));
        $this->assertSame($filler, file_get_contents($extracted.'/private/filler.bin'));
        $this->assertSame($managed, file_get_contents($extracted.'/managed/3/products/probe.txt'));

        // A manifest re-encrypted with a valid cipher but stale inventory HMAC
        // must still be rejected before any remote object is read.
        $tamperedManifest = $manifest;
        $tamperedManifest['managed_entries']['managed/3/products/probe.txt']['object_key'] = 'objects/ab/'.str_repeat('c', 64).'.enc';
        $tamperedPlainPath = $work.'/manifest-tampered.json';
        $tamperedJson = json_encode($tamperedManifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        file_put_contents($tamperedPlainPath, $tamperedJson);
        $tamperedEncryptedPath = $work.'/manifest-tampered.enc';
        $tamperedMeta = $cipher->encryptFile($tamperedPlainPath, $tamperedEncryptedPath, $backupKey);
        $tamperedRun = new StorageBackupRun([
            'storage_volume_id' => $volume->id,
            'backup_type' => 'weekly',
            'source_name' => 'application',
            'status' => 'completed',
            'object_key' => 'manifests/weekly/tampered.enc',
            'metadata' => [
                'format_version' => 3,
                'manifest_plaintext_size' => $tamperedMeta['size_bytes'],
                'manifest_plaintext_sha256' => $tamperedMeta['sha256'],
            ],
        ]);
        $tamperedRun->setRelation('volume', $volume);
        $noRemoteAccess = Mockery::mock(StorageManager::class);
        $noRemoteAccess->shouldNotReceive('volumeDisk');
        $tamperedService = new StorageBackupService($noRemoteAccess);

        try {
            $tamperedService->materializeIncrementalManifest(
                $tamperedRun,
                $tamperedEncryptedPath,
                $work,
                $work.'/tampered-extracted'
            );
            $this->fail('A manifest with a stale inventory HMAC must be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('امضای موجودی Manifest', $exception->getMessage());
        }
    }

    public function test_restore_creates_and_exhausts_current_month_budget_when_snapshot_has_no_row(): void
    {
        config([
            'storage_management.backup.max_class_a_ops_per_month' => 80,
            'storage_management.backup.max_class_b_ops_per_month' => 800,
            'storage_management.backup.max_iran_ops_per_month' => 700,
            'storage_management.backup.max_iran_source_read_bytes_per_month' => 5 * 1024 * 1024 * 1024,
        ]);

        $volume = StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Restore budget fixture',
            'provider' => 'tigris',
            'driver' => 'local',
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $command = new RestoreStorageBackup();
        $method = new \ReflectionMethod($command, 'exhaustBackupUsageAfterRestore');
        $method->setAccessible(true);
        $method->invoke($command, $volume);

        $this->assertDatabaseHas('storage_backup_usage_periods', [
            'storage_volume_id' => $volume->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'class_a_operations' => 80,
            'class_b_operations' => 800,
            'source_read_operations' => 700,
            'source_read_bytes' => 5 * 1024 * 1024 * 1024,
        ]);
    }

    private function temporaryDirectory(): string
    {
        $path = sys_get_temp_dir().'/farast-incremental-restore-'.bin2hex(random_bytes(8));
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
