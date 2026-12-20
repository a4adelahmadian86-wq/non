<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Models\StoreProductPreview;
use App\Models\StoreCourse;
use App\Models\StoreCourseInstructor;
use App\Models\StoreCourseSection;
use App\Models\StoreCourseLesson;
use App\Models\User;
use App\Services\ProductSupervisorSnapshotBuilder;
use App\Services\ProductSupervisorClient;
use App\Services\ProductPublicationReadiness;
use App\Services\AuthorizationService;
use App\Jobs\ReviewProductForPublication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class ProductPublicationReviewLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Publication QA',
            'mobile' => '09120000071',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);
    }

    private function product(): StoreProduct
    {
        $category = StoreCategory::create([
            'name' => 'دسته انتشار',
            'slug' => 'publication-review-category',
            'is_active' => true,
        ]);

        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول در انتظار انتشار',
            'slug' => 'publication-review-product',
            'sku' => 'PUB-REVIEW-001',
            'type' => 'digital_file',
            'short_description' => 'معرفی محصول',
            'description' => 'شرح محصول برای بررسی ناظر',
            'price_rials' => 125000,
            'status' => 'draft',
            'published_at' => null,
            'metadata' => [
                'ai_supervisor' => [
                    'enabled' => true,
                    'mode' => 'review_gate',
                    'checks' => ['content' => true, 'pricing' => true],
                    'instructions' => 'بررسی دقیق محتوای محصول',
                ],
            ],
        ]);

        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'products/publication-review.pdf',
            'original_name' => 'publication-review.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 100,
            'sha256' => hash('sha256', 'publication-review-file'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);

        return $product;
    }

    private function configureSupervisor(StoreProduct $product, string $verdict = 'approved'): void
    {
        config([
            'services.product_supervisor.url' => 'https://supervisor.example.test',
            'services.product_supervisor.token' => 'test-supervisor-token',
        ]);

        Http::fake([
            'https://supervisor.example.test/v1/reviews/products' => Http::response([
                'review_id' => 'review-'.$product->id,
                'product_id' => (string) $product->id,
                'verdict' => $verdict,
                'score' => 96,
                'findings' => [],
                'model' => 'test-model',
            ], 200),
        ]);
    }

    private function review(StoreProduct $product): void
    {
        $this->from(route('admin.store.edit', $product))
            ->post(route('admin.store.ai-supervisor.review', $product))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHas('status');
    }

    private function publicationPayload(StoreProduct $product, int $price): array
    {
        return [
            'category_id' => $product->category_id,
            'title' => $product->title,
            'sku' => $product->sku,
            'type' => $product->type,
            'short_description' => $product->short_description,
            'description' => $product->description,
            'price_rials' => $price,
            'status' => 'published',
        ];
    }

    public function test_approved_supervisor_review_can_authorize_publication_of_the_unchanged_snapshot(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $this->configureSupervisor($product);

        $this->actingAs($admin);
        $this->review($product);

        $review = data_get($product->fresh()->metadata, 'ai_supervisor.last_review');
        $this->assertSame('approved', data_get($review, 'verdict'));
        $this->assertNotEmpty(data_get($review, 'snapshot_hash'));

        $this->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $this->publicationPayload($product, 125000))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHas('status');

        $this->assertSame('published', $product->fresh()->status);
        $this->assertNotNull($product->fresh()->published_at);
    }

    public function test_changing_a_reviewed_price_invalidates_the_approval_before_publication(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $this->configureSupervisor($product);

        $this->actingAs($admin);
        $this->review($product);

        $this->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $this->publicationPayload($product, 150000))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $product->fresh()->status);
        $this->assertSame(125000, $product->fresh()->price_rials);
    }

    public function test_non_approved_supervisor_verdict_cannot_authorize_publication(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $this->configureSupervisor($product, 'needs_changes');

        $this->actingAs($admin);
        $this->review($product);

        $this->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $this->publicationPayload($product, 125000))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $product->fresh()->status);
    }

    public function test_sample_preview_review_evidence_changes_the_publication_snapshot(): void
    {
        $product = $this->product();
        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $settings['checks'] = array_replace([
            'content' => true,
            'pricing' => true,
            'seo' => true,
            'media' => true,
            'policy' => true,
            'course' => true,
        ], (array) ($settings['checks'] ?? []));

        $preview = StoreProductPreview::create([
            'product_id' => $product->id,
            'disk' => 'private',
            'path' => 'store/previews/'.$product->id.'/sample.pdf',
            'mime' => 'application/pdf',
            'kind' => 'pdf',
            'access_level' => 'sample',
            'is_active' => true,
            'watermarked' => true,
            'sort_order' => 1,
        ]);

        $builder = app(ProductSupervisorSnapshotBuilder::class);
        $before = $builder->fingerprint($builder->buildReviewSnapshot($product, $settings));

        $metadata = (array) $product->metadata;
        $metadata['ai_supervisor']['asset_reviews']['preview:'.$preview->id] = [
            'review_id' => 'sample-review-'.$preview->id,
            'summary' => 'نمونه بررسی شد.',
            'findings' => [],
            'warnings' => [],
            'sha256' => hash('sha256', 'sample-preview'),
            'reviewed_at' => now()->toISOString(),
        ];
        $product->update(['metadata' => $metadata]);

        $after = $builder->fingerprint($builder->buildReviewSnapshot($product->fresh(), $settings));
        $this->assertNotSame($before, $after);
    }

    public function test_published_course_resources_require_antivirus_clean_or_manual_structural_override(): void
    {
        $product = $this->product();
        $product->update(['type' => 'course']);
        $owner = User::factory()->create();
        app(AuthorizationService::class)->assignRole($this->admin(), $owner, 'course_instructor', 'own');
        $course = StoreCourse::create(['product_id' => $product->id, 'owner_user_id' => $owner->id]);
        StoreCourseInstructor::create(['course_id' => $course->id, 'user_id' => $owner->id, 'assigned_by' => $owner->id]);
        $section = StoreCourseSection::create([
            'course_id' => $course->id,
            'title' => 'بخش اول',
            'sort_order' => 0,
        ]);
        $lesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'جلسه اول',
            'slug' => 'publication-review-first-lesson',
            'lesson_type' => 'text',
            'content' => 'محتوای جلسه برای انتشار دوره.',
            'is_published' => true,
            'sort_order' => 0,
        ]);
        $resource = StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'version' => $product->version,
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/lessons/resource.pdf',
            'original_name' => 'resource.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'sha256' => hash('sha256', 'course resource'),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'structural',
            'scan_engine' => 'internal-structural',
            'scanned_at' => now(),
        ]);

        $readiness = app(ProductPublicationReadiness::class);
        $this->assertNotEmpty($readiness->publicationBlockers($product));
        $this->assertSame([], $readiness->publicationBlockers($product, true));

        $resource->update(['scan_status' => 'warning']);
        $this->assertNotEmpty($readiness->publicationBlockers($product, true));
    }

    public function test_structural_only_scan_routes_supervisor_result_to_manual_approval(): void
    {
        $product = $this->product();
        $product->files()->where('purpose', 'product_download')->where('is_primary', true)->update(['scan_status' => 'structural']);

        $metadata = (array) $product->metadata;
        $metadata['ai_supervisor'] = [
            'enabled' => true,
            'mode' => 'review_gate',
            'checks' => [
                'content' => true,
                'pricing' => true,
                'seo' => true,
                'media' => true,
                'policy' => true,
                'course' => true,
            ],
        ];
        $metadata['publication_workflow'] = [
            'status' => 'queued',
            'submitted_by' => 0,
        ];
        $product->update(['metadata' => $metadata]);

        $supervisor = Mockery::mock(ProductSupervisorClient::class);
        $supervisor->shouldReceive('configured')->once()->andReturn(true);
        $supervisor->shouldReceive('review')->once()->andReturn([
            'review_id' => 'structural-review-'.$product->id,
            'verdict' => 'approved',
            'score' => 91,
            'summary' => 'بازبینی محتوا تأیید شد؛ اسکن آنتی‌ویروس درخواست نشده است.',
            'findings' => [],
            'warnings' => [],
            'provider_status' => ['groq' => 'completed'],
        ]);

        (new ReviewProductForPublication($product->id))->handle(
            $supervisor,
            app(ProductSupervisorSnapshotBuilder::class),
            app(ProductPublicationReadiness::class),
            app(AuthorizationService::class)
        );

        $workflow = data_get($product->fresh()->metadata, 'publication_workflow');
        $this->assertSame('awaiting_manual_approval', $workflow['status']);
        $this->assertTrue($workflow['manual_structural_scan_override_available']);
        $this->assertFalse($workflow['publication_authorized']);
        $this->assertNotEmpty($workflow['publication_blockers']);
    }

    public function test_manager_can_override_a_non_approved_verdict_with_a_fresh_snapshot_and_reason(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $product->files()->where('purpose', 'product_download')->where('is_primary', true)->update(['scan_status' => 'structural']);
        $readiness = app(ProductPublicationReadiness::class);
        $this->assertNotEmpty($readiness->publicationBlockers($product->fresh()));
        $this->assertSame([], $readiness->publicationBlockers($product->fresh(), true));

        $metadata = (array) $product->metadata;
        $metadata['ai_supervisor']['checks'] = [
            'content' => true,
            'pricing' => true,
            'seo' => true,
            'media' => true,
            'policy' => true,
            'course' => true,
        ];
        $product->update(['metadata' => $metadata]);
        $this->configureSupervisor($product, 'needs_changes');

        $this->actingAs($admin);
        $this->review($product);

        $metadata = (array) $product->fresh()->metadata;
        $metadata['publication_workflow'] = [
            'status' => 'awaiting_manual_approval',
            'ai_verdict' => 'needs_changes',
        ];
        $product->update(['metadata' => $metadata]);

        $this->from(route('admin.store.edit', $product))
            ->post(route('admin.store.publication.manual-approve', $product), [
                'reason' => 'پس از بررسی مستقل مستندات و رفع موارد پرریسک، انتشار را تأیید کردم.',
            ])
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHas('status');

        $published = $product->fresh();
        $this->assertSame('published', $published->status);
        $this->assertSame('published_by_manager', data_get($published->metadata, 'publication_workflow.status'));
        $this->assertSame((int) $admin->id, data_get($published->metadata, 'publication_workflow.manual_approved_by'));
        $this->assertFalse(data_get($published->metadata, 'publication_workflow.automated_publication'));
        $this->assertTrue(data_get($published->metadata, 'publication_workflow.manual_structural_scan_override'));
        $this->assertFalse(data_get($published->metadata, 'publication_workflow.manual_structural_scan_override_available'));
    }

    public function test_manual_publication_approval_rejects_a_stale_supervisor_snapshot(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $settings['enabled'] = true;
        $settings['mode'] = 'review_gate';
        $settings['checks'] = array_replace(['content' => true, 'pricing' => true, 'seo' => true, 'media' => true, 'policy' => true, 'course' => true], (array) ($settings['checks'] ?? []));
        $metadata = (array) $product->metadata;
        $metadata['ai_supervisor']['checks'] = $settings['checks'];
        $product->update(['metadata' => $metadata]);

        $snapshotBuilder = app(ProductSupervisorSnapshotBuilder::class);
        $snapshotHash = $snapshotBuilder->fingerprint(
            $snapshotBuilder->buildReviewSnapshot($product, $settings)
        );

        $metadata = (array) $product->metadata;
        $metadata['ai_supervisor']['last_review'] = [
            'review_id' => 'manual-approval-review-'.$product->id,
            'verdict' => 'approved',
            'snapshot_hash' => $snapshotHash,
        ];
        $metadata['publication_workflow'] = [
            'status' => 'awaiting_admin_approval',
            'ai_verdict' => 'approved',
        ];
        $product->update(['metadata' => $metadata]);

        // Simulate an edit after the AI report was produced but before a manager approves it.
        $product->update(['price_rials' => 150000]);

        $this->actingAs($admin)
            ->from(route('admin.store.edit', $product))
            ->post(route('admin.store.publication.manual-approve', $product), [
                'reason' => 'بررسی دستی پس از تغییر قیمت',
            ])
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasErrors('status');

        $this->assertSame('draft', $product->fresh()->status);
        $this->assertSame('stale', data_get($product->fresh()->metadata, 'publication_workflow.status'));
    }

}
