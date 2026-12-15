<?php

namespace Tests\Feature;

use App\Jobs\PublishProductKnowledgeBundle;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Models\StoreProductDocument;
use App\Models\StoreProductDocumentChunk;
use App\Models\StoreProductFile;
use App\Services\ProductMetadataReviewGate;
use App\Services\ProductSupervisorSnapshotBuilder;
use App\Services\Storage\StorageManager;
use App\Services\Storage\KnowledgeBundleCipher;
use App\Services\ProductKnowledgeBundleReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PublishProductKnowledgeBundleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['storage_management.knowledge.encryption_key' => str_repeat('a', 64)]);
    }

    protected function tearDown(): void
    {
        foreach (StorageVolume::query()->pluck('id') as $id) {
            File::deleteDirectory(storage_path('app/storage-volumes/'.$id));
        }
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_ProcessProductDocumentStorageTest_completed_and_reviewed_document_is_published_once_across_mysql_connections(): void
    {
        $iran = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Iran AI knowledge',
            'driver' => 'local',
            'capacity_bytes' => 10485760,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);

        $category = StoreCategory::create([
            'name' => 'Knowledge test',
            'slug' => 'knowledge-publish-test',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'Knowledge test product',
            'slug' => 'knowledge-publish-test-product',
            'sku' => 'KNOWLEDGE-PUBLISH-TEST',
            'type' => 'digital_file',
            'price_rials' => 0,
            'status' => 'published',
            'published_at' => now(),
            'version' => '1.0',
        ]);

        $sourceHash = hash('sha256', 'source-product-file-for-knowledge-publish');
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => 1,
            'disk' => 'private',
            'path' => 'knowledge-publish/source.txt',
            'original_name' => 'source.txt',
            'mime' => 'text/plain',
            'size_bytes' => 40,
            'sha256' => $sourceHash,
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);

        $document = StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $file->id,
            'source_sha256' => $sourceHash,
            'processing_status' => 'completed',
            'detected_type' => 'pdf',
            'structure_json' => [
                'ai_review' => [
                    'summary' => 'A reviewed factual summary',
                    'findings' => ['A source-grounded finding'],
                    'warnings' => ['No unsupported claims detected.'],
                    'media_reports' => ['visual' => 'A verified visual report.'],
                    'analysis_batch_count' => 1,
                    'successful_analysis_batches' => 1,
                    'provider_status' => [
                        'provider_broker_text' => 'completed',
                        'provider_broker_vision' => 'completed',
                    ],
                ],
                'completeness' => [
                    'extraction_complete' => true,
                    'analysis_batches_complete' => true,
                    'analysis_batch_count' => 1,
                    'successful_analysis_batches' => 1,
                ],
                'inspection' => [
                    'detected_type' => 'pdf',
                    'extracted_characters' => 40,
                    'embedded_image_count' => 1,
                    'visual_inventory_complete' => true,
                    'visual_review_truncated' => false,
                    'extraction_truncated' => false,
                ],
            ],
        ]);

        $chunkText = 'This is approved source-grounded product knowledge.';
        StoreProductDocumentChunk::create([
            'document_id' => $document->id,
            'chunk_index' => 0,
            'chunk_type' => 'text',
            'locator_json' => ['page' => 1],
            'content_text' => $chunkText,
            'content_sha256' => hash('sha256', $chunkText),
            'metadata_json' => [],
        ]);
        $document->facts()->create([
            'source_sha256' => $sourceHash,
            'fact_type' => 'specification',
            'fact_key' => 'reviewed_value',
            'fact_value' => 'verified',
            'evidence_text' => $chunkText,
            'locator_json' => ['page' => 1],
            'verification_status' => 'evidence_backed',
        ]);
        $document->pages()->create([
            'page_number' => 1,
            'page_kind' => 'pdf_page',
            'locator_key' => 'page:1',
            'locator_json' => ['page' => 1, 'reader_page' => 1, 'content_blocks' => [
                ['type' => 'paragraph', 'text' => 'Page evidence.'],
            ]],
            'content_text' => 'Page evidence.',
            'content_html' => '<section><p>Page evidence.</p></section>',
            'content_sha256' => hash('sha256', 'Page evidence.'),
            'has_extracted_text' => true,
        ]);

        $job = new PublishProductKnowledgeBundle((int) $document->id);
        $metadataReviewGate = app(ProductMetadataReviewGate::class);

        // Provider completion alone is not reviewer approval and must never publish.
        $job->handle(app(StorageManager::class), $metadataReviewGate);
        $this->assertSame(0, StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->count());
        $this->assertNull(data_get($document->fresh()->structure_json, 'knowledge_bundle'));

        // An approval based on a truncated 12,000-character review context is insufficient.
        $longKnowledgeText = str_repeat('unreviewed long-form knowledge ', 500);
        $longChunk = StoreProductDocumentChunk::create([
            'document_id' => $document->id,
            'chunk_index' => 1,
            'chunk_type' => 'text',
            'locator_json' => ['page' => 2],
            'content_text' => $longKnowledgeText,
            'content_sha256' => hash('sha256', $longKnowledgeText),
            'metadata_json' => [],
        ]);
        $this->approveKnowledgeSnapshot($product);
        $truncatedApproval = $metadataReviewGate->checkKnowledge($product->fresh());
        $this->assertFalse($truncatedApproval['approved'], json_encode($truncatedApproval));
        $job->handle(app(StorageManager::class), $metadataReviewGate);
        $this->assertSame(0, StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->count());
        $this->assertNull(data_get($document->fresh()->structure_json, 'knowledge_bundle'));
        $longChunk->delete();
        $this->approveKnowledgeSnapshot($product);

        // A verdict/hash without a durable reviewer identity is not an approval.
        $metadata = (array) $product->fresh()->metadata;
        $supervisorSettings = (array) data_get($metadata, 'ai_supervisor', []);
        $lastReview = (array) data_get($supervisorSettings, 'last_review', []);
        unset($lastReview['review_id']);
        $supervisorSettings['last_review'] = $lastReview;
        $metadata['ai_supervisor'] = $supervisorSettings;
        $product->update(['metadata' => $metadata]);
        $job->handle(app(StorageManager::class), $metadataReviewGate);
        $this->assertSame(0, StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->count());
        $this->assertNull(data_get($document->fresh()->structure_json, 'knowledge_bundle'));
        $this->approveKnowledgeSnapshot($product);
        $currentApproval = $metadataReviewGate->checkKnowledge($product->fresh());
        $this->assertTrue($currentApproval['approved'], json_encode($currentApproval));

        // Any change to the persisted document knowledge invalidates the reviewer snapshot.
        $staleChunkText = 'Changed after reviewer approval.';
        StoreProductDocumentChunk::query()->where('document_id', $document->id)->update([
            'content_text' => $staleChunkText,
            'content_sha256' => hash('sha256', $staleChunkText),
        ]);
        $staleApproval = $metadataReviewGate->checkKnowledge($product->fresh());
        $this->assertFalse($staleApproval['approved'], json_encode($staleApproval));
        $job->handle(app(StorageManager::class), $metadataReviewGate);
        $this->assertSame(0, StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->count());
        $this->assertNull(data_get($document->fresh()->structure_json, 'knowledge_bundle'));

        $this->approveKnowledgeSnapshot($product);
        $stagedContext = app(\App\Services\ProductKnowledgeService::class)->contextForProduct($product->fresh());
        $this->assertSame([], $stagedContext['sources'], 'AI consumers must not read SQL staging before a verified private bundle exists.');
        $this->assertSame(1, $document->chunks()->count(), 'The reviewer staging remains available until the bundle is published.');
        $currentApproval = $metadataReviewGate->checkKnowledge($product->fresh());
        $this->assertTrue($currentApproval['approved'], json_encode($currentApproval));
        $chunkText = $staleChunkText;
        $realStorage = app(StorageManager::class);
        $storage = \Mockery::mock($realStorage)->makePartial();
        $storage->shouldReceive('storeKnowledgeBundle')->once()->andReturnUsing(
            function (string $compressed, int $documentId, int $productId, int $version) use ($job, $storage, $metadataReviewGate, $realStorage): array {
                // Simulate a second worker reaching the storage boundary after the first
                // worker committed its reservation. In the MySQL audit job, switch the
                // second worker to a genuinely independent PDO connection so the test
                // verifies that the reservation is visible across database connections.
                if (DB::connection()->getDriverName() === 'mysql') {
                    $originalDefault = DB::getDefaultConnection();
                    $concurrentConnection = 'mysql_concurrent';
                    config([
                        'database.connections.'.$concurrentConnection => config('database.connections.'.$originalDefault),
                    ]);
                    // Commit the test's outer RefreshDatabase transaction so the
                    // reservation committed by the first worker is visible to the
                    // independent MySQL connection.
                    if (DB::connection($originalDefault)->transactionLevel() > 0) {
                        DB::connection($originalDefault)->commit();
                    }
                    DB::purge($concurrentConnection);
                    DB::setDefaultConnection($concurrentConnection);
                    try {
                        $job->handle($storage, $metadataReviewGate);
                    } finally {
                        DB::setDefaultConnection($originalDefault);
                        DB::purge($concurrentConnection);
                    }
                } else {
                    // SQLite remains the fast default for the broad feature suite.
                    $job->handle($storage, $metadataReviewGate);
                }

                return $realStorage->storeKnowledgeBundle($compressed, $documentId, $productId, $version);
            }
        );
        $job->handle($storage, $metadataReviewGate);

        $document->refresh();
        $bundleReference = (array) data_get($document->structure_json, 'knowledge_bundle', []);

        $this->assertSame($iran->id, StorageManagedFile::findOrFail($bundleReference['managed_file_id'])->storage_volume_id);
        $this->assertSame('iran_primary', StorageManagedFile::findOrFail($bundleReference['managed_file_id'])->drive_key);
        $this->assertSame('storage_volume:'.$iran->id, $bundleReference['disk']);
        $this->assertSame($sourceHash, $bundleReference['source_sha256']);
        $this->assertSame('active', $bundleReference['storage_status']);
        $bundleBytes = app(StorageManager::class)->get($bundleReference['disk'], $bundleReference['path']);
        $bundlePayload = json_decode(gzdecode(app(KnowledgeBundleCipher::class)->decrypt($bundleBytes)), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Knowledge test product', $bundlePayload['product_metadata']['title']);
        $this->assertSame('test-review-'.$product->id, $bundlePayload['review']['product_supervisor_review_id']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $bundlePayload['review']['product_supervisor_snapshot_sha256']);
        $this->assertSame('A verified visual report.', $bundlePayload['review']['media_reports']['visual']);
        $this->assertSame('No unsupported claims detected.', $bundlePayload['review']['warnings'][0]);
        $this->assertSame($chunkText, $bundlePayload['chunks'][0]['content']);
        $this->assertSame('verified', $bundlePayload['facts'][0]['value']);
        $this->assertSame('Page evidence.', $bundlePayload['pages'][0]['content']);
        $this->assertSame(0, $document->chunks()->count());
        $this->assertSame(0, $document->facts()->count());
        $this->assertSame(0, $document->pages()->count());
        $this->assertTrue((bool) data_get($document->fresh()->structure_json, 'knowledge_bundle.sql_staging_cleared'));
        $persistedReview = (array) data_get($document->fresh()->structure_json, 'ai_review', []);
        $this->assertArrayNotHasKey('summary', $persistedReview);
        $this->assertArrayNotHasKey('findings', $persistedReview);
        $this->assertArrayNotHasKey('media_reports', $persistedReview);
        $approvedContext = app(\App\Services\ProductKnowledgeService::class)->contextForProduct($product->fresh());
        $this->assertSame($chunkText, data_get($approvedContext, 'sources.0.chunks.0.content'));
        $this->assertSame('A verified visual report.', data_get($approvedContext, 'sources.0.media_reports.visual'));
        $this->assertSame(1, (int) data_get(StorageManagedFile::findOrFail($bundleReference['managed_file_id'])->metadata, 'knowledge_bundle_encryption_version'));
        $hydratedDocument = $document->fresh(['file', 'product']);
        $bundleReader = app(ProductKnowledgeBundleReader::class);
        $this->assertTrue($bundleReader->hydrateDocument($hydratedDocument));
        $this->assertSame($chunkText, $hydratedDocument->chunks->first()->content_text);

        // If an optional bundle helper is unavailable, the AI reader fails closed.
        // SQL staging has already been pruned, so it must not become a fallback source.
        $this->app->bind(\App\Services\Storage\KnowledgeBundleLocalCache::class, function (): never {
            throw new \RuntimeException('Optional knowledge cache is unavailable.');
        });
        $fallbackDocument = $document->fresh(['file', 'product']);
        $this->assertFalse($bundleReader->hydrateDocument($fallbackDocument, $currentApproval));
        $this->assertFalse($fallbackDocument->relationLoaded('chunks'));
        $this->assertSame(0, $fallbackDocument->chunks()->count());
        $this->assertSame([], app(\App\Services\ProductKnowledgeService::class)->contextForProduct($product->fresh())['sources']);
        $this->app->instance(
            \App\Services\Storage\KnowledgeBundleLocalCache::class,
            new \App\Services\Storage\KnowledgeBundleLocalCache()
        );

        $this->app->bind(\App\Services\Storage\KnowledgeBundleCipher::class, function (): never {
            throw new \Illuminate\Contracts\Container\BindingResolutionException(
                'Target class [App\Services\Storage\KnowledgeBundleCipher] does not exist.'
            );
        });
        $cipherFallbackDocument = $document->fresh(['file', 'product']);
        $this->assertFalse($bundleReader->hydrateDocument($cipherFallbackDocument, $currentApproval));
        $this->assertFalse($cipherFallbackDocument->relationLoaded('chunks'));
        $this->assertSame(0, $cipherFallbackDocument->chunks()->count());
        $this->app->instance(
            \App\Services\Storage\KnowledgeBundleCipher::class,
            new \App\Services\Storage\KnowledgeBundleCipher()
        );

        $this->assertSame('verified', $hydratedDocument->facts->first()->fact_value);
        $this->assertSame('Page evidence.', $hydratedDocument->pages->first()->content_text);
        $this->assertSame('A verified visual report.', data_get($hydratedDocument->structure_json, 'ai_review.media_reports.visual'));

        // A second read must use the checksum-verified encrypted local cache,
        // not fetch the same object again from the authoritative storage volume.
        $managedBundle = StorageManagedFile::findOrFail((int) $bundleReference['managed_file_id']);
        $localObjectPath = \App\Services\Storage\StoragePath::localVolumePath($iran, $managedBundle->file_key);
        $this->assertFileExists($localObjectPath);
        $this->assertTrue(unlink($localObjectPath));
        $cachedDocument = $document->fresh(['file', 'product']);
        $this->assertTrue($bundleReader->hydrateDocument($cachedDocument));
        $this->assertSame($chunkText, $cachedDocument->chunks->first()->content_text);
        $this->assertFileDoesNotExist($localObjectPath);
        $this->assertTrue(is_dir(dirname($localObjectPath)) || mkdir(dirname($localObjectPath), 0750, true));
        $this->assertSame(strlen($bundleBytes), file_put_contents($localObjectPath, $bundleBytes));
        $this->assertSame(1, StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->count());

        $firstManagedId = (int) $bundleReference['managed_file_id'];
        $firstVersion = (int) $bundleReference['version'];
        $firstFingerprint = (string) $bundleReference['content_sha256'];

        // Re-review after metadata changes must read the old approved bundle from Arvan,
        // not depend on the SQL staging rows that were pruned after publication.
        $product->update(['description' => 'Updated product description requiring a fresh review.']);
        $this->assertFalse($metadataReviewGate->checkKnowledge($product->fresh())['approved']);
        $reviewSettings = (array) data_get($product->fresh()->metadata, 'ai_supervisor', []);
        $reReviewSnapshot = app(ProductSupervisorSnapshotBuilder::class)->buildReviewSnapshot($product->fresh(), $reviewSettings);
        $this->assertSame($chunkText, data_get($reReviewSnapshot, 'document_knowledge.sources.0.chunks.0.content'));
        $this->approveKnowledgeSnapshot($product);
        $this->assertTrue($metadataReviewGate->checkKnowledge($product->fresh())['approved']);
        $job->handle(app(StorageManager::class), $metadataReviewGate);
        $document->refresh();
        $bundleReference = (array) data_get($document->structure_json, 'knowledge_bundle', []);
        $this->assertGreaterThan($firstVersion, (int) $bundleReference['version']);
        $this->assertSame(0, $document->chunks()->count());
        $this->assertSame(0, $document->facts()->count());
        $this->assertSame(0, $document->pages()->count());
        $firstManagedId = (int) $bundleReference['managed_file_id'];
        $firstVersion = (int) $bundleReference['version'];
        $firstFingerprint = (string) $bundleReference['content_sha256'];

        // A retry hours later must reuse the same immutable bundle despite the
        // document's updated_at changing when its pointer was written.
        \Illuminate\Support\Carbon::setTestNow(now()->addHours(6));
        $job->handle(app(StorageManager::class), app(ProductMetadataReviewGate::class));

        $document->refresh();
        $retryPointer = (array) data_get($document->structure_json, 'knowledge_bundle', []);
        $this->assertSame(2, StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->count());
        $this->assertSame($firstManagedId, (int) $retryPointer['managed_file_id']);
        $this->assertSame($firstVersion, (int) $retryPointer['version']);
        $this->assertSame($firstFingerprint, (string) $retryPointer['content_sha256']);

        // Reproduce a publisher that resumes after its reservation expires while a
        // newer publisher reuses the same immutable managed object and activates it.
        $raceProduct = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'Stale publisher race product',
            'slug' => 'stale-publisher-race-product',
            'sku' => 'STALE-PUBLISHER-RACE-TEST',
            'type' => 'digital_file',
            'price_rials' => 0,
            'status' => 'published',
            'published_at' => now(),
            'version' => '1.0',
        ]);
        $raceSourceHash = hash('sha256', 'source-product-file-for-stale-publisher-race');
        $raceFile = StoreProductFile::create([
            'product_id' => $raceProduct->id,
            'purpose' => 'product_download',
            'version' => 1,
            'disk' => 'private',
            'path' => 'stale-publisher-race/source.txt',
            'original_name' => 'source.txt',
            'mime' => 'text/plain',
            'size_bytes' => 42,
            'sha256' => $raceSourceHash,
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);
        $raceDocument = StoreProductDocument::create([
            'product_id' => $raceProduct->id,
            'product_file_id' => $raceFile->id,
            'source_sha256' => $raceSourceHash,
            'processing_status' => 'completed',
            'detected_type' => 'txt',
            'structure_json' => [
                'ai_review' => [
                    'summary' => 'Reviewed race summary',
                    'findings' => ['A verified race finding'],
                    'analysis_batch_count' => 1,
                    'successful_analysis_batches' => 1,
                    'provider_status' => ['gemini' => 'completed'],
                ],
                'completeness' => [
                    'extraction_complete' => true,
                    'analysis_batches_complete' => true,
                    'analysis_batch_count' => 1,
                    'successful_analysis_batches' => 1,
                ],
                'inspection' => [
                    'detected_type' => 'txt',
                    'extracted_characters' => 42,
                    'extraction_truncated' => false,
                ],
            ],
        ]);
        $raceChunkText = 'Reviewed knowledge for stale publisher race.';
        StoreProductDocumentChunk::create([
            'document_id' => $raceDocument->id,
            'chunk_index' => 0,
            'chunk_type' => 'text',
            'locator_json' => ['page' => 1],
            'content_text' => $raceChunkText,
            'content_sha256' => hash('sha256', $raceChunkText),
            'metadata_json' => [],
        ]);

        $this->approveKnowledgeSnapshot($raceProduct);

        $raceJob = new PublishProductKnowledgeBundle((int) $raceDocument->id);
        $raceStorage = \Mockery::mock($realStorage)->makePartial();
        $raceStorage->shouldReceive('storeKnowledgeBundle')->once()->andReturnUsing(
            function (string $compressed, int $documentId, int $productId, int $version) use ($realStorage, $raceJob, $metadataReviewGate, $raceDocument): array {
                $stored = $realStorage->storeKnowledgeBundle($compressed, $documentId, $productId, $version);

                $fresh = $raceDocument->fresh();
                $structure = (array) $fresh->structure_json;
                $claim = (array) data_get($structure, 'knowledge_bundle_publication_claim', []);
                $claim['claimed_at'] = now()->subMinutes(11)->toIso8601String();
                $structure['knowledge_bundle_publication_claim'] = $claim;
                $fresh->update(['structure_json' => $structure]);

                // The second publisher takes over the expired claim, reuses the
                // already-written bundle, and commits the document pointer.
                $raceJob->handle($realStorage, $metadataReviewGate);

                return $stored;
            }
        );
        $raceJob->handle($raceStorage, $metadataReviewGate);

        $raceDocument->refresh();
        $racePointer = (array) data_get($raceDocument->structure_json, 'knowledge_bundle', []);
        $raceManaged = StorageManagedFile::findOrFail((int) $racePointer['managed_file_id']);
        $this->assertSame(1, StorageManagedFile::query()
            ->where('source_module', 'ai-knowledge-bundle')
            ->where('source_id', $raceDocument->id)
            ->count());
        $this->assertSame('active', $raceManaged->status);
        $this->assertFalse((bool) data_get($raceManaged->metadata, 'reference_pending', false));
        $this->assertSame($raceManaged->id, (int) $racePointer['managed_file_id']);

        // The MySQL branch committed the test transaction to expose the claim to
        // another connection; explicitly remove every fixture before test teardown.
        StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->delete();
        StoreProductDocumentChunk::query()->where('document_id', $raceDocument->id)->delete();
        StoreProductDocumentChunk::query()->where('document_id', $document->id)->delete();
        $raceDocument->delete();
        $raceFile->delete();
        $raceProduct->delete();
        $document->delete();
        $file->delete();
        $product->delete();
        $category->delete();
        File::deleteDirectory(storage_path('app/storage-volumes/'.$iran->id));
        $iran->delete();
    }

    private function approveKnowledgeSnapshot(StoreProduct $product): void
    {
        $settings = [
            'enabled' => true,
            'checks' => ['content' => true, 'policy' => true],
        ];
        ksort($settings['checks']);
        $metadata = (array) $product->metadata;
        $builder = app(ProductSupervisorSnapshotBuilder::class);
        $snapshot = $builder->buildReviewSnapshot($product->fresh(), $settings);
        $metadataSnapshot = ProductSupervisorSnapshotBuilder::buildMetadataSnapshot($product->fresh(), $settings);
        $settings['last_review'] = [
            'review_id' => 'test-review-'.$product->id,
            'verdict' => 'approved',
            'reviewed_checks' => ['content', 'policy'],
            'metadata_snapshot_hash' => ProductSupervisorSnapshotBuilder::fingerprintMetadata($metadataSnapshot),
            'snapshot_hash' => $builder->fingerprint($snapshot),
        ];
        $metadata['ai_supervisor'] = $settings;
        $product->update(['metadata' => $metadata]);

        // Simulate MySQL JSON key-order normalization without invalidating the approval.
        $reorderedMetadata = (array) $product->fresh()->metadata;
        $reorderedSettings = (array) data_get($reorderedMetadata, 'ai_supervisor', []);
        $reorderedSettings['checks'] = array_reverse((array) ($reorderedSettings['checks'] ?? []), true);
        $reorderedMetadata['ai_supervisor'] = $reorderedSettings;
        $product->update(['metadata' => $reorderedMetadata]);

        $persisted = $product->fresh();
        $persistedSettings = (array) data_get($persisted->metadata, 'ai_supervisor', []);
        $persistedSettings['checks'] = (array) ($persistedSettings['checks'] ?? []);
        ksort($persistedSettings['checks']);
        $storedMetadataHash = (string) data_get($persistedSettings, 'last_review.metadata_snapshot_hash', '');
        $currentMetadataSnapshot = ProductSupervisorSnapshotBuilder::buildMetadataSnapshot($persisted, $persistedSettings);
        $currentMetadataHash = ProductSupervisorSnapshotBuilder::fingerprintMetadata($currentMetadataSnapshot);
        $this->assertSame($storedMetadataHash, $currentMetadataHash, json_encode([
            'stored_metadata_hash' => $storedMetadataHash,
            'current_metadata_hash' => $currentMetadataHash,
            'stored_settings' => $persistedSettings,
            'initial_metadata_snapshot' => $metadataSnapshot,
            'current_snapshot' => $currentMetadataSnapshot,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
