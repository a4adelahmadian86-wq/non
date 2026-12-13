<?php

namespace Tests\Feature;

use App\Http\Controllers\ManagedStoragePublicController;
use App\Jobs\PublishProductKnowledgeBundle;
use App\Models\StorageManagedFile;
use App\Models\StorageBackupRun;
use App\Models\StorageVolume;
use App\Models\StoreProductFile;
use App\Models\StoreProductDocument;
use App\Models\StoreProductDocumentChunk;
use App\Models\StoreProduct;
use App\Models\StoreCategory;
use App\Models\User;
use App\Services\Storage\StorageManager;
use App\Services\Storage\KnowledgeBundleCipher;
use App\Services\ProductSupervisorSnapshotBuilder;
use App\Services\ProductMetadataReviewGate;
use App\Services\Storage\S3CompatibleAdapter;
use App\Services\Storage\StorageTransferService;
use App\Services\StorageConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StorageCoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['storage_management.knowledge.encryption_key' => str_repeat('a', 64)]);
    }

    protected function tearDown(): void
    {
        foreach (StorageVolume::query()->pluck('id') as $id) File::deleteDirectory(storage_path('app/storage-volumes/'.$id));
        parent::tearDown();
    }

    public function test_only_validated_knowledge_bundle_uses_iran_primary_volume(): void
    {
        $iran = StorageVolume::create([
            'drive_key' => 'iran_primary', 'name' => 'Iran AI knowledge', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $foreign = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Foreign', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $iranProduct = StorageVolume::create([
            'drive_key' => 'iran_product_primary', 'name' => 'Iran product assets', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);

        $category = StoreCategory::create([
            'name' => 'دسته دانش آزمون',
            'slug' => 'knowledge-bundle-storage-tests',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول دانش آزمون',
            'slug' => 'knowledge-bundle-storage-product',
            'sku' => 'KNOWLEDGE-BUNDLE-STORAGE',
            'type' => 'digital_file',
            'price_rials' => 0,
            'status' => 'published',
            'published_at' => now(),
            'version' => '1.0',
        ]);
        $sourceHash = hash('sha256', 'source-product-file-not-uploaded');
        $productFile = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => 1,
            'disk' => 'private',
            'path' => 'knowledge-test/source.pdf',
            'original_name' => 'source.txt',
            'mime' => 'text/plain',
            'size_bytes' => strlen('source-product-file-not-uploaded'),
            'sha256' => $sourceHash,
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);
        $document = StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $productFile->id,
            'source_sha256' => $sourceHash,
            'processing_status' => 'completed',
            'detected_type' => 'txt',
            'structure_json' => [
                'ai_review' => [
                    'summary' => 'approved derived knowledge',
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
                    'extracted_characters' => 30,
                    'extraction_truncated' => false,
                ],
            ],
        ]);
        StoreProductDocumentChunk::create([
            'document_id' => $document->id,
            'chunk_index' => 0,
            'chunk_type' => 'text',
            'locator_json' => ['page' => 1],
            'content_text' => 'approved derived knowledge',
            'content_sha256' => hash('sha256', 'approved derived knowledge'),
            'metadata_json' => [],
        ]);

        $approval = $this->approveKnowledgeSnapshot($product);
        $bundlePayload = [
            'schema_version' => 1,
            'bundle_version' => 1,
            'document_id' => $document->id,
            'product_id' => $product->id,
            'source_file_id' => $productFile->id,
            'source_sha256' => $sourceHash,
            'review' => [
                'semantic_review_complete' => true,
                'extraction_complete' => true,
                'product_supervisor_review_id' => $approval['review_id'],
                'product_supervisor_snapshot_sha256' => $approval['snapshot_sha256'],
            ],
            'chunks' => [['content' => 'approved derived knowledge', 'content_sha256' => hash('sha256', 'approved derived knowledge'), 'locator' => []]],
            'facts' => [],
            'pages' => [],
        ];
        $fingerprintPayload = $bundlePayload;
        unset($fingerprintPayload['bundle_version']);
        $bundlePayload['content_sha256'] = hash('sha256', json_encode($fingerprintPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $bundle = gzencode(json_encode($bundlePayload, JSON_THROW_ON_ERROR));

        $spoofed = app(StorageManager::class)->storeContents(
            $bundle,
            'document-'.$document->id.'-v1.json.gz',
            'application/gzip',
            StorageManager::CRITICAL,
            'ai-knowledge-bundle',
            \App\Models\StoreProductDocument::class,
            (int) $document->id,
            (int) $product->id,
            'private'
        );
        $this->assertSame($iranProduct->id, $spoofed['volume_id']);
        $this->assertSame('iran_product_primary', StorageManagedFile::findOrFail($spoofed['managed_file_id'])->drive_key);
        app(StorageManager::class)->delete($spoofed['disk'], $spoofed['path']);

        $legacyProductAsset = StorageManagedFile::create([
            'storage_volume_id' => $iran->id,
            'drive_key' => 'iran_primary',
            'file_key' => 'store-product-file/legacy-product.pdf',
            'file_key_hash' => hash('sha256', 'store-product-file/legacy-product.pdf'),
            'original_name' => 'legacy-product.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 100,
            'checksum' => hash('sha256', 'legacy-product'),
            'classification' => 'critical',
            'source_module' => 'store-product-file',
            'product_id' => 77,
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => ['disk' => 'storage_volume:'.$iran->id],
        ]);
        try {
            app(StorageManager::class)->storeKnowledgeBundle($bundle, (int) $document->id, (int) $product->id, 1);
            $this->fail('Knowledge bundle must not be written while a legacy product object remains on Iran.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('فایل‌های محصول قدیمی', $exception->getMessage());
        }
        $legacyProductAsset->update(['status' => 'deleted']);

        $approval = $this->approveKnowledgeSnapshot($product);
        $bundlePayload['review']['product_supervisor_review_id'] = $approval['review_id'];
        $bundlePayload['review']['product_supervisor_snapshot_sha256'] = $approval['snapshot_sha256'];
        $fingerprintPayload = $bundlePayload;
        unset($fingerprintPayload['bundle_version'], $fingerprintPayload['content_sha256']);
        $bundlePayload['content_sha256'] = hash('sha256', json_encode($fingerprintPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $bundle = gzencode(json_encode($bundlePayload, JSON_THROW_ON_ERROR));

        $stored = app(StorageManager::class)->storeKnowledgeBundle($bundle, (int) $document->id, (int) $product->id, 1);

        $this->assertSame($iran->id, $stored['volume_id']);
        $this->assertNotSame($foreign->id, $stored['volume_id']);
        $this->assertDatabaseHas('storage_managed_files', [
            'id' => $stored['managed_file_id'],
            'drive_key' => 'iran_primary',
            'source_module' => 'ai-knowledge-bundle',
            'product_id' => $product->id,
            'visibility' => 'private',
        ]);
        $this->assertSame($bundle, app(KnowledgeBundleCipher::class)->decrypt(app(StorageManager::class)->get($stored['disk'], $stored['path'])));
    }

    public function test_product_assets_are_routed_to_iran_product_storage_even_when_critical_is_requested(): void
    {
        $foreign = StorageVolume::create([
            'drive_key' => 'iran_product_primary', 'name' => 'Iran product assets', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $iran = StorageVolume::create([
            'drive_key' => 'iran_primary', 'name' => 'Iran knowledge only', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);

        $cases = [
            ['store-product-file', \App\Models\StoreProductFile::class],
            ['store-product-artifact', \App\Models\StoreProductDocumentArtifact::class],
            ['store-cover', \App\Models\StoreProduct::class],
            ['store-product-image', \App\Models\StoreProductImage::class],
            ['other-product-preview', \App\Models\StoreProductPreview::class],
        ];

        foreach ($cases as [$sourceModule, $sourceType]) {
            $stored = app(StorageManager::class)->storeUploadedFile(
                UploadedFile::fake()->createWithContent('product-asset.bin', 'must-stay-on-iran-product-drive'),
                StorageManager::CRITICAL,
                $sourceModule,
                $sourceType,
                null,
                42
            );

            $this->assertSame($foreign->id, $stored['volume_id']);
            $this->assertDatabaseHas('storage_managed_files', [
                'id' => $stored['managed_file_id'],
                'drive_key' => 'iran_product_primary',
                'product_id' => 42,
                'classification' => 'non_critical',
            ]);
        }

        $this->assertSame(0, $iran->fresh()->object_count);
    }

    public function test_public_product_assets_are_served_from_iran_product_managed_storage(): void
    {
        StorageVolume::create([
            'drive_key' => 'iran_product_primary', 'name' => 'Iran public product assets', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);

        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pV8AAAAASUVORK5CYII=', true);
        $stored = app(StorageManager::class)->storeContents(
            $bytes,
            'product-42-cover.png',
            'image/png',
            StorageManager::NON_CRITICAL,
            'store-cover',
            \App\Models\StoreProduct::class,
            42,
            42,
            'public'
        );

        $file = StorageManagedFile::findOrFail($stored['managed_file_id']);
        $response = app(ManagedStoragePublicController::class)->show($file, app(StorageManager::class));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($bytes, $response->getContent());
        $this->assertSame('iran_product_primary', $file->drive_key);
    }

    public function test_active_legacy_product_image_in_local_private_storage_remains_publicly_available(): void
    {
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pV8AAAAASUVORK5CYII=', true);
        $key = 'legacy-product-assets/cover.png';
        Storage::disk('private')->put($key, $bytes);

        $file = StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'iran_primary',
            'file_key' => $key,
            'file_key_hash' => hash('sha256', $key),
            'original_name' => 'legacy-cover.png',
            'mime' => 'image/png',
            'size_bytes' => strlen($bytes),
            'checksum' => hash('sha256', $bytes),
            'classification' => 'critical',
            'source_module' => 'store-cover',
            'source_type' => \App\Models\StoreProduct::class,
            'source_id' => 42,
            'product_id' => 42,
            'visibility' => 'public',
            'status' => 'active',
            'metadata' => ['disk' => 'private'],
        ]);

        $response = app(ManagedStoragePublicController::class)->show($file, app(StorageManager::class));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($bytes, $response->getContent());
    }

    public function test_active_legacy_product_image_on_arvan_is_never_served(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-thr-at1',
            'endpoint' => 'https://s3.ir-thr-at1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => [],
            'capacity_bytes' => 10485760,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);
        $file = StorageManagedFile::create([
            'storage_volume_id' => $volume->id,
            'drive_key' => 'iran_primary',
            'file_key' => 'legacy-product-assets/arvan-cover.png',
            'file_key_hash' => hash('sha256', 'legacy-product-assets/arvan-cover.png'),
            'original_name' => 'arvan-cover.png',
            'mime' => 'image/png',
            'size_bytes' => 100,
            'checksum' => hash('sha256', 'legacy-product-image'),
            'classification' => 'critical',
            'source_module' => 'store-cover',
            'source_type' => \App\Models\StoreProduct::class,
            'source_id' => 42,
            'product_id' => 42,
            'visibility' => 'public',
            'status' => 'active',
            'metadata' => ['disk' => 'storage_volume:'.$volume->id],
        ]);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(ManagedStoragePublicController::class)->show($file, app(StorageManager::class));
    }

    private function approveKnowledgeSnapshot(StoreProduct $product): array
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
            'review_id' => 'storage-test-review-'.$product->id,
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
            'current_snapshot' => $currentMetadataSnapshot,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return app(ProductMetadataReviewGate::class)->checkKnowledge($product->fresh());
    }

    public function test_private_critical_uploads_stay_on_local_private_storage(): void
    {
        StorageVolume::create([
            'drive_key' => 'iran_primary', 'name' => 'Iran knowledge', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);

        $stored = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('critical.txt', 'private-only'),
            StorageManager::CRITICAL,
            'sensitive-private-module'
        );

        $this->assertNull($stored['volume_id']);
        $this->assertSame('private', $stored['disk']);
        $this->assertSame('active', $stored['status']);
        $this->assertSame('local_private', StorageManagedFile::findOrFail($stored['managed_file_id'])->drive_key);
        $this->assertSame('private-only', app(StorageManager::class)->get($stored['disk'], $stored['path']));
    }

    public function test_non_critical_uploads_use_foreign_volume(): void
    {
        $foreign = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Foreign', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);

        $stored = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('editor.txt', 'foreign-preferred'),
            StorageManager::NON_CRITICAL,
            'editor'
        );

        $this->assertSame($foreign->id, $stored['volume_id']);
        $this->assertSame('foreign-preferred', app(StorageManager::class)->get($stored['disk'], $stored['path']));
    }

    public function test_uploads_are_staged_locally_when_no_remote_target_is_healthy(): void
    {
        $stored = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('staged.txt', 'keep-me'),
            StorageManager::NON_CRITICAL,
            'test'
        );

        $this->assertNull($stored['volume_id']);
        $this->assertSame('private', $stored['disk']);
        $this->assertSame('pending_transfer', $stored['status']);
        $this->assertTrue(app(StorageManager::class)->exists($stored['disk'], $stored['path']));
        $this->assertDatabaseHas('storage_managed_files', [
            'id' => $stored['managed_file_id'],
            'status' => 'pending_transfer',
            'storage_volume_id' => null,
        ]);
    }

    public function test_managed_deletes_are_deferred_until_backup_snapshot_finishes(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Iran', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $storage = app(StorageManager::class);
        $stored = $storage->storeUploadedFile(
            UploadedFile::fake()->createWithContent('deferred.txt', 'keep-until-snapshot'),
            StorageManager::NON_CRITICAL,
            'test'
        );
        $lock = StorageBackupRun::create([
            'backup_type' => 'weekly', 'source_name' => 'snapshot_lock',
            'status' => 'running', 'started_at' => now(),
        ]);

        $storage->delete($stored['disk'], $stored['path']);
        $this->assertTrue($storage->exists($stored['disk'], $stored['path']));
        $this->assertDatabaseHas('storage_managed_files', ['id' => $stored['managed_file_id'], 'status' => 'delete_pending']);

        $lock->update(['status' => 'completed', 'completed_at' => now()]);
        $this->assertSame(1, $storage->cleanupDeferredDeletes());
        $this->assertFalse($storage->exists($stored['disk'], $stored['path']));
        $volume->refresh();
        $this->assertSame(0, $volume->used_bytes);
        $this->assertSame(0, $volume->object_count);
    }

    public function test_deleting_a_staged_file_does_not_require_a_volume_relation(): void
    {
        $storage = app(StorageManager::class);
        $stored = $storage->storeUploadedFile(
            UploadedFile::fake()->createWithContent('staged-delete.txt', 'staged'),
            StorageManager::NON_CRITICAL,
            'test'
        );

        $storage->delete($stored['disk'], $stored['path']);
        $this->assertFalse($storage->exists($stored['disk'], $stored['path']));
        $this->assertDatabaseHas('storage_managed_files', ['id' => $stored['managed_file_id'], 'status' => 'deleted']);
    }

    public function test_deleting_a_managed_file_releases_volume_usage_and_object_count(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Iran', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $storage = app(StorageManager::class);
        $stored = $storage->storeUploadedFile(
            UploadedFile::fake()->createWithContent('delete.txt', 'delete-me'),
            StorageManager::NON_CRITICAL,
            'test'
        );

        $volume->refresh();
        $this->assertSame(9, $volume->used_bytes);
        $this->assertSame(1, $volume->object_count);

        $storage->delete($stored['disk'], $stored['path']);
        $volume->refresh();

        $this->assertSame(0, $volume->used_bytes);
        $this->assertSame(0, $volume->object_count);
        $this->assertDatabaseHas('storage_managed_files', ['id' => $stored['managed_file_id'], 'status' => 'deleted']);
    }
    public function test_upload_fails_over_to_the_next_healthy_volume_in_the_same_drive(): void
    {
        $failed = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Unavailable S3', 'driver' => 's3',
            'endpoint' => 'https://storage.invalid.example', 'bucket' => 'bucket',
            'credentials' => ['key' => 'key', 'secret' => 'secret'],
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $iran = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Iran fallback', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 2,
        ]);

        $adapter = \Mockery::mock(\App\Services\Storage\S3CompatibleAdapter::class);
        $adapter->shouldReceive('putFile')->once()->andThrow(new \RuntimeException('provider unavailable'));
        $adapter->shouldReceive('delete')->zeroOrMoreTimes();
        app()->instance(\App\Services\Storage\S3CompatibleAdapter::class, $adapter);
        app()->forgetInstance(StorageManager::class);

        $stored = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('critical-failover.txt', 'keep-in-iran'),
            StorageManager::NON_CRITICAL,
            'test'
        );

        $this->assertSame($iran->id, $stored['volume_id']);
        $this->assertNotSame($failed->id, $stored['volume_id']);
        $this->assertSame('error', $failed->fresh()->status);
        $this->assertSame('keep-in-iran', app(StorageManager::class)->get($stored['disk'], $stored['path']));
    }

    public function test_public_managed_assets_are_served_without_exposing_private_files(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/pV8AAAAASUVORK5CYII=');
        $stored = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('public.png', $png),
            StorageManager::NON_CRITICAL,
            'test-public-asset',
            null,
            null,
            null,
            'public'
        );

        $this->get('/storage/managed/'.$stored['managed_file_id'])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertContent($png);

        $private = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('private.png', $png),
            StorageManager::CRITICAL,
            'test-private-asset'
        );

        $this->get('/storage/managed/'.$private['managed_file_id'])->assertNotFound();
        $storage = app(StorageManager::class);
        $storage->delete($stored['disk'], $stored['path']);
        $storage->delete($private['disk'], $private['path']);
    }


    public function test_rebinding_a_restored_remote_file_cleans_old_object_after_successful_transfer(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Iran restore source', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $stored = app(StorageManager::class)->storeUploadedFile(
            UploadedFile::fake()->createWithContent('restore.txt', 'restore-content'),
            StorageManager::NON_CRITICAL,
            'restore-test'
        );
        $stagingPath = 'restore-recovery/'.$stored['managed_file_id'].'/restore.txt';
        Storage::disk('private')->put($stagingPath, 'restore-content');

        $managed = StorageManagedFile::findOrFail($stored['managed_file_id']);
        app(StorageTransferService::class)->rebindToStaging($managed, $stagingPath);

        $volume->refresh();
        $managed->refresh();
        $this->assertSame((int) $stored['size_bytes'], $volume->used_bytes);
        $this->assertSame(1, $volume->object_count);
        $this->assertNull($managed->storage_volume_id);
        $this->assertSame('pending_transfer', $managed->status);
        $this->assertSame($stagingPath, $managed->file_key);
        $this->assertSame('private', data_get($managed->metadata, 'disk'));
        $oldKey = (string) data_get($managed->metadata, 'orphaned_source.file_key');
        $this->assertNotSame('', $oldKey);
        $this->assertTrue(app(StorageManager::class)->exists('storage_volume:'.$volume->id, $oldKey));

        $this->assertSame(1, app(StorageTransferService::class)->transferPending());
        $managed->refresh();
        $volume->refresh();
        $this->assertSame('active', $managed->status);
        $this->assertSame($volume->id, $managed->storage_volume_id);
        $this->assertSame((int) $stored['size_bytes'], $volume->used_bytes);
        $this->assertSame(1, $volume->object_count);
        $this->assertNull(data_get($managed->metadata, 'orphaned_source'));
        $this->assertFalse(app(StorageManager::class)->exists('storage_volume:'.$volume->id, $oldKey));
        $this->assertTrue(app(StorageManager::class)->exists($managed->metadata['disk'], $managed->file_key));
    }

    public function test_legacy_staged_product_asset_targeted_to_knowledge_drive_is_redirected_to_iran_product_volume(): void
    {
        $foreign = StorageVolume::create([
            'drive_key' => 'iran_product_primary', 'name' => 'Iran product asset target', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $key = 'legacy-product-staging/product-file.pdf';
        $contents = 'product binary stays outside the Arvan knowledge bucket';
        Storage::disk('private')->put($key, $contents);
        $managed = StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'iran_primary',
            'file_key' => $key,
            'file_key_hash' => hash('sha256', $key),
            'original_name' => 'product-file.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => strlen($contents),
            'checksum' => hash('sha256', $contents),
            'classification' => 'critical',
            'source_module' => 'store-product-file',
            'source_type' => \App\Models\StoreProductFile::class,
            'product_id' => 42,
            'visibility' => 'private',
            'status' => 'pending_transfer',
            'metadata' => [
                'disk' => 'private',
                'staging_disk' => 'private',
                'target_drive' => 'iran_primary',
                'reference_pending' => false,
            ],
        ]);

        $this->assertSame(1, app(StorageTransferService::class)->transferPending());
        $managed->refresh();
        $foreign->refresh();

        $this->assertSame('iran_product_primary', $managed->drive_key);
        $this->assertSame('non_critical', $managed->classification);
        $this->assertSame('iran_product_primary', data_get($managed->metadata, 'target_drive'));
        $this->assertSame($foreign->id, $managed->storage_volume_id);
        $this->assertSame('active', $managed->status);
        $this->assertSame($contents, app(StorageManager::class)->get($managed->metadata['disk'], $managed->file_key));
        $this->assertSame(strlen($contents), $foreign->used_bytes);
    }

    public function test_validated_staged_knowledge_bundle_with_product_id_transfers_to_iran_not_foreign(): void
    {
        Bus::fake();
        $foreign = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Foreign product target', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);

        $category = StoreCategory::create([
            'name' => 'Knowledge transfer test',
            'slug' => 'knowledge-transfer-test',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'Knowledge transfer product',
            'slug' => 'knowledge-transfer-product',
            'sku' => 'KNOWLEDGE-TRANSFER-TEST',
            'type' => 'digital_file',
            'price_rials' => 0,
            'status' => 'published',
            'published_at' => now(),
            'version' => '1.0',
        ]);

        $sourceHash = hash('sha256', 'source-product-file-for-staged-knowledge');
        $productFile = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => 1,
            'disk' => 'private',
            'path' => 'knowledge-transfer/source.txt',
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
            'product_file_id' => $productFile->id,
            'source_sha256' => $sourceHash,
            'processing_status' => 'completed',
            'detected_type' => 'txt',
            'structure_json' => [
                'ai_review' => [
                    'summary' => 'A completed source-grounded knowledge summary',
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

        StoreProductDocumentChunk::create([
            'document_id' => $document->id,
            'chunk_index' => 0,
            'chunk_type' => 'text',
            'locator_json' => ['page' => 1],
            'content_text' => 'A completed source-grounded knowledge summary',
            'content_sha256' => hash('sha256', 'A completed source-grounded knowledge summary'),
            'metadata_json' => [],
        ]);
        $approval = $this->approveKnowledgeSnapshot($product);

        $bundlePayload = [
            'schema_version' => 1,
            'bundle_version' => 1,
            'document_id' => $document->id,
            'product_id' => $product->id,
            'source_file_id' => $productFile->id,
            'source_sha256' => $sourceHash,
            'review' => [
                'semantic_review_complete' => true,
                'extraction_complete' => true,
                'product_supervisor_review_id' => $approval['review_id'],
                'product_supervisor_snapshot_sha256' => $approval['snapshot_sha256'],
            ],
            'product_metadata' => null,
            'document_analysis' => [],
            'summary' => 'A completed source-grounded knowledge summary',
            'findings' => [],
            'chunks' => [],
            'facts' => [],
            'pages' => [],
        ];
        $fingerprintPayload = $bundlePayload;
        unset($fingerprintPayload['bundle_version']);
        $bundlePayload['content_sha256'] = hash('sha256', json_encode($fingerprintPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $bundle = gzencode(json_encode($bundlePayload, JSON_THROW_ON_ERROR), 6);
        $this->assertIsString($bundle);

        $stored = app(StorageManager::class)->storeKnowledgeBundle(
            $bundle,
            (int) $document->id,
            (int) $product->id,
            1
        );
        $managed = StorageManagedFile::findOrFail($stored['managed_file_id']);
        $metadata = (array) $managed->metadata;
        $metadata['knowledge_bundle_version'] = 1;
        $metadata['knowledge_bundle_source_sha256'] = $sourceHash;
        $metadata['knowledge_bundle_content_sha256'] = $bundlePayload['content_sha256'];
        $metadata['knowledge_bundle_review_id'] = $approval['review_id'];
        $metadata['knowledge_bundle_review_snapshot_sha256'] = $approval['snapshot_sha256'];
        $metadata['reference_pending'] = false;
        $managed->update(['metadata' => $metadata]);

        $structure = (array) $document->structure_json;
        $bundlePointer = (array) data_get($structure, 'knowledge_bundle', []);
        $bundlePointer['version'] = 1;
        $bundlePointer['managed_file_id'] = (int) $managed->id;
        $bundlePointer['checksum'] = (string) $managed->checksum;
        $bundlePointer['source_sha256'] = $sourceHash;
        $bundlePointer['content_sha256'] = $bundlePayload['content_sha256'];
        $bundlePointer['path'] = (string) $managed->file_key;
        $bundlePointer['disk'] = (string) data_get($managed->metadata, 'disk', 'private');
        $structure['knowledge_bundle'] = $bundlePointer;
        $document->update(['structure_json' => $structure]);

        $iran = StorageVolume::create([
            'drive_key' => 'iran_primary', 'name' => 'Iran knowledge target', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);

        $staleStructure = (array) $document->structure_json;
        $stalePointer = (array) data_get($staleStructure, 'knowledge_bundle', []);
        $stalePointer['managed_file_id'] = (int) $managed->id + 1000;
        $staleStructure['knowledge_bundle'] = $stalePointer;
        $document->update(['structure_json' => $staleStructure]);

        $this->assertSame(0, app(StorageTransferService::class)->transferPending());
        $managed->refresh();
        $this->assertSame('transfer_error', $managed->status);
        $this->assertNull($managed->storage_volume_id);
        $this->assertTrue(Storage::disk('private')->exists($managed->file_key));

        $restoredStructure = (array) $document->fresh()->structure_json;
        $restoredPointer = (array) data_get($restoredStructure, 'knowledge_bundle', []);
        $restoredPointer['managed_file_id'] = (int) $managed->id;
        $restoredStructure['knowledge_bundle'] = $restoredPointer;
        $document->update(['structure_json' => $restoredStructure]);

        // A staged bundle must not reach Arvan after its reviewer-approved
        // document snapshot changes, even when the source file and pointer remain valid.
        $staleStructure = $restoredStructure;
        data_set($staleStructure, 'ai_review.summary', 'Changed after reviewer approval.');
        $document->update(['structure_json' => $staleStructure]);
        $this->assertSame(0, app(StorageTransferService::class)->transferPending());
        $managed->refresh();
        $this->assertSame('transfer_error', $managed->status);
        $this->assertNull($managed->storage_volume_id);
        $this->assertTrue(Storage::disk('private')->exists($managed->file_key));

        // Restoring the exact reviewed snapshot permits the same staged bundle to retry.
        $document->update(['structure_json' => $restoredStructure]);
        $this->assertSame(1, app(StorageTransferService::class)->transferPending());
        Bus::assertDispatchedTimes(PublishProductKnowledgeBundle::class, 1);
        Bus::assertDispatched(PublishProductKnowledgeBundle::class, fn ($job) => $job->documentId === $document->id);
        $managed->refresh();
        $iran->refresh();
        $foreign->refresh();

        $this->assertSame('iran_primary', $managed->drive_key);
        $this->assertSame($iran->id, $managed->storage_volume_id);
        $this->assertSame('active', $managed->status);
        $this->assertSame(0, $foreign->object_count);
        $this->assertSame($bundle, app(KnowledgeBundleCipher::class)->decrypt(app(StorageManager::class)->get('storage_volume:'.$iran->id, $managed->file_key)));
    }

    public function test_unvalidated_staged_knowledge_bundle_is_not_transferred_to_either_remote_drive(): void
    {
        $iran = StorageVolume::create([
            'drive_key' => 'iran_primary', 'name' => 'Iran knowledge target', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $foreign = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Foreign product target', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);

        $key = 'ai-knowledge-bundle/document-91-v1.json.gz';
        $contents = gzencode('{"schema_version":1,"derived":"unvalidated"}');
        Storage::disk('private')->put($key, $contents);
        $managed = StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'iran_primary',
            'file_key' => $key,
            'file_key_hash' => hash('sha256', $key),
            'original_name' => 'document-91-v1.json.gz',
            'mime' => 'application/gzip',
            'size_bytes' => strlen($contents),
            'checksum' => hash('sha256', $contents),
            'classification' => 'critical',
            'source_module' => 'ai-knowledge-bundle',
            'source_type' => StoreProductDocument::class,
            'source_id' => 91,
            'product_id' => 42,
            'visibility' => 'private',
            'status' => 'pending_transfer',
            'metadata' => [
                'disk' => 'private',
                'staging_disk' => 'private',
                'target_drive' => 'iran_primary',
                'reference_pending' => false,
            ],
        ]);

        $this->assertSame(0, app(StorageTransferService::class)->transferPending());
        $managed->refresh();
        $iran->refresh();
        $foreign->refresh();

        $this->assertSame('transfer_error', $managed->status);
        $this->assertSame('knowledge_bundle_validation_failed', data_get($managed->metadata, 'transfer_error'));
        $this->assertNull($managed->storage_volume_id);
        $this->assertSame(0, $iran->object_count);
        $this->assertSame(0, $foreign->object_count);
        $this->assertTrue(Storage::disk('private')->exists($key));
    }

    public function test_staged_transfer_is_claimed_once_and_updates_inventory_once(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'foreign_primary', 'name' => 'Foreign transfer target', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);
        $key = 'transfer-tests/one-file.txt';
        $contents = 'exactly-once-transfer';
        Storage::disk('private')->put($key, $contents);
        $managed = StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'foreign_primary',
            'file_key' => $key,
            'file_key_hash' => hash('sha256', $key),
            'original_name' => 'one-file.txt',
            'mime' => 'text/plain',
            'size_bytes' => strlen($contents),
            'checksum' => hash('sha256', $contents),
            'classification' => 'non_critical',
            'source_module' => 'transfer-test',
            'visibility' => 'private',
            'status' => 'pending_transfer',
            'metadata' => [
                'disk' => 'private',
                'staging_disk' => 'private',
                'target_drive' => 'foreign_primary',
                'reference_pending' => false,
            ],
        ]);

        $transfer = app(StorageTransferService::class);
        $this->assertSame(1, $transfer->transferPending());
        $managed->refresh();
        $volume->refresh();

        $this->assertSame('active', $managed->status);
        $this->assertSame($volume->id, $managed->storage_volume_id);
        $this->assertSame('storage_volume:'.$volume->id, data_get($managed->metadata, 'disk'));
        $this->assertSame(strlen($contents), $volume->used_bytes);
        $this->assertSame(1, $volume->object_count);
        $this->assertFalse(Storage::disk('private')->exists($key));
        $this->assertSame(0, $transfer->transferPending());

        $volume->refresh();
        $this->assertSame(strlen($contents), $volume->used_bytes);
        $this->assertSame(1, $volume->object_count);
    }

    public function test_storage_volume_paths_reject_parent_directory_segments(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary', 'name' => 'Iran path guard', 'driver' => 'local',
            'capacity_bytes' => 10485760, 'used_bytes' => 0, 'object_count' => 0,
            'status' => 'healthy', 'is_active' => true, 'priority' => 1,
        ]);

        $this->expectException(\InvalidArgumentException::class);
        app(StorageManager::class)->exists('storage_volume:'.$volume->id, '../outside.txt');
    }


    public function test_empty_volume_can_be_deleted_after_historical_file_rows_are_detached(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_blocked' => false,
        ]);
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Empty historical volume',
            'driver' => 'local',
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => false,
            'last_checked_at' => now(),
            'priority' => 1,
            'metadata' => [
                'inventory_checked_at' => now()->toIso8601String(),
                'inventory_source' => 'local_filesystem',
                'inventory_snapshot_used_bytes' => 0,
                'inventory_snapshot_object_count' => 0,
            ],
        ]);
        StorageManagedFile::create([
            'storage_volume_id' => $volume->id,
            'drive_key' => 'iran_primary',
            'file_key' => 'historical/deleted-file.txt',
            'file_key_hash' => hash('sha256', 'historical/deleted-file.txt'),
            'original_name' => 'deleted-file.txt',
            'mime' => 'text/plain',
            'size_bytes' => 10,
            'checksum' => hash('sha256', 'deleted-file'),
            'classification' => 'critical',
            'source_module' => 'storage-test',
            'visibility' => 'private',
            'status' => 'deleted',
            'metadata' => ['disk' => 'storage_volume:'.$volume->id],
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.storage.destroy', $volume))
            ->assertRedirect(route('admin.storage.index'));

        $this->assertDatabaseMissing('storage_volumes', ['id' => $volume->id]);
        $this->assertDatabaseHas('storage_managed_files', [
            'file_key' => 'historical/deleted-file.txt',
            'storage_volume_id' => null,
            'status' => 'deleted',
        ]);
    }


    public function test_local_inventory_ignores_and_reclaims_abandoned_write_artifacts(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary', 'name' => 'Local inventory', 'driver' => 'local',
            'used_bytes' => 0, 'object_count' => 0, 'status' => 'unverified',
            'is_active' => true, 'priority' => 1,
        ]);
        $root = storage_path('app/storage-volumes/'.$volume->id);
        File::ensureDirectoryExists($root.'/documents');
        file_put_contents($root.'/documents/real.txt', 'real');
        $abandoned = $root.'/.farast-upload-abandoned.tmp';
        file_put_contents($abandoned, 'partial-write');
        touch($abandoned, now()->subHours(2)->timestamp);

        app(StorageConnectionService::class)->verify($volume, true);
        $volume->refresh();

        $this->assertSame(4, $volume->used_bytes);
        $this->assertSame(1, $volume->object_count);
        $this->assertFileDoesNotExist($abandoned);
    }


    public function test_unknown_file_classification_is_rejected_without_storing_or_staging_the_file(): void
    {
        Storage::fake('private');

        try {
            app(StorageManager::class)->storeUploadedFile(
                UploadedFile::fake()->createWithContent('misclassified.txt', 'must-not-leave-region'),
                'critcal',
                'test'
            );
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('طبقه‌بندی فایل برای تعیین محل نگهداری معتبر نیست.', $exception->getMessage());
            $this->assertDatabaseCount('storage_managed_files', 0);
            $this->assertDatabaseCount('storage_volumes', 0);
            $this->assertSame([], Storage::disk('private')->allFiles());

            return;
        }

        $this->fail('Unknown file classification must fail closed.');
    }


    public function test_generated_contents_are_registered_in_the_managed_storage_inventory(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Generated artifact volume',
            'driver' => 'local',
            'capacity_bytes' => 10485760,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);

        $contents = '%PDF-1.4 generated preview payload';
        $stored = app(StorageManager::class)->storeContents(
            $contents,
            'generated-preview.pdf',
            'application/pdf',
            StorageManager::NON_CRITICAL,
            'store-product-preview'
        );

        $this->assertSame($volume->id, $stored['volume_id']);
        $this->assertSame($contents, app(StorageManager::class)->get($stored['disk'], $stored['path']));
        $this->assertSame(strlen($contents), $stored['size_bytes']);
        $this->assertSame(hash('sha256', $contents), $stored['sha256']);
        $this->assertDatabaseHas('storage_managed_files', [
            'id' => $stored['managed_file_id'],
            'status' => 'active',
            'checksum' => hash('sha256', $contents),
            'source_module' => 'store-product-preview',
        ]);
    }


    public function test_knowledge_bundle_source_change_during_remote_upload_keeps_staging_and_does_not_sync_stale_pointer(): void
    {
        $category = StoreCategory::create([
            'name' => 'Transfer race test',
            'slug' => 'transfer-race-test',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'Transfer race product',
            'slug' => 'transfer-race-product',
            'sku' => 'TRANSFER-RACE-TEST',
            'type' => 'digital_file',
            'price_rials' => 0,
            'status' => 'published',
            'published_at' => now(),
            'version' => '1.0',
        ]);

        $sourceBytes = 'original product source';
        $sourceHash = hash('sha256', $sourceBytes);
        $sourceFile = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => 1,
            'disk' => 'private',
            'path' => 'transfer-race/source.pdf',
            'original_name' => 'source.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => strlen($sourceBytes),
            'sha256' => $sourceHash,
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);

        $document = StoreProductDocument::create([
            'product_id' => $product->id,
            'product_file_id' => $sourceFile->id,
            'source_sha256' => $sourceHash,
            'processing_status' => 'completed',
            'detected_type' => 'txt',
            'structure_json' => [
                'ai_review' => [
                    'summary' => 'Transfer race source-grounded summary',
                    'findings' => [],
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
                    'extracted_characters' => 38,
                    'extraction_truncated' => false,
                ],
            ],
        ]);
        StoreProductDocumentChunk::create([
            'document_id' => $document->id,
            'chunk_index' => 0,
            'chunk_type' => 'text',
            'locator_json' => ['page' => 1],
            'content_text' => 'Transfer race source-grounded summary',
            'content_sha256' => hash('sha256', 'Transfer race source-grounded summary'),
            'metadata_json' => [],
        ]);
        $approval = $this->approveKnowledgeSnapshot($product);

        $bundleBytes = app(KnowledgeBundleCipher::class)->encrypt(gzencode('{"derived":"knowledge only"}'));
        $this->assertIsString($bundleBytes);
        $bundleKey = 'ai-knowledge-bundle/document-'.$document->id.'-v1.json.gz';
        Storage::disk('private')->put($bundleKey, $bundleBytes);
        $bundleChecksum = hash('sha256', $bundleBytes);

        $managed = StorageManagedFile::create([
            'storage_volume_id' => null,
            'drive_key' => 'iran_primary',
            'file_key' => $bundleKey,
            'file_key_hash' => hash('sha256', $bundleKey),
            'original_name' => 'document-'.$document->id.'-v1.json.gz',
            'mime' => 'application/vnd.farast.knowledge-bundle',
            'size_bytes' => strlen($bundleBytes),
            'checksum' => $bundleChecksum,
            'classification' => 'critical',
            'source_module' => 'ai-knowledge-bundle',
            'source_type' => StoreProductDocument::class,
            'source_id' => $document->id,
            'product_id' => $product->id,
            'visibility' => 'private',
            'status' => 'pending_transfer',
            'metadata' => [
                'disk' => 'private',
                'staging_disk' => 'private',
                'target_drive' => 'iran_primary',
                'reference_pending' => false,
                'knowledge_bundle_version' => 1,
                'knowledge_bundle_encryption_version' => 1,
                'knowledge_bundle_source_sha256' => $sourceHash,
                'knowledge_bundle_review_id' => $approval['review_id'],
                'knowledge_bundle_review_snapshot_sha256' => $approval['snapshot_sha256'],
            ],
        ]);

        $structure = (array) $document->structure_json;
        $structure['knowledge_bundle'] = [
            'version' => 1,
            'managed_file_id' => $managed->id,
            'disk' => 'private',
            'path' => $bundleKey,
            'checksum' => $bundleChecksum,
            'source_sha256' => $sourceHash,
        ];
        $document->update(['structure_json' => $structure]);

        $target = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'S3 race-test target',
            'provider' => 'arvan',
            'driver' => 's3',
            'bucket' => 'farast-knowledge-ir',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'credentials' => [],
            'capacity_bytes' => 10485760,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
            'metadata' => [
                'inventory_checked_at' => now()->toIso8601String(),
                'inventory_source' => 'arvan_bucket_metrics',
                'inventory_snapshot_used_bytes' => 0,
                'inventory_snapshot_object_count' => 0,
            ],
        ]);

        $adapter = new class extends S3CompatibleAdapter {
            public array $objects = [];
            public $afterPut = null;

            public function putFile(StorageVolume $volume, string $key, string $localPath): void
            {
                $this->objects[$key] = file_get_contents($localPath);
                if (is_callable($this->afterPut)) {
                    ($this->afterPut)();
                }
            }

            public function verifyUploadedObject(StorageVolume $volume, string $key, string $expectedChecksum, int $expectedSize): void
            {
                $contents = $this->objects[$key] ?? null;
                if (! is_string($contents)
                    || strlen($contents) !== $expectedSize
                    || ! hash_equals(strtolower($expectedChecksum), hash('sha256', $contents))) {
                    throw new \RuntimeException('Test S3 object verification failed.');
                }
            }

            public function downloadTo(StorageVolume $volume, string $key, string $target): void
            {
                file_put_contents($target, $this->objects[$key]);
            }

            public function delete(StorageVolume $volume, string $key): void
            {
                unset($this->objects[$key]);
            }
        };

        $newSourceHash = hash('sha256', 'changed source during upload');
        $adapter->afterPut = function () use ($sourceFile, $document, $newSourceHash): void {
            $sourceFile->update(['sha256' => $newSourceHash]);
            $document->update(['source_sha256' => $newSourceHash]);
        };
        app()->instance(S3CompatibleAdapter::class, $adapter);

        $this->assertSame(0, app(StorageTransferService::class)->transferPending());

        $managed->refresh();
        $target->refresh();
        $document->refresh();
        $pointer = (array) data_get($document->structure_json, 'knowledge_bundle', []);

        $this->assertSame('transfer_error', $managed->status);
        $this->assertNull($managed->storage_volume_id);
        $this->assertSame('knowledge_bundle_source_or_pointer_changed_during_transfer', data_get($managed->metadata, 'transfer_error'));
        $this->assertTrue(Storage::disk('private')->exists($bundleKey));
        $this->assertSame([], $adapter->objects);
        $this->assertSame($managed->id, (int) $pointer['managed_file_id']);
        $this->assertSame($sourceHash, $pointer['source_sha256']);
        $this->assertSame('healthy', $target->status);
        $this->assertSame(0, $target->object_count);
        $this->assertSame(0, $target->used_bytes);
    }


    public function test_s3_connection_verification_persists_only_successfully_listed_bucket_inventory(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'bucket' => 'farast-knowledge-ir',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'credentials' => [],
            'capacity_bytes' => null,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'unverified',
            'is_active' => true,
            'priority' => 1,
            'metadata' => [
                'last_error' => 'Call to undefined method App\\Services\\Storage\\S3CompatibleAdapter::probeWriteAccess()',
                'health_check_failures' => 3,
                'health_check_next_at' => now()->addHour()->toIso8601String(),
            ],
        ]);

        $adapter = \Mockery::mock(S3CompatibleAdapter::class);
        $adapter->shouldReceive('probeWriteAccess')->once()->with($volume)->andReturn([
            'bucket_access' => true, 'write' => true, 'read' => true, 'delete' => true,
        ]);
        $adapter->shouldReceive('inventory')->once()->with($volume)->andReturn([
            'object_count' => 3,
            'used_bytes' => 1234,
            'source' => 'arvan_bucket_metrics',
        ]);
        app()->instance(S3CompatibleAdapter::class, $adapter);

        app(StorageConnectionService::class)->verify($volume, true, false, true);
        $volume->refresh();

        $this->assertSame(1234, $volume->used_bytes);
        $this->assertSame(3, $volume->object_count);
        $this->assertFalse(data_get($volume->capabilities, 'list'));
        $this->assertTrue(data_get($volume->capabilities, 'bucket_metrics'));
        $this->assertNotEmpty(data_get($volume->metadata, 'inventory_checked_at'));
        $this->assertSame('arvan_bucket_metrics', data_get($volume->metadata, 'inventory_source'));
        $this->assertSame(1234, data_get($volume->metadata, 'inventory_snapshot_used_bytes'));
        $this->assertSame(3, data_get($volume->metadata, 'inventory_snapshot_object_count'));
        $this->assertNull(data_get($volume->metadata, 'inventory_error'));
        $this->assertArrayNotHasKey('last_error', (array) $volume->metadata);
        $this->assertArrayNotHasKey('health_check_failures', (array) $volume->metadata);
        $this->assertArrayNotHasKey('health_check_next_at', (array) $volume->metadata);
    }

    public function test_explicit_s3_connection_check_keeps_connection_healthy_when_bucket_inventory_cannot_be_listed(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'bucket' => 'farast-knowledge-ir',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'credentials' => [],
            'used_bytes' => 4321,
            'object_count' => 9,
            'status' => 'unverified',
            'is_active' => true,
            'priority' => 1,
            'metadata' => [
                'last_error' => 'A previous connection probe failed',
                'health_check_failures' => 2,
                'health_check_next_at' => now()->addHour()->toIso8601String(),
                'inventory_checked_at' => now()->subHour()->toIso8601String(),
                'inventory_source' => 'arvan_bucket_metrics',
                'inventory_snapshot_used_bytes' => 4321,
                'inventory_snapshot_object_count' => 9,
            ],
        ]);

        $adapter = \Mockery::mock(S3CompatibleAdapter::class);
        $adapter->shouldReceive('probeWriteAccess')->once()->with($volume)->andReturn([
            'bucket_access' => true, 'write' => true, 'read' => true, 'delete' => true,
        ]);
        $adapter->shouldReceive('inventory')->once()->with($volume)
            ->andThrow(new \RuntimeException('AccessDenied'));
        app()->instance(S3CompatibleAdapter::class, $adapter);

        $result = app(StorageConnectionService::class)->verify($volume, true, false, true);
        $volume->refresh();

        $this->assertSame('healthy', $volume->status);
        $this->assertTrue(data_get($volume->capabilities, 'bucket_access'));
        $this->assertTrue(data_get($volume->capabilities, 'write'));
        $this->assertTrue(data_get($volume->capabilities, 'read'));
        $this->assertTrue(data_get($volume->capabilities, 'delete'));
        $this->assertFalse(data_get($volume->capabilities, 'list'));
        $this->assertFalse(data_get($volume->capabilities, 'bucket_metrics'));
        $this->assertSame('AccessDenied', data_get($volume->metadata, 'inventory_error'));
        $this->assertSame(4321, $volume->used_bytes);
        $this->assertSame(9, $volume->object_count);
        $this->assertSame(4321, data_get($volume->metadata, 'inventory_snapshot_used_bytes'));
        $this->assertSame(9, data_get($volume->metadata, 'inventory_snapshot_object_count'));
        $this->assertArrayNotHasKey('inventory_source', (array) $volume->metadata);
        $this->assertNotEmpty(data_get($volume->metadata, 'inventory_attempted_at'));
        $this->assertTrue($result['inventory_refreshed'] === false);
        $this->assertSame('AccessDenied', $result['inventory_error']);
        $this->assertArrayNotHasKey('last_error', (array) $volume->metadata);
        $this->assertArrayNotHasKey('health_check_failures', (array) $volume->metadata);
        $this->assertArrayNotHasKey('health_check_next_at', (array) $volume->metadata);
    }



    public function test_storage_dashboard_shows_registered_remote_hosts_not_local_staging_volumes(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_blocked' => false,
        ]);

        StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Local staging only',
            'driver' => 'local',
            'used_bytes' => 13600000000,
            'object_count' => 99,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);
        $arvan = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Real Arvan bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'bucket' => 'farast-knowledge-ir',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'credentials' => [],
            'capacity_bytes' => null,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'unverified',
            'is_active' => true,
            'priority' => 2,
            'metadata' => [],
        ]);

        $secondary = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Secondary Arvan bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'bucket' => 'farast-knowledge-ir-secondary',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'credentials' => [],
            'capacity_bytes' => null,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'unverified',
            'is_active' => true,
            'priority' => 3,
            'metadata' => [],
        ]);

        DB::table('storage_volume_usage_monthly')->insert([
            'storage_volume_id' => $arvan->id,
            'usage_month' => now()->utc()->format('Y-m'),
            'connection_fingerprint' => str_repeat('a', 64),
            'volume_name' => 'Real Arvan bucket',
            'drive_key' => 'iran_primary',
            'provider' => 'arvan',
            'endpoint_host' => 's3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'request_count' => 4,
            'head_requests' => 1,
            'get_requests' => 2,
            'other_requests' => 1,
            'upload_bytes' => 1024,
            'download_bytes' => 2048,
            'failed_requests' => 1,
            'last_request_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('storage_volume_usage_monthly')->insert([
            'storage_volume_id' => $secondary->id,
            'usage_month' => now()->utc()->format('Y-m'),
            'connection_fingerprint' => str_repeat('b', 64),
            'volume_name' => 'Secondary Arvan bucket',
            'drive_key' => 'iran_primary',
            'provider' => 'arvan',
            'endpoint_host' => 's3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir-secondary',
            'request_count' => 2,
            'get_requests' => 2,
            'download_bytes' => 512,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.storage.index'))
            ->assertOk()
            ->assertSee('2 اتصال ثبت‌شده')
            ->assertSee('farast-knowledge-ir')
            ->assertSee('مصرف همین باکت در ماه جاری: 4 درخواست')
            ->assertSee('مصرف همین باکت در ماه جاری: 2 درخواست')
            ->assertSee('دریافت نشده')
            ->assertSee('بکاپ خارج')
            ->assertDontSee('Local staging only')
            ->assertDontSee('۴ درایو منطقی');
    }


    public function test_storage_volume_cannot_be_deleted_when_bucket_inventory_is_unknown_even_if_health_check_is_recent(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_blocked' => false,
        ]);
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Uninventoried Arvan bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'bucket' => 'farast-knowledge-ir',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'credentials' => [],
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'last_checked_at' => now(),
            'priority' => 1,
            'metadata' => [],
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.storage.destroy', $volume))
            ->assertStatus(409);

        $this->assertDatabaseHas('storage_volumes', ['id' => $volume->id]);
    }


    public function test_failed_arvan_refresh_invalidates_the_previous_usage_snapshot(): void
    {
        $volume = StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge bucket',
            'provider' => 'arvan',
            'driver' => 's3',
            'bucket' => 'farast-knowledge-ir',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'credentials' => [],
            'capacity_bytes' => null,
            'used_bytes' => 123456,
            'object_count' => 17,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
            'metadata' => [
                'inventory_attempted_at' => now()->subHour()->toIso8601String(),
                'inventory_checked_at' => now()->subHour()->toIso8601String(),
                'inventory_source' => 'arvan_bucket_metrics',
                'inventory_snapshot_used_bytes' => 123456,
                'inventory_snapshot_object_count' => 17,
            ],
        ]);

        $controller = app(\App\Http\Controllers\AdminStorageController::class);
        $method = new \ReflectionMethod($controller, 'recordVerificationFailure');
        $method->invoke($controller, $volume, new \RuntimeException('AccessDenied while refreshing Arvan bucket metrics'));

        $freshVolume = $volume->fresh();
        $metadata = (array) $freshVolume->metadata;

        $this->assertSame(123456, $freshVolume->used_bytes);
        $this->assertSame(17, $freshVolume->object_count);
        $this->assertSame('error', $freshVolume->status);
        $this->assertNotEmpty($metadata['inventory_error'] ?? null);
        $this->assertArrayNotHasKey('inventory_source', $metadata);
        $this->assertArrayNotHasKey('inventory_snapshot_used_bytes', $metadata);
        $this->assertArrayNotHasKey('inventory_snapshot_object_count', $metadata);
    }


    public function test_duplicate_s3_volume_rows_route_writes_to_one_best_verified_physical_bucket(): void
    {
        $base = [
            'drive_key' => 'iran_primary',
            'provider' => 'arvan',
            'driver' => 's3',
            'bucket' => 'farast-knowledge-ir',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'credentials' => [],
            'capacity_bytes' => null,
            'used_bytes' => 0,
            'object_count' => 0,
            'is_active' => true,
        ];

        $failed = StorageVolume::create($base + [
            'name' => 'Legacy failed duplicate',
            'status' => 'error',
            'priority' => 100,
            'capabilities' => ['bucket_access' => true, 'list' => true],
        ]);
        $limited = StorageVolume::create($base + [
            'name' => 'Legacy limited duplicate',
            'status' => 'healthy',
            'priority' => 200,
            'capabilities' => ['bucket_access' => true, 'list' => true],
        ]);
        $complete = StorageVolume::create($base + [
            'name' => 'Canonical verified bucket',
            'status' => 'healthy',
            'priority' => 300,
            'capabilities' => [
                'bucket_access' => true,
                'list' => true,
                'read' => true,
                'write' => true,
                'delete' => true,
            ],
            'last_success_at' => now(),
        ]);

        $method = new \ReflectionMethod(StorageManager::class, 'selectVolumes');
        $selected = $method->invoke(app(StorageManager::class), 'iran_primary', 1);

        $this->assertCount(1, $selected);
        $this->assertSame([$complete->id], $selected->pluck('id')->all());
        $this->assertDatabaseHas('storage_volumes', ['id' => $failed->id]);
        $this->assertDatabaseHas('storage_volumes', ['id' => $limited->id]);
    }

}
