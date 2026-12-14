<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Services\AuthorizationService;
use App\Models\StoreProductFile;
use App\Jobs\ProcessProductDocument;
use App\Models\StoreProductDocument;
use App\Models\StoreProductIngestion;
use App\Models\StoreProductDocumentPage;
use App\Models\StoreProductImage;
use App\Models\StorageManagedFile;
use App\Models\StoreTag;
use App\Models\User;
use App\Services\UploadSecurityService;
use App\Services\ProductKnowledgeService;
use App\Services\ProductContentGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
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


    public function test_product_editor_hides_internal_identifiers_and_generates_them_automatically(): void
    {
        $admin = $this->admin();
        $category = $this->category();

        $this->actingAs($admin)
            ->get(route('admin.store.create'))
            ->assertOk()
            ->assertDontSee('شناسه محصول (SKU)')
            ->assertDontSee('نشانی اختصاصی (Slug)')
            ->assertDontSee('نوع مجوز استفاده')
            ->assertSee('admin-store-product-wizard.js')
            ->assertSee('product-upload-step')
            ->assertSee('انتخاب، بازرسی و ذخیره فایل محصول');
        $this->assertStringNotContainsString('name="related_product_ids[]"', (string) file_get_contents(resource_path('views/admin/store/form.blade.php')));

        $response = $this->actingAs($admin)->post(route('admin.store.store'), [
            'category_id' => $category->id,
            'title' => 'محصول با شناسه خودکار',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $product = StoreProduct::query()->where('title', 'محصول با شناسه خودکار')->firstOrFail();
        $response->assertRedirect(route('admin.store.edit', $product).'#product-files');
        $this->assertNotEmpty($product->sku);
        $this->assertStringStartsWith('PRD-', $product->sku);
        $this->assertNotEmpty($product->slug);

        $this->actingAs($admin)
            ->get(route('admin.store.edit', $product))
            ->assertOk()
            ->assertSee('data-product-ingestion', false)
            ->assertSee('data-ingestion-input', false)
            ->assertSee('data-ingestion-confirm', false)
            ->assertSee('data-ingestion-folder', false)
            ->assertSee('data-ingestion-selected', false)
            ->assertSee('بررسی امن فایل')
            ->assertSee('بررسی ساختار و امنیت');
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

    public function test_new_products_are_always_created_as_private_drafts_and_cover_path_is_not_mass_assignable(): void
    {
        $admin = $this->admin();
        $category = $this->category();

        $response = $this->actingAs($admin)->post(
            route('admin.store.store'),
            $this->payload($category, [
                'status' => 'published',
                'cover_path' => 'https://attacker.invalid/fake-cover.jpg',
            ])
        );

        $product = StoreProduct::query()->where('sku', 'TEST-PRODUCT-001')->firstOrFail();

        $response->assertRedirect(route('admin.store.edit', $product).'#product-files');
        $this->assertSame('draft', $product->status);
        $this->assertNull($product->published_at);
        $this->assertNull($product->cover_path);
    }

    public function test_creating_a_course_product_also_creates_its_course_catalog_record(): void
    {
        $admin = $this->admin();
        $category = $this->category();

        $response = $this->actingAs($admin)->post(
            route('admin.store.store'),
            $this->payload($category, [
                'title' => 'دوره آزمایشی',
                'sku' => 'TEST-COURSE-001',
                'type' => 'course',
            ])
        );

        $product = StoreProduct::query()->where('sku', 'TEST-COURSE-001')->firstOrFail();

        $response->assertRedirect(route('admin.store.course.edit', $product));
        $this->assertDatabaseHas('store_courses', ['product_id' => $product->id]);
        $this->assertSame('draft', $product->status);
    }

    public function test_product_creation_synchronizes_tags_and_related_products(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $tag = StoreTag::create(['name' => 'طراحی', 'slug' => 'design']);
        $related = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول مکمل',
            'slug' => 'related-product',
            'sku' => 'RELATED-PRODUCT-001',
            'type' => 'digital_file',
            'price_rials' => 50000,
            'status' => 'draft',
        ]);

        $response = $this->actingAs($admin)->post(
            route('admin.store.store'),
            $this->payload($category, [
                'tag_ids' => [$tag->id],
                'related_product_ids' => [$related->id],
            ])
        );

        $product = StoreProduct::query()->where('sku', 'TEST-PRODUCT-001')->firstOrFail();
        $response->assertRedirect(route('admin.store.edit', $product).'#product-files');
        $this->assertDatabaseHas('store_product_tag', [
            'product_id' => $product->id,
            'tag_id' => $tag->id,
        ]);
        $this->assertDatabaseHas('store_product_related', [
            'product_id' => $product->id,
            'related_product_id' => $related->id,
        ]);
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

        $this->actingAs($admin)
            ->from(route('admin.store.create'))
            ->post(route('admin.store.store'), $this->payload($category, [
                'compare_at_price_rials' => 125000,
            ]))
            ->assertRedirect(route('admin.store.create'))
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

    public function test_public_product_knowledge_requires_approved_bundle_while_review_context_uses_hash_matched_facts_and_sample_pages(): void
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
        $publicContext = $service->contextForProduct($product);
        $this->assertSame('not_available', $publicContext['knowledge_status']);
        $this->assertSame(0, $publicContext['source_count']);
        $this->assertSame([], $publicContext['sources']);

        // SQL rows are staging only. The supervisor's internal review context may
        // inspect them before publication, but ordinary AI consumers may not.
        $full = $service->contextForProduct($product, 12000, false, true);
        $sample = $service->contextForProduct($product, 12000, true, true);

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

    public function test_delivery_policy_is_exposed_and_reader_only_publication_requires_a_ready_reader(): void
    {
        Storage::fake('private');
        $admin = $this->admin();
        $category = $this->category();

        $this->actingAs($admin)
            ->get(route('admin.store.create'))
            ->assertOk()
            ->assertDontSee('name="download_policy"', false)
            ->assertSee('data-product-intake', false);

        $this->actingAs($admin)->post(route('admin.store.store'), $this->payload($category, [
            'title' => 'محصول سیاست تحویل',
            'sku' => 'DELIVERY-POLICY-001',
            'download_policy' => 'reader_only',
        ]))->assertRedirect();

        $deliveryProduct = StoreProduct::query()->where('sku', 'DELIVERY-POLICY-001')->firstOrFail();
        $this->actingAs($admin)
            ->get(route('admin.store.edit', $deliveryProduct))
            ->assertOk()
            ->assertSee('name="download_policy"', false)
            ->assertSee('فقط مطالعه آنلاین');
        $this->assertSame('reader_only', $deliveryProduct->download_policy);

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
            'scan_status' => 'clean',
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
        Queue::assertPushed(ProcessProductDocument::class);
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

    public function test_course_lesson_resource_is_saved_with_product_document_and_queued_for_knowledge_processing(): void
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
                'antivirus_status' => 'clean',
                'antivirus_engine' => 'clamav',
                'antivirus_scanned_at' => now()->toISOString(),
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
        $this->assertSame('queued', $document->processing_status);
        Queue::assertPushed(ProcessProductDocument::class, fn ($job) => $job->documentId === $document->id);
    }


    public function test_admin_can_update_and_deactivate_categories_without_detaching_products(): void
    {
        $admin = $this->admin();
        $parent = $this->category();
        $child = StoreCategory::create([
            'parent_id' => $parent->id,
            'name' => 'زیردسته اولیه',
            'slug' => 'initial-child-category',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $child->id,
            'title' => 'محصول متصل به زیردسته',
            'slug' => 'product-in-child-category',
            'sku' => 'CHILD-CATEGORY-PRODUCT-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.store.taxonomy.categories.update', $child), [
                'name' => 'زیردسته به‌روزشده',
                'slug' => 'updated-child-category',
                'parent_id' => $parent->id,
                'description' => 'توضیح دسته',
                'icon' => 'book',
                'seo_title' => 'عنوان سئو',
                'seo_description' => 'توضیح سئو',
                'is_active' => 0,
                'sort_order' => 12,
            ])
            ->assertRedirect(route('admin.store.taxonomy.index'));

        $this->assertDatabaseHas('store_categories', [
            'id' => $child->id,
            'name' => 'زیردسته به‌روزشده',
            'slug' => 'updated-child-category',
            'parent_id' => $parent->id,
            'is_active' => 0,
            'sort_order' => 12,
        ]);
        $this->assertSame($child->id, $product->fresh()->category_id);
    }

    public function test_category_hierarchy_rejects_parent_cycles(): void
    {
        $admin = $this->admin();
        $parent = $this->category();
        $child = StoreCategory::create([
            'parent_id' => $parent->id,
            'name' => 'فرزند',
            'slug' => 'cycle-child',
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.store.taxonomy.index'))
            ->put(route('admin.store.taxonomy.categories.update', $parent), [
                'name' => $parent->name,
                'slug' => $parent->slug,
                'parent_id' => $child->id,
                'description' => null,
                'icon' => null,
                'seo_title' => null,
                'seo_description' => null,
                'is_active' => 1,
                'sort_order' => 0,
            ])
            ->assertRedirect(route('admin.store.taxonomy.index'))
            ->assertSessionHasErrors('parent_id');

        $this->assertNull($parent->fresh()->parent_id);
    }

    public function test_admin_can_rename_tags_and_cannot_delete_tags_attached_to_products(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $tag = StoreTag::create(['name' => 'نام اولیه', 'slug' => 'initial-tag']);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول دارای برچسب',
            'slug' => 'tagged-product',
            'sku' => 'TAGGED-PRODUCT-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $product->tags()->attach($tag->id);

        $this->actingAs($admin)
            ->from(route('admin.store.taxonomy.index'))
            ->delete(route('admin.store.taxonomy.tags.destroy', $tag))
            ->assertRedirect(route('admin.store.taxonomy.index'))
            ->assertSessionHasErrors('tag');

        $this->actingAs($admin)
            ->put(route('admin.store.taxonomy.tags.update', $tag), [
                'name' => 'نام به‌روزشده',
                'slug' => 'updated-tag',
            ])
            ->assertRedirect(route('admin.store.taxonomy.index'));

        $this->assertDatabaseHas('store_tags', ['id' => $tag->id, 'name' => 'نام به‌روزشده', 'slug' => 'updated-tag']);
        $this->assertSame([$tag->id], $product->fresh()->tags()->pluck('store_tags.id')->all());

        $unusedTag = StoreTag::create(['name' => 'برچسب بلااستفاده', 'slug' => 'unused-tag']);
        $this->actingAs($admin)
            ->delete(route('admin.store.taxonomy.tags.destroy', $unusedTag))
            ->assertRedirect(route('admin.store.taxonomy.index'));
        $this->assertDatabaseMissing('store_tags', ['id' => $unusedTag->id]);
    }

    public function test_taxonomy_manager_shows_category_and_tag_usage_counts(): void
    {
        $admin = $this->admin();
        $category = $this->category();
        $child = StoreCategory::create([
            'parent_id' => $category->id,
            'name' => 'زیردسته شمارش',
            'slug' => 'counted-child',
            'is_active' => true,
        ]);
        $tag = StoreTag::create(['name' => 'برچسب شمارش', 'slug' => 'counted-tag']);
        $product = StoreProduct::create([
            'category_id' => $child->id,
            'title' => 'محصول شمارش',
            'slug' => 'counted-product',
            'sku' => 'COUNTED-PRODUCT-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
        $product->tags()->attach($tag->id);

        $this->actingAs($admin)
            ->get(route('admin.store.taxonomy.index'))
            ->assertOk()
            ->assertSee('مدیریت دسته‌بندی‌ها و برچسب‌ها')
            ->assertSee('برچسب شمارش')
            ->assertSee('زیردسته شمارش')
            ->assertSee('1 محصول');
    }


}
