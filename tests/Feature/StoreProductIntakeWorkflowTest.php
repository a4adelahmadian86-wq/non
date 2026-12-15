<?php

namespace Tests\Feature;

use App\Jobs\ReviewProductIntakeFile;
use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Services\ProductSupervisorSnapshotBuilder;
use App\Models\StoreProductIngestion;
use App\Models\StoreProductIntakeSession;
use App\Models\User;
use App\Services\Storage\StorageManager;
use App\Services\ProductSupervisorClient;
use App\Services\UploadSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StoreProductIntakeWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Intake Admin',
            'mobile' => '09123456789',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);
    }

    public function test_file_is_staged_inspected_and_adopted_before_any_catalog_product_exists(): void
    {
        Storage::fake('private');
        Queue::fake();
        $admin = $this->admin();
        $contents = "این فایل پیش از ثبت مشخصات محصول بررسی می‌شود.";
        $checksum = hash('sha256', $contents);
        $size = strlen($contents);

        $sessionResponse = $this->actingAs($admin)->postJson(route('admin.store.intakes.start'), [
            'product_type' => 'digital_file',
        ])->assertCreated();
        $sessionId = $sessionResponse->json('intake_session_id');

        $this->mock(UploadSecurityService::class, function ($mock) use ($checksum, $size) {
            $mock->shouldReceive('inspect')->twice()->andReturn([
                'safe' => true,
                'mime' => 'text/plain',
                'size' => $size,
                'checksum' => $checksum,
                'scan' => 'farast_static_v1',
                'scan_label' => 'بررسی ساختاری داخلی فراست',
                'risk_level' => 'low',
                'detected_type' => 'text',
                'archive_entry_count' => 0,
                'archive_expanded_bytes' => 0,
                'findings' => [],
                'warnings' => [],
            ]);
        });

        $preflight = $this->actingAs($admin)->post(
            route('admin.store.intakes.files.preflight', $sessionId),
            ['file' => UploadedFile::fake()->createWithContent('guide.txt', $contents), 'is_primary' => '1', 'relative_path' => 'module-01/guide.txt'],
            ['Accept' => 'application/json']
        )->assertCreated();

        $ingestionId = $preflight->json('ingestion_id');
        $this->assertDatabaseHas('store_product_ingestions', [
            'id' => $ingestionId,
            'product_id' => null,
            'intake_session_id' => $sessionId,
            'status' => 'inspected',
        ]);
        $this->assertDatabaseCount('store_products', 0);

        $this->actingAs($admin)
            ->postJson(route('admin.store.intakes.files.confirm', [$sessionId, $ingestionId]))
            ->assertOk()
            ->assertJsonPath('session.status', 'review_pending')
            ->assertJsonPath('file.supervisor_status', 'queued');

        $ingestion = StoreProductIngestion::query()->findOrFail($ingestionId);
        $this->assertNull($ingestion->product_id);
        $this->assertSame('uploaded', $ingestion->status);
        $this->assertSame('not_configured', $ingestion->antivirus_status);
        $this->assertSame('module-01/guide.txt', data_get($ingestion->inspection_json, 'relative_path'));
        $this->assertNotNull($ingestion->managed_file_id);
        $this->assertTrue(app(StorageManager::class)->exists($ingestion->storage_disk, $ingestion->storage_path));
        $this->assertDatabaseCount('store_products', 0);
        Queue::assertPushed(ReviewProductIntakeFile::class);
    }

    public function test_failed_intake_review_can_be_retried_without_reuploading_the_file(): void
    {
        Storage::fake('private');
        Queue::fake();
        $admin = $this->admin();
        $session = StoreProductIntakeSession::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $admin->id,
            'product_type' => 'digital_file',
            'status' => 'review_attention',
            'expires_at' => now()->addHours(2),
        ]);
        $contents = 'retained private file bytes';
        $managed = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('retry.txt', $contents),
            StorageManager::CRITICAL,
            'products'
        );
        $ingestion = StoreProductIngestion::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'product_id' => null,
            'intake_session_id' => $session->id,
            'user_id' => $admin->id,
            'status' => 'uploaded',
            'staging_disk' => 'private',
            'staging_path' => 'uploaded:'.$managed['managed_file_id'],
            'storage_disk' => $managed['disk'],
            'storage_path' => $managed['path'],
            'managed_file_id' => $managed['managed_file_id'],
            'original_name' => 'retry.txt',
            'mime' => 'text/plain',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'inspection_json' => ['safe' => true, 'detected_type' => 'text'],
            'is_primary' => true,
            'expires_at' => now()->addMinutes(30),
            'confirmed_at' => now(),
            'supervisor_status' => 'failed',
            'supervisor_review_json' => ['status' => 'failed', 'reason' => 'provider_timeout'],
            'antivirus_status' => 'not_requested',
        ]);

        $this->mock(ProductSupervisorClient::class, function ($mock) {
            $mock->shouldReceive('configured')->once()->andReturn(true);
        });

        $this->actingAs($admin)
            ->postJson(route('admin.store.intakes.files.retry-review', [$session, $ingestion->id]))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('store_product_ingestions', [
            'id' => $ingestion->id,
            'status' => 'uploaded',
            'supervisor_status' => 'queued',
        ]);
        $this->assertDatabaseHas('store_product_intake_sessions', [
            'id' => $session->id,
            'status' => 'review_pending',
        ]);
        Queue::assertPushed(ReviewProductIntakeFile::class);
    }

    public function test_intake_session_cannot_be_read_or_modified_by_another_admin(): void
    {
        $owner = $this->admin();
        $otherAdmin = User::create([
            'name' => 'Other Admin',
            'mobile' => '09123456780',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);

        $session = StoreProductIntakeSession::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $owner->id,
            'product_type' => 'course',
            'status' => 'selecting_files',
            'expires_at' => now()->addHours(2),
        ]);

        $this->actingAs($otherAdmin)
            ->getJson(route('admin.store.intakes.progress', $session))
            ->assertNotFound();
    }

    public function test_intake_persists_faqs_and_audiences_atomically_and_includes_them_in_supervisor_snapshot(): void
    {
        Storage::fake('private');
        Queue::fake();
        $admin = $this->admin();
        $category = StoreCategory::create(['name' => 'دسته ثبت یکپارچه', 'slug' => 'intake-marketing-category']);
        $session = StoreProductIntakeSession::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $admin->id,
            'product_type' => 'digital_file',
            'status' => 'files_reviewed',
            'expires_at' => now()->addHours(2),
        ]);
        $contents = 'reviewed product file bytes';
        $managed = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('integrated.txt', $contents),
            StorageManager::CRITICAL,
            'products'
        );
        StoreProductIngestion::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'product_id' => null,
            'intake_session_id' => $session->id,
            'user_id' => $admin->id,
            'status' => 'uploaded',
            'staging_path' => 'uploaded:'.$managed['managed_file_id'],
            'storage_disk' => $managed['disk'],
            'storage_path' => $managed['path'],
            'managed_file_id' => $managed['managed_file_id'],
            'original_name' => 'integrated.txt',
            'mime' => 'text/plain',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'inspection_json' => ['safe' => true, 'detected_type' => 'text'],
            'is_primary' => true,
            'expires_at' => now()->addMinutes(30),
            'confirmed_at' => now(),
            'supervisor_status' => 'completed',
            'supervisor_review_json' => ['status' => 'completed'],
            'supervisor_reviewed_at' => now(),
            'antivirus_status' => 'not_requested',
        ]);

        $response = $this->actingAs($admin)->postJson(route('admin.store.intakes.submit', $session), [
            'category_id' => $category->id,
            'title' => 'محصول یکپارچه',
            'type' => 'digital_file',
            'price_rials' => 120000,
            'status' => 'draft',
            'faqs' => [
                ['question' => 'این محصول چه چیزی ارائه می‌کند؟', 'answer' => 'یک فایل بررسی‌شده و قابل دریافت.'],
            ],
            'audiences' => [
                ['name' => 'دانشجویان', 'description' => 'برای یادگیری و تمرین.'],
            ],
        ]);

        $product = StoreProduct::query()->where('title', 'محصول یکپارچه')->firstOrFail();
        $response->assertCreated()->assertJsonPath('edit_url', route('admin.store.edit', $product));
        $this->assertDatabaseHas('store_product_faqs', [
            'product_id' => $product->id,
            'question' => 'این محصول چه چیزی ارائه می‌کند؟',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('store_product_audiences', [
            'product_id' => $product->id,
            'name' => 'دانشجویان',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('store_product_files', [
            'product_id' => $product->id,
            'original_name' => 'integrated.txt',
            'is_primary' => true,
        ]);
        $this->assertDatabaseHas('store_product_intake_sessions', [
            'id' => $session->id,
            'product_id' => $product->id,
            'status' => 'submitted',
        ]);

        $snapshot = ProductSupervisorSnapshotBuilder::buildMetadataSnapshot($product->fresh(), ['checks' => ['content' => true]]);
        $this->assertSame('این محصول چه چیزی ارائه می‌کند؟', $snapshot['faqs'][0]['question']);
        $this->assertSame('دانشجویان', $snapshot['audiences'][0]['name']);
        $this->assertFalse($snapshot['has_clean_primary_file']);
        $this->assertFalse($snapshot['has_antivirus_clean_primary_file']);
        $this->assertTrue($snapshot['has_structurally_valid_primary_file']);
    }

    public function test_invalid_marketing_details_roll_back_product_and_file_attachment_together(): void
    {
        Storage::fake('private');
        Queue::fake();
        $admin = $this->admin();
        $category = StoreCategory::create(['name' => 'دسته rollback', 'slug' => 'intake-marketing-rollback']);
        $session = StoreProductIntakeSession::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $admin->id,
            'product_type' => 'digital_file',
            'status' => 'files_reviewed',
            'expires_at' => now()->addHours(2),
        ]);
        $contents = 'rollback product file bytes';
        $managed = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('rollback.txt', $contents),
            StorageManager::CRITICAL,
            'products'
        );
        $ingestion = StoreProductIngestion::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'product_id' => null,
            'intake_session_id' => $session->id,
            'user_id' => $admin->id,
            'status' => 'uploaded',
            'staging_path' => 'uploaded:'.$managed['managed_file_id'],
            'storage_disk' => $managed['disk'],
            'storage_path' => $managed['path'],
            'managed_file_id' => $managed['managed_file_id'],
            'original_name' => 'rollback.txt',
            'mime' => 'text/plain',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'inspection_json' => ['safe' => true],
            'is_primary' => true,
            'expires_at' => now()->addMinutes(30),
            'confirmed_at' => now(),
            'supervisor_status' => 'completed',
            'antivirus_status' => 'not_requested',
        ]);

        $this->actingAs($admin)->from(route('admin.store.intakes.details', $session))->post(
            route('admin.store.intakes.submit', $session),
            [
                'category_id' => $category->id,
                'title' => 'نباید ثبت شود',
                'type' => 'digital_file',
                'price_rials' => 100000,
                'status' => 'draft',
                'faqs' => [['question' => 'x', 'answer' => '']],
                'audiences' => [],
            ]
        )->assertRedirect(route('admin.store.intakes.details', $session))
            ->assertSessionHasErrors();

        $this->assertDatabaseMissing('store_products', ['title' => 'نباید ثبت شود']);
        $this->assertDatabaseHas('store_product_ingestions', [
            'id' => $ingestion->id,
            'product_id' => null,
            'status' => 'uploaded',
            'managed_file_id' => $managed['managed_file_id'],
        ]);
        $this->assertDatabaseHas('store_product_intake_sessions', [
            'id' => $session->id,
            'product_id' => null,
            'status' => 'files_reviewed',
        ]);
    }

    public function test_cancelled_intake_file_cleanup_is_durable_and_retried_after_storage_failure(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $session = StoreProductIntakeSession::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $admin->id,
            'product_type' => 'digital_file',
            'status' => 'selecting_files',
            'expires_at' => now()->addHours(2),
        ]);
        $contents = 'cancel cleanup retry bytes';
        $managed = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('cancel-retry.txt', $contents),
            StorageManager::CRITICAL,
            'products'
        );
        $ingestion = StoreProductIngestion::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'product_id' => null,
            'intake_session_id' => $session->id,
            'user_id' => $admin->id,
            'status' => 'uploaded',
            'staging_path' => 'uploaded:'.$managed['managed_file_id'],
            'storage_disk' => $managed['disk'],
            'storage_path' => $managed['path'],
            'managed_file_id' => $managed['managed_file_id'],
            'original_name' => 'cancel-retry.txt',
            'mime' => 'text/plain',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'inspection_json' => ['safe' => true],
            'is_primary' => true,
            'expires_at' => now()->addMinutes(30),
            'confirmed_at' => now(),
            'supervisor_status' => 'completed',
            'antivirus_status' => 'not_requested',
        ]);

        $attempt = 0;
        $this->mock(StorageManager::class, function ($mock) use (&$attempt) {
            $mock->shouldReceive('delete')->twice()->andReturnUsing(function () use (&$attempt) {
                $attempt++;
                if ($attempt === 1) {
                    throw new \RuntimeException('temporary_storage_outage');
                }

                return;
            });
        });

        $this->actingAs($admin)
            ->deleteJson(route('admin.store.intakes.files.cancel', [$session, $ingestion->id]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('cleanup_pending', true)
            ->assertJsonPath('progress.file_count', 0);

        $this->assertDatabaseHas('store_product_ingestions', [
            'id' => $ingestion->id,
            'status' => 'cleanup_pending',
            'storage_path' => $managed['path'],
            'managed_file_id' => $managed['managed_file_id'],
        ]);

        $this->artisan('farast:prune-product-ingestions')->assertExitCode(0);

        $this->assertDatabaseHas('store_product_ingestions', [
            'id' => $ingestion->id,
            'status' => 'rejected',
            'staging_path' => 'cancelled',
            'storage_disk' => null,
            'storage_path' => null,
            'managed_file_id' => null,
            'supervisor_status' => 'cancelled',
        ]);
    }

    public function test_prune_command_still_cleans_expired_preflight_uploads_attached_to_existing_products(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $category = StoreCategory::create(['name' => 'دسته آزمایشی', 'slug' => 'intake-prune-category']);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'seller_id' => $admin->id,
            'title' => 'محصول آزمایشی',
            'slug' => 'intake-prune-product',
            'sku' => 'INTAKE-PRUNE-001',
            'type' => 'digital_file',
            'price_rials' => 0,
            'status' => 'draft',
        ]);
        $path = 'store/quarantine/product-ingestions/'.$product->id.'/expired.txt';
        Storage::disk('private')->put($path, 'expired preflight bytes');
        $ingestion = StoreProductIngestion::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'product_id' => $product->id,
            'intake_session_id' => null,
            'user_id' => $admin->id,
            'status' => 'inspected',
            'staging_disk' => 'private',
            'staging_path' => $path,
            'original_name' => 'expired.txt',
            'mime' => 'text/plain',
            'size_bytes' => strlen('expired preflight bytes'),
            'sha256' => hash('sha256', 'expired preflight bytes'),
            'inspection_json' => ['safe' => true],
            'is_primary' => true,
            'expires_at' => now()->subMinute(),
        ]);

        $this->artisan('farast:prune-product-ingestions')->assertExitCode(0);

        $this->assertFalse(Storage::disk('private')->exists($path));
        $this->assertDatabaseHas('store_product_ingestions', [
            'id' => $ingestion->id,
            'product_id' => $product->id,
            'status' => 'expired',
            'staging_path' => 'expired',
        ]);
    }

    public function test_product_details_are_loaded_into_the_existing_intake_workspace(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->get(route('admin.store.create'));

        $response->assertOk()
            ->assertSee('id="productEditorForm"', false)
            ->assertSee('id="product-upload-step"', false)
            ->assertSee('data-product-intake', false)
            ->assertSee('data-intake-file-picker', false)
            ->assertSee('admin-store-product-wizard.js', false)
            ->assertSee('product-intake-session.js', false)
            ->assertSee('انتخاب، بازرسی و ذخیره فایل محصول')
            ->assertSee('ناظر هوشمند');

        $this->assertStringNotContainsString('data-ai-content-field="slug"', (string) file_get_contents(resource_path('views/admin/store/form.blade.php')));
        $this->assertStringNotContainsString('data-ai-content-field="license_type"', (string) file_get_contents(resource_path('views/admin/store/form.blade.php')));
        $this->assertStringNotContainsString("'slug'", (string) file_get_contents(public_path('js/admin-store-product-ai.js')));
        $this->assertStringNotContainsString("'license_type'", (string) file_get_contents(public_path('js/admin-store-product-ai.js')));
    }


    public function test_intake_migration_refuses_to_drop_any_session_history(): void
    {
        $admin = $this->admin();
        $session = StoreProductIntakeSession::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $admin->id,
            'product_type' => 'digital_file',
            'status' => 'cancelled',
            'expires_at' => now()->subMinute(),
        ]);

        $migration = require database_path('migrations/2026_11_11_000040_create_store_product_intake_sessions.php');

        try {
            $migration->down();
            $this->fail('A migration rollback must not drop intake session history.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('product_intake_history_exists_rollback_refused', $exception->getMessage());
        }

        $this->assertDatabaseHas('store_product_intake_sessions', ['id' => $session->id]);
    }


    public function test_intake_migration_refuses_to_drop_orphaned_ingestion_provenance(): void
    {
        $admin = $this->admin();
        $id = (string) \Illuminate\Support\Str::uuid();
        DB::table('store_product_ingestions')->insert([
            'id' => $id,
            'product_id' => null,
            'user_id' => $admin->id,
            'status' => 'uploaded',
            'staging_disk' => 'private',
            'staging_path' => 'intake/'.$id.'/source.pdf',
            'storage_disk' => 'private',
            'storage_path' => 'store/products/orphan/source.pdf',
            'original_name' => 'source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 128,
            'sha256' => hash('sha256', 'orphaned intake provenance'),
            'inspection_json' => json_encode([]),
            'is_primary' => false,
            'expires_at' => now()->addHour(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_11_11_000040_create_store_product_intake_sessions.php');

        try {
            $migration->down();
            $this->fail('A migration rollback must not discard orphaned file provenance.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('product_intake_ingestion_provenance_exists_rollback_refused', $exception->getMessage());
        }

        $this->assertDatabaseHas('store_product_ingestions', ['id' => $id, 'storage_path' => 'store/products/orphan/source.pdf']);
    }


    public function test_intake_confirmation_rejects_an_infected_file_before_managed_storage_adoption(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $sessionId = $this->actingAs($admin)->postJson(route('admin.store.intakes.start'), [
            'product_type' => 'digital_file',
        ])->assertCreated()->json('intake_session_id');

        $this->mock(UploadSecurityService::class, function ($mock) {
            $mock->shouldReceive('inspect')->once()->andReturn([
                'safe' => true,
                'mime' => 'text/plain',
                'size' => 64,
                'checksum' => hash('sha256', 'infected fixture'),
                'scan' => 'farast_static_v1',
                'risk_level' => 'low',
                'detected_type' => 'text',
            ]);
            $mock->shouldReceive('inspect')->once()->andReturn([
                'safe' => false,
                'mime' => 'text/plain',
                'size' => 64,
                'checksum' => hash('sha256', 'infected fixture'),
                'scan' => 'farast_static_v1',
                'risk_level' => 'blocked',
                'findings' => ['antivirus_malware_detected'],
                'antivirus_status' => 'infected',
                'antivirus_engine' => 'clamav',
                'antivirus_scanned_at' => now()->toISOString(),
            ]);
        });

        $preflight = $this->actingAs($admin)->post(
            route('admin.store.intakes.files.preflight', $sessionId),
            ['file' => UploadedFile::fake()->createWithContent('infected.txt', 'infected fixture')],
            ['Accept' => 'application/json']
        )->assertCreated();

        $ingestionId = $preflight->json('ingestion_id');
        $ingestion = StoreProductIngestion::query()->findOrFail($ingestionId);
        $stagingPath = $ingestion->staging_path;

        $this->actingAs($admin)
            ->postJson(route('admin.store.intakes.files.confirm', [$sessionId, $ingestionId]))
            ->assertUnprocessable();

        $ingestion->refresh();
        $this->assertSame('rejected', $ingestion->status);
        $this->assertSame('infected', $ingestion->antivirus_status);
        $this->assertSame('blocked', $ingestion->supervisor_status);
        Storage::disk('private')->assertMissing($stagingPath);
        $this->assertDatabaseCount('storage_managed_files', 0);
    }



    public function test_intake_confirmation_runs_local_clamav_and_persists_clean_status(): void
    {
        Storage::fake('private');
        Queue::fake();
        $admin = $this->admin();
        $binary = tempnam(sys_get_temp_dir(), 'farast-intake-clamav-');
        file_put_contents($binary, "#!/bin/sh\nprintf '%s: OK\\n' \"\$2\"\nexit 0\n");
        chmod($binary, 0700);
        config([
            'farast.security.clamscan_binary' => $binary,
            'farast.security.clamscan_timeout' => 10,
        ]);

        try {
            $sessionId = $this->actingAs($admin)->postJson(route('admin.store.intakes.start'), [
                'product_type' => 'digital_file',
            ])->assertCreated()->json('intake_session_id');

            $preflight = $this->actingAs($admin)->post(
                route('admin.store.intakes.files.preflight', $sessionId),
                ['file' => UploadedFile::fake()->createWithContent('clean-guide.txt', 'ordinary course notes'), 'is_primary' => '1'],
                ['Accept' => 'application/json']
            )->assertCreated();

            $ingestionId = $preflight->json('ingestion_id');
            $this->actingAs($admin)
                ->postJson(route('admin.store.intakes.files.confirm', [$sessionId, $ingestionId]))
                ->assertOk()
                ->assertJsonPath('session.status', 'review_pending');

            $ingestion = StoreProductIngestion::query()->findOrFail($ingestionId);
            $this->assertSame('uploaded', $ingestion->status);
            $this->assertSame('clean', $ingestion->antivirus_status);
            $this->assertSame('clamav', $ingestion->antivirus_engine);
            $this->assertNotNull($ingestion->antivirus_scanned_at);
            $this->assertNotNull($ingestion->managed_file_id);
            Queue::assertPushed(ReviewProductIntakeFile::class);
        } finally {
            @unlink($binary);
        }
    }


    public function test_broker_vision_and_audio_statuses_complete_intake_reviews(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $reviews = [];
        $ingestions = [];

        foreach ([
            [
                'name' => 'vision.png',
                'type' => 'image',
                'provider_status' => ['provider_broker_vision' => 'completed'],
                'inspection' => ['detected_type' => 'image', 'embedded_image_count' => 1, 'extracted_characters' => 0],
            ],
            [
                'name' => 'voice.wav',
                'type' => 'audio',
                'provider_status' => ['provider_broker_transcription' => 'completed'],
                'inspection' => ['detected_type' => 'audio', 'embedded_image_count' => 0, 'extracted_characters' => 0],
            ],
        ] as $case) {
            $session = StoreProductIntakeSession::create([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'user_id' => $admin->id,
                'product_type' => 'digital_file',
                'status' => 'review_pending',
                'expires_at' => now()->addHours(2),
            ]);
            $contents = 'private fixture bytes for '.$case['type'];
            $managed = app(StorageManager::class)->storeUploadedFile(
                UploadedFile::fake()->createWithContent($case['name'], $contents),
                StorageManager::CRITICAL,
                'products'
            );
            $ingestion = StoreProductIngestion::create([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'product_id' => null,
                'intake_session_id' => $session->id,
                'user_id' => $admin->id,
                'status' => 'uploaded',
                'staging_disk' => 'private',
                'staging_path' => 'uploaded:'.$managed['managed_file_id'],
                'storage_disk' => $managed['disk'],
                'storage_path' => $managed['path'],
                'managed_file_id' => $managed['managed_file_id'],
                'original_name' => $case['name'],
                'mime' => $case['type'] === 'image' ? 'image/png' : 'audio/wav',
                'size_bytes' => strlen($contents),
                'sha256' => hash('sha256', $contents),
                'inspection_json' => ['safe' => true, 'detected_type' => $case['type']],
                'is_primary' => true,
                'expires_at' => now()->addMinutes(30),
                'confirmed_at' => now(),
                'supervisor_status' => 'queued',
                'antivirus_status' => 'clean',
            ]);
            $ingestions[] = $ingestion;
            $reviews[] = [
                'review_id' => 'review-'.$case['type'],
                'summary' => 'review complete',
                'findings' => [],
                'warnings' => [],
                'provider_status' => $case['provider_status'],
                'security_gate' => 'structural_checks_passed',
                'inspection' => array_merge($case['inspection'], [
                    'antivirus_status' => 'clean',
                    'upstream_scan_status' => 'structural_checks_passed',
                ]),
            ];
        }

        $supervisor = $this->mock(ProductSupervisorClient::class, function ($mock) use ($reviews) {
            $mock->shouldReceive('configured')->twice()->andReturn(true);
            $mock->shouldReceive('reviewFile')->twice()->andReturn($reviews[0], $reviews[1]);
        });
        $storage = app(StorageManager::class);

        foreach ($ingestions as $ingestion) {
            (new ReviewProductIntakeFile($ingestion->id))->handle($supervisor, $storage);
            $this->assertSame('completed', $ingestion->fresh()->supervisor_status);
        }
    }


}
