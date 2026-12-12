<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Models\StoreProductAudience;
use App\Models\StoreProductFaq;
use App\Services\AuthorizationService;
use App\Models\StoreProductFile;
use App\Models\StoreCourse;
use App\Models\StoreCourseSection;
use App\Models\StoreCourseLesson;
use App\Jobs\ProcessProductDocument;
use App\Jobs\ReviewProductIntakeFile;
use App\Models\StoreProductDocument;
use App\Models\StoreProductIngestion;
use App\Models\StoreProductIntakeSession;
use App\Models\StoreProductDocumentPage;
use App\Models\StoreProductImage;
use App\Models\StoreProductPreview;
use App\Models\StorageManagedFile;
use App\Models\StoreTag;
use App\Models\User;
use App\Services\UploadSecurityService;
use App\Services\ProductKnowledgeService;
use App\Services\ProductSupervisorClient;
use App\Services\ProductContentGenerationService;
use App\Services\Storage\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\DB;
use Mockery;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AdminStoreProductWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Store Admin',
            'mobile' => '09123456789',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);
    }

    private function category(): StoreCategory
    {
        return StoreCategory::create([
            'name' => 'دسته آزمایشی',
            'slug' => 'test-products',
            'is_active' => true,
        ]);
    }

    private function payload(StoreCategory $category, array $overrides = []): array
    {
        return array_merge([
            'category_id' => $category->id,
            'title' => 'محصول آزمایشی',
            'sku' => 'TEST-PRODUCT-001',
            'type' => 'digital_file',
            'price_rials' => 125000,
            'status' => 'draft',
            'short_description' => 'توضیح کوتاه',
        ], $overrides);
    }


    private function readyIntakeSession(User $admin, string $type = 'digital_file'): StoreProductIntakeSession
    {
        Storage::fake('private');
        $session = StoreProductIntakeSession::create([
            'id' => (string) Str::uuid(),
            'user_id' => $admin->id,
            'product_type' => $type,
            'status' => 'review_pending',
            'metadata' => [],
            'expires_at' => now()->addHours(2),
        ]);

        $managed = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('intake.txt', 'content inspected before product details'),
            StorageManager::CRITICAL,
            'products'
        );

        StoreProductIngestion::create([
            'id' => (string) Str::uuid(),
            'product_id' => null,
            'intake_session_id' => $session->id,
            'user_id' => $admin->id,
            'status' => 'uploaded',
            'staging_disk' => 'private',
            'staging_path' => 'uploaded:'.$managed['managed_file_id'],
            'storage_disk' => $managed['disk'],
            'storage_path' => $managed['path'],
            'managed_file_id' => $managed['managed_file_id'],
            'original_name' => 'intake.txt',
            'mime' => 'text/plain',
            'size_bytes' => strlen('content inspected before product details'),
            'sha256' => hash('sha256', 'content inspected before product details'),
            'inspection_json' => ['safe' => true, 'detected_type' => 'text'],
            'is_primary' => $type === 'digital_file',
            'expires_at' => now()->addMinutes(30),
            'confirmed_at' => now(),
            'supervisor_status' => 'completed',
            'supervisor_review_json' => ['status' => 'completed', 'provider_status' => ['groq' => 'completed']],
            'supervisor_reviewed_at' => now(),
            'antivirus_status' => 'not_requested',
        ]);

        $session->update(['status' => 'files_reviewed']);

        return $session->fresh();
    }

    public function test_new_product_entry_is_type_first_and_legacy_direct_creation_remains_compatible(): void
    {
        $admin = $this->admin();
        $category = $this->category();

        $this->actingAs($admin)
            ->get(route('admin.store.create'))
            ->assertOk()
            ->assertSee('data-product-intake', false)
            ->assertSee('product-intake-session.js')
            ->assertSee('نوع محصول را انتخاب کنید')
            ->assertSee('data-intake-folder-picker', false)
            ->assertSee('بازبینی ناظر')
            ->assertDontSee('name="download_policy"', false);

        $this->assertStringNotContainsString('name="related_product_ids[]"', (string) file_get_contents(resource_path('views/admin/store/form.blade.php')));

        $this->actingAs($admin)
            ->post(route('admin.store.store'), [
                'category_id' => $category->id,
                'title' => 'محصول از مسیر سازگار قدیمی',
                'type' => 'digital_file',
                'price_rials' => 100000,
                'status' => 'published',
            ])
            ->assertRedirect(route('admin.store.edit', StoreProduct::query()->where('title', 'محصول از مسیر سازگار قدیمی')->value('id')).'#product-files');

        $legacyCreated = StoreProduct::query()->where('title', 'محصول از مسیر سازگار قدیمی')->firstOrFail();
        $this->assertSame('draft', $legacyCreated->status);
        $this->assertNull($legacyCreated->published_at);
        $this->assertSame(0, $legacyCreated->files()->count());

        $legacyProduct = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول موجود برای ویرایش',
            'slug' => 'existing-product-for-edit',
            'sku' => 'EXISTING-EDIT-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.store.edit', $legacyProduct))
            ->assertOk()
            ->assertSee('data-product-ingestion', false)
            ->assertSee('data-ingestion-input', false)
            ->assertSee('data-ingestion-confirm', false)
            ->assertSee('data-ingestion-folder', false)
            ->assertSee('data-ingestion-selected', false)
            ->assertSee('بررسی امن فایل')
            ->assertSee('بررسی ساختار و امنیت');
    }
    public function test_intake_product_editor_renders_the_six_steps_in_the_requested_order(): void
    {
        $admin = $this->admin();
        $session = $this->readyIntakeSession($admin);

        $this->actingAs($admin)
            ->get(route('admin.store.intakes.details', $session))
            ->assertOk()
            ->assertSee('admin-store-product-wizard.js', false)
            ->assertSee('sequential6', false)
            ->assertSeeInOrder([
                'href="#product-identity"',
                'href="#product-pricing"',
                'href="#product-content"',
                'href="#product-upload-step"',
                'href="#product-discovery"',
                'href="#product-ai-supervisor"',
            ])
            ->assertSee('id="product-upload-step"', false)
            ->assertSee('گام چهارم · فایل اصلی')
            ->assertSee('گام پنجم')
            ->assertSee('گام ششم · کنترل کیفیت هوشمند');
    }

    public function test_product_index_filters_by_category_and_supports_whitelisted_sorting(): void
    {
        $admin = $this->admin();
        $firstCategory = $this->category();
        $secondCategory = StoreCategory::create([
            'name' => 'دسته دوم',
            'slug' => 'second-test-category',
            'is_active' => false,
        ]);
        StoreProduct::create([
            'category_id' => $firstCategory->id,
            'title' => 'محصول الف',
            'slug' => 'product-alpha',
            'sku' => 'PRODUCT-ALPHA-001',
            'type' => 'digital_file',
            'price_rials' => 200000,
            'status' => 'draft',
        ]);
        StoreProduct::create([
            'category_id' => $firstCategory->id,
            'title' => 'محصول ارزان',
            'slug' => 'product-cheap',
            'sku' => 'PRODUCT-CHEAP-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        StoreProduct::create([
            'category_id' => $secondCategory->id,
            'title' => 'محصول ب',
            'slug' => 'product-beta',
            'sku' => 'PRODUCT-BETA-001',
            'type' => 'digital_file',
            'price_rials' => 150000,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.store.index', ['category_id' => $firstCategory->id, 'sort' => 'price_asc']))
            ->assertOk()
            ->assertSeeInOrder(['محصول ارزان', 'محصول الف'])
            ->assertDontSee('محصول ب')
            ->assertSee('name="category_id"', false)
            ->assertSee('name="sort"', false);

        $this->actingAs($admin)
            ->get(route('admin.store.index', ['category_id' => $secondCategory->id]))
            ->assertOk()
            ->assertSee('محصول ب')
            ->assertSee('دسته دوم (غیرفعال)');
    }

    public function test_bulk_archive_unpublishes_products_without_deleting_the_product_records(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $published = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول منتشرشده برای بایگانی گروهی',
            'slug' => 'bulk-archive-published',
            'sku' => 'BULK-ARCHIVE-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'published',
            'published_at' => now(),
        ]);
        $draft = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'پیش‌نویس برای بایگانی گروهی',
            'slug' => 'bulk-archive-draft',
            'sku' => 'BULK-ARCHIVE-002',
            'type' => 'digital_file',
            'price_rials' => 50000,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.store.bulk-archive'), [
                'product_ids' => [$published->id, $draft->id],
            ])
            ->assertRedirect(route('admin.store.index'))
            ->assertSessionHas('status');

        $this->assertSame('archived', $published->fresh()->status);
        $this->assertNull($published->fresh()->published_at);
        $this->assertSame('archived', $draft->fresh()->status);
        $this->assertDatabaseHas('store_products', ['id' => $published->id]);
        $this->assertDatabaseHas('store_products', ['id' => $draft->id]);
    }

    public function test_product_with_storage_assets_is_archived_instead_of_hard_deleted(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'پیش‌نویس دارای فایل',
            'slug' => 'draft-with-stored-file',
            'sku' => 'DRAFT-STORED-FILE-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $path = 'store/products/'.$product->id.'/preserved-source.pdf';
        Storage::disk('private')->put($path, 'preserved-product-bytes');
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => $path,
            'original_name' => 'preserved-source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => strlen('preserved-product-bytes'),
            'sha256' => hash('sha256', 'preserved-product-bytes'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test',
            'scanned_at' => now(),
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.store.destroy', $product))
            ->assertRedirect(route('admin.store.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('store_products', [
            'id' => $product->id,
            'status' => 'archived',
            'published_at' => null,
        ]);
        $this->assertDatabaseHas('store_product_files', [
            'id' => $file->id,
            'product_id' => $product->id,
        ]);
        Storage::disk('private')->assertExists($path);
    }

    public function test_product_with_marketing_details_is_archived_instead_of_violating_restrictive_foreign_keys(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'پیش‌نویس دارای مشخصات بازاریابی',
            'slug' => 'draft-with-marketing-details',
            'sku' => 'DRAFT-MARKETING-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $faq = StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'پرسش حفظ‌شده چیست؟',
            'answer' => 'این داده باید باقی بماند.',
        ]);
        $audience = StoreProductAudience::create([
            'product_id' => $product->id,
            'name' => 'مخاطب حفظ‌شده',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.store.destroy', $product))
            ->assertRedirect(route('admin.store.index'));

        $this->assertDatabaseHas('store_products', [
            'id' => $product->id,
            'status' => 'archived',
            'published_at' => null,
        ]);
        $this->assertDatabaseHas('store_product_faqs', ['id' => $faq->id, 'product_id' => $product->id]);
        $this->assertDatabaseHas('store_product_audiences', ['id' => $audience->id, 'product_id' => $product->id]);
    }

    public function test_bulk_archive_requires_a_bounded_non_empty_selection(): void
    {
        $this->actingAs($this->admin())
            ->from(route('admin.store.index'))
            ->post(route('admin.store.bulk-archive'), ['product_ids' => []])
            ->assertRedirect(route('admin.store.index'))
            ->assertSessionHasErrors('product_ids');
    }

    public function test_product_catalog_exposes_document_pipeline_and_queue_health_without_source_content(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول دارای سند ناموفق',
            'slug' => 'product-with-failed-document',
            'sku' => 'PRODUCT-FAILED-DOC-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => 1,
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/source.pdf',
            'original_name' => 'private-customer-file.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'sha256' => str_repeat('a', 64),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'farast_static_v1',
            'scanned_at' => now(),
        ]);
        StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $file->id,
            'source_sha256' => $file->sha256,
            'processing_status' => 'failed',
            'failure_code' => 'document_processing_failed',
        ]);
        $extractedFile = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => 2,
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/source-v2.pdf',
            'original_name' => 'private-customer-file-v2.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 2048,
            'sha256' => str_repeat('b', 64),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'farast_static_v1',
            'scanned_at' => now(),
        ]);
        StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $extractedFile->id,
            'source_sha256' => $extractedFile->sha256,
            'processing_status' => 'extracted',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.store.index'))
            ->assertOk()
            ->assertSee('وضعیت زیرساخت پردازش محصولات')
            ->assertSee('نیازمند بررسی')
            ->assertSee('محصول دارای سند ناموفق')
            ->assertSee('استخراج‌شده')
            ->assertDontSee('private-customer-file.pdf')
            ->assertDontSee('private-customer-file-v2.pdf');
    }

    public function test_legacy_direct_creation_stays_draft_and_ignores_forged_cover_path(): void
    {
        $admin = $this->admin();
        $category = $this->category();

        $this->actingAs($admin)->post(
            route('admin.store.store'),
            $this->payload($category, [
                'status' => 'published',
                'cover_path' => 'https://attacker.invalid/fake-cover.jpg',
            ])
        )->assertRedirect(route('admin.store.edit', StoreProduct::query()->where('sku', 'TEST-PRODUCT-001')->value('id')).'#product-files');

        $product = StoreProduct::query()->where('sku', 'TEST-PRODUCT-001')->firstOrFail();
        $this->assertSame('draft', $product->status);
        $this->assertNull($product->published_at);
        $this->assertNull($product->cover_path);
        $this->assertSame(0, $product->files()->count());
    }
    public function test_sample_preview_is_reviewed_and_saved_under_its_own_asset_key(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول دارای نمونه',
            'slug' => 'product-with-sample-preview',
            'sku' => 'SAMPLE-REVIEW-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
            'metadata' => ['ai_supervisor' => ['enabled' => true]],
        ]);
        $path = 'store/previews/'.$product->id.'/sample.pdf';
        Storage::disk('private')->put($path, "%PDF-1.4\nreviewable sample content");
        $preview = StoreProductPreview::create([
            'product_id' => $product->id,
            'disk' => 'private',
            'path' => $path,
            'mime' => 'application/pdf',
            'kind' => 'pdf',
            'access_level' => 'sample',
            'is_active' => true,
            'watermarked' => true,
            'sort_order' => 1,
        ]);

        $supervisor = Mockery::mock(ProductSupervisorClient::class);
        $supervisor->shouldReceive('configured')->once()->andReturn(true);
        $supervisor->shouldReceive('reviewFile')
            ->once()
            ->withArgs(fn ($stream, $filename, $context) => is_resource($stream)
                && $filename === 'sample.pdf'
                && ($context['product_id'] ?? null) === (string) $product->id)
            ->andReturn([
                'review_id' => 'sample-review-'.$preview->id,
                'summary' => 'نمونه بررسی شد.',
                'findings' => [],
                'warnings' => [],
                'provider_status' => ['groq' => 'completed'],
                'inspection' => [
                    'detected_type' => 'pdf',
                    'extracted_characters' => 28,
                    'antivirus_status' => 'not_configured',
                    'upstream_scan_status' => 'not_provided',
                    'archive_entries' => [],
                ],
                'security_gate' => 'manual_scan_required',
                'redacted_sensitive_items' => 0,
            ]);
        $this->app->instance(ProductSupervisorClient::class, $supervisor);

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->post(route('admin.store.ai-supervisor.previews.review', [$product, $preview]))
            ->assertRedirect(route('admin.store.edit', $product));

        $review = data_get($product->fresh()->metadata, 'ai_supervisor.asset_reviews.preview:'.$preview->id);
        $this->assertSame('sample-review-'.$preview->id, $review['review_id']);
        $this->assertSame(hash('sha256', "%PDF-1.4\nreviewable sample content"), $review['sha256']);
    }

    public function test_course_intake_starts_without_creating_a_product_or_course_shell(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->postJson(route('admin.store.intakes.start'), [
            'product_type' => 'course',
        ])->assertCreated();

        $sessionId = $response->json('intake_session_id');
        $this->assertDatabaseHas('store_product_intake_sessions', [
            'id' => $sessionId,
            'user_id' => $admin->id,
            'product_type' => 'course',
            'status' => 'selecting_files',
            'product_id' => null,
        ]);
        $this->assertDatabaseCount('store_products', 0);
        $this->assertDatabaseCount('store_courses', 0);
    }
    public function test_course_intake_does_not_persist_digital_product_faqs_or_audiences(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $category = $this->category();
        $session = $this->readyIntakeSession($admin, 'course');

        $this->actingAs($admin)->post(
            route('admin.store.intakes.submit', $session),
            $this->payload($category, [
                'title' => 'دوره بدون اطلاعات بازاریابی فایل‌محور',
                'type' => 'course',
                'sku' => 'COURSE-NO-MARKETING-001',
                'faqs' => [
                    ['question' => 'این پرسش نباید ذخیره شود؟', 'answer' => 'برای محصول دوره در این بخش ثبت نمی‌شود.'],
                ],
                'audiences' => [
                    ['name' => 'مخاطب آزمایشی', 'description' => 'این مخاطب برای دوره نباید در جدول فایل‌محور ثبت شود.'],
                ],
            ])
        )->assertRedirect(route('admin.store.course.edit', StoreProduct::query()->where('sku', 'COURSE-NO-MARKETING-001')->value('id')));

        $product = StoreProduct::query()->where('sku', 'COURSE-NO-MARKETING-001')->firstOrFail();
        $this->assertSame('course', $product->type);
        $this->assertSame(0, $product->faqs()->count());
        $this->assertSame(0, $product->audiences()->count());

        $this->actingAs($admin)
            ->get(route('admin.store.edit', $product))
            ->assertOk()
            ->assertDontSee('class="store-panel product-marketing-details"', false);
    }

    public function test_course_with_structural_only_published_lesson_resource_requires_manual_reason(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create($this->payload($category, [
            'title' => 'دوره با منبع ساختاری',
            'slug' => 'course-structural-resource',
            'sku' => 'COURSE-STRUCTURAL-RESOURCE-001',
            'type' => 'course',
        ]));
        $course = StoreCourse::create(['product_id' => $product->id]);
        $section = StoreCourseSection::create([
            'course_id' => $course->id,
            'title' => 'بخش اول',
            'sort_order' => 0,
        ]);
        $lesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'جلسه اول',
            'slug' => 'lesson-one',
            'lesson_type' => 'text',
            'content' => 'محتوای قابل انتشار',
            'is_published' => true,
            'sort_order' => 0,
        ]);
        StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'version' => $product->version,
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/lessons/resource.pdf',
            'original_name' => 'resource.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'sha256' => hash('sha256', 'course structural resource'),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'structural',
            'scan_engine' => 'internal-structural',
            'scanned_at' => now(),
        ]);

        $publishPayload = $this->payload($category, [
            'title' => 'دوره با منبع ساختاری',
            'sku' => 'COURSE-STRUCTURAL-RESOURCE-001',
            'type' => 'course',
            'status' => 'published',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.store.update', $product), $publishPayload)
            ->assertSessionHasErrors('manual_publication_reason');

        $this->assertSame('draft', $product->fresh()->status);

        $this->actingAs($admin)
            ->put(route('admin.store.update', $product), array_merge($publishPayload, [
                'manual_publication_reason' => 'منبع جلسه بررسی ساختاری شده و انتشار با مسئولیت مدیر تأیید شد.',
            ]))
            ->assertRedirect();

        $published = $product->fresh();
        $this->assertSame('published', $published->status);
        $this->assertTrue(data_get($published->metadata, 'publication_workflow.manual_structural_scan_override'));
        $this->assertSame(
            'منبع جلسه بررسی ساختاری شده و انتشار با مسئولیت مدیر تأیید شد.',
            data_get($published->metadata, 'publication_workflow.manual_structural_scan_override_reason')
        );
    }

    public function test_course_intake_json_response_returns_the_same_workspace_course_url(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $category = $this->category();
        $session = $this->readyIntakeSession($admin, 'course');

        $response = $this->actingAs($admin)->postJson(
            route('admin.store.intakes.submit', $session),
            $this->payload($category, [
                'title' => 'دوره در فضای کاری یکپارچه',
                'type' => 'course',
                'sku' => 'COURSE-WORKSPACE-JSON-001',
            ])
        )->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('product_type', 'course');

        $product = StoreProduct::query()->where('sku', 'COURSE-WORKSPACE-JSON-001')->firstOrFail();
        $this->assertSame(route('admin.store.edit', $product), $response->json('edit_url'));
        $this->assertSame(route('admin.store.course.edit', $product), $response->json('course_url'));

        $this->actingAs($admin)
            ->get(route('admin.store.edit', $product))
            ->assertOk()
            ->assertSee('data-course-workspace-url', false)
            ->assertDontSee('class="store-panel product-marketing-details"', false);

        $this->get(route('admin.store.course.edit', $product))
            ->assertOk()
            ->assertSee('course-admin', false)
            ->assertSee('data-product-workspace-url', false)
            ->assertSee('data-product-editor-script', false);
    }

    public function test_product_submission_after_file_review_synchronizes_tags_and_keeps_product_private(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $category = $this->category();
        $tag = StoreTag::create(['name' => 'طراحی', 'slug' => 'design']);
        $session = $this->readyIntakeSession($admin);

        $response = $this->actingAs($admin)->post(
            route('admin.store.intakes.submit', $session),
            $this->payload($category, [
                'title' => 'محصول ثبت‌شده پس از بررسی',
                'sku' => 'TEST-PRODUCT-001',
                'tag_ids' => [$tag->id],
                'faqs' => [
                    ['question' => 'محتوای این محصول چیست؟', 'answer' => 'فایل اصلی بررسی‌شده به همراه توضیحات محصول.'],
                ],
                'audiences' => [
                    ['name' => 'دانشجویان', 'description' => 'برای یادگیری و تمرین.'],
                ],
            ])
        );

        $product = StoreProduct::query()->where('sku', 'TEST-PRODUCT-001')->firstOrFail();
        $response->assertRedirect(route('admin.store.edit', $product).'#product-files');
        $this->assertSame('draft', $product->status);
        $this->assertNull($product->published_at);
        $this->assertDatabaseHas('store_product_tag', [
            'product_id' => $product->id,
            'tag_id' => $tag->id,
        ]);
        $this->assertDatabaseHas('store_product_faqs', [
            'product_id' => $product->id,
            'question' => 'محتوای این محصول چیست؟',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('store_product_audiences', [
            'product_id' => $product->id,
            'name' => 'دانشجویان',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('store_product_files', [
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'scan_status' => 'structural',
            'is_primary' => true,
        ]);
        $this->assertDatabaseHas('store_product_ingestions', [
            'intake_session_id' => $session->id,
            'product_id' => $product->id,
            'status' => 'attached',
        ]);
        $this->assertDatabaseHas('store_product_intake_sessions', [
            'id' => $session->id,
            'product_id' => $product->id,
            'status' => 'submitted',
        ]);
        $this->assertDatabaseHas('store_product_documents', [
            'product_id' => $product->id,
            'processing_status' => 'awaiting_security_scan',
            'failure_code' => 'antivirus_scan_required',
        ]);
    }
    public function test_product_update_saves_faqs_and_audiences_and_deactivates_omitted_rows(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول با جزئیات بازاریابی',
            'slug' => 'product-marketing-update',
            'sku' => 'MARKETING-UPDATE-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $oldFaq = StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'پرسش قدیمی چیست؟',
            'answer' => 'پاسخ قدیمی.',
            'is_active' => true,
        ]);
        $oldAudience = StoreProductAudience::create([
            'product_id' => $product->id,
            'name' => 'مخاطب قدیمی',
            'description' => 'توضیح قدیمی.',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->putJson(route('admin.store.update', $product), $this->payload($category, [
                'title' => $product->title,
                'sku' => $product->sku,
                'faqs_present' => '1',
                'audiences_present' => '1',
                'faqs' => [
                    ['id' => $oldFaq->id, 'question' => 'پرسش به‌روز چیست؟', 'answer' => 'پاسخ به‌روز و کامل.'],
                ],
                'audiences' => [],
            ]))
            ->assertOk()
            ->assertJsonPath('edit_url', route('admin.store.edit', $product));

        $this->assertDatabaseHas('store_product_faqs', [
            'id' => $oldFaq->id,
            'question' => 'پرسش به‌روز چیست؟',
            'answer' => 'پاسخ به‌روز و کامل.',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('store_product_audiences', [
            'id' => $oldAudience->id,
            'is_active' => false,
        ]);
        $this->assertDatabaseHas('store_product_faqs', [
            'product_id' => $product->id,
            'question' => 'پرسش به‌روز چیست؟',
            'is_active' => true,
        ]);
        $this->assertSame(1, $product->fresh()->faqs()->count());
        $this->assertSame(0, $product->fresh()->audiences()->count());
    }

    public function test_admin_can_create_a_tag_from_the_product_editor(): void
    {
        $this->actingAs($this->admin())
            ->from(route('admin.store.create'))
            ->post(route('admin.store.tags.store'), [
                'name' => 'بازاریابی',
                'slug' => 'marketing',
            ])
            ->assertRedirect(route('admin.store.create'));

        $this->assertDatabaseHas('store_tags', [
            'name' => 'بازاریابی',
            'slug' => 'marketing',
        ]);
    }

    public function test_product_gallery_upload_is_scanned_and_saved_to_public_storage(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول گالری',
            'slug' => 'gallery-product',
            'sku' => 'GALLERY-PRODUCT-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);

        $this->mock(UploadSecurityService::class, function ($mock) {
            $mock->shouldReceive('inspect')->once()->andReturnUsing(function ($path) {
                $checksum = hash_file('sha256', Storage::disk('private')->path($path));

                return [
                    'safe' => true,
                    'mime' => 'image/jpeg',
                    'size' => Storage::disk('private')->size($path),
                    'checksum' => $checksum,
                    'scan' => 'test-clean',
                ];
            });
        });

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->post(route('admin.store.images.upload', $product), [
                'image' => UploadedFile::fake()->image('gallery.jpg', 800, 600),
                'alt' => 'نمای محصول',
            ])
            ->assertRedirect(route('admin.store.edit', $product));

        $image = StoreProductImage::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame('نمای محصول', $image->alt);
        $this->assertTrue($image->is_active);
        $this->assertStringStartsWith('storage/managed/', $image->path);
        $managed = StorageManagedFile::query()
            ->where('source_type', StoreProductImage::class)
            ->where('source_id', $image->id)
            ->firstOrFail();
        $disk = (string) data_get($managed->metadata, 'disk', 'private');
        $this->assertTrue(app(\App\Services\Storage\StorageManager::class)->exists($disk, $managed->file_key));
    }

    public function test_gallery_image_deletion_removes_only_the_owned_public_asset(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول گالری',
            'slug' => 'gallery-delete-product',
            'sku' => 'GALLERY-DELETE-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $relativePath = 'store/product-images/'.$product->id.'/gallery.jpg';
        Storage::disk('public')->put($relativePath, 'image-data');
        $image = StoreProductImage::create([
            'product_id' => $product->id,
            'path' => 'storage/'.$relativePath,
            'alt' => 'نمای محصول',
            'kind' => 'image',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->delete(route('admin.store.images.delete', [$product, $image]))
            ->assertRedirect(route('admin.store.edit', $product));

        $this->assertDatabaseMissing('store_product_images', ['id' => $image->id]);
        Storage::disk('public')->assertMissing($relativePath);
    }

    public function test_compare_at_price_must_be_greater_than_the_sale_price(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $session = StoreProductIntakeSession::create([
            'id' => (string) Str::uuid(),
            'user_id' => $admin->id,
            'product_type' => 'digital_file',
            'status' => 'files_reviewed',
            'expires_at' => now()->addHours(2),
        ]);

        $this->actingAs($admin)
            ->from(route('admin.store.intakes.details', $session))
            ->post(route('admin.store.intakes.submit', $session), $this->payload($category, [
                'compare_at_price_rials' => 125000,
            ]))
            ->assertRedirect(route('admin.store.intakes.details', $session))
            ->assertSessionHasErrors('compare_at_price_rials');

        $this->assertDatabaseMissing('store_products', ['sku' => 'TEST-PRODUCT-001']);
    }
    public function test_admin_publication_is_audited_and_requires_a_clean_primary_file(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول آماده تأیید',
            'slug' => 'product-ready-for-approval',
            'sku' => 'PRODUCT-APPROVAL-001',
            'type' => 'digital_file',
            'price_rials' => 125000,
            'short_description' => 'شرح محصول',
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $this->payload($category, [
                'title' => $product->title,
                'sku' => $product->sku,
                'status' => 'published',
            ]))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $product->fresh()->status);
        $this->assertDatabaseMissing('farast_audit_events', [
            'event_type' => 'store.product.published',
            'aggregate_type' => 'store_product',
            'aggregate_id' => $product->id,
        ]);

        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/approval-primary.pdf',
            'original_name' => 'approval-primary.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 17,
            'sha256' => hash('sha256', 'safe-test-content'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test',
            'scanned_at' => now(),
        ]);

        $this->actingAs($admin)
            ->put(route('admin.store.update', $product), $this->payload($category, [
                'title' => $product->title,
                'sku' => $product->sku,
                'status' => 'published',
            ]))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasNoErrors();

        $published = $product->fresh();
        $this->assertSame('published', $published->status);
        $this->assertNotNull($published->published_at);
        $this->assertDatabaseHas('farast_audit_events', [
            'event_type' => 'store.product.published',
            'user_id' => $admin->id,
            'aggregate_type' => 'store_product',
            'aggregate_id' => $product->id,
        ]);
    }

    public function test_publication_requires_the_separate_store_products_publish_permission(): void
    {
        $admin = $this->admin();
        app(AuthorizationService::class)->syncDefaults();
        $this->assertDatabaseHas('permissions', [
            'key' => 'store.products.publish',
            'label' => 'تأیید و انتشار محصول',
        ]);
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول نیازمند مجوز انتشار',
            'slug' => 'product-publish-permission',
            'sku' => 'PRODUCT-PUBLISH-PERMISSION-001',
            'type' => 'digital_file',
            'price_rials' => 125000,
            'short_description' => 'شرح محصول',
            'status' => 'draft',
        ]);

        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/permission-primary.pdf',
            'original_name' => 'permission-primary.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 17,
            'sha256' => hash('sha256', 'safe-test-content'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test',
            'scanned_at' => now(),
        ]);

        $authorization = Mockery::mock(AuthorizationService::class)->makePartial();
        $authorization->shouldReceive('allows')
            ->andReturnUsing(fn ($user, string $permission): bool => $permission === 'store.manage');
        $this->app->instance(AuthorizationService::class, $authorization);

        $this->actingAs($admin)
            ->put(route('admin.store.update', $product), $this->payload($category, [
                'title' => $product->title,
                'sku' => $product->sku,
                'status' => 'published',
            ]))
            ->assertForbidden();

        $this->assertSame('draft', $product->fresh()->status);
        $this->assertDatabaseMissing('farast_audit_events', [
            'event_type' => 'store.product.published',
            'aggregate_type' => 'store_product',
            'aggregate_id' => $product->id,
        ]);
    }


    public function test_manual_publication_uses_the_canonical_store_products_publish_permission(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول برای آزمون مجوز تأیید دستی',
            'slug' => 'manual-approval-permission-check',
            'sku' => 'MANUAL-APPROVAL-PERMISSION-001',
            'type' => 'digital_file',
            'price_rials' => 125000,
            'status' => 'draft',
        ]);

        $authorization = Mockery::mock(AuthorizationService::class)->makePartial();
        $authorization->shouldReceive('allows')
            ->andReturnUsing(fn ($user, string $permission): bool => $permission === 'store.manage');
        $this->app->instance(AuthorizationService::class, $authorization);

        $this->actingAs($admin)
            ->post(route('admin.store.publication.manual-approve', $product), [])
            ->assertForbidden();

        $this->assertSame('draft', $product->fresh()->status);
    }

    public function test_manual_publication_rejects_a_stale_supervisor_snapshot_and_marks_workflow_stale(): void
    {
        $admin = $this->admin();
        app(AuthorizationService::class)->syncDefaults();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول با گزارش ناظر',
            'slug' => 'manual-approval-stale-review',
            'sku' => 'MANUAL-APPROVAL-STALE-001',
            'type' => 'digital_file',
            'price_rials' => 125000,
            'short_description' => 'شرح اولیه محصول',
            'status' => 'draft',
            'metadata' => [
                'ai_supervisor' => [
                    'enabled' => true,
                    'mode' => 'review_gate',
                    'checks' => ['content' => true, 'pricing' => true, 'seo' => true, 'media' => true, 'policy' => true, 'course' => true],
                ],
                'publication_workflow' => ['status' => 'awaiting_admin_approval'],
            ],
        ]);
        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/manual-approval-stale.pdf',
            'original_name' => 'manual-approval-stale.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 17,
            'sha256' => hash('sha256', 'safe-test-content'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test',
            'scanned_at' => now(),
        ]);

        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $snapshotBuilder = app(\App\Services\ProductSupervisorSnapshotBuilder::class);
        $snapshotHash = $snapshotBuilder->fingerprint($snapshotBuilder->buildReviewSnapshot($product, $settings));
        $metadata = (array) $product->metadata;
        $metadata['ai_supervisor']['last_review'] = [
            'review_id' => 'review-stale-001',
            'snapshot_hash' => $snapshotHash,
            'verdict' => 'approved',
        ];
        $product->update(['metadata' => $metadata]);

        // Any reviewed input change after the report makes the old approval stale.
        $product->update(['title' => 'عنوان تغییرکرده پس از بازبینی']);

        $this->actingAs($admin)
            ->post(route('admin.store.publication.manual-approve', $product), [
                'reason' => 'بازبینی دستی پس از تغییر محتوا',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $product->fresh()->status);
        $this->assertSame('stale', data_get($product->fresh()->metadata, 'publication_workflow.status'));
        $this->assertSame(
            'manual_approval_rejected_stale_supervisor_snapshot',
            data_get($product->fresh()->metadata, 'publication_workflow.last_error_code')
        );
        $this->assertFalse((bool) data_get($product->fresh()->metadata, 'publication_workflow.publication_authorized', false));
        $this->assertFalse((bool) data_get($product->fresh()->metadata, 'publication_workflow.automated_publication', false));
    }

    public function test_manual_publication_accepts_a_fresh_supervisor_snapshot(): void
    {
        $admin = $this->admin();
        app(AuthorizationService::class)->syncDefaults();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول آماده انتشار با گزارش تازه',
            'slug' => 'manual-approval-fresh-review',
            'sku' => 'MANUAL-APPROVAL-FRESH-001',
            'type' => 'digital_file',
            'price_rials' => 125000,
            'short_description' => 'شرح محصول',
            'status' => 'draft',
            'metadata' => [
                'ai_supervisor' => [
                    'enabled' => true,
                    'mode' => 'review_gate',
                    'checks' => ['content' => true, 'pricing' => true, 'seo' => true, 'media' => true, 'policy' => true, 'course' => true],
                ],
                'publication_workflow' => ['status' => 'awaiting_admin_approval', 'ai_verdict' => 'approved'],
            ],
        ]);
        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/manual-approval-fresh.pdf',
            'original_name' => 'manual-approval-fresh.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 17,
            'sha256' => hash('sha256', 'safe-test-content'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test',
            'scanned_at' => now(),
        ]);

        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $snapshotBuilder = app(\App\Services\ProductSupervisorSnapshotBuilder::class);
        $snapshotHash = $snapshotBuilder->fingerprint($snapshotBuilder->buildReviewSnapshot($product, $settings));
        $metadata = (array) $product->metadata;
        $metadata['ai_supervisor']['last_review'] = [
            'review_id' => 'review-fresh-001',
            'snapshot_hash' => $snapshotHash,
            'verdict' => 'approved',
        ];
        $product->update(['metadata' => $metadata]);

        $this->actingAs($admin)
            ->post(route('admin.store.publication.manual-approve', $product), [
                'reason' => 'تأیید نهایی پس از بررسی کامل',
            ])
            ->assertRedirect(route('admin.store.edit', $product));

        $this->assertSame('published', $product->fresh()->status);
        $this->assertSame('published_by_manager', data_get($product->fresh()->metadata, 'publication_workflow.status'));
    }

    public function test_last_primary_file_cannot_be_deleted_while_product_is_published(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول منتشرشده',
            'slug' => 'published-product',
            'sku' => 'PUBLISHED-PRODUCT-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'published',
            'published_at' => now(),
        ]);
        $path = 'store/products/'.$product->id.'/primary.pdf';
        Storage::disk('private')->put($path, 'safe-test-content');
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => $path,
            'original_name' => 'primary.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 17,
            'sha256' => hash('sha256', 'safe-test-content'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test',
            'scanned_at' => now(),
        ]);

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->delete(route('admin.store.files.delete', [$product, $file]))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasErrors('file');

        $this->assertDatabaseHas('store_product_files', ['id' => $file->id]);
        Storage::disk('private')->assertExists($path);
    }

    public function test_admin_can_poll_document_study_sample_and_audio_status_without_receiving_source_content(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'سند وضعیت پردازش',
            'slug' => 'document-processing-status',
            'sku' => 'DOCUMENT-STATUS-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/status.pdf',
            'original_name' => 'status.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'sha256' => str_repeat('a', 64),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'farast_static_v1',
            'scanned_at' => now(),
        ]);
        StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $file->id,
            'source_sha256' => str_repeat('a', 64),
            'processing_status' => 'completed',
            'detected_type' => 'pdf',
            'page_count' => 12,
            'word_count' => 2400,
            'character_count' => 15000,
            'structure_json' => [
                'completeness' => [
                    'extraction_complete' => true,
                    'analysis_batches_complete' => true,
                    'analysis_batch_count' => 1,
                    'successful_analysis_batches' => 1,
                ],
                'sample' => ['generated_once' => true, 'selected_pages' => [2, 5, 9]],
                'audio' => ['status' => 'completed', 'duration_ms' => 240000, 'segment_count' => 18],
            ],
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.store.files.processing', [$product, $file]))
            ->assertOk()
            ->assertJsonPath('processing_status', 'completed')
            ->assertJsonPath('page_count', 12)
            ->assertJsonPath('sample_status', 'completed')
            ->assertJsonPath('sample_pages', [2, 5, 9])
            ->assertJsonPath('audio_status', 'completed')
            ->assertJsonPath('audio_duration_ms', 240000)
            ->assertJsonMissingPath('content_chunks')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_product_knowledge_uses_only_hash_matched_evidence_backed_facts_and_respects_sample_pages(): void
    {
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'کتاب دانش‌محور',
            'slug' => 'knowledge-book',
            'sku' => 'KNOWLEDGE-BOOK-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $hash = str_repeat('b', 64);
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/knowledge.pdf',
            'original_name' => 'knowledge.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 2048,
            'sha256' => $hash,
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'farast_static_v1',
            'scanned_at' => now(),
        ]);
        $document = StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $file->id,
            'source_sha256' => $hash,
            'processing_status' => 'completed',
            'detected_type' => 'pdf',
            'page_count' => 10,
            'structure_json' => [
                'sample' => ['selected_pages' => [2]],
                'inspection' => [
                    'detected_type' => 'pdf',
                    'extracted_characters' => 15000,
                    'extraction_truncated' => false,
                    'transcription_truncated' => false,
                    'embedded_image_count' => 0,
                    'visual_inventory_complete' => true,
                    'visual_review_truncated' => false,
                ],
                'completeness' => [
                    'extraction_complete' => true,
                    'analysis_batches_complete' => true,
                    'analysis_batch_count' => 1,
                    'successful_analysis_batches' => 1,
                ],
                'ai_review' => ['provider_status' => ['groq_text' => 'completed']],
            ],
        ]);
        $document->facts()->createMany([
            [
                'source_sha256' => $hash,
                'fact_type' => 'quantity',
                'fact_key' => 'تعداد فصل‌ها',
                'fact_value' => '۸ فصل',
                'evidence_text' => 'این کتاب شامل ۸ فصل است.',
                'locator_json' => ['page' => 2],
                'verification_status' => 'evidence_backed',
            ],
            [
                'source_sha256' => $hash,
                'fact_type' => 'date',
                'fact_key' => 'تاریخ انتشار',
                'fact_value' => '۱۴۰۴',
                'evidence_text' => 'تاریخ انتشار: ۱۴۰۴',
                'locator_json' => ['page' => 3],
                'verification_status' => 'evidence_backed',
            ],
            [
                'source_sha256' => str_repeat('c', 64),
                'fact_type' => 'quantity',
                'fact_key' => 'اطلاعات قدیمی',
                'fact_value' => '۱۰۰',
                'evidence_text' => 'این مقدار از نسخه قبلی است.',
                'locator_json' => ['page' => 2],
                'verification_status' => 'evidence_backed',
            ],
        ]);

        $service = app(ProductKnowledgeService::class);
        $full = $service->contextForProduct($product);
        $sample = $service->contextForProduct($product, 12000, true);

        $this->assertCount(2, $full['sources'][0]['facts']);
        $this->assertSame('available', $full['knowledge_status']);
        $this->assertTrue($full['sources'][0]['semantic_review_complete']);
        $this->assertCount(1, $sample['sources'][0]['facts']);
        $this->assertSame('تعداد فصل‌ها', $sample['sources'][0]['facts'][0]['key']);
        $this->assertSame('public_sample_only', $sample['access_scope']);
    }

    public function test_published_file_product_requires_an_active_clean_primary_file_on_every_update(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول پیش‌نویس',
            'slug' => 'draft-product',
            'sku' => 'DRAFT-PRODUCT-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $this->payload($category, [
                'title' => $product->title,
                'sku' => $product->sku,
                'status' => 'published',
            ]))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $product->fresh()->status);
        $this->assertNull($product->fresh()->published_at);
    }

    public function test_pdf_sample_upload_stores_only_the_configured_pages(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول نمونه PDF',
            'slug' => 'pdf-sample-product',
            'sku' => 'PDF-SAMPLE-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
            'preview_pages' => 2,
        ]);

        $source = new \FPDF();
        $source->SetFont('Arial', '', 14);
        for ($page = 1; $page <= 4; $page++) {
            $source->AddPage();
            $source->Cell(0, 12, 'Private page '.$page);
        }
        $pdfBytes = $source->Output('S');

        $this->mock(UploadSecurityService::class, function ($mock) {
            $mock->shouldReceive('inspect')->once()->andReturnUsing(function ($path) {
                $disk = Storage::disk('private');

                return [
                    'safe' => true,
                    'mime' => 'application/pdf',
                    'size' => $disk->size($path),
                    'checksum' => hash_file('sha256', $disk->path($path)),
                    'scan' => 'test-clean',
                ];
            });
        });

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->post(route('admin.store.previews.upload', $product), [
                'preview' => UploadedFile::fake()->createWithContent('private-document.pdf', $pdfBytes),
                'access_level' => 'sample',
            ])
            ->assertRedirect(route('admin.store.edit', $product));

        $preview = \App\Models\StoreProductPreview::query()->where('product_id', $product->id)->firstOrFail();
        $this->assertSame(4, $preview->source_page_count);
        $this->assertSame(2, $preview->included_page_count);
        Storage::disk('private')->assertExists($preview->path);
        $this->assertSame(2, (new \setasign\Fpdi\Fpdi())->setSourceFile(Storage::disk('private')->path($preview->path)));
    }


    public function test_product_supervisor_snapshot_includes_the_delivery_policy(): void
    {
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول فقط‌خواندنی',
            'slug' => 'snapshot-reader-only',
            'sku' => 'SNAPSHOT-READER-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'download_policy' => 'reader_only',
            'status' => 'draft',
        ]);

        $snapshot = app(\App\Services\ProductSupervisorSnapshotBuilder::class)->build($product, []);

        $this->assertSame('reader_only', $snapshot['download_policy']);
    }

    public function test_course_submission_creates_course_shell_and_attaches_reviewed_intake_resources(): void
    {
        Queue::fake();
        $admin = $this->admin();
        $category = $this->category();
        $session = $this->readyIntakeSession($admin, 'course');

        $response = $this->actingAs($admin)->post(
            route('admin.store.intakes.submit', $session),
            $this->payload($category, [
                'title' => 'دوره ثبت‌شده پس از بررسی',
                'sku' => 'TEST-COURSE-INTAKE-001',
                'type' => 'course',
            ])
        );

        $product = StoreProduct::query()->where('sku', 'TEST-COURSE-INTAKE-001')->firstOrFail();
        $response->assertRedirect(route('admin.store.course.edit', $product));
        $this->assertSame('draft', $product->status);
        $this->assertDatabaseHas('store_courses', ['product_id' => $product->id]);
        $this->assertDatabaseHas('store_product_files', [
            'product_id' => $product->id,
            'purpose' => 'course_resource',
            'course_lesson_id' => null,
            'is_primary' => false,
        ]);
        $this->assertDatabaseHas('store_product_intake_sessions', [
            'id' => $session->id,
            'product_id' => $product->id,
            'status' => 'submitted',
        ]);
        $this->assertDatabaseHas('store_product_documents', [
            'product_id' => $product->id,
            'processing_status' => 'awaiting_security_scan',
            'failure_code' => 'antivirus_scan_required',
        ]);
        Queue::assertNotPushed(ProcessProductDocument::class);
    }

    public function test_delivery_policy_is_exposed_after_intake_and_reader_only_publication_requires_a_ready_reader(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $category = $this->category();

        $this->actingAs($admin)
            ->get(route('admin.store.create'))
            ->assertOk()
            ->assertDontSee('name="download_policy"', false)
            ->assertSee('data-product-intake', false);

        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول مطالعه آنلاین',
            'slug' => 'reader-only-product',
            'sku' => 'READER-ONLY-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'download_policy' => 'reader_only',
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.store.edit', $product))
            ->assertOk()
            ->assertSee('name="download_policy"', false)
            ->assertSee('فقط مطالعه آنلاین');

        $path = 'store/products/'.$product->id.'/reader-only.pdf';
        $bytes = 'private-reader-source';
        Storage::disk('private')->put($path, $bytes);
        $hash = hash('sha256', $bytes);
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => $path,
            'original_name' => 'reader-only.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => strlen($bytes),
            'sha256' => $hash,
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'structural',
            'scan_engine' => 'farast_static_v1',
            'scanned_at' => now(),
        ]);
        $document = StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $file->id,
            'source_sha256' => $hash,
            'processing_status' => 'extracted',
            'detected_type' => 'pdf',
            'page_count' => 1,
            'structure_json' => ['reader' => ['ready' => false, 'page_count' => 1]],
        ]);
        $publishPayload = $this->payload($category, [
            'title' => $product->title,
            'sku' => $product->sku,
            'status' => 'published',
            'download_policy' => 'reader_only',
            'manual_publication_reason' => 'تأیید مدیر پس از بررسی ساختاری و آماده‌شدن کامل خوانشگر.',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $publishPayload)
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $product->fresh()->status);

        $document->update([
            'structure_json' => ['reader' => ['ready' => true, 'page_count' => 1]],
        ]);
        $document->pages()->create([
            'page_number' => 1,
            'page_kind' => 'pdf_page',
            'locator_key' => 'pdf:1',
            'locator_json' => ['page' => 1],
            'content_text' => 'متن صفحه آزمایشی',
            'content_html' => '<p>متن صفحه آزمایشی</p>',
            'content_sha256' => hash('sha256', 'متن صفحه آزمایشی'),
            'has_extracted_text' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $publishPayload)
            ->assertRedirect(route('admin.store.edit', $product));

        $this->assertSame('published', $product->fresh()->status);
        $this->assertSame('reader_only', $product->fresh()->download_policy);
    }
    public function test_replacing_primary_file_unpublishes_reader_only_product_until_reprocessing_finishes(): void
    {
        Storage::fake('private');
        Queue::fake();
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول مطالعه آنلاین منتشرشده',
            'slug' => 'published-reader-only',
            'sku' => 'PUBLISHED-READER-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'download_policy' => 'reader_only',
            'status' => 'published',
            'published_at' => now(),
        ]);
        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/old-primary.pdf',
            'original_name' => 'old-primary.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 10,
            'sha256' => str_repeat('a', 64),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'farast_static_v1',
            'scanned_at' => now(),
        ]);

        $newBytes = 'replacement-primary-file';
        $newHash = hash('sha256', $newBytes);
        $stagingPath = 'store/quarantine/'.$product->id.'/replacement.pdf';
        Storage::disk('private')->put($stagingPath, $newBytes);
        $ingestion = StoreProductIngestion::create([
            'id' => (string) Str::uuid(),
            'product_id' => $product->id,
            'user_id' => $admin->id,
            'status' => 'inspected',
            'staging_disk' => 'private',
            'staging_path' => $stagingPath,
            'original_name' => 'replacement.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => strlen($newBytes),
            'sha256' => $newHash,
            'inspection_json' => ['safe' => true, 'detected_type' => 'pdf'],
            'is_primary' => true,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->mock(UploadSecurityService::class, function ($mock) use ($stagingPath, $newBytes, $newHash) {
            $mock->shouldReceive('inspect')->once()->with($stagingPath, 'application/pdf', 50 * 1024 * 1024)->andReturn([
                'safe' => true,
                'mime' => 'application/pdf',
                'size' => strlen($newBytes),
                'checksum' => $newHash,
                'scan' => 'test-clean',
                'detected_type' => 'pdf',
                'page_count' => 1,
                'antivirus_status' => 'clean',
                'antivirus_engine' => 'clamav',
                'antivirus_scanned_at' => now()->toISOString(),
            ]);
        });

        $response = $this->actingAs($admin)
            ->post(route('admin.store.files.confirm', [$product, $ingestion->id]));

        $response->assertOk()
            ->assertJsonPath('product.status', 'draft')
            ->assertJsonPath('product.requires_republish', true);
        $this->assertSame('draft', $product->fresh()->status);
        $this->assertNull($product->fresh()->published_at);
        $this->assertDatabaseHas('store_product_files', [
            'product_id' => $product->id,
            'sha256' => $newHash,
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);
        $this->assertDatabaseHas('store_product_ingestions', [
            'id' => $ingestion->id,
            'status' => 'uploaded',
        ]);
        Queue::assertPushed(ReviewProductIntakeFile::class);
        Queue::assertNotPushed(ProcessProductDocument::class);
    }


    public function test_incomplete_static_archive_review_is_saved_as_warning_not_clean(): void
    {
        Storage::fake('private');
        Queue::fake();
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'آرشیو دارای بررسی محدود',
            'slug' => 'archive-limited-review',
            'sku' => 'ARCHIVE-WARNING-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);

        $bytes = 'archive-with-limited-static-review';
        $checksum = hash('sha256', $bytes);
        $stagingPath = 'store/quarantine/'.$product->id.'/archive.zip';
        Storage::disk('private')->put($stagingPath, $bytes);
        $ingestion = StoreProductIngestion::create([
            'id' => (string) Str::uuid(),
            'product_id' => $product->id,
            'user_id' => $admin->id,
            'status' => 'inspected',
            'staging_disk' => 'private',
            'staging_path' => $stagingPath,
            'original_name' => 'archive.zip',
            'mime' => 'application/zip',
            'size_bytes' => strlen($bytes),
            'sha256' => $checksum,
            'inspection_json' => ['safe' => true, 'risk_level' => 'warning'],
            'is_primary' => true,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->mock(UploadSecurityService::class, function ($mock) use ($stagingPath, $bytes, $checksum) {
            $mock->shouldReceive('inspect')->once()->with($stagingPath, 'application/zip', 50 * 1024 * 1024)->andReturn([
                'safe' => true,
                'mime' => 'application/zip',
                'size' => strlen($bytes),
                'checksum' => $checksum,
                'scan' => 'farast_static_v1',
                'detected_type' => 'archive',
                'risk_level' => 'warning',
                'findings' => ['برخی اعضای آرشیو به‌دلیل محدودیت اندازه کامل بررسی نشدند.'],
                'warnings' => [],
            ]);
        });

        $this->actingAs($admin)
            ->post(route('admin.store.files.confirm', [$product, $ingestion->id]))
            ->assertOk();

        $file = StoreProductFile::query()
            ->where('product_id', $product->id)
            ->where('purpose', 'product_download')
            ->firstOrFail();
        $this->assertSame('warning', $file->scan_status);
        $this->assertNotSame('clean', $file->scan_status);
        $this->assertTrue($file->is_primary);
        $this->assertSame('draft', $product->fresh()->status);
    }

    public function test_ai_suggested_tags_are_created_only_during_product_save_and_seo_keywords_are_persisted(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول برای تکمیل هوشمند',
            'slug' => 'smart-fill-product',
            'sku' => 'SMART-FILL-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);

        $this->from(route('admin.store.edit', $product))
            ->actingAs($admin)
            ->put(route('admin.store.update', $product), $this->payload($category, [
                'title' => 'محصول راهنمای نصب',
                'sku' => 'SMART-FILL-001',
                'ai_content_tag_names' => ['راهنمای نصب', 'آموزش کاربردی'],
                'seo_focus_keyword' => 'راهنمای نصب محصول',
                'seo_secondary_keywords' => 'آموزش نصب، راهنمای کاربردی',
            ]))
            ->assertRedirect(route('admin.store.edit', $product));

        $saved = $product->fresh();
        $this->assertDatabaseHas('store_tags', ['name' => 'راهنمای نصب']);
        $this->assertDatabaseHas('store_tags', ['name' => 'آموزش کاربردی']);
        $this->assertSame('راهنمای نصب محصول', data_get($saved->metadata, 'seo.focus_keyword'));
        $this->assertSame(
            ['آموزش نصب', 'راهنمای کاربردی'],
            data_get($saved->metadata, 'seo.secondary_keywords')
        );
        $this->assertSame(
            2,
            $saved->tags()->whereIn('name', ['راهنمای نصب', 'آموزش کاربردی'])->count()
        );
    }


    public function test_accepted_ai_field_evidence_is_persisted_with_refreshed_provenance(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول دارای شواهد',
            'slug' => 'evidence-backed-product',
            'sku' => 'EVIDENCE-BACKED-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $fieldEvidence = [];
        foreach (['title', 'short_description', 'description', 'seo_title', 'seo_description'] as $field) {
            $fieldEvidence[$field] = ['fact_ids' => [], 'source_ids' => ['file:1']];
        }
        $this->mock(ProductContentGenerationService::class, function ($mock) use ($fieldEvidence) {
            $mock->shouldReceive('assertFreshProvenance')->twice()->andReturn(['file:1' => 'source-fingerprint']);
            $mock->shouldReceive('validateFieldEvidence')->twice()->andReturn($fieldEvidence);
            $mock->shouldReceive('currentSourceFingerprints')->once()->andReturn([
                'file:1' => 'source-fingerprint',
                'product:content' => 'saved-product-fingerprint',
            ]);
        });

        $this->from(route('admin.store.edit', $product))
            ->actingAs($admin)
            ->put(route('admin.store.update', $product), $this->payload($category, [
                'title' => 'محصول دارای شواهد معتبر',
                'ai_content_source_fingerprints' => json_encode(['file:1' => 'source-fingerprint']),
                'ai_content_signature' => str_repeat('a', 64),
                'ai_content_request_id' => 'request-evidence-1',
                'ai_content_model' => 'gemini-test',
                'ai_content_field_evidence' => json_encode($fieldEvidence),
            ]))
            ->assertRedirect(route('admin.store.edit', $product));

        $metadata = (array) $product->fresh()->metadata;
        $this->assertSame($fieldEvidence, data_get($metadata, 'ai_content.field_evidence'));
        $this->assertSame('saved-product-fingerprint', data_get($metadata, 'ai_content.source_fingerprints.product:content'));
    }

    public function test_course_lesson_resource_waits_for_antivirus_before_knowledge_processing(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'دوره منابع آموزشی',
            'slug' => 'course-resources',
            'sku' => 'COURSE-RESOURCE-001',
            'type' => 'course',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $course = \App\Models\StoreCourse::create(['product_id' => $product->id]);
        $section = \App\Models\StoreCourseSection::create([
            'course_id' => $course->id,
            'title' => 'بخش نخست',
            'sort_order' => 1,
        ]);
        $lesson = \App\Models\StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'درس راهنما',
            'slug' => 'lesson-guide',
            'lesson_type' => 'file',
            'is_published' => true,
            'sort_order' => 1,
        ]);

        Storage::fake('private');
        Queue::fake();
        $checksum = hash('sha256', 'course-resource-pdf');
        $this->mock(UploadSecurityService::class, function ($mock) use ($checksum) {
            $mock->shouldReceive('inspect')->once()->andReturn([
                'safe' => true,
                'mime' => 'application/pdf',
                'size' => 1024,
                'checksum' => $checksum,
                'scan' => 'test-clean',
            ]);
        });

        $this->actingAs($admin)
            ->post(route('admin.store.course.resources.upload', [$product, $lesson]), [
                'file' => UploadedFile::fake()->create('lesson-guide.pdf', 1024, 'application/pdf'),
            ])
            ->assertRedirect();

        $file = StoreProductFile::query()
            ->where('product_id', $product->id)
            ->where('purpose', 'lesson_resource')
            ->firstOrFail();
        $document = StoreProductDocument::query()->where('product_file_id', $file->id)->firstOrFail();

        $this->assertSame($product->id, $document->product_id);
        $this->assertSame($file->sha256, $document->source_sha256);
        $this->assertSame('structural', $file->scan_status);
        $this->assertSame('awaiting_security_scan', $document->processing_status);
        $this->assertSame('antivirus_scan_required', $document->failure_code);
        Queue::assertNotPushed(ProcessProductDocument::class);
    }


    public function test_non_root_staff_cannot_publish_even_with_legacy_publish_permission(): void
    {
        $admin = $this->admin();
        app(AuthorizationService::class)->syncDefaults();
        $employee = User::create([
            'name' => 'Product Staff',
            'mobile' => '09123456780',
            'password' => 'secret',
            'role' => User::ROLE_EMPLOYEE,
        ]);
        foreach (['store.manage', 'store.products.publish'] as $permission) {
            $permissionId = (int) DB::table('permissions')->where('key', $permission)->value('id');
            DB::table('user_permission_grants')->insert([
                'user_id' => $employee->id,
                'permission_id' => $permissionId,
                'effect' => 'allow',
                'scope' => 'global',
                'organization_id' => null,
                'team_id' => null,
                'granted_by' => $admin->id,
                'starts_at' => now()->subMinute(),
                'expires_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول با مجوز قدیمی انتشار',
            'slug' => 'legacy-publish-grant-blocked',
            'sku' => 'LEGACY-PUBLISH-GRANT-001',
            'type' => 'digital_file',
            'price_rials' => 125000,
            'short_description' => 'شرح محصول',
            'status' => 'draft',
        ]);
        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/legacy-publish-primary.pdf',
            'original_name' => 'legacy-publish-primary.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 17,
            'sha256' => hash('sha256', 'safe-test-content'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test',
            'scanned_at' => now(),
        ]);

        $this->actingAs($employee)
            ->put(route('admin.store.update', $product), $this->payload($category, [
                'title' => $product->title,
                'sku' => $product->sku,
                'status' => 'published',
            ]))
            ->assertForbidden();

        $this->assertSame('draft', $product->fresh()->status);
        $this->assertDatabaseMissing('farast_audit_events', [
            'event_type' => 'store.product.published',
            'aggregate_type' => 'store_product',
            'aggregate_id' => $product->id,
        ]);
    }

    public function test_staff_can_edit_an_already_published_product_without_becoming_root(): void
    {
        $admin = $this->admin();
        app(AuthorizationService::class)->syncDefaults();
        $employee = User::create([
            'name' => 'Product Editor',
            'mobile' => '09123456781',
            'password' => 'secret',
            'role' => User::ROLE_EMPLOYEE,
        ]);
        $permissionId = (int) DB::table('permissions')->where('key', 'store.manage')->value('id');
        DB::table('user_permission_grants')->insert([
            'user_id' => $employee->id,
            'permission_id' => $permissionId,
            'effect' => 'allow',
            'scope' => 'global',
            'organization_id' => null,
            'team_id' => null,
            'granted_by' => $admin->id,
            'starts_at' => now()->subMinute(),
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $category = $this->category();
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول منتشرشده برای ویرایش',
            'slug' => 'published-product-staff-edit',
            'sku' => 'PUBLISHED-STAFF-EDIT-001',
            'type' => 'digital_file',
            'price_rials' => 125000,
            'short_description' => 'شرح قبلی',
            'status' => 'published',
            'published_at' => now()->subDay(),
        ]);
        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/published-staff-edit.pdf',
            'original_name' => 'published-staff-edit.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 17,
            'sha256' => hash('sha256', 'safe-test-content'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test',
            'scanned_at' => now(),
        ]);

        $this->actingAs($employee)
            ->put(route('admin.store.update', $product), $this->payload($category, [
                'title' => 'عنوان ویرایش‌شده توسط کارشناس',
                'sku' => $product->sku,
                'status' => 'published',
            ]))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasNoErrors();

        $this->assertSame('published', $product->fresh()->status);
        $this->assertSame('عنوان ویرایش‌شده توسط کارشناس', $product->fresh()->title);
    }

}
