<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreCourse;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseSection;
use App\Models\StoreProduct;
use App\Models\StoreProductDocument;
use App\Models\StoreProductDocumentChunk;
use App\Http\Controllers\AdminProductSupervisorController;
use App\Models\StoreProductDocumentFact;
use App\Models\StoreProductFile;
use App\Models\User;
use App\Services\EditorAiAssistService;
use App\Services\ProductContentGenerationService;
use App\Services\ProductContentPrivacyFilter;
use App\Services\ProductKnowledgeBundleReader;
use App\Services\ProductKnowledgeService;
use App\Services\ProductSupervisorSnapshotBuilder;
use App\Services\ProductSupervisorClient;
use App\Services\ProductMetadataReviewGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductContentGenerationTest extends TestCase
{
    use RefreshDatabase;

    private function mockApprovedKnowledgeBundle(array $data, bool $includeFacts = true, bool $includeSummary = true): void
    {
        $reader = \Mockery::mock(ProductKnowledgeBundleReader::class);
        $reader->shouldReceive('hydrateDocument')->zeroOrMoreTimes()
            ->andReturnUsing(function (StoreProductDocument $document) use ($data, $includeFacts, $includeSummary): bool {
                $chunkText = 'BUNDLE_ONLY: approved, source-grounded content';
                $document->setRelation('chunks', collect([new StoreProductDocumentChunk([
                    'document_id' => $document->id, 'chunk_index' => 0, 'chunk_type' => 'page',
                    'locator_json' => ['page' => 1], 'content_text' => $chunkText,
                    'content_sha256' => hash('sha256', $chunkText),
                ])]));
                $fact = $includeFacts ? $data['fact']->fresh() : null;
                $document->setRelation('facts', $fact ? collect([$fact]) : collect());
                $document->setRelation('pages', collect());
                $structure = (array) ($document->structure_json ?? []);
                $review = (array) data_get($structure, 'ai_review', []);
                if (! $includeSummary) {
                    unset($review['summary']);
                    $mediaReports = (array) ($review['media_reports'] ?? []);
                    $mediaReports['visual'] = 'گزارش بینایی تأییدشده برای تصویر محصول.';
                    $review['media_reports'] = $mediaReports;
                }
                $structure['ai_review'] = $review;
                $document->setAttribute('structure_json', $structure);
                return true;
            });
        $this->app->instance(ProductKnowledgeBundleReader::class, $reader);

        $gate = \Mockery::mock(ProductMetadataReviewGate::class);
        $gate->shouldReceive('check')->zeroOrMoreTimes()->andReturn(['approved' => true, 'reason' => null]);
        $gate->shouldReceive('checkKnowledge')->zeroOrMoreTimes()->andReturn([
            'approved' => true, 'reason' => null, 'review_id' => 'test-approved-private-bundle',
            'snapshot_sha256' => str_repeat('a', 64),
        ]);
        $this->app->instance(ProductMetadataReviewGate::class, $gate);
    }

    private function productWithKnowledge(): array
    {
        $admin = User::create([
            'name' => 'Product Admin',
            'mobile' => '09123456789',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);
        $category = StoreCategory::create([
            'name' => 'دسته دانش‌محور',
            'slug' => 'evidence-products',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول آزمایشی',
            'slug' => 'evidence-product',
            'sku' => 'EVIDENCE-PRODUCT-001',
            'type' => 'digital_file',
            'price_rials' => 100000,
            'status' => 'draft',
        ]);

        $sourceHash = hash('sha256', 'private-file-bytes');
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'store/products/'.$product->id.'/private.pdf',
            'original_name' => 'private.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1024,
            'sha256' => $sourceHash,
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test-clean',
            'scanned_at' => now(),
        ]);
        $document = StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $file->id,
            'source_sha256' => $sourceHash,
            'processing_status' => 'completed',
            'detected_type' => 'pdf',
            'page_count' => 4,
            'word_count' => 800,
            'character_count' => 5000,
            'structure_json' => [
                'inspection' => [
                    'detected_type' => 'pdf',
                    'extracted_characters' => 5000,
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
                'ai_review' => [
                    'provider_status' => ['cloudflare_text' => 'completed'],
                    'analysis_batch_count' => 1,
                    'successful_analysis_batches' => 1,
                    'summary' => 'این فایل شامل راهنمای نصب و استفاده از محصول است.',
                    'findings' => [],
                ],
            ],
        ]);
        $fact = StoreProductDocumentFact::create([
            'document_id' => $document->id,
            'source_sha256' => $sourceHash,
            'fact_type' => 'feature',
            'fact_key' => 'محتوای راهنما',
            'fact_value' => 'راهنمای نصب مرحله‌به‌مرحله',
            'evidence_text' => 'در صفحه نخست، مراحل نصب به‌صورت گام‌به‌گام توضیح داده شده است.',
            'locator_json' => ['page' => 1],
            'verification_status' => 'evidence_backed',
        ]);
        StoreProductDocumentChunk::create([
            'document_id' => $document->id,
            'chunk_index' => 0,
            'chunk_type' => 'page',
            'locator_json' => ['page' => 1],
            'content_text' => 'RAW_PRIVATE_CHUNK_SENTINEL: full private source content',
            'content_sha256' => hash('sha256', 'RAW_PRIVATE_CHUNK_SENTINEL'),
            'metadata_json' => [],
        ]);

        $this->approveProductMetadata($product);

        return compact('admin', 'category', 'product', 'file', 'document', 'fact');
    }

    private function approveProductMetadata(StoreProduct $product, array $checks = ['content' => true, 'policy' => true]): void
    {
        if ($product->type === 'course') {
            $checks['course'] = true;
        }

        $settings = ['enabled' => true, 'checks' => $checks];
        $snapshot = ProductSupervisorSnapshotBuilder::buildMetadataSnapshot($product->fresh(), $settings);
        $settings['last_review'] = [
            'verdict' => 'approved',
            'metadata_snapshot_hash' => ProductSupervisorSnapshotBuilder::fingerprintMetadata($snapshot),
            'reviewed_checks' => array_keys(array_filter($checks)),
        ];
        $product->update(['metadata' => ['ai_supervisor' => $settings]]);
    }

    public function test_ai_receives_only_redacted_stored_knowledge_report_not_raw_document_chunks(): void
    {
        $data = $this->productWithKnowledge();
        $data['product']->update(['description' => 'توضیح محصول؛ ایمیل مالک owner@example.com']);
        $this->approveProductMetadata($data['product']);
        $data['file']->update(['original_name' => 'owner@example.com-private.pdf']);
        $structure = (array) $data['document']->structure_json;
        $structure['ai_review']['summary'] .= ' تماس 09121234567';
        $structure['ai_review']['findings'] = [[
            'severity' => 'warning',
            'title' => 'کلید API '.'sk-'.str_repeat('a', 32),
            'detail' => 'شماره شبا DE89370400440532013000 در متن دیده شد.',
        ]];
        $structure['inspection']['embedded_image_count'] = 1;
        $structure['inspection']['visual_review_required'] = true;
        $structure['ai_review']['provider_status']['groq_vision'] = 'completed';
        $structure['ai_review']['media_reports']['visual'] = 'گزارش بینایی: بسته‌بندی آبی؛ تماس 09121234567';
        $data['document']->update(['structure_json' => $structure]);
        $data['fact']->update([
            'fact_value' => 'راهنمای نصب مرحله‌به‌مرحله؛ شبا DE89370400440532013000؛ کارت 4111111111111111؛ کارت فارسی '.'۴'.str_repeat('۱', 15).'; کد ملی 0012345679 و شناسه فارسی ۰۰۱۲۳۴۵۶۷۹; pass'.'word: demo1234; postgres'.'://user:demo@db.example.com/app',
            'evidence_text' => 'در صفحه نخست راهنما آمده است؛ کلید '.'sk-'.str_repeat('a', 32),
        ]);
        $this->mockApprovedKnowledgeBundle($data);

        $this->mock(EditorAiAssistService::class, function ($mock) use ($data) {
            $mock->shouldReceive('assist')
                ->once()
                ->withArgs(function ($operation, $text, $context) use ($data) {
                    $this->assertSame('product.content.generate', $operation);
                    $this->assertStringContainsString('این فایل شامل راهنمای نصب', $text);
                    $this->assertStringContainsString('راهنمای نصب مرحله‌به‌مرحله', $text);
                    $this->assertStringContainsString('گزارش بینایی: بسته‌بندی آبی', $text);
                    $this->assertStringNotContainsString('RAW_PRIVATE_CHUNK_SENTINEL', $text);
                    $this->assertStringNotContainsString('private-file-bytes', $text);
                    $this->assertStringNotContainsString('private.pdf', $text);
                    $this->assertStringNotContainsString('owner@example.com', $text);
                    $this->assertStringNotContainsString('09121234567', $text);
                    $this->assertStringNotContainsString('sk-'.str_repeat('a', 32), $text);
                    $this->assertStringNotContainsString('DE89370400440532013000', $text);
                    $this->assertStringNotContainsString('4111111111111111', $text);
                    $this->assertStringNotContainsString('۴'.str_repeat('۱', 15), $text);
                    $this->assertStringNotContainsString('0012345679', $text);
                    $this->assertStringNotContainsString('۰۰۱۲۳۴۵۶۷۹', $text);
                    $this->assertStringNotContainsString('demo1234', $text);
                    $this->assertStringContainsString('[REDACTED]', $text);
                    $this->assertSame('gemini', $context['provider']);
                    $this->assertSame('external', $context['processing_mode']);

                    return true;
                })
                ->andReturn([
                    'result' => [
                        'title' => 'راهنمای نصب محصول',
                        'short_description' => 'راهنمای مرحله‌به‌مرحله نصب محصول',
                        'description' => 'این راهنما مراحل نصب را توضیح می‌دهد؛ تماس 09121234567.',
                        'seo_title' => 'راهنمای نصب محصول',
                        'seo_description' => 'راهنمای نصب محصول با مراحل روشن و گام‌به‌گام.',
                        'focus_keyword' => 'راهنمای نصب محصول',
                        'version' => '99.0',
                        'license_type' => 'مجوز تجاری',
                        'secondary_keywords' => ['آموزش نصب'],
                        'tags' => ['راهنما'],
                        'category_id' => (string) $data['category']->id,
                        'category_reason' => 'هم‌خوان با محتوای راهنما',
                        'selling_points' => ['آموزش گام‌به‌گام'],
                        'used_fact_ids' => [$data['fact']->id],
                        'used_source_ids' => ['file:'.$data['file']->id],
                        'field_evidence' => [
                            ['field' => 'title', 'fact_ids' => [$data['fact']->id], 'source_ids' => ['file:'.$data['file']->id]],
                            ['field' => 'short_description', 'fact_ids' => [$data['fact']->id], 'source_ids' => ['file:'.$data['file']->id]],
                            ['field' => 'description', 'fact_ids' => [$data['fact']->id], 'source_ids' => ['file:'.$data['file']->id]],
                            ['field' => 'seo_title', 'fact_ids' => [], 'source_ids' => ['product:existing']],
                            ['field' => 'seo_description', 'fact_ids' => [$data['fact']->id], 'source_ids' => ['file:'.$data['file']->id]],
                            ['field' => 'focus_keyword', 'fact_ids' => [$data['fact']->id], 'source_ids' => ['file:'.$data['file']->id]],
                            ['field' => 'tags', 'fact_ids' => [$data['fact']->id], 'source_ids' => ['file:'.$data['file']->id]],
                            ['field' => 'selling_points', 'fact_ids' => [$data['fact']->id], 'source_ids' => ['file:'.$data['file']->id]],
                            ['field' => 'category', 'fact_ids' => [$data['fact']->id], 'source_ids' => ['file:'.$data['file']->id]],
                        ],
                        'unknowns' => [],
                    ],
                    'ai' => [
                        'request_id' => 'test-request-id',
                        'model' => 'gemini-test',
                    ],
                ]);
        });

        $result = app(ProductContentGenerationService::class)->generate($data['admin'], $data['product']);

        $this->assertSame('راهنمای نصب محصول', $result['suggestions']['title']);
        $this->assertSame('', $result['suggestions']['version']);
        $this->assertSame('', $result['suggestions']['license_type']);
        $this->assertStringNotContainsString('09121234567', $result['suggestions']['description']);
        $this->assertStringContainsString('[REDACTED]', $result['suggestions']['description']);
        $this->assertSame((string) $data['category']->id, $result['suggestions']['category_id']);
        $this->assertSame([$data['fact']->id], $result['suggestions']['used_fact_ids']);
        $this->assertSame([$data['fact']->id], $result['suggestions']['field_evidence']['title']['fact_ids']);
        $this->assertSame(['file:'.$data['file']->id], $result['suggestions']['field_evidence']['title']['source_ids']);
        $this->assertSame('product:existing', $result['sources'][0]['source_id']);
        $this->assertSame($data['fact']->id, $result['sources'][1]['facts'][0]['id']);
        $this->assertNotEmpty($result['sources'][1]['file_name']);
        $this->assertSame('available', app(ProductContentGenerationService::class)->readiness($data['product'])['status']);
    }

    public function test_cloudflare_vision_completes_image_only_product_knowledge(): void
    {
        $data = $this->productWithKnowledge();
        $data['file']->update([
            'mime' => 'image/jpeg',
            'original_name' => 'cover.jpg',
        ]);

        $structure = (array) $data['document']->structure_json;
        $structure['inspection'] = [
            'detected_type' => 'image',
            'extracted_characters' => 0,
            'extraction_truncated' => false,
            'transcription_truncated' => false,
            'embedded_image_count' => 0,
            'visual_inventory_complete' => true,
            'visual_review_truncated' => false,
        ];
        $structure['completeness'] = [
            'extraction_complete' => true,
            'analysis_batches_complete' => true,
            'analysis_batch_count' => 0,
            'successful_analysis_batches' => 0,
        ];
        $structure['ai_review'] = [
            'provider_status' => ['cloudflare_vision' => 'completed'],
            'analysis_batch_count' => 0,
            'successful_analysis_batches' => 0,
            'summary' => 'تصویر جلد محصول بررسی شده است.',
            'findings' => [],
        ];
        $data['document']->update([
            'detected_type' => 'image',
            'processing_status' => 'completed',
            'page_count' => 1,
            'word_count' => 0,
            'character_count' => 0,
            'structure_json' => $structure,
        ]);
        $this->mockApprovedKnowledgeBundle($data, false, false);

        $readiness = app(ProductContentGenerationService::class)->readiness($data['product']->fresh());

        $this->assertSame('available', $readiness['status']);
    }

    public function test_supervisor_review_persists_metadata_fingerprint_and_required_check_scope(): void
    {
        $data = $this->productWithKnowledge();
        $product = $data['product'];
        $product->update(['metadata' => [
            'ai_supervisor' => [
                'enabled' => true,
                'checks' => ['content' => true, 'policy' => true],
            ],
        ]]);

        $supervisor = \Mockery::mock(ProductSupervisorClient::class);
        $supervisor->shouldReceive('configured')->once()->andReturn(true);
        $supervisor->shouldReceive('review')->once()->withArgs(function (array $snapshot): bool {
            $this->assertArrayHasKey('document_knowledge', $snapshot);
            $this->assertSame('محصول آزمایشی', $snapshot['title']);
            return true;
        })->andReturn([
            'review_id' => 'review-approved-1',
            'verdict' => 'approved',
            'score' => 98,
            'model' => 'supervisor-test',
        ]);

        $this->actingAs($data['admin']);
        app(AdminProductSupervisorController::class)->review(
            $product->fresh(),
            $supervisor,
            app(ProductSupervisorSnapshotBuilder::class)
        );

        $saved = $product->fresh();
        $review = (array) data_get($saved->metadata, 'ai_supervisor.last_review', []);
        $this->assertSame('approved', $review['verdict']);
        $this->assertSame(['content', 'policy'], $review['reviewed_checks']);
        $this->assertSame(64, strlen($review['metadata_snapshot_hash']));
        $this->assertTrue(app(ProductMetadataReviewGate::class)->check($saved)['approved']);
    }

    public function test_approved_bundle_hydration_avoids_eager_sql_chunk_fact_and_page_reads(): void
    {
        $data = $this->productWithKnowledge();

        $reader = \Mockery::mock(ProductKnowledgeBundleReader::class);
        $reader->shouldReceive('hydrateDocument')->twice()->andReturnUsing(function (StoreProductDocument $document): bool {
            $chunkText = 'BUNDLE_ONLY_CHUNK: validated bundle content';
            $document->setRelation('chunks', collect([
                new StoreProductDocumentChunk([
                    'document_id' => $document->id,
                    'chunk_index' => 0,
                    'chunk_type' => 'page',
                    'locator_json' => ['page' => 1],
                    'content_text' => $chunkText,
                    'content_sha256' => hash('sha256', $chunkText),
                ]),
            ]));
            $document->setRelation('facts', collect([
                new StoreProductDocumentFact([
                    'document_id' => $document->id,
                    'source_sha256' => $document->source_sha256,
                    'fact_type' => 'feature',
                    'fact_key' => 'bundle_fact',
                    'fact_value' => 'bundle_value',
                    'evidence_text' => 'evidence from approved bundle',
                    'locator_json' => ['page' => 1],
                    'verification_status' => 'evidence_backed',
                ]),
            ]));
            $document->setRelation('pages', collect());

            return true;
        });
        $this->app->instance(ProductKnowledgeBundleReader::class, $reader);

        $gate = \Mockery::mock(ProductMetadataReviewGate::class);
        $gate->shouldReceive('check')->twice()->andReturn(['approved' => true]);
        $gate->shouldReceive('checkKnowledge')->twice()->andReturn(['approved' => true]);
        $this->app->instance(ProductMetadataReviewGate::class, $gate);

        $service = app(ProductKnowledgeService::class);
        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();

        $service->contextForProduct($data['product']->fresh());
        $firstQueries = $connection->getQueryLog();

        $connection->flushQueryLog();
        $service->contentGenerationContext($data['product']->fresh());
        $secondQueries = $connection->getQueryLog();
        $connection->disableQueryLog();

        $queries = collect(array_merge($firstQueries, $secondQueries))
            ->pluck('query')
            ->implode("\n");

        $this->assertDoesNotMatchRegularExpression(
            '/store_product_document_(?:chunks|facts|pages)/i',
            $queries,
            'A validated bundle must hydrate these relations before SQL fallback is considered.'
        );
    }

    public function test_unapproved_product_metadata_is_hidden_from_normal_ai_context_but_visible_to_reviewer(): void
    {
        $data = $this->productWithKnowledge();
        $data['product']->update(['metadata' => []]);

        $knowledge = app(ProductKnowledgeService::class);
        $normalContext = $knowledge->contextForProduct($data['product']->fresh());
        $reviewContext = $knowledge->contextForProduct($data['product']->fresh(), 12000, false, true);
        $generationContext = $knowledge->contentGenerationContext($data['product']->fresh());

        $this->assertNull($normalContext['product_title']);
        $this->assertNull($normalContext['download_policy']);
        $this->assertSame('not_approved', $normalContext['product_metadata_status']);
        $this->assertSame('محصول آزمایشی', $reviewContext['product_title']);
        $this->assertSame('review_input', $reviewContext['product_metadata_status']);
        $this->assertSame('not_available', $generationContext['knowledge_status']);
        $this->assertSame([], $generationContext['product_context']);
        $this->assertContains('product_metadata_not_approved', collect($generationContext['reasons'])->pluck('code')->all());
    }

    public function test_product_metadata_review_requires_content_and_policy_checks(): void
    {
        $data = $this->productWithKnowledge();
        $this->approveProductMetadata($data['product'], ['content' => true]);

        $context = app(ProductKnowledgeService::class)->contentGenerationContext($data['product']->fresh());

        $this->assertSame('not_available', $context['knowledge_status']);
        $this->assertContains('product_metadata_review_scope_incomplete', collect($context['reasons'])->pluck('code')->all());
        $this->assertSame([], $context['product_context']);
    }

    public function test_product_metadata_changes_invalidate_the_reviewer_approval(): void
    {
        $data = $this->productWithKnowledge();
        $data['product']->update(['description' => 'توضیح تغییر یافته پس از بررسی']);

        $context = app(ProductKnowledgeService::class)->contentGenerationContext($data['product']->fresh());

        $this->assertSame('not_available', $context['knowledge_status']);
        $this->assertContains('product_metadata_review_stale', collect($context['reasons'])->pluck('code')->all());
        $this->assertSame([], $context['product_context']);
    }

    public function test_generation_rejects_required_fields_without_field_level_evidence(): void
    {
        $service = app(ProductContentGenerationService::class);
        $method = new \ReflectionMethod(ProductContentGenerationService::class, 'normalizeResult');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ai_product_content_invalid');

        $method->invoke($service, [
            'title' => 'عنوان بدون شاهد',
            'short_description' => 'معرفی بدون شاهد',
            'description' => 'توضیحات بدون شاهد',
            'seo_title' => 'عنوان SEO بدون شاهد',
            'seo_description' => 'توضیح SEO بدون شاهد',
            'focus_keyword' => 'کلیدواژه',
            'secondary_keywords' => [],
            'tags' => [],
            'category_id' => '',
            'category_reason' => '',
            'selling_points' => [],
            'used_fact_ids' => [],
            'used_source_ids' => [],
            'field_evidence' => [],
            'unknowns' => [],
        ], [], [], [], []);
    }

    public function test_generation_rejects_fact_citations_attributed_to_another_source(): void
    {
        $service = app(ProductContentGenerationService::class);
        $method = new \ReflectionMethod(ProductContentGenerationService::class, 'normalizeResult');
        $factIds = [41];
        $sourceIds = ['file:2'];
        $fieldEvidence = [];
        foreach (['title', 'short_description', 'description', 'seo_title', 'seo_description'] as $field) {
            $fieldEvidence[] = [
                'field' => $field,
                'fact_ids' => [41],
                'source_ids' => ['file:2'],
            ];
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ai_product_content_invalid');
        $method->invoke($service, [
            'title' => 'عنوان',
            'short_description' => 'معرفی',
            'description' => 'توضیحات',
            'seo_title' => 'عنوان SEO',
            'seo_description' => 'توضیح SEO',
            'focus_keyword' => '',
            'secondary_keywords' => [],
            'tags' => [],
            'category_id' => '',
            'category_reason' => '',
            'selling_points' => [],
            'used_fact_ids' => $factIds,
            'used_source_ids' => $sourceIds,
            'field_evidence' => $fieldEvidence,
            'unknowns' => [],
        ], [], $factIds, $sourceIds, [41 => 'file:1']);
    }

    public function test_saved_field_evidence_is_validated_against_the_current_knowledge_store(): void
    {
        $data = $this->productWithKnowledge();
        $this->mockApprovedKnowledgeBundle($data);
        $fields = [];
        foreach (['title', 'short_description', 'description', 'seo_title', 'seo_description'] as $field) {
            $fields[$field] = [
                'fact_ids' => [$data['fact']->id],
                'source_ids' => ['file:'.$data['file']->id],
            ];
        }

        $validated = app(ProductContentGenerationService::class)->validateFieldEvidence(
            $data['product'],
            json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );

        $this->assertSame([$data['fact']->id], $validated['description']['fact_ids']);
        $this->assertSame(['file:'.$data['file']->id], $validated['description']['source_ids']);
    }

    public function test_saved_field_evidence_rejects_a_source_that_does_not_own_the_fact(): void
    {
        $data = $this->productWithKnowledge();
        $this->mockApprovedKnowledgeBundle($data);
        $fields = [];
        foreach (['title', 'short_description', 'description', 'seo_title', 'seo_description'] as $field) {
            $fields[$field] = [
                'fact_ids' => [$data['fact']->id],
                'source_ids' => ['file:999999'],
            ];
        }

        $this->expectException(ValidationException::class);
        app(ProductContentGenerationService::class)->validateFieldEvidence(
            $data['product'],
            json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
        );
    }

    public function test_privacy_filter_removes_private_file_metadata_and_signed_urls(): void
    {
        $payload = app(ProductContentPrivacyFilter::class)->sanitize([
            'source' => [
                'original_name' => 'private-customer.pdf',
                'storage_path' => 'private/customer/123/file.pdf',
                'signed_url' => 'https://storage.example.test/file?token=secret-value',
                'facts' => [[
                    'value' => 'راهنمای نصب معتبر؛ https://bucket.example.test/file?X-Amz-Signature=private-signature-value',
                ]],
            ],
        ]);

        $this->assertArrayNotHasKey('original_name', $payload['source']);
        $this->assertArrayNotHasKey('storage_path', $payload['source']);
        $this->assertArrayNotHasKey('signed_url', $payload['source']);
        $this->assertStringContainsString('راهنمای نصب معتبر', $payload['source']['facts'][0]['value']);
        $this->assertStringNotContainsString('private-signature-value', $payload['source']['facts'][0]['value']);
        $this->assertStringNotContainsString('X-Amz-Signature', $payload['source']['facts'][0]['value']);
    }

    public function test_text_document_without_text_summary_or_facts_is_not_ready_even_if_visual_report_exists(): void
    {
        $data = $this->productWithKnowledge();
        $data['fact']->delete();
        $structure = (array) $data['document']->structure_json;
        $structure['ai_review']['summary'] = 'بررسی ساختاری فایل انجام شد؛ تحلیل معنایی کامل نیست.';
        $structure['ai_review']['media_reports']['visual'] = 'گزارش بینایی: بسته‌بندی آبی';
        $structure['ai_review']['provider_status']['groq_vision'] = 'completed';
        $structure['inspection']['embedded_image_count'] = 1;
        $structure['inspection']['visual_inventory_complete'] = true;
        $structure['inspection']['visual_review_truncated'] = false;
        $data['document']->update(['structure_json' => $structure]);

        $readiness = app(ProductContentGenerationService::class)->readiness($data['product']->fresh());

        $this->assertNotSame('available', $readiness['status']);
        $this->assertContains('knowledge_report_empty', collect($readiness['reasons'])->pluck('code')->all());
    }

    public function test_generation_rejects_a_document_whose_source_hash_is_stale(): void
    {
        $data = $this->productWithKnowledge();
        $readiness = app(ProductContentGenerationService::class)->readiness($data['product']);
        $data['file']->update(['sha256' => hash('sha256', 'replacement-file')]);
        $data['product']->refresh();

        $this->expectException(ValidationException::class);
        app(ProductContentGenerationService::class)->assertFreshProvenance(
            $data['product'],
            json_encode($readiness['source_fingerprints']),
            $readiness['source_signature']
        );
    }

    public function test_generation_is_blocked_until_document_processing_is_complete(): void
    {
        $data = $this->productWithKnowledge();
        $data['document']->update(['processing_status' => 'extracted']);

        $this->mock(EditorAiAssistService::class, function ($mock) {
            $mock->shouldNotReceive('assist');
        });
        $this->expectException(ValidationException::class);

        app(ProductContentGenerationService::class)->generate($data['admin'], $data['product']);
    }


    public function test_generation_is_blocked_when_mixed_document_images_are_not_reviewed(): void
    {
        $data = $this->productWithKnowledge();
        $structure = (array) $data['document']->structure_json;
        $structure['inspection']['embedded_image_count'] = 1;
        $structure['inspection']['visual_review_required'] = true;
        $structure['ai_review']['provider_status']['groq_vision'] = 'not_configured';
        $data['document']->update(['structure_json' => $structure]);

        $this->mock(EditorAiAssistService::class, function ($mock) {
            $mock->shouldNotReceive('assist');
        });
        $this->expectException(ValidationException::class);

        app(ProductContentGenerationService::class)->generate($data['admin'], $data['product']);
    }

    public function test_generation_is_blocked_when_audio_transcription_was_truncated(): void
    {
        $data = $this->productWithKnowledge();
        $data['document']->update(['detected_type' => 'audio']);
        $structure = (array) $data['document']->structure_json;
        $structure['inspection']['detected_type'] = 'audio';
        $structure['inspection']['transcription_truncated'] = true;
        $structure['ai_review']['provider_status']['groq_text'] = 'completed';
        $data['document']->update(['structure_json' => $structure]);

        $this->mock(EditorAiAssistService::class, function ($mock) {
            $mock->shouldNotReceive('assist');
        });
        $this->expectException(ValidationException::class);

        app(ProductContentGenerationService::class)->generate($data['admin'], $data['product']);
    }

    public function test_course_metadata_edits_invalidate_generated_provenance(): void
    {
        $category = StoreCategory::create(['name' => 'دوره‌های آموزشی', 'slug' => 'course-provenance', 'is_active' => true]);
        $product = StoreProduct::create([
            'category_id' => $category->id, 'title' => 'دوره آزمایشی', 'slug' => 'course-provenance-test',
            'sku' => 'COURSE-PROVENANCE-001', 'type' => 'course', 'price_rials' => 0, 'status' => 'draft',
        ]);
        $course = StoreCourse::create(['product_id' => $product->id, 'subtitle' => 'زیرعنوان اولیه', 'level' => 'beginner', 'language' => 'fa']);
        $section = StoreCourseSection::create(['course_id' => $course->id, 'title' => 'بخش نخست']);
        StoreCourseLesson::create([
            'section_id' => $section->id, 'title' => 'درس نخست', 'slug' => 'course-provenance-first-lesson',
            'lesson_type' => 'text', 'summary' => 'خلاصه درس نخست', 'content' => 'متن کامل و قابل استناد درس نخست دوره.',
            'is_published' => false,
        ]);

        $this->approveProductMetadata($product);
        $service = app(ProductContentGenerationService::class);
        $readiness = $service->readiness($product);
        $this->assertSame('available', $readiness['status']);
        $this->assertArrayHasKey('product:content', $readiness['source_fingerprints']);

        $course->update(['subtitle' => 'زیرعنوان تغییر یافته']);

        $this->expectException(ValidationException::class);
        $service->assertFreshProvenance(
            $product->fresh(),
            json_encode($readiness['source_fingerprints'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $readiness['source_signature']
        );
    }

    public function test_concurrent_product_content_edit_invalidates_generated_provenance(): void
    {
        $data = $this->productWithKnowledge();
        $service = app(ProductContentGenerationService::class);
        $readiness = $service->readiness($data['product']);

        $this->assertArrayHasKey('product:content', $readiness['source_fingerprints']);
        $data['product']->update(['title' => 'عنوانی که همکار هم‌زمان تغییر داده است']);

        $this->expectException(ValidationException::class);
        $service->assertFreshProvenance(
            $data['product']->fresh(),
            json_encode($readiness['source_fingerprints']),
            $readiness['source_signature']
        );
    }

}
