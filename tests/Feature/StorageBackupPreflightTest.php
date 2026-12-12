<?php

namespace Tests\Feature;

use App\Models\StorageBackupRun;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Services\Storage\StorageBackupService;
use App\Services\Storage\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class StorageBackupPreflightTest extends TestCase
{
    use RefreshDatabase;

    public function test_backup_does_not_read_source_files_when_no_healthy_destination_exists(): void
    {
        config(['storage_management.backup.encryption_key' => '', 'storage_management.backup.enable_iran_replica' => false]);

        StorageVolume::forceCreate([
            'drive_key' => 'iran_primary',
            'name' => 'Iran primary only',
            'driver' => 's3',
            'endpoint' => 'https://iran.example.test',
            'bucket' => 'farast-primary',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('downloadTo');
        $storage->shouldNotReceive('uploadBackup');

        try {
            (new StorageBackupService($storage))->runWeekly('manual');
            $this->fail('A backup without a configured destination must fail before creating an archive.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('هیچ مقصد سالمی', $exception->getMessage());
        }

        $this->assertDatabaseHas('storage_backup_runs', [
            'backup_type' => 'manual',
            'source_name' => 'application',
            'status' => 'failed',
            'error_message' => 'هیچ مقصد سالمی برای بکاپ پیکربندی نشده است؛ برای جلوگیری از مصرف ترافیک، آرشیو ساخته نشد.',
        ]);

        $run = StorageBackupRun::query()
            ->where('backup_type', 'manual')
            ->where('source_name', 'application')
            ->sole();

        $this->assertTrue((bool) data_get($run->metadata, 'archive_skipped'));
        $this->assertSame('no_healthy_destination', data_get($run->metadata, 'reason'));
    }

    public function test_weekly_full_backup_skips_iran_primary_sources_by_default_even_with_external_target(): void
    {
        config([
            'storage_management.backup.encryption_key' => '',
            'storage_management.backup.enable_iran_replica' => false,
            'storage_management.backup.allow_iran_primary_full_source_reads' => false,
        ]);

        $iran = StorageVolume::forceCreate([
            'drive_key' => 'iran_primary',
            'name' => 'Iran primary',
            'driver' => 's3',
            'endpoint' => 'https://iran.example.test',
            'bucket' => 'farast-primary',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'External backup',
            'driver' => 's3',
            'endpoint' => 'https://backup.example.test',
            'bucket' => 'farast-backups',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageManagedFile::create([
            'storage_volume_id' => $iran->id,
            'drive_key' => 'iran_primary',
            'file_key' => 'products/private/source.pdf',
            'original_name' => 'source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'checksum' => str_repeat('a', 64),
            'classification' => 'critical',
            'status' => 'active',
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('downloadTo');
        $storage->shouldNotReceive('uploadBackup');

        try {
            (new StorageBackupService($storage))->runWeekly('weekly');
            $this->fail('A full backup must not read Iran primary objects without explicit approval.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('بکاپ کامل از iran_primary غیرفعال است', $exception->getMessage());
        }

        $run = StorageBackupRun::query()
            ->where('backup_type', 'weekly')
            ->where('source_name', 'application')
            ->sole();

        $this->assertSame('failed', $run->status);
        $this->assertTrue((bool) data_get($run->metadata, 'archive_skipped'));
        $this->assertSame('iran_primary_full_read_disabled', data_get($run->metadata, 'reason'));
    }


    public function test_weekly_full_backup_keeps_iran_staging_guard_even_when_other_remote_reads_are_opted_in(): void
    {
        config([
            'storage_management.backup.encryption_key' => '',
            'storage_management.backup.enable_iran_replica' => false,
            'storage_management.backup.allow_iran_primary_full_source_reads' => false,
            'storage_management.backup.allow_unbudgeted_remote_full_source_reads' => true,
        ]);

        $source = StorageVolume::forceCreate([
            'drive_key' => 'iran_primary',
            'name' => 'Iran primary staging source',
            'driver' => 's3',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'External backup destination',
            'driver' => 's3',
            'endpoint' => 'https://backup.example.test',
            'bucket' => 'farast-backups',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'iran_primary',
            'file_key' => 'staging/knowledge-bundle.bin',
            'original_name' => 'knowledge-bundle.bin',
            'mime' => 'application/vnd.farast.knowledge-bundle',
            'size_bytes' => 512,
            'checksum' => str_repeat('d', 64),
            'classification' => 'critical',
            'status' => 'pending_transfer',
            'metadata' => [
                'staging_disk' => 'storage_volume:'.$source->id,
                'staging_file_key' => 'staging/knowledge-bundle.bin',
            ],
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('downloadTo');
        $storage->shouldNotReceive('uploadBackup');

        try {
            (new StorageBackupService($storage))->runWeekly('weekly');
            $this->fail('The general remote-read opt-in must not override the separate Iran primary staging guard.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('بکاپ کامل از iran_primary غیرفعال است', $exception->getMessage());
        }

        $run = StorageBackupRun::query()
            ->where('backup_type', 'weekly')
            ->where('source_name', 'application')
            ->sole();

        $this->assertSame('failed', $run->status);
        $this->assertTrue((bool) data_get($run->metadata, 'archive_skipped'));
        $this->assertSame('iran_primary_full_read_disabled', data_get($run->metadata, 'reason'));
    }

    public function test_local_storage_volume_staging_is_not_misclassified_as_remote_s3(): void
    {
        config([
            'storage_management.backup.encryption_key' => '',
            'storage_management.backup.enable_iran_replica' => false,
            'storage_management.backup.allow_iran_primary_full_source_reads' => false,
            'storage_management.backup.allow_unbudgeted_remote_full_source_reads' => false,
        ]);

        $local = StorageVolume::forceCreate([
            'drive_key' => 'foreign_primary',
            'name' => 'Local staging volume',
            'driver' => 'local',
            'endpoint' => null,
            'bucket' => null,
            'credentials' => [],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'External backup destination',
            'driver' => 's3',
            'endpoint' => 'https://backup.example.test',
            'bucket' => 'farast-backups',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'foreign_primary',
            'file_key' => 'staging/local-source.pdf',
            'original_name' => 'local-source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 128,
            'checksum' => str_repeat('e', 64),
            'classification' => 'non_critical',
            'status' => 'pending_transfer',
            'metadata' => [
                'staging_disk' => 'storage_volume:'.$local->id,
                'staging_file_key' => 'staging/local-source.pdf',
            ],
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('downloadTo');
        $storage->shouldNotReceive('uploadBackup');

        try {
            (new StorageBackupService($storage))->runWeekly('weekly');
            $this->fail('Missing encryption configuration must stop before archive creation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('FARAST_BACKUP_ENCRYPTION_KEY', $exception->getMessage());
            $this->assertStringNotContainsString('منابع S3 خارجی غیرفعال است', $exception->getMessage());
        }
    }

    public function test_weekly_full_backup_skips_other_remote_s3_sources_without_explicit_opt_in(): void
    {
        config([
            'storage_management.backup.encryption_key' => '',
            'storage_management.backup.enable_iran_replica' => false,
            'storage_management.backup.allow_iran_primary_full_source_reads' => true,
            'storage_management.backup.allow_unbudgeted_remote_full_source_reads' => false,
        ]);

        $source = StorageVolume::forceCreate([
            'drive_key' => 'foreign_primary',
            'name' => 'External primary source',
            'driver' => 's3',
            'endpoint' => 'https://foreign.example.test',
            'bucket' => 'farast-product-files',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'External backup destination',
            'driver' => 's3',
            'endpoint' => 'https://backup.example.test',
            'bucket' => 'farast-backups',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageManagedFile::create([
            'storage_volume_id' => $source->id,
            'drive_key' => 'foreign_primary',
            'file_key' => 'products/private/source.pdf',
            'original_name' => 'source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'checksum' => str_repeat('b', 64),
            'classification' => 'non_critical',
            'status' => 'active',
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('downloadTo');
        $storage->shouldNotReceive('uploadBackup');

        try {
            (new StorageBackupService($storage))->runWeekly('weekly');
            $this->fail('A full backup must not read other remote S3 volumes without explicit approval.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('بکاپ کامل از منابع راه دور خارج از ایران غیرفعال است', $exception->getMessage());
        }

        $run = StorageBackupRun::query()
            ->where('backup_type', 'weekly')
            ->where('source_name', 'application')
            ->sole();

        $this->assertSame('failed', $run->status);
        $this->assertTrue((bool) data_get($run->metadata, 'archive_skipped'));
        $this->assertSame('unbudgeted_remote_source_read_disabled', data_get($run->metadata, 'reason'));
    }

    public function test_weekly_full_backup_skips_files_ir_sources_without_explicit_opt_in(): void
    {
        config([
            'storage_management.backup.encryption_key' => '',
            'storage_management.backup.enable_iran_replica' => false,
            'storage_management.backup.allow_iran_primary_full_source_reads' => true,
            'storage_management.backup.allow_unbudgeted_remote_full_source_reads' => false,
        ]);

        $source = StorageVolume::forceCreate([
            'drive_key' => 'foreign_primary',
            'name' => 'Files.ir primary source',
            'provider' => 'files.ir',
            'driver' => 'files_ir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'credentials' => ['token' => 'encrypted-test-token', 'workspace_id' => 12, 'parent_id' => 0],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'External backup destination',
            'driver' => 's3',
            'endpoint' => 'https://backup.example.test',
            'bucket' => 'farast-backups',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageManagedFile::create([
            'storage_volume_id' => $source->id,
            'drive_key' => 'foreign_primary',
            'file_key' => 'products/private/files-ir-source.pdf',
            'original_name' => 'files-ir-source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'checksum' => str_repeat('c', 64),
            'classification' => 'non_critical',
            'status' => 'active',
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('downloadTo');
        $storage->shouldNotReceive('uploadBackup');

        try {
            (new StorageBackupService($storage))->runWeekly('weekly');
            $this->fail('A full backup must not read Files.ir sources without explicit approval.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('بکاپ کامل از منابع راه دور خارج از ایران غیرفعال است', $exception->getMessage());
        }

        $run = StorageBackupRun::query()
            ->where('backup_type', 'weekly')
            ->where('source_name', 'application')
            ->sole();

        $this->assertSame('failed', $run->status);
        $this->assertTrue((bool) data_get($run->metadata, 'archive_skipped'));
        $this->assertSame('unbudgeted_remote_source_read_disabled', data_get($run->metadata, 'reason'));
    }

    public function test_weekly_full_backup_skips_remote_s3_staging_sources_without_explicit_opt_in(): void
    {
        config([
            'storage_management.backup.encryption_key' => '',
            'storage_management.backup.enable_iran_replica' => false,
            'storage_management.backup.allow_iran_primary_full_source_reads' => true,
            'storage_management.backup.allow_unbudgeted_remote_full_source_reads' => false,
        ]);

        $source = StorageVolume::forceCreate([
            'drive_key' => 'foreign_primary',
            'name' => 'Remote staging source',
            'driver' => 's3',
            'endpoint' => 'https://foreign.example.test',
            'bucket' => 'farast-product-files',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'External backup destination',
            'driver' => 's3',
            'endpoint' => 'https://backup.example.test',
            'bucket' => 'farast-backups',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'foreign_primary',
            'file_key' => 'staging/source.pdf',
            'original_name' => 'source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'checksum' => str_repeat('c', 64),
            'classification' => 'non_critical',
            'status' => 'pending_transfer',
            'metadata' => [
                'staging_disk' => 'storage_volume:'.$source->id,
                'staging_file_key' => 'staging/source.pdf',
            ],
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('downloadTo');
        $storage->shouldNotReceive('uploadBackup');

        try {
            (new StorageBackupService($storage))->runWeekly('weekly');
            $this->fail('A full backup must not read remote S3 staging sources without explicit approval.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('بکاپ کامل از منابع راه دور خارج از ایران غیرفعال است', $exception->getMessage());
        }

        $run = StorageBackupRun::query()
            ->where('backup_type', 'weekly')
            ->where('source_name', 'application')
            ->sole();

        $this->assertSame('failed', $run->status);
        $this->assertSame('unbudgeted_remote_source_read_disabled', data_get($run->metadata, 'reason'));
    }

    public function test_arvan_endpoint_is_never_accepted_as_a_backup_destination(): void
    {
        config([
            'storage_management.backup.encryption_key' => '',
            'storage_management.backup.enable_iran_replica' => false,
        ]);

        StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'Misconfigured Arvan backup',
            'driver' => 's3',
            'endpoint' => 'https://s3.ir-thr-at1.arvanstorage.ir',
            'bucket' => 'farast-backup',
            'credentials' => ['key' => 'test', 'secret' => 'test'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('downloadTo');
        $storage->shouldNotReceive('uploadBackup');

        try {
            (new StorageBackupService($storage))->runWeekly('manual');
            $this->fail('Arvan endpoints must never be accepted as backup destinations.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('هیچ مقصد سالمی', $exception->getMessage());
        }

        $run = StorageBackupRun::query()
            ->where('backup_type', 'manual')
            ->where('source_name', 'application')
            ->sole();

        $this->assertTrue((bool) data_get($run->metadata, 'archive_skipped'));
        $this->assertSame('no_healthy_destination', data_get($run->metadata, 'reason'));
    }


    public function test_backup_reserves_destination_capacity_and_uses_metadata_head_instead_of_remote_get(): void
    {
        if (! class_exists(\ZipArchive::class) || ! defined(\ZipArchive::class.'::EM_AES_256')) {
            $this->markTestSkipped('Zip AES-256 support is required for this backup integration test.');
        }

        $connection = (string) config('database.default');
        $databaseConfig = (array) config('database.connections.'.$connection, []);
        if (($databaseConfig['driver'] ?? $connection) !== 'sqlite') {
            $this->markTestSkipped('This test uses a separate SQLite dump fixture.');
        }

        $databaseFile = tempnam(sys_get_temp_dir(), 'farast-backup-db-');
        if (! is_string($databaseFile)) {
            $this->fail('Could not create the SQLite backup fixture.');
        }
        $pdo = new \PDO('sqlite:'.$databaseFile);
        $pdo->exec('CREATE TABLE backup_probe (id INTEGER PRIMARY KEY)');
        $pdo = null;

        config([
            'database.connections.'.$connection.'.database' => $databaseFile,
            'storage_management.backup.encryption_key' => 'test-backup-key-for-reservation-and-head-verification',
            'storage_management.backup.enable_iran_replica' => false,
            'storage_management.backup.allow_iran_primary_full_source_reads' => false,
        ]);

        StorageVolume::forceCreate([
            'drive_key' => 'foreign_backup',
            'name' => 'External backup destination',
            'provider' => 's3-compatible',
            'driver' => 's3',
            'region' => 'us-east-1',
            'endpoint' => 'https://backup.example.test',
            'bucket' => 'farast-backups-test',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'is_active' => true,
            'status' => 'healthy',
            'priority' => 1,
            'used_bytes' => 0,
            'object_count' => 0,
        ]);

        $storage = Mockery::mock(StorageManager::class);
        $storage->shouldReceive('reserveBackupObject')
            ->once()
            ->with(Mockery::type(StorageVolume::class), Mockery::type('string'), Mockery::type('int'))
            ->andReturn('backup-capacity-reservation');
        $storage->shouldReceive('uploadBackup')
            ->once()
            ->with(Mockery::type(StorageVolume::class), Mockery::type('string'), Mockery::type('string'));
        $storage->shouldReceive('verifyBackupUpload')
            ->once()
            ->with(Mockery::type(StorageVolume::class), Mockery::type('string'), Mockery::type('string'), Mockery::type('int'));
        $storage->shouldReceive('commitVolumeCapacityReservation')
            ->once()
            ->with(Mockery::type('string'), Mockery::type(StorageVolume::class), Mockery::type('string'), Mockery::type('int'));
        $storage->shouldNotReceive('downloadTo');
        $storage->shouldNotReceive('exists');
        $storage->shouldNotReceive('rollbackVolumeCapacityReservation');

        try {
            $results = (new StorageBackupService($storage))->runWeekly('manual');
            $this->assertCount(1, $results);
            $this->assertSame('completed', $results[0]['status']);
            $this->assertDatabaseHas('storage_backup_runs', [
                'backup_type' => 'manual',
                'source_name' => 'application',
                'status' => 'completed',
            ]);
        } finally {
            @unlink($databaseFile);
        }
    }


}
