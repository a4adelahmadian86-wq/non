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
use App\Services\Storage\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PublishProductKnowledgeBundleTest extends TestCase
{
    use RefreshDatabase;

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
            'detected_type' => 'txt',
            'structure_json' => [
                'ai_review' => [
                    'summary' => 'A reviewed factual summary',
                    'findings' => ['A source-grounded finding'],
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
                    'extracted_characters' => 40,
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

        $job = new PublishProductKnowledgeBundle((int) $document->id);
        $metadataReviewGate = app(ProductMetadataReviewGate::class);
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
        $bundlePayload = json_decode(gzdecode($bundleBytes), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($bundlePayload['product_metadata']);
        $this->assertSame($chunkText, $bundlePayload['chunks'][0]['content']);
        $this->assertSame(1, StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->count());

        $firstManagedId = (int) $bundleReference['managed_file_id'];
        $firstVersion = (int) $bundleReference['version'];
        $firstFingerprint = (string) $bundleReference['content_sha256'];

        // A retry hours later must reuse the same immutable bundle despite the
        // document's updated_at changing when its pointer was written.
        \Illuminate\Support\Carbon::setTestNow(now()->addHours(6));
        $job->handle(app(StorageManager::class), app(ProductMetadataReviewGate::class));

        $document->refresh();
        $retryPointer = (array) data_get($document->structure_json, 'knowledge_bundle', []);
        $this->assertSame(1, StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->count());
        $this->assertSame($firstManagedId, (int) $retryPointer['managed_file_id']);
        $this->assertSame($firstVersion, (int) $retryPointer['version']);
        $this->assertSame($firstFingerprint, (string) $retryPointer['content_sha256']);

        // The MySQL branch committed the test transaction to expose the claim to
        // another connection; explicitly remove every fixture before test teardown.
        StorageManagedFile::query()->where('source_module', 'ai-knowledge-bundle')->delete();
        StoreProductDocumentChunk::query()->where('document_id', $document->id)->delete();
        $document->delete();
        $file->delete();
        $product->delete();
        $category->delete();
        File::deleteDirectory(storage_path('app/storage-volumes/'.$iran->id));
        $iran->delete();
    }
}
