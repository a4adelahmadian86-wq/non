<?php

namespace Tests\Feature;

use App\Models\StorageBackupObject;
use App\Models\StorageBackupRun;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Models\User;
use App\Services\Storage\StorageBackupObjectCipher;
use App\Services\Storage\StorageBackupService;
use App\Services\Storage\StorageManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class StorageBackupIncrementalRestoreCommandTest extends TestCase
{
    private string $databasePath;
    private string $originalDefault;
    private array $originalSqlite;
    private string $originalBackupKey;
    private array $volumeIds = [];
    private ?int $managedFileId = null;
    private ?string $workDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefault = (string) config('database.default');
        $this->originalSqlite = (array) config('database.connections.sqlite', []);
        $this->originalBackupKey = (string) config('storage_management.backup.encryption_key', '');
        $databasePath = tempnam(sys_get_temp_dir(), 'farast-incremental-restore-db-');
        if (! is_string($databasePath) || $databasePath === '') {
            throw new RuntimeException('Could not create incremental restore test database.');
        }
        $this->databasePath = $databasePath;

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->databasePath,
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        try {
            Artisan::call('up');
        } catch (\Throwable) {
        }

        DB::purge('sqlite');
        config([
            'database.default' => $this->originalDefault,
            'database.connections.sqlite' => $this->originalSqlite,
            'storage_management.backup.encryption_key' => $this->originalBackupKey,
        ]);
        DB::purge();

        foreach ($this->volumeIds as $volumeId) {
            File::deleteDirectory(storage_path('app/storage-volumes/'.$volumeId));
        }
        if ($this->managedFileId !== null) {
            File::deleteDirectory(storage_path('app/private/restore-recovery/'.$this->managedFileId));
        }
        if ($this->workDirectory !== null) {
            File::deleteDirectory($this->workDirectory);
        }
        if (isset($this->databasePath) && is_file($this->databasePath)) {
            @unlink($this->databasePath);
        }

        parent::tearDown();
    }

    public function test_v3_backup_restores_database_managed_file_and_backup_inventory(): void
    {
        if (! class_exists(ZipArchive::class) || ! defined(ZipArchive::class.'::EM_AES_256')
            || ! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            $this->markTestSkipped('ZipArchive AES-256 and Sodium secretstream are required.');
        }

        $this->workDirectory = sys_get_temp_dir().'/farast-incremental-restore-command-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->workDirectory);

        $backupKey = str_repeat('incremental-restore-command-key-', 2);
        config([
            'storage_management.backup.encryption_key' => $backupKey,
            'storage_management.backup.max_target_storage_bytes' => 4 * 1024 * 1024 * 1024,
            'storage_management.backup.max_class_a_ops_per_month' => 8000,
            'storage_management.backup.max_class_b_ops_per_month' => 80000,
            'storage_management.backup.max_iran_ops_per_month' => 7000,
            'storage_management.backup.max_iran_source_read_bytes_per_month' => 5 * 1024 * 1024 * 1024,
            'storage_management.backup.keep_latest' => 1,
        ]);

        $sourceVolume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Incremental restore source',
            'driver' => 'local',
            'capacity_bytes' => 64 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);
        $targetVolume = StorageVolume::create([
            'drive_key' => 'foreign_backup',
            'name' => 'Incremental restore backup',
            'provider' => 'tigris',
            'driver' => 'local',
            'capacity_bytes' => 128 * 1024 * 1024,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);
        $this->volumeIds = [(int) $sourceVolume->id, (int) $targetVolume->id];

        $beforeSnapshot = User::factory()->create();
        $sourcePath = $this->workDirectory.'/managed-content.json';
        $payload = '{"product_id":42,"knowledge":"verified FARAST knowledge"}';
        file_put_contents($sourcePath, $payload);
        $fileKey = 'knowledge/products/42/content.json';
        $storage = app(StorageManager::class);
        $storage->uploadBackup($sourceVolume, $fileKey, $sourcePath);

        $managedFile = StorageManagedFile::create([
            'storage_volume_id' => $sourceVolume->id,
            'drive_key' => 'iran_primary',
            'file_key' => $fileKey,
            'file_key_hash' => hash('sha256', $fileKey),
            'original_name' => 'content.json',
            'mime' => 'application/json',
            'size_bytes' => strlen($payload),
            'checksum' => hash('sha256', $payload),
            'classification' => 'critical',
            'source_module' => 'product_knowledge',
            'source_type' => 'fixture',
            'source_id' => 42,
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => [],
        ]);
        $this->managedFileId = (int) $managedFile->id;
        $sourceVolume->update([
            'used_bytes' => strlen($payload),
            'object_count' => 1,
        ]);

        DB::statement('PRAGMA wal_checkpoint(FULL)');
        $coreArchivePath = $this->workDirectory.'/core.zip';
        $backupService = new StorageBackupService($storage);
        $createArchive = new \ReflectionMethod($backupService, 'createArchive');
        $createArchive->setAccessible(true);
        $createArchive->invoke($backupService, $coreArchivePath, $this->workDirectory, $backupKey, false);

        $cipher = new StorageBackupObjectCipher();
        $coreEncryptedPath = $this->workDirectory.'/core.zip.enc';
        $coreMeta = $cipher->encryptFile($coreArchivePath, $coreEncryptedPath, $backupKey);
        $managedEncryptedPath = $this->workDirectory.'/managed.enc';
        $managedMeta = $cipher->encryptFile($sourcePath, $managedEncryptedPath, $backupKey);
        $keyFingerprint = hash_hmac('sha256', 'farast-backup-object-key-id-v1', $backupKey);

        $coreOpaque = hash_hmac('sha256', $coreMeta['sha256'], $backupKey);
        $coreObjectKey = 'objects/'.substr($coreOpaque, 0, 2).'/'.$coreOpaque.'.enc';
        $managedOpaque = hash_hmac('sha256', $managedMeta['sha256'], $backupKey);
        $managedObjectKey = 'objects/'.substr($managedOpaque, 0, 2).'/'.$managedOpaque.'.enc';

        $storage->uploadBackup($targetVolume, $coreObjectKey, $coreEncryptedPath);
        $storage->uploadBackup($targetVolume, $managedObjectKey, $managedEncryptedPath);

        $coreObject = StorageBackupObject::create([
            'storage_volume_id' => $targetVolume->id,
            'sha256' => $coreMeta['sha256'],
            'key_fingerprint' => $keyFingerprint,
            'size_bytes' => $coreMeta['size_bytes'],
            'object_key' => $coreObjectKey,
            'encrypted_size_bytes' => $coreMeta['encrypted_size_bytes'],
            'status' => 'verified',
            'verified_at' => now(),
            'metadata' => ['source_kind' => 'local_snapshot_core'],
        ]);
        $managedObject = StorageBackupObject::create([
            'storage_volume_id' => $targetVolume->id,
            'sha256' => $managedMeta['sha256'],
            'key_fingerprint' => $keyFingerprint,
            'size_bytes' => $managedMeta['size_bytes'],
            'object_key' => $managedObjectKey,
            'encrypted_size_bytes' => $managedMeta['encrypted_size_bytes'],
            'status' => 'verified',
            'verified_at' => now(),
            'metadata' => ['source_kind' => 'managed_remote'],
        ]);

        $entryMethod = new \ReflectionMethod($backupService, 'backupObjectManifestEntry');
        $entryMethod->setAccessible(true);
        $coreReference = $entryMethod->invoke($backupService, $coreObject);
        $managedReference = $entryMethod->invoke($backupService, $managedObject);
        $managedReference['source_kind'] = 'managed_remote';
        $managedReference['source_file_id'] = (int) $managedFile->id;
        $managedReference['source_drive_key'] = 'iran_primary';
        $managedReference['source_volume_id'] = (int) $sourceVolume->id;

        $managedEntries = [
            'managed/'.$sourceVolume->id.'/'.str_replace(['..', '\\'], '_', $fileKey) => $managedReference,
        ];
        $databaseDriver = 'sqlite';
        $inventory = [
            'core' => $coreReference,
            'managed_entries' => $managedEntries,
            'database_driver' => $databaseDriver,
        ];
        $hmacKeyMethod = new \ReflectionMethod($backupService, 'manifestHmacKey');
        $hmacKeyMethod->setAccessible(true);
        $manifest = [
            'format_version' => 3,
            'created_at' => now()->toIso8601String(),
            'application' => config('app.name'),
            'database_driver' => $databaseDriver,
            'storage_policy' => 'farast-storage-core-v1',
            'core' => $coreReference,
            'managed_entries' => $managedEntries,
            'entry_count' => count($managedEntries) + 1,
            'source_read_bytes' => strlen($payload),
            'inventory_hmac' => hash_hmac(
                'sha256',
                json_encode($inventory, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $hmacKeyMethod->invoke($backupService, $backupKey)
            ),
        ];

        $manifestPlainPath = $this->workDirectory.'/manifest.json';
        $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($manifestPlainPath, $manifestJson);
        $manifestEncryptedPath = $this->workDirectory.'/manifest.enc';
        $manifestMeta = $cipher->encryptFile($manifestPlainPath, $manifestEncryptedPath, $backupKey);
        $manifestChecksum = hash_file('sha256', $manifestEncryptedPath);
        $manifestKey = 'manifests/weekly/incremental-restore-test.enc';
        $storage->uploadBackup($targetVolume, $manifestKey, $manifestEncryptedPath);

        $run = StorageBackupRun::create([
            'storage_volume_id' => $targetVolume->id,
            'backup_type' => 'weekly',
            'source_name' => 'application',
            'status' => 'completed',
            'object_key' => $manifestKey,
            'size_bytes' => $manifestMeta['encrypted_size_bytes'],
            'checksum' => $manifestChecksum,
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
            'metadata' => [
                'format_version' => 3,
                'manifest_plaintext_size' => $manifestMeta['size_bytes'],
                'manifest_plaintext_sha256' => $manifestMeta['sha256'],
                'encrypted' => true,
                'object_count' => 2,
                'source_read_bytes' => strlen($payload),
            ],
        ]);
        $run->backupObjects()->sync([$coreObject->id, $managedObject->id]);
        $targetVolume->update([
            'used_bytes' => $coreMeta['encrypted_size_bytes'] + $managedMeta['encrypted_size_bytes'] + $manifestMeta['encrypted_size_bytes'],
            'object_count' => 3,
        ]);

        $afterSnapshot = User::factory()->create();

        $exitCode = Artisan::call('storage:restore-backup', [
            'runId' => $run->id,
            '--confirm' => true,
        ]);
        $output = Artisan::output();
        Artisan::call('up');

        $this->assertSame(0, $exitCode, $output);
        $this->assertDatabaseHas('users', ['id' => $beforeSnapshot->id]);
        $this->assertDatabaseMissing('users', ['id' => $afterSnapshot->id]);
        $this->assertDatabaseHas('storage_backup_runs', [
            'id' => $run->id,
            'status' => 'completed',
            'object_key' => $manifestKey,
            'checksum' => $manifestChecksum,
            'size_bytes' => $manifestMeta['encrypted_size_bytes'],
        ]);
        $this->assertSame(2, StorageBackupObject::query()->where('storage_volume_id', $targetVolume->id)->count());
        $this->assertSame(2, DB::table('storage_backup_run_objects')->where('storage_backup_run_id', $run->id)->count());
        $restoredManagedFile = StorageManagedFile::findOrFail($managedFile->id);
        $this->assertNull($restoredManagedFile->storage_volume_id);
        $this->assertSame('pending_transfer', $restoredManagedFile->status);
        $this->assertSame(hash('sha256', $restoredManagedFile->file_key), $restoredManagedFile->file_key_hash);
        $stagedPath = storage_path('app/private/'.$restoredManagedFile->file_key);
        $this->assertSame($payload, file_get_contents($stagedPath));
        $this->assertDatabaseHas('storage_backup_usage_periods', [
            'storage_volume_id' => $targetVolume->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'class_a_operations' => 8000,
            'class_b_operations' => 80000,
            'source_read_operations' => 7000,
            'source_read_bytes' => 5 * 1024 * 1024 * 1024,
            'downloaded_bytes' => 20000000000,
        ]);
    }
}
