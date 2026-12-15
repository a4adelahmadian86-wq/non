<?php

namespace Tests\Feature;

use App\Jobs\GenerateProductDocumentAudio;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Models\StoreProductDocument;
use App\Models\StoreProductDocumentArtifact;
use App\Models\StoreProductDocumentChunk;
use App\Models\StoreProductFile;
use App\Models\StoreProductPreview;
use App\Services\ProductDocumentAudioService;
use App\Services\Storage\StorageManager;
use App\Services\ProductKnowledgeBundleReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GenerateProductDocumentAudioStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        foreach (StorageVolume::query()->pluck('id') as $id) {
            File::deleteDirectory(storage_path('app/storage-volumes/'.$id));
        }
        parent::tearDown();
    }

    public function test_generated_audio_is_managed_and_reader_preview_references_follow_it(): void
    {
        config([
            'services.document_audio.url' => 'https://document-audio.example.test/v1/synthesize',
            'services.document_audio.token' => 'test-token',
            'services.document_audio.voice_id' => 'farast-document-fa-male-37-v1',
        ]);

        $pcm = str_repeat("\0", 1600);
        $format = pack('vvVVvv', 1, 1, 16000, 32000, 2, 16);
        $wav = 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVEfmt '.pack('V', 16).$format.'data'.pack('V', strlen($pcm)).$pcm;
        Http::fake([
            'document-audio.example.test/*' => Http::response($wav, 200, ['Content-Type' => 'audio/wav']),
        ]);

        $category = StoreCategory::create([
            'name' => 'دسته آزمون صوت',
            'slug' => 'audio-storage-tests',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول آزمون صوت',
            'slug' => 'audio-storage-product',
            'sku' => 'AUDIO-STORAGE-TEST',
            'type' => 'digital_file',
            'price_rials' => 0,
            'status' => 'published',
            'published_at' => now(),
            'version' => '1.0',
        ]);
        $productFile = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => 1,
            'disk' => 'private',
            'path' => 'legacy/source.pdf',
            'original_name' => 'source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 256,
            'sha256' => hash('sha256', 'source'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);
        $document = StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $productFile->id,
            'source_sha256' => hash('sha256', 'source'),
            'processing_status' => 'completed',
        ]);
        $document->chunks()->create([
            'chunk_index' => 0,
            'chunk_type' => 'page_text',
            'locator_json' => ['page' => 1],
            'content_text' => 'متن آماده برای تولید صوت.',
            'content_sha256' => hash('sha256', 'متن آماده برای تولید صوت.'),
            'metadata_json' => [],
        ]);
        StoreProductDocumentArtifact::create([
            'document_id' => $document->id,
            'artifact_type' => 'audio_full_wav',
            'version' => 3,
            'disk' => 'private',
            'path' => 'legacy/old-audio.wav',
            'mime' => 'audio/wav',
            'size_bytes' => 128,
            'sha256' => hash('sha256', 'old-audio'),
            'metadata_json' => ['generated_once' => true],
        ]);
        $preview = StoreProductPreview::create([
            'product_id' => $product->id,
            'disk' => 'private',
            'path' => 'legacy/old-audio.wav',
            'mime' => 'audio/wav',
            'page_number' => 1,
            'kind' => 'reader_document',
            'access_level' => 'full',
            'watermarked' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $volume = StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Reader audio artifact volume',
            'driver' => 'local',
            'capacity_bytes' => 10485760,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);

        $job = new GenerateProductDocumentAudio($document->id);
        $bundleReader = \Mockery::mock(ProductKnowledgeBundleReader::class);
        $bundleReader->shouldReceive('hydrateDocument')->twice()->andReturnUsing(function (StoreProductDocument $hydratedDocument): bool {
            $chunkText = 'متن آماده برای تولید صوت.';
            $hydratedDocument->setRelation('chunks', collect([
                new StoreProductDocumentChunk([
                    'document_id' => $hydratedDocument->id,
                    'chunk_index' => 0,
                    'chunk_type' => 'page_text',
                    'locator_json' => ['page' => 1],
                    'content_text' => $chunkText,
                    'content_sha256' => hash('sha256', $chunkText),
                    'metadata_json' => [],
                ]),
            ]));

            return true;
        });
        $this->app->instance(ProductKnowledgeBundleReader::class, $bundleReader);

        $connection = DB::connection();
        $connection->enableQueryLog();
        $connection->flushQueryLog();
        $job->handle(app(ProductDocumentAudioService::class), app(StorageManager::class), $bundleReader);
        $audioQueries = $connection->getQueryLog();
        $connection->disableQueryLog();
        $this->assertDoesNotMatchRegularExpression(
            '/store_product_document_chunks/i',
            collect($audioQueries)->pluck('query')->implode("\n"),
            'Audio generation must use the already-hydrated bundle relation rather than eagerly reading SQL chunks.'
        );

        $artifact = $document->fresh()->artifacts()
            ->where('artifact_type', 'audio_full_wav')
            ->where('version', 3)
            ->firstOrFail();
        $managed = StorageManagedFile::query()
            ->where('source_type', StoreProductDocumentArtifact::class)
            ->where('source_id', $artifact->id)
            ->firstOrFail();
        $preview->refresh();

        // The fixture has no FARA provider alignment chunk, so these word intervals are estimates.
        $this->assertSame('estimated', data_get($artifact->metadata_json, 'segments.0.alignment_quality'));
        $this->assertNotEmpty(data_get($artifact->metadata_json, 'segments.0.words'));
        $this->assertSame('estimated_word_timing', data_get($artifact->metadata_json, 'granularity'));
        $this->assertSame('estimated_word_timing', data_get($document->fresh()->structure_json, 'audio.granularity'));
        $this->assertSame('estimated', data_get($preview->audio_timing, '0.alignment_quality'));

        // Re-running the job over an existing artifact must repair legacy overstated metadata.
        $legacyMetadata = (array) $artifact->metadata_json;
        $legacyMetadata['granularity'] = 'phoneme_aligned_sentence_word';
        $artifact->update(['metadata_json' => $legacyMetadata]);
        $document->update(['structure_json' => ['audio' => [
            'status' => 'completed',
            'granularity' => 'phoneme_aligned_sentence_word',
        ]]]);
        $job->handle(app(ProductDocumentAudioService::class), app(StorageManager::class), app(ProductKnowledgeBundleReader::class));
        $artifact->refresh();
        $this->assertSame('estimated_word_timing', data_get($artifact->metadata_json, 'granularity'));
        $this->assertSame('estimated_word_timing', data_get($document->fresh()->structure_json, 'audio.granularity'));

        $this->assertSame('storage_volume:'.$volume->id, $artifact->disk);
        $this->assertSame($artifact->path, $managed->file_key);
        $this->assertSame(false, data_get($managed->metadata, 'reference_pending'));
        $this->assertSame('active', $managed->status);
        $this->assertSame('storage_volume:'.$volume->id, $preview->disk);
        $this->assertSame($artifact->path, $preview->path);
        $this->assertSame('storage_volume:'.$volume->id, $preview->audio_disk);
        $this->assertSame($artifact->path, $preview->audio_path);
        $this->assertSame('audio/wav', $preview->audio_mime);
        $this->assertNotEmpty($preview->audio_timing);
        $this->assertTrue(app(StorageManager::class)->exists($artifact->disk, $artifact->path));
        $this->assertStringStartsWith('RIFF', app(StorageManager::class)->get($artifact->disk, $artifact->path));
        Http::assertSentCount(1);
    }

    public function test_audio_job_refuses_inactive_source_before_hydration_or_provider_access(): void
    {
        $category = StoreCategory::create([
            'name' => 'دسته صوت غیرفعال',
            'slug' => 'inactive-audio-source-tests',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول صوت غیرفعال',
            'slug' => 'inactive-audio-source-product',
            'sku' => 'INACTIVE-AUDIO-SOURCE',
            'type' => 'digital_file',
            'price_rials' => 0,
            'status' => 'published',
            'published_at' => now(),
            'version' => '1.0',
        ]);
        $sourceHash = hash('sha256', 'inactive source');
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => 1,
            'disk' => 'private',
            'path' => 'legacy/inactive-source.pdf',
            'original_name' => 'inactive-source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 15,
            'sha256' => $sourceHash,
            'is_primary' => true,
            'is_active' => false,
            'scan_status' => 'clean',
        ]);
        $document = StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $file->id,
            'source_sha256' => $sourceHash,
            'processing_status' => 'completed',
            'structure_json' => [],
        ]);

        $audioService = \Mockery::mock(ProductDocumentAudioService::class);
        $audioService->shouldNotReceive('configured');
        $bundleReader = \Mockery::mock(ProductKnowledgeBundleReader::class);
        $bundleReader->shouldNotReceive('hydrateDocument');
        $storage = \Mockery::mock(StorageManager::class);
        $storage->shouldNotReceive('exists');
        $storage->shouldNotReceive('storeContents');

        (new GenerateProductDocumentAudio($document->id))->handle($audioService, $storage, $bundleReader);

        $this->assertSame(
            'failed',
            data_get($document->fresh()->structure_json, 'audio.status')
        );
        $this->assertSame(
            'source_file_not_active_or_clean',
            data_get($document->fresh()->structure_json, 'audio.reason')
        );
    }

}
