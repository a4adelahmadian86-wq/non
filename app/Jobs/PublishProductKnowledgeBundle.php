<?php

namespace App\Jobs;

use App\Models\StorageManagedFile;
use App\Models\StoreProduct;
use App\Models\StoreProductDocument;
use App\Services\ProductMetadataReviewGate;
use App\Services\ProductKnowledgeBundleReader;
use App\Services\Storage\StorageManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class PublishProductKnowledgeBundle implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 8;
    public int $timeout = 300;
    public array $backoff = [60, 300, 900, 1800, 3600];

    public function __construct(public readonly int $documentId)
    {
        $this->onQueue('documents');
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDays(3);
    }

    public function handle(
        StorageManager $storage,
        ProductMetadataReviewGate $metadataReviewGate,
        ?ProductKnowledgeBundleReader $bundleReader = null
    ): void {
        $bundleReader ??= app(ProductKnowledgeBundleReader::class);
        $document = StoreProductDocument::query()
            ->with(['file', 'product.category', 'product.tags', 'chunks', 'facts', 'pages'])
            ->find($this->documentId);

        if (! $document || ! $document->file || ! $document->product) {
            return;
        }

        $file = $document->file;
        if (! $file->is_active || $file->scan_status !== 'clean'
            || ! hash_equals(strtolower((string) $document->source_sha256), strtolower((string) $file->sha256))) {
            return;
        }

        $structure = (array) ($document->structure_json ?? []);
        $bundlePointer = (array) data_get($structure, 'knowledge_bundle', []);
        $hasStagedRows = $document->chunks->isNotEmpty() || $document->facts->isNotEmpty() || $document->pages->isNotEmpty();
        $hasStagedReviewContent = filled(data_get($structure, 'ai_review.summary'))
            || (array) data_get($structure, 'ai_review.findings', []) !== []
            || (array) data_get($structure, 'ai_review.warnings', []) !== []
            || (array) data_get($structure, 'ai_review.media_reports', []) !== [];
        if ((bool) ($bundlePointer['sql_staging_cleared'] ?? false)
            && ! $hasStagedRows
            && ! $hasStagedReviewContent) {
            $bundleReader->hydrateDocument($document, null, true);
            $structure = (array) ($document->structure_json ?? []);
        }

        $reviewState = (array) data_get($structure, 'ai_review', []);
        $completeness = (array) data_get($structure, 'completeness', []);
        $inspection = (array) data_get($structure, 'inspection', []);
        $providers = (array) ($reviewState['provider_status'] ?? []);
        $detectedType = (string) ($inspection['detected_type'] ?? $document->detected_type ?? '');
        $expectedBatches = (int) ($completeness['analysis_batch_count'] ?? $reviewState['analysis_batch_count'] ?? 0);
        $successfulBatches = (int) ($completeness['successful_analysis_batches'] ?? $reviewState['successful_analysis_batches'] ?? 0);

        $textReviewComplete = $expectedBatches > 0
            && $successfulBatches >= $expectedBatches
            && in_array('completed', [
                $providers['provider_broker_text'] ?? null,
                $providers['cloudflare_text'] ?? null,
                $providers['groq_text'] ?? null,
                $providers['gemini'] ?? null,
            ], true)
            && (bool) ($completeness['analysis_batches_complete'] ?? false);

        $visionReviewCompleted = in_array('completed', [
            $providers['provider_broker_vision'] ?? null,
            $providers['cloudflare_vision'] ?? null,
            $providers['groq_vision'] ?? null,
        ], true);
        $imageCapableTypes = ['pdf', 'docx', 'pptx', 'xlsx'];
        $inventoryKnown = array_key_exists('visual_inventory_complete', $inspection);
        $visualInventoryComplete = $inventoryKnown
            ? (bool) $inspection['visual_inventory_complete']
            : (! in_array($detectedType, $imageCapableTypes, true)
                && ! ($detectedType === 'audio' && ! array_key_exists('transcription_truncated', $inspection)));

        if ($detectedType === 'image' && $visionReviewCompleted) {
            $visualInventoryComplete = true;
        }

        $visualReviewRequired = (int) ($inspection['embedded_image_count'] ?? 0) > 0 || $detectedType === 'image';
        $visualReviewComplete = ! $visualReviewRequired
            || ($visionReviewCompleted && $visualInventoryComplete && ! (bool) ($inspection['visual_review_truncated'] ?? false));
        $visualOnlyReviewComplete = $expectedBatches === 0
            && $visualReviewRequired
            && $visualReviewComplete
            && (int) ($inspection['extracted_characters'] ?? 0) === 0;
        $semanticReviewComplete = $visualInventoryComplete
            && (($textReviewComplete && $visualReviewComplete) || $visualOnlyReviewComplete);

        $transcriptionKnown = array_key_exists('transcription_truncated', $inspection);
        $audioReviewCompleted = in_array('completed', [
            $providers['provider_broker_transcription'] ?? null,
            $providers['cloudflare_transcription'] ?? null,
            $providers['groq_transcription'] ?? null,
        ], true);
        $transcriptionComplete = $detectedType !== 'audio'
            || ($audioReviewCompleted && $transcriptionKnown && ! (bool) $inspection['transcription_truncated']);
        $extractionComplete = (bool) ($completeness['extraction_complete'] ?? false)
            && ! (bool) ($inspection['extraction_truncated'] ?? false)
            && $transcriptionComplete;

        $hasDerivedKnowledge = $document->chunks->isNotEmpty()
            || $document->facts->isNotEmpty()
            || $document->pages->isNotEmpty()
            || filled(data_get($reviewState, 'summary'))
            || (array) data_get($reviewState, 'findings', []) !== []
            || (array) data_get($reviewState, 'media_reports', []) !== [];

        if ($document->processing_status !== 'completed'
            || ! $extractionComplete
            || ! $semanticReviewComplete
            || ! $hasDerivedKnowledge) {
            return;
        }

        $knowledgeApproval = $metadataReviewGate->checkKnowledge($document->product);
        if (! ($knowledgeApproval['approved'] ?? false)) {
            return;
        }

        $metadataApproval = $metadataReviewGate->check($document->product);
        $approvedProductMetadata = null;
        if ($metadataApproval['approved']) {
            $approvedProductMetadata = [
                'title' => (string) $document->product->title,
                'type' => (string) $document->product->type,
                'short_description' => (string) ($document->product->short_description ?? ''),
                'description' => (string) ($document->product->description ?? ''),
                'category' => (string) ($document->product->category?->name ?? ''),
                'tags' => $document->product->tags->pluck('name')->map(fn ($name) => (string) $name)->values()->all(),
                'approval_status' => 'approved',
            ];
        }

        $productMetadataChecksum = hash('sha256', json_encode($approvedProductMetadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $chunks = $document->chunks->map(fn ($chunk) => [
            'chunk_index' => (int) $chunk->chunk_index,
            'chunk_type' => (string) $chunk->chunk_type,
            'locator' => (array) ($chunk->locator_json ?? []),
            'content' => (string) $chunk->content_text,
            'content_sha256' => hash('sha256', (string) $chunk->content_text),
        ])->values()->all();

        $facts = $document->facts
            ->filter(fn ($fact) => $fact->verification_status === 'evidence_backed'
                && hash_equals(strtolower((string) $file->sha256), strtolower((string) $fact->source_sha256))
                && trim((string) $fact->evidence_text) !== '')
            ->map(fn ($fact) => [
                'type' => (string) $fact->fact_type,
                'key' => (string) $fact->fact_key,
                'value' => (string) $fact->fact_value,
                'evidence' => (string) $fact->evidence_text,
                'locator' => (array) ($fact->locator_json ?? []),
                'verification_status' => 'evidence_backed',
                'source_sha256' => strtolower((string) $fact->source_sha256),
            ])->values()->all();

        $pages = $document->pages->map(fn ($page) => [
            'page_number' => (int) $page->page_number,
            'page_kind' => (string) $page->page_kind,
            'locator_key' => $page->locator_key,
            'locator' => (array) ($page->locator_json ?? []),
            'content' => (string) $page->content_text,
            'content_sha256' => hash('sha256', (string) $page->content_text),
            'has_extracted_text' => (bool) $page->has_extracted_text,
        ])->values()->all();

        $bundleContent = [
            'schema_version' => 1,
            'document_id' => (int) $document->id,
            'product_id' => (int) $document->product_id,
            'source_file_id' => (int) $document->product_file_id,
            'source_sha256' => strtolower((string) $document->source_sha256),
            'review' => [
                'product_supervisor_review_id' => (string) ($knowledgeApproval['review_id'] ?? ''),
                'product_supervisor_snapshot_sha256' => (string) ($knowledgeApproval['snapshot_sha256'] ?? ''),
                'semantic_review_complete' => true,
                'extraction_complete' => true,
                'reviewed_provider_status' => $providers,
                'warnings' => (array) data_get($reviewState, 'warnings', []),
                'media_reports' => (array) data_get($reviewState, 'media_reports', []),
            ],
            'product_metadata' => $approvedProductMetadata,
            'document_analysis' => [
                'detected_type' => $detectedType,
                'language' => $document->language,
                'page_count' => $document->page_count,
                'word_count' => (int) $document->word_count,
                'character_count' => (int) $document->character_count,
                'extraction_version' => (int) $document->extraction_version,
                'inspection' => array_intersect_key($inspection, array_flip([
                    'detected_type',
                    'page_count',
                    'embedded_image_count',
                    'extracted_characters',
                    'extraction_truncated',
                    'visual_inventory_complete',
                    'visual_review_truncated',
                    'transcription_truncated',
                ])),
                'completeness' => $completeness,
            ],
            'summary' => data_get($reviewState, 'summary'),
            'findings' => (array) data_get($reviewState, 'findings', []),
            'chunks' => $chunks,
            'facts' => $facts,
            'pages' => $pages,
        ];

        $bundleContentJson = json_encode($bundleContent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $contentFingerprint = hash('sha256', $bundleContentJson);

        $existingBundleMeta = (array) data_get($structure, 'knowledge_bundle', []);
        $existingManaged = ! empty($existingBundleMeta['managed_file_id'])
            ? StorageManagedFile::find((int) $existingBundleMeta['managed_file_id'])
            : null;
        $existingMetadataMatches = $existingManaged
            && hash_equals(strtolower((string) ($existingBundleMeta['content_sha256'] ?? '')), $contentFingerprint)
            && hash_equals(strtolower((string) ($existingBundleMeta['source_sha256'] ?? '')), strtolower((string) $document->source_sha256))
            && hash_equals(strtolower((string) ($existingBundleMeta['product_metadata_sha256'] ?? '')), $productMetadataChecksum)
            && hash_equals(strtolower((string) data_get($existingManaged->metadata, 'knowledge_bundle_content_sha256', '')), $contentFingerprint)
            && (int) data_get($existingManaged->metadata, 'knowledge_bundle_encryption_version', 0) === 1
            && ! (bool) data_get($existingManaged->metadata, 'reference_pending', false)
            && $storage->exists((string) data_get($existingManaged->metadata, 'disk', 'private'), (string) $existingManaged->file_key);

        if ($existingMetadataMatches && $existingManaged->status === 'active'
            && $bundleReader->read($document, $knowledgeApproval) !== null) {
            $this->pruneSqlStaging($document->id, $existingManaged->id, $contentFingerprint);
            return;
        }

        if ($existingMetadataMatches && in_array($existingManaged->status, ['pending_transfer', 'transfer_error'], true)) {
            return;
        }

        $claimToken = bin2hex(random_bytes(16));
        $version = DB::transaction(function () use ($document, $file, $storage, $metadataReviewGate, $contentFingerprint, $productMetadataChecksum, $claimToken): ?int {
            $locked = StoreProductDocument::query()->lockForUpdate()->find($document->id);
            if (! $locked
                || (int) $locked->product_file_id !== (int) $file->id
                || ! hash_equals(strtolower((string) $locked->source_sha256), strtolower((string) $document->source_sha256))
                || $locked->processing_status !== 'completed') {
                return null;
            }

            $product = StoreProduct::query()->lockForUpdate()->find((int) $locked->product_id);
            if (! $product || ! ($metadataReviewGate->checkKnowledge($product)['approved'] ?? false)) {
                return null;
            }

            $current = (array) ($locked->structure_json ?? []);
            $currentBundle = (array) data_get($current, 'knowledge_bundle', []);
            if (hash_equals(strtolower((string) ($currentBundle['content_sha256'] ?? '')), $contentFingerprint)
                && hash_equals(strtolower((string) ($currentBundle['product_metadata_sha256'] ?? '')), $productMetadataChecksum)) {
                $currentManaged = ! empty($currentBundle['managed_file_id'])
                    ? StorageManagedFile::find((int) $currentBundle['managed_file_id'])
                    : null;
                if ($currentManaged
                    && (int) data_get($currentManaged->metadata, 'knowledge_bundle_encryption_version', 0) === 1
                    && ! (bool) data_get($currentManaged->metadata, 'reference_pending', false)
                    && in_array($currentManaged->status, ['active', 'pending_transfer', 'transfer_error'], true)
                    && $storage->exists((string) data_get($currentManaged->metadata, 'disk', 'private'), (string) $currentManaged->file_key)) {
                    return null;
                }
            }

            $activeClaim = (array) ($current['knowledge_bundle_publication_claim'] ?? []);
            $claimedAt = strtotime((string) ($activeClaim['claimed_at'] ?? ''));
            if ($claimedAt !== false && $claimedAt > now()->subMinutes(10)->timestamp) {
                return null;
            }

            $current['knowledge_bundle_publication_claim'] = [
                'token' => $claimToken,
                'content_sha256' => $contentFingerprint,
                'product_metadata_sha256' => $productMetadataChecksum,
                'claimed_at' => now()->toIso8601String(),
            ];
            $locked->update(['structure_json' => $current]);

            return max(1, (int) ($currentBundle['version'] ?? 0) + 1);
        });

        // A concurrent publisher already owns this document, or has published this exact snapshot.
        if ($version === null) {
            return;
        }
        $bundle = array_merge($bundleContent, [
            'bundle_version' => $version,
            'content_sha256' => $contentFingerprint,
        ]);

        try {
            $json = json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            // One immutable object per document version keeps S3 request/object counts low.
            // Maximum gzip compression reduces both Arvan storage usage and download traffic.
            $compressed = gzencode($json, 9, FORCE_GZIP);
            if (! is_string($compressed)) {
                throw new RuntimeException('فشرده‌سازی بسته دانش ناموفق بود.');
            }
        } catch (Throwable $exception) {
            $this->releasePublicationClaim($document->id, $claimToken);
            throw $exception;
        }
        $originalName = "document-{$document->id}-v{$version}.json.gz";

        try {
            $existing = StorageManagedFile::query()
                ->where('source_module', 'ai-knowledge-bundle')
                ->where('source_type', StoreProductDocument::class)
                ->where('source_id', $document->id)
                ->where('original_name', $originalName)
                ->where('metadata->knowledge_bundle_content_sha256', $contentFingerprint)
                ->where('metadata->knowledge_bundle_encryption_version', 1)
                ->whereIn('status', ['active', 'pending_transfer', 'transfer_error'])
                ->first();

            if ($existing) {
                $stored = [
                    'managed_file_id' => (int) $existing->id,
                    'disk' => (string) data_get($existing->metadata, 'disk', 'private'),
                    'path' => (string) $existing->file_key,
                    'volume_id' => $existing->storage_volume_id,
                    'size_bytes' => (int) $existing->size_bytes,
                    'mime' => (string) $existing->mime,
                    'sha256' => (string) $existing->checksum,
                    'status' => (string) $existing->status,
                ];
            } else {
                $stored = $storage->storeKnowledgeBundle($compressed, (int) $document->id, (int) $document->product_id, $version);
            }

            $pointerUpdated = DB::transaction(function () use ($document, $file, $stored, $version, $metadataReviewGate, $knowledgeApproval, $productMetadataChecksum, $contentFingerprint, $claimToken): bool {
                // Match transfer-service lock order and re-check the original source before publishing its pointer.
                $managed = StorageManagedFile::query()->lockForUpdate()->find((int) $stored['managed_file_id']);
                $sourceFile = \App\Models\StoreProductFile::query()->whereKey((int) $file->id)->lockForUpdate()->first();
                $locked = StoreProductDocument::query()->lockForUpdate()->find($document->id);
                $product = $locked ? StoreProduct::query()->lockForUpdate()->find((int) $locked->product_id) : null;
                $finalKnowledgeApproval = $product ? $metadataReviewGate->checkKnowledge($product) : ['approved' => false];

                $current = (array) ($locked?->structure_json ?? []);
                $activeClaim = (array) ($current['knowledge_bundle_publication_claim'] ?? []);
                $reviewIdMatches = hash_equals(
                    (string) ($knowledgeApproval['review_id'] ?? ''),
                    (string) ($finalKnowledgeApproval['review_id'] ?? '')
                );
                $snapshotMatches = hash_equals(
                    (string) ($knowledgeApproval['snapshot_sha256'] ?? ''),
                    (string) ($finalKnowledgeApproval['snapshot_sha256'] ?? '')
                );
                $claimMatches = hash_equals((string) ($activeClaim['token'] ?? ''), $claimToken);
                $sourceMatches = $locked
                    && $sourceFile
                    && (int) $locked->product_file_id === (int) $file->id
                    && (int) $sourceFile->id === (int) $file->id
                    && (int) $sourceFile->product_id === (int) $locked->product_id
                    && (bool) $sourceFile->is_active
                    && $sourceFile->scan_status === 'clean'
                    && hash_equals(strtolower((string) $locked->source_sha256), strtolower((string) $document->source_sha256))
                    && hash_equals(strtolower((string) $sourceFile->sha256), strtolower((string) $document->source_sha256))
                    && $locked->processing_status === 'completed';

                if (! $managed || ! $locked || ! $sourceFile || ! $product
                    || ! ($finalKnowledgeApproval['approved'] ?? false)
                    || ! $reviewIdMatches
                    || ! $snapshotMatches
                    || ! $claimMatches
                    || ! $sourceMatches) {
                    Log::warning('Knowledge bundle pointer commit blocked by a failed final guard.', [
                        'document_id' => $document->id,
                        'managed_file_found' => (bool) $managed,
                        'source_file_found' => (bool) $sourceFile,
                        'product_found' => (bool) $product,
                        'review_approved' => (bool) ($finalKnowledgeApproval['approved'] ?? false),
                        'review_reason' => $finalKnowledgeApproval['reason'] ?? null,
                        'review_id_matches' => $reviewIdMatches,
                        'snapshot_matches' => $snapshotMatches,
                        'claim_matches' => $claimMatches,
                        'source_matches' => (bool) $sourceMatches,
                    ]);
                    return false;
                }

                $metadata = (array) $managed->metadata;
                $metadata['knowledge_bundle_version'] = $version;
                $metadata['knowledge_bundle_source_sha256'] = strtolower((string) $document->source_sha256);
                $metadata['knowledge_bundle_content_sha256'] = $contentFingerprint;
                $metadata['knowledge_bundle_review_id'] = (string) ($knowledgeApproval['review_id'] ?? '');
                $metadata['knowledge_bundle_review_snapshot_sha256'] = (string) ($knowledgeApproval['snapshot_sha256'] ?? '');
                $metadata['reference_pending'] = false;
                $managed->update(['metadata' => $metadata]);

                unset($current['knowledge_bundle_publication_claim']);
                $current['knowledge_bundle'] = [
                    'version' => $version,
                    'managed_file_id' => (int) $managed->id,
                    'disk' => (string) data_get($managed->metadata, 'disk', 'private'),
                    'path' => (string) $managed->file_key,
                    'checksum' => (string) $managed->checksum,
                    'source_sha256' => strtolower((string) $document->source_sha256),
                    'product_metadata_sha256' => $productMetadataChecksum,
                    'content_sha256' => $contentFingerprint,
                    'size_bytes' => (int) $managed->size_bytes,
                    'storage_status' => (string) $managed->status,
                    'sql_staging_cleared' => $managed->status === 'active',
                    'stored_at' => now()->toIso8601String(),
                ];

                if ($managed->status === 'active') {
                    $reviewState = (array) data_get($current, 'ai_review', []);
                    unset($reviewState['summary'], $reviewState['findings'], $reviewState['warnings'], $reviewState['media_reports']);
                    $current['ai_review'] = $reviewState;
                }

                $locked->update(['structure_json' => $current]);

                if ($managed->status === 'active') {
                    $locked->chunks()->delete();
                    $locked->facts()->delete();
                    $locked->pages()->delete();
                }

                return true;
            });
        } catch (Throwable $exception) {
            $this->releasePublicationClaim($document->id, $claimToken);
            if ($exception instanceof \App\Services\Storage\KnowledgeBundleBudgetExceeded) {
                $this->fail($exception);
                return;
            }
            throw $exception;
        }

        if (! $pointerUpdated) {
            // A newer publisher may have reused this exact managed object and activated
            // it before this stale worker reached finalization. Lock in the same order
            // as transfer/pointer activation and never invalidate an object that the
            // current document pointer already references.
            DB::transaction(function () use ($stored, $document): void {
                $stale = StorageManagedFile::query()
                    ->lockForUpdate()
                    ->find((int) $stored['managed_file_id']);
                if (! $stale) {
                    return;
                }

                $currentDocument = StoreProductDocument::query()
                    ->lockForUpdate()
                    ->find($document->id);
                $currentPointer = (array) data_get($currentDocument?->structure_json, 'knowledge_bundle', []);
                if ((int) ($currentPointer['managed_file_id'] ?? 0) === (int) $stale->id) {
                    return;
                }

                $metadata = (array) $stale->metadata;
                $metadata['reference_pending'] = true;
                $metadata['transfer_error'] = 'source_changed_during_knowledge_publication';
                $stale->update(['status' => 'transfer_error', 'metadata' => $metadata]);
            });

            // Release only our own reservation; never disturb a newer publisher's claim.
            $this->releasePublicationClaim($document->id, $claimToken);
        }
    }


    private function pruneSqlStaging(int $documentId, int $managedId, string $contentFingerprint): void
    {
        DB::transaction(function () use ($documentId, $managedId, $contentFingerprint): void {
            $managed = StorageManagedFile::query()->lockForUpdate()->find($managedId);
            $locked = StoreProductDocument::query()->lockForUpdate()->find($documentId);
            if (! $managed || $managed->status !== 'active' || ! $locked || $locked->processing_status !== 'completed') {
                return;
            }

            $structure = (array) ($locked->structure_json ?? []);
            $pointer = (array) data_get($structure, 'knowledge_bundle', []);
            if ((int) ($pointer['managed_file_id'] ?? 0) !== $managedId
                || ! hash_equals(strtolower((string) ($pointer['content_sha256'] ?? '')), strtolower($contentFingerprint))
                || ! hash_equals(strtolower((string) data_get($managed->metadata, 'knowledge_bundle_content_sha256', '')), strtolower($contentFingerprint))) {
                return;
            }

            $reviewState = (array) data_get($structure, 'ai_review', []);
            unset($reviewState['summary'], $reviewState['findings'], $reviewState['warnings'], $reviewState['media_reports']);
            $structure['ai_review'] = $reviewState;
            $pointer['sql_staging_cleared'] = true;
            $structure['knowledge_bundle'] = $pointer;
            $locked->update(['structure_json' => $structure]);
            $locked->chunks()->delete();
            $locked->facts()->delete();
            $locked->pages()->delete();
        });
    }

    private function releasePublicationClaim(int $documentId, string $claimToken): void
    {
        DB::transaction(function () use ($documentId, $claimToken): void {
            $locked = StoreProductDocument::query()->lockForUpdate()->find($documentId);
            if (! $locked) {
                return;
            }

            $structure = (array) ($locked->structure_json ?? []);
            $claim = (array) ($structure['knowledge_bundle_publication_claim'] ?? []);
            if (! hash_equals((string) ($claim['token'] ?? ''), $claimToken)) {
                return;
            }

            unset($structure['knowledge_bundle_publication_claim']);
            $locked->update(['structure_json' => $structure]);
        });
    }
}