<?php

namespace Tests\Feature;

use App\Http\Controllers\AdminStorageController;
use App\Models\StorageVolume;
use App\Models\User;
use App\Services\Storage\ArvanObjectStorageUsageReports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class ArvanObjectStorageUsageReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_fetches_only_read_only_usage_reports_and_persists_provider_payloads(): void
    {
        config([
            'storage_management.arvan.management_api_key' => 'machine-user-test-key',
            'storage_management.arvan.management_api_base_url' => 'https://storage.arvanapis.ir/v1',
        ]);

        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => [],
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);

        Http::fake(fn (Request $request) => Http::response([
            'message' => 'success',
            'data' => ['requested_url' => $request->url()],
        ], 200));

        $result = app(ArvanObjectStorageUsageReports::class)->refresh($volume);

        $this->assertTrue($result['complete']);
        $this->assertSame(['storage', 'traffic', 'operations', 'usage-rate'], array_keys($result['reports']));
        $this->assertNotEmpty($result['checked_at']);

        foreach (['storage', 'traffic', 'operations', 'usage-rate'] as $report) {
            Http::assertSent(function (Request $request) use ($report): bool {
                return $request->method() === 'GET'
                    && str_contains($request->url(), '/v1/reports/'.$report)
                    && str_contains($request->url(), 'bucket=farast-knowledge-ir')
                    && str_contains($request->url(), 'region=ir-central1')
                    && $request->hasHeader('Authorization', 'Apikey machine-user-test-key');
            });
        }

        $stored = $volume->fresh()->metadata['arvan_usage_reports'];
        $this->assertTrue($stored['complete']);
        $this->assertSame($result['reports'], $stored['reports']);
    }

    public function test_it_preserves_previous_report_data_and_marks_partial_failures_without_fabricating_zeroes(): void
    {
        config([
            'storage_management.arvan.management_api_key' => 'machine-user-test-key',
            'storage_management.arvan.management_api_base_url' => 'https://storage.arvanapis.ir/v1',
        ]);

        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => [],
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
            'metadata' => ['arvan_usage_reports' => [
                'reports' => [
                    'storage' => ['storageBytes' => 123],
                    'traffic' => ['cachedTrafficBytes' => 9],
                ],
            ]],
        ]);

        Http::fake([
            'storage.arvanapis.ir/v1/reports/storage*' => Http::response(['data' => ['storageBytes' => 456]], 200),
            'storage.arvanapis.ir/v1/reports/*' => Http::response(['message' => 'unavailable'], 503),
        ]);

        try {
            app(ArvanObjectStorageUsageReports::class)->refresh($volume);
            $this->fail('Partial provider failures must be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('traffic', $exception->getMessage());
        }

        $reports = $volume->fresh()->metadata['arvan_usage_reports'];
        $this->assertFalse($reports['complete']);
        $this->assertSame(['storageBytes' => 456], $reports['reports']['storage']);
        $this->assertSame(['cachedTrafficBytes' => 9], $reports['reports']['traffic']);
        $this->assertArrayHasKey('traffic', $reports['errors']);
        $this->assertArrayHasKey('operations', $reports['errors']);
        $this->assertArrayHasKey('usage-rate', $reports['errors']);

        $requestsAfterFailure = Http::recorded()->count();
        try {
            app(ArvanObjectStorageUsageReports::class)->refresh($volume->fresh());
            $this->fail('A recent partial report must be throttled.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('شش ساعت', $exception->getMessage());
        }
        $this->assertSame($requestsAfterFailure, Http::recorded()->count());
    }

    public function test_usage_report_service_refuses_any_volume_outside_the_approved_iran_knowledge_bucket(): void
    {
        config([
            'storage_management.arvan.management_api_key' => 'machine-user-test-key',
            'storage_management.arvan.management_api_base_url' => 'https://storage.arvanapis.ir/v1',
        ]);

        $volume = StorageVolume::create([
            'drive_key' => 'foreign_primary',
            'name' => 'Unexpected Arvan volume',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => [],
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);

        Http::preventStrayRequests();

        try {
            app(ArvanObjectStorageUsageReports::class)->refresh($volume);
            $this->fail('Only the approved iran_primary knowledge bucket may be queried.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('اتصال برای دریافت گزارش مدیریتی آروان معتبر نیست', $exception->getMessage());
        }
    }

    public function test_storage_admin_page_renders_usage_reports_for_the_matching_volume_only(): void
    {
        Auth::login(User::factory()->create(['role' => User::ROLE_ADMIN]));
        StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => [],
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
            'metadata' => ['arvan_usage_reports' => [
                'checked_at' => now()->toIso8601String(),
                'complete' => true,
                'reports' => ['storage' => ['storageBytes' => 456]],
                'errors' => [],
            ]],
        ]);
        StorageVolume::create([
            'drive_key' => 'foreign_primary',
            'name' => 'Non-Arvan operational bucket',
            'provider' => 's3-compatible',
            'driver' => 's3',
            'region' => 'us-east-1',
            'endpoint' => 'https://s3.example.com',
            'bucket' => 'farast-operational',
            'credentials' => [],
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
            'metadata' => ['arvan_usage_reports' => [
                'checked_at' => now()->toIso8601String(),
                'complete' => true,
                'reports' => ['storage' => ['private-marker' => 999]],
                'errors' => [],
            ]],
        ]);

        $foreignVolume = StorageVolume::query()->where('drive_key', 'foreign_primary')->firstOrFail();
        DB::table('storage_volume_reservations')->insert([
            'storage_volume_id' => $foreignVolume->id,
            'reservation_key' => (string) \Illuminate\Support\Str::uuid(),
            'object_key' => 'pending-cleanup-object',
            'bytes' => 123,
            'objects' => 1,
            'status' => 'cleanup_pending',
            'expires_at' => null,
            'metadata' => json_encode(['purpose' => 'managed_file_upload'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $html = app(AdminStorageController::class)->index()->with('errors', new ViewErrorBag())->render(); = app(AdminStorageController::class)->index()->with('errors', new ViewErrorBag())->render();

        $this->assertStringContainsString('گزارش رسمی مصرف حساب آروان', $html);
        $this->assertStringContainsString('storageBytes', $html);
        $this->assertStringContainsString('456', $html);
        $this->assertStringNotContainsString('private-marker', $html);
        $this->assertStringContainsString('رزروهای فعال یا در حال پاک‌سازی', $html);
        $this->assertStringContainsString('موارد نیازمند پاک‌سازی: 1', $html);
    }



    public function test_complete_reports_are_cached_for_twenty_hours_unless_force_is_requested(): void
    {
        config([
            'storage_management.arvan.management_api_key' => 'machine-user-test-key',
            'storage_management.arvan.management_api_base_url' => 'https://storage.arvanapis.ir/v1',
        ]);

        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => [],
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);

        Http::fake(fn () => Http::response(['data' => ['usage' => 1]], 200));
        $service = app(ArvanObjectStorageUsageReports::class);

        $first = $service->refresh($volume);
        $second = $service->refresh($volume->fresh());
        $this->assertSame($first, $second);
        $this->assertCount(4, Http::recorded());

        $service->refresh($volume->fresh(), true);
        $this->assertCount(8, Http::recorded());
    }



    public function test_report_response_is_not_saved_if_approved_volume_is_disabled_during_request(): void
    {
        config([
            'storage_management.arvan.management_api_key' => 'machine-user-test-key',
            'storage_management.arvan.management_api_base_url' => 'https://storage.arvanapis.ir/v1',
        ]);

        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => [],
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);

        Http::fake(function (Request $request) use ($volume) {
            StorageVolume::query()->whereKey($volume->id)->update(['is_active' => false]);
            return Http::response(['data' => ['usage' => 1]], 200);
        });

        try {
            app(ArvanObjectStorageUsageReports::class)->refresh($volume);
            $this->fail('A report must not be saved after its volume is disabled.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('اتصال برای دریافت گزارش مدیریتی آروان معتبر نیست', $exception->getMessage());
        }

        $this->assertArrayNotHasKey('arvan_usage_reports', (array) $volume->fresh()->metadata);
    }


}
