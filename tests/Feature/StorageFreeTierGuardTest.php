<?php

namespace Tests\Feature;

use App\Console\Commands\CheckStorageVolumes;
use App\Http\Controllers\AdminStorageController;
use App\Models\StorageVolume;
use App\Models\StorageManagedFile;
use App\Services\StorageConnectionService;
use App\Services\Storage\S3CompatibleAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class StorageFreeTierGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_iran_primary_drive_is_described_as_ai_knowledge_only(): void
    {
        $view = app(AdminStorageController::class)->index();
        $driveOptions = $view->getData()['driveOptions'];
        $iran = $driveOptions->firstWhere('key', 'iran_primary');

        $this->assertNotNull($iran);
        $this->assertSame('مخزن پایگاه دانش هوش مصنوعی', $iran['title']);
        $this->assertStringContainsString('فایل اصلی محصول', $iran['purpose']);
        $productDrive = $driveOptions->firstWhere('key', 'iran_product_primary');
        $this->assertNotNull($productDrive);
        $this->assertStringContainsString('فایل اصلی محصولات', $productDrive['purpose']);
        $this->assertStringNotContainsString('فایل‌های محصولات', $driveOptions->firstWhere('key', 'foreign_primary')['purpose']);
    }

    public function test_filesir_dashboard_uses_provider_quota_as_effective_capacity(): void
    {
        StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Files.ir quota display',
            'provider' => 'files.ir',
            'driver' => 'filesir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'bucket' => '123',
            'credentials' => ['api_key' => 'test-key', 'workspace_id' => 123],
            'metadata' => [
                'inventory_checked_at' => now()->toIso8601String(),
                'inventory_snapshot_used_bytes' => 200,
                'inventory_snapshot_object_count' => 0,
                'provider_total_bytes' => 1000,
                'provider_remaining_bytes' => 800,
                'inventory_source' => 'filesir_account_usage_managed_index',
            ],
            'capacity_bytes' => null,
            'used_bytes' => 200,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);

        $view = app(AdminStorageController::class)->index();
        $drive = $view->getData()['drives']->firstWhere('key', 'iran_product_primary');

        $this->assertNotNull($drive);
        $this->assertSame(1000, (int) $drive['internal_cap']);
        $this->assertSame(200, (int) $drive['used']);
        $this->assertSame('مصرف کل حساب Files.ir', $drive['usage_label']);
        $this->assertSame('فایل‌های ثبت‌شده در FARAST', $drive['objects_label']);
    }

    public function test_arvan_is_rejected_for_operational_and_backup_drives(): void
    {
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldNotReceive('verify');

        foreach (['iran_product_primary', 'foreign_primary', 'iran_backup', 'foreign_backup'] as $drive) {
            $request = Request::create('/admin/storage', 'POST', [
                'drive_key' => $drive,
                'connection_json' => json_encode([
                    'driver' => 's3',
                    'provider' => 'arvan',
                    'region' => 'ir-central1',
                    'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
                    'bucket' => 'farast-knowledge-ir',
                    'credentials' => [
                        'key' => 'test-access-key',
                        'secret' => 'test-secret-key',
                        'use_path_style_endpoint' => true,
                    ],
                ], JSON_THROW_ON_ERROR),
            ]);

            app(AdminStorageController::class)->store($request, $connections);
        }

        $this->assertDatabaseCount('storage_volumes', 0);
    }

    public function test_arvan_rejects_noncanonical_api_endpoint_port_and_path(): void
    {
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldNotReceive('verify');

        foreach ([
            'https://s3.ir-central1.arvanstorage.ir:8443',
            'https://s3.ir-central1.arvanstorage.ir/proxy',
        ] as $endpoint) {
            $request = Request::create('/admin/storage', 'POST', [
                'drive_key' => 'iran_primary',
                'connection_json' => json_encode([
                    'driver' => 's3',
                    'provider' => 'arvan',
                    'region' => 'ir-central1',
                    'endpoint' => $endpoint,
                    'bucket' => 'farast-knowledge-ir',
                    'credentials' => [
                        'key' => 'test-access-key',
                        'secret' => 'test-secret-key',
                        'use_path_style_endpoint' => true,
                    ],
                ], JSON_THROW_ON_ERROR),
            ]);

            app(AdminStorageController::class)->store($request, $connections);
        }

        $this->assertDatabaseCount('storage_volumes', 0);
    }

    public function test_arvan_in_progress_zone_endpoint_is_rejected_for_iran_primary(): void
    {
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldNotReceive('verify');

        $request = Request::create('/admin/storage', 'POST', [
            'drive_key' => 'iran_primary',
            'connection_json' => json_encode([
                'driver' => 's3',
                'provider' => 'arvan',
                'region' => 'ir-thr-at1',
                'endpoint' => 'https://s3.ir-thr-at1.arvanstorage.ir',
                'bucket' => 'farast-knowledge-ir',
                'credentials' => [
                    'key' => 'test-access-key',
                    'secret' => 'test-secret-key',
                    'use_path_style_endpoint' => true,
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        app(AdminStorageController::class)->store($request, $connections);

        $this->assertDatabaseCount('storage_volumes', 0);
    }

    public function test_arvan_connection_is_blocked_while_legacy_product_objects_remain_on_iran_drive(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Existing Iran volume',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'capacity_bytes' => 10485760,
            'used_bytes' => 100,
            'object_count' => 1,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);
        StorageManagedFile::create([
            'storage_volume_id' => $volume->id,
            'drive_key' => 'iran_primary',
            'file_key' => 'store-product-file/legacy.pdf',
            'file_key_hash' => hash('sha256', 'store-product-file/legacy.pdf'),
            'original_name' => 'legacy.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 100,
            'checksum' => hash('sha256', 'legacy-product-file'),
            'classification' => 'critical',
            'source_module' => 'store-product-file',
            'source_type' => null,
            'source_id' => null,
            'product_id' => 55,
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => ['disk' => 'storage_volume:'.$volume->id],
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldNotReceive('verify');
        $request = Request::create('/admin/storage', 'POST', [
            'drive_key' => 'iran_primary',
            'connection_json' => json_encode([
                'driver' => 's3',
                'provider' => 'arvan',
                'region' => 'ir-central1',
                'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
                'bucket' => 'farast-knowledge-ir',
                'credentials' => [
                    'key' => 'new-test-key',
                    'secret' => 'new-test-secret',
                    'use_path_style_endpoint' => true,
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        app(AdminStorageController::class)->store($request, $connections);

        $this->assertDatabaseCount('storage_volumes', 1);
    }

    public function test_admin_can_set_manual_storage_cap_and_health_interval_without_initial_inventory(): void
    {
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->with(Mockery::type(StorageVolume::class), false, true, true)
            ->andReturn(['inventory_refreshed' => true]);

        $request = Request::create('/admin/storage', 'POST', [
            'drive_key' => 'iran_primary',
            'connection_json' => json_encode([
                'driver' => 's3',
                'provider' => 'arvan',
                'region' => 'ir-central1',
                'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
                'bucket' => 'farast-private',
                'capacity_bytes' => 4500000000,
                'file_limit' => 10000,
                'max_file_bytes' => 104857600,
                'health_check_interval_minutes' => 1440,
                'credentials' => [
                    'key' => 'test-access-key',
                    'secret' => 'test-secret-key',
                    'use_path_style_endpoint' => false,
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        app(AdminStorageController::class)->store($request, $connections);

        $volume = StorageVolume::query()->sole();
        $this->assertSame(4500000000, (int) $volume->capacity_bytes);
        $this->assertSame(10000, (int) $volume->file_limit);
        $this->assertSame(104857600, (int) $volume->max_file_bytes);
        $this->assertSame(1440, (int) data_get($volume->metadata, 'health_check_interval_minutes'));
        $this->assertNull(data_get($volume->metadata, 'inventory_checked_at'), 'Connection registration must not list the bucket.');
        $this->assertTrue((bool) data_get($volume->credentials, 'use_path_style_endpoint'));
    }

    public function test_manual_admin_connection_check_explicitly_verifies_permissions_and_inventory(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan low-cost health-check volume',
            'driver' => 's3',
            'provider' => 'arvan',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-private',
            'credentials' => ['key' => 'key', 'secret' => 'secret', 'region' => 'ir-central1'],
            'capacity_bytes' => 4500000000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->with($volume, true, false, true)
            ->andReturn(['bucket_access' => true]);

        $response = app(AdminStorageController::class)->verify($volume, $connections);

        $this->assertNotNull($response);
    }

    public function test_healthy_volume_is_not_probed_before_its_configured_interval(): void
    {
        StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan free-tier volume',
            'driver' => 's3',
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'farast-private',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'capacity_bytes' => 4500000000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'last_checked_at' => now()->subMinutes(30),
            'metadata' => ['health_check_interval_minutes' => 60],
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldNotReceive('verify');
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->artisan('storage:check-volumes')
            ->expectsOutput('Healthy: 0; failed: 0; skipped: 1')
            ->assertExitCode(0);
    }

    public function test_legacy_arvan_volume_is_still_limited_to_daily_health_checks(): void
    {
        StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Legacy Arvan healthy volume',
            'provider' => 'arvan',
            'driver' => 's3',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'status' => 'healthy',
            'is_active' => true,
            'last_checked_at' => now()->subMinutes(30),
            // Older rows may still carry the pre-cost-guard five-minute value.
            'metadata' => ['health_check_interval_minutes' => 5],
        ]);

        StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Legacy Arvan failed volume',
            'provider' => 'arvan',
            'driver' => 's3',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'status' => 'error',
            'is_active' => true,
            'last_checked_at' => now()->subMinutes(30),
            'metadata' => [
                'health_check_interval_minutes' => 5,
                'health_check_next_at' => now()->subMinute()->toIso8601String(),
            ],
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldNotReceive('verify');
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->artisan('storage:check-volumes')
            ->expectsOutput('Healthy: 0; failed: 0; skipped: 2')
            ->assertExitCode(0);
    }


    public function test_failed_volume_is_backed_off_after_a_probe_failure(): void
    {
        StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Temporarily unavailable volume',
            'driver' => 's3',
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'farast-private',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'capacity_bytes' => 4500000000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'error',
            'is_active' => true,
            'last_checked_at' => now()->subMinutes(10),
            'metadata' => [
                'health_check_interval_minutes' => 60,
                'health_check_failures' => 2,
                'health_check_next_at' => now()->addMinutes(30)->toIso8601String(),
            ],
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldNotReceive('verify');
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->artisan('storage:check-volumes')
            ->expectsOutput('Healthy: 0; failed: 0; skipped: 1')
            ->assertExitCode(0);
    }

    public function test_unhealthy_volume_is_retried_after_backoff_and_resets_failure_state_on_success(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Temporarily unavailable volume',
            'driver' => 's3',
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'farast-private',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'capacity_bytes' => 4500000000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'error',
            'is_active' => true,
            'last_checked_at' => now()->subMinutes(90),
            'metadata' => [
                'health_check_interval_minutes' => 60,
                'health_check_failures' => 2,
                'health_check_next_at' => now()->subMinute()->toIso8601String(),
                'last_error' => 'previous failure',
            ],
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->with(Mockery::on(fn ($candidate) => $candidate->is($volume)), false, true)
            ->andReturnUsing(function (StorageVolume $candidate): array {
                $candidate->forceFill([
                    'status' => 'healthy',
                    'last_checked_at' => now(),
                    'last_success_at' => now(),
                    'metadata' => array_merge((array) $candidate->metadata, ['inventory_attempted_at' => null]),
                ])->save();

                return ['read' => true, 'write' => true, 'delete' => true];
            });
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->artisan('storage:check-volumes')
            ->expectsOutput('Healthy: 1; failed: 0; skipped: 0')
            ->assertExitCode(0);

        $metadata = (array) $volume->fresh()->metadata;
        $this->assertArrayNotHasKey('health_check_failures', $metadata);
        $this->assertArrayNotHasKey('health_check_next_at', $metadata);
        $this->assertArrayNotHasKey('last_error', $metadata);
    }

    public function test_unhealthy_volume_is_retried_even_inside_the_normal_interval_after_explicit_expiry(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Expired retry volume',
            'driver' => 's3',
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'farast-private',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'capacity_bytes' => 4500000000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'error',
            'is_active' => true,
            'last_checked_at' => now()->subMinutes(10),
            'metadata' => ['health_check_interval_minutes' => 60],
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->with(Mockery::on(fn ($candidate) => $candidate->is($volume)), false, true)
            ->andReturnUsing(function (StorageVolume $candidate): array {
                $candidate->forceFill([
                    'status' => 'healthy',
                    'last_checked_at' => now(),
                    'last_success_at' => now(),
                ])->save();

                return ['read' => true, 'write' => true, 'delete' => true];
            });
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->artisan('storage:check-volumes')
            ->expectsOutput('Healthy: 1; failed: 0; skipped: 0')
            ->assertExitCode(0);
    }

    public function test_failure_uses_exponential_delay_and_persists_next_attempt(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Failing volume',
            'driver' => 's3',
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'farast-private',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'capacity_bytes' => 4500000000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'error',
            'is_active' => true,
            'metadata' => ['health_check_interval_minutes' => 60, 'health_check_failures' => 1],
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->with(Mockery::on(fn ($candidate) => $candidate->is($volume)), false, true)
            ->andThrow(new \RuntimeException('temporary outage'));
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->artisan('storage:check-volumes')->assertExitCode(1);

        $metadata = (array) $volume->fresh()->metadata;
        $this->assertSame(2, (int) $metadata['health_check_failures']);
        $this->assertTrue(now()->addMinutes(119)->lt(\Illuminate\Support\Carbon::parse($metadata['health_check_next_at'])));
        $this->assertTrue(now()->addMinutes(121)->gt(\Illuminate\Support\Carbon::parse($metadata['health_check_next_at'])));
    }

    public function test_scheduled_s3_verification_skips_probe_inventory_even_when_no_inventory_exists(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Inventory-protected volume',
            'driver' => 's3',
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'farast-private',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'capacity_bytes' => 4500000000,
            'used_bytes' => 1234,
            'object_count' => 7,
            'status' => 'unverified',
            'is_active' => true,
            'capabilities' => ['write' => true, 'read' => true, 'delete' => true],
            'metadata' => [],
        ]);

        $adapter = Mockery::mock(S3CompatibleAdapter::class);
        $adapter->shouldReceive('probe')->once()->with(Mockery::on(fn ($candidate) => $candidate->is($volume)))
            ->andReturn(['bucket_access' => true]);
        $adapter->shouldNotReceive('inventory');

        $service = new StorageConnectionService($adapter);
        $result = $service->verify($volume, false, true);

        $this->assertSame(['bucket_access' => true], $result);
        $this->assertSame('healthy', $volume->fresh()->status);
        $this->assertSame(1234, (int) $volume->fresh()->used_bytes);
        $this->assertSame(7, (int) $volume->fresh()->object_count);
        $this->assertTrue((bool) data_get($volume->fresh()->capabilities, 'write'));
        $this->assertTrue((bool) data_get($volume->fresh()->capabilities, 'read'));
        $this->assertTrue((bool) data_get($volume->fresh()->capabilities, 'delete'));
        $this->assertNull(data_get($volume->fresh()->metadata, 'inventory_attempted_at'));
    }

    public function test_explicit_s3_verification_can_refresh_inventory(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Manual inventory volume',
            'driver' => 's3',
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'farast-private',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'capacity_bytes' => 4500000000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'unverified',
            'is_active' => true,
            'metadata' => [],
        ]);

        $adapter = Mockery::mock(S3CompatibleAdapter::class);
        $adapter->shouldReceive('probe')->once()->with(Mockery::on(fn ($candidate) => $candidate->is($volume)))
            ->andReturn(['bucket_access' => true]);
        $adapter->shouldReceive('inventory')->once()->with(Mockery::on(fn ($candidate) => $candidate->is($volume)))
            ->andReturn(['used_bytes' => 9876, 'object_count' => 11, 'source' => 's3_list_objects_v2']);

        $service = new StorageConnectionService($adapter);
        $service->verify($volume, true);

        $fresh = $volume->fresh();
        $this->assertSame(9876, (int) $fresh->used_bytes);
        $this->assertSame(11, (int) $fresh->object_count);
        $this->assertNotNull(data_get($fresh->metadata, 'inventory_attempted_at'));
    }


    public function test_iran_primary_defaults_to_daily_health_checks_without_initial_inventory_scan(): void
    {
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->with(Mockery::type(StorageVolume::class), false, true, true)
            ->andReturnNull();

        $request = Request::create('/admin/storage', 'POST', [
            'drive_key' => 'iran_primary',
            'connection_json' => json_encode([
                'driver' => 's3',
                'provider' => 'arvan',
                'region' => 'ir-central1',
                'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
                'bucket' => 'farast-private',
                'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            ], JSON_THROW_ON_ERROR),
        ]);

        app(AdminStorageController::class)->store($request, $connections);

        $volume = StorageVolume::query()->sole();
        $this->assertSame(1440, (int) data_get($volume->metadata, 'health_check_interval_minutes'));
    }

    public function test_failed_arvan_registration_reuses_the_existing_volume_when_credentials_are_corrected(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Failed Arvan registration',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'old-key', 'secret' => 'old-secret'],
            'capacity_bytes' => 4500000000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'error',
            'is_active' => true,
            'priority' => 100,
            'metadata' => ['last_error' => 'previous invalid credentials'],
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->with(Mockery::on(fn ($candidate) => $candidate->is($volume)), false, true, true)
            ->andReturnUsing(function (StorageVolume $candidate): array {
                $candidate->update(['status' => 'healthy']);
                return ['bucket_access' => true, 'write' => true, 'read' => true, 'delete' => true];
            });

        $request = Request::create('/admin/storage', 'POST', [
            'drive_key' => 'iran_primary',
            'connection_json' => json_encode([
                'driver' => 's3',
                'provider' => 'arvan',
                'region' => 'ir-central1',
                'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
                'bucket' => 'farast-knowledge-ir',
                'health_check_interval_minutes' => 1440,
                'credentials' => [
                    'key' => 'corrected-key',
                    'secret' => 'corrected-secret',
                    'use_path_style_endpoint' => true,
                ],
            ], JSON_THROW_ON_ERROR),
        ]);

        app(AdminStorageController::class)->store($request, $connections);

        $this->assertDatabaseCount('storage_volumes', 1);
        $this->assertSame('corrected-key', $volume->fresh()->credentials['key']);
        $this->assertSame('corrected-secret', $volume->fresh()->credentials['secret']);
        $this->assertSame('healthy', $volume->fresh()->status);
        $this->assertArrayNotHasKey('last_error', (array) $volume->fresh()->metadata);
    }

    public function test_storage_volume_collection_get_route_redirects_to_dashboard_while_post_route_remains_registered(): void
    {
        $getRoute = app('router')->getRoutes()->match(Request::create('/admin/storage/volumes', 'GET'));
        $postRoute = app('router')->getRoutes()->match(Request::create('/admin/storage/volumes', 'POST'));

        $this->assertSame('admin.storage.volumes.index', $getRoute->getName());
        $this->assertSame('admin.storage.store', $postRoute->getName());
    }


    public function test_admin_storage_pages_never_trigger_automatic_arvan_inventory_listing(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan manual inventory fixture',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
            'metadata' => [],
        ]);

        $controller = app(AdminStorageController::class);
        $index = $controller->index();
        $show = $controller->show($volume);

        $this->assertSame('admin.storage.index', $index->name());
        $this->assertSame('admin.storage.volume', $show->name());
        $this->assertArrayNotHasKey('inventory_attempted_at', (array) $volume->fresh()->metadata);
        $this->assertArrayNotHasKey('inventory_checked_at', (array) $volume->fresh()->metadata);
    }



    public function test_scheduled_arvan_health_check_skips_provider_requests_until_initial_inventory_is_verified(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan pending inventory health-check fixture',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'capacity_bytes' => 4_500_000_000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'unverified',
            'is_active' => true,
            'priority' => 1,
            'metadata' => [],
        ]);

        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldNotReceive('verify');
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->artisan('storage:check-volumes')->assertExitCode(0);

        $this->assertSame('unverified', $volume->fresh()->status);
        $this->assertNull($volume->fresh()->last_checked_at);
        $this->assertArrayNotHasKey('last_checked_at', (array) $volume->fresh()->metadata);
    }



    public function test_filesir_is_registered_only_on_the_product_drive_with_encrypted_api_key(): void
    {
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->with(Mockery::type(StorageVolume::class), false, true, true)
            ->andReturnNull();

        $request = Request::create('/admin/storage', 'POST', [
            'drive_key' => 'iran_product_primary',
            'driver' => 'filesir',
            'workspace_id' => 123,
            'password' => 'test-filesir-api-key',
        ]);

        app(AdminStorageController::class)->store($request, $connections);

        $volume = StorageVolume::query()->where('driver', 'filesir')->firstOrFail();
        $this->assertSame('iran_product_primary', $volume->drive_key);
        $this->assertSame('123', $volume->bucket);
        $this->assertSame('files.ir', $volume->provider);
        $this->assertSame(60, (int) data_get($volume->metadata, 'health_check_interval_minutes'));
        $this->assertSame('test-filesir-api-key', data_get($volume->credentials, 'api_key'));

        $rawCredentials = (string) \Illuminate\Support\Facades\DB::table('storage_volumes')
            ->where('id', $volume->id)
            ->value('credentials');
        $this->assertStringNotContainsString('test-filesir-api-key', $rawCredentials);
    }

    public function test_filesir_admin_form_persists_manual_capacity_and_file_limits(): void
    {
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->with(Mockery::type(StorageVolume::class), false, true, true)
            ->andReturn(['inventory_refreshed' => true]);

        $request = Request::create('/admin/storage', 'POST', [
            'drive_key' => 'iran_product_primary',
            'driver' => 'filesir',
            'workspace_id' => 123,
            'password' => 'test-filesir-api-key',
            'capacity_bytes' => 1000000,
            'max_file_bytes' => 250000,
            'file_limit' => 500,
        ]);

        app(AdminStorageController::class)->store($request, $connections);

        $volume = StorageVolume::query()->where('driver', 'filesir')->firstOrFail();
        $this->assertSame(1000000, (int) $volume->capacity_bytes);
        $this->assertSame(250000, (int) $volume->max_file_bytes);
        $this->assertSame(500, (int) $volume->file_limit);
    }

    public function test_filesir_cannot_be_misclassified_as_the_ai_knowledge_or_foreign_backup_drive(): void
    {
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldNotReceive('verify');

        foreach (['iran_primary', 'foreign_backup', 'foreign_primary'] as $drive) {
            $request = Request::create('/admin/storage', 'POST', [
                'drive_key' => $drive,
                'driver' => 'filesir',
                'workspace_id' => 123,
                'password' => 'test-filesir-api-key-'.$drive,
            ]);

            app(AdminStorageController::class)->store($request, $connections);
        }

        $this->assertDatabaseCount('storage_volumes', 0);
    }


    public function test_filesir_volume_cannot_be_deleted_while_account_usage_is_nonzero(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Files.ir account with unindexed objects',
            'provider' => 'files.ir',
            'driver' => 'filesir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'bucket' => '123',
            'credentials' => ['api_key' => 'test-key', 'workspace_id' => 123],
            'metadata' => [
                'inventory_checked_at' => now()->toIso8601String(),
                'inventory_snapshot_used_bytes' => 1024,
                'inventory_snapshot_object_count' => 0,
                'inventory_source' => 'filesir_account_usage_managed_index',
            ],
            'used_bytes' => 1024,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);

        try {
            app(AdminStorageController::class)->destroy($volume);
            $this->fail('A Files.ir account with provider-side usage must not be deleted.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('storage_volumes', ['id' => $volume->id]);
    }

}
