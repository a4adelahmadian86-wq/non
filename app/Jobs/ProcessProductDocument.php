<?php

namespace App\Jobs;

use App\Models\StoreProductDocument;
use App\Models\StoreProductDocumentArtifact;
use App\Models\StoreProductPreview;
use App\Models\StoreProductFile;
use App\Jobs\GenerateProductDocumentAudio;
use App\Services\ProductSupervisorClient;
use App\Services\Storage\StorageManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessProductDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Keep transient provider/storage outages in the durable queue instead of
    // permanently failing a document after only a few short attempts.
    public int $tries = 3;
    public int $timeout = 600;
    public array $backoff = [60, 300, 900, 1800, 3600];

    public function retryUntil(): \DateTimeInterface
    {
        // Free Workers AI quotas reset daily; keep the durable job alive across temporary quota windows.
        return now()->addDays(3);
    }

    public function __construct(public readonly int $documentId)
    {
        $this->onQueue('documents');
    }

    public function handle(ProductSupervisorClient $supervisor, StorageManager $storage): void
    {
        $document = StoreProductDocument::query()
            ->with(['file.product.category', 'file.product.tags'])
            ->find($this->documentId);

        if (! $document || ! $document->file || ! $document->product) {
            return;
        }

        $file = $document->file;
        $product = $document->product;
        if ((int) $document->product_file_id !== (int) $file->id
            || (int) $file->product_id !== (int) $product->id
            || ! $file->is_active
            || $file->scan_status !== 'clean') {
            $document->update([
                'processing_status' => 'stale',
                'failure_code' => 'source_file_not_active_or_clean',
            ]);

            return;
        }

        if (! $supervisor->configured()) {
            $document->update(['processing_status' => 'awaiting_provider', 'failure_code' => 'supervisor_not_configured']);
            return;
        }
        $sourceDisk = $file->disk ?: 'private';
        $sourcePath = (string) $file->path;
        $sourceTemporaryPath = tempnam(sys_get_temp_dir(), 'farast-product-source-');
        if (! is_string($sourceTemporaryPath)) {
            $document->update(['processing_status' => 'failed', 'failure_code' => 'source_temp_unavailable']);
            throw new \RuntimeException('product_source_temp_unavailable');
        }
        try {
            $storage->downloadTo($sourceDisk, $sourcePath, $sourceTemporaryPath);
        } catch (\Throwable $exception) {
            @unlink($sourceTemporaryPath);
            $document->update(['processing_status' => 'failed', 'failure_code' => 'source_file_unavailable']);
            throw $exception;
        }
        $stream = fopen($sourceTemporaryPath, 'rb');
        if (! is_resource($stream)) {
            if ($sourceTemporaryPath) @unlink($sourceTemporaryPath);
            $document->update(['processing_status' => 'failed', 'failure_code' => 'source_stream_unavailable']);
            return;
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            $currentHash = hash_final($hash);
            rewind($stream);
            if (! hash_equals((string) $document->source_sha256, $currentHash)
                || ! hash_equals((string) $file->sha256, $currentHash)) {
                $document->update(['processing_status' => 'stale', 'failure_code' => 'source_checksum_changed']);
                return;
            }

            $document->update(['processing_status' => 'processing', 'failure_code' => null]);
            $product->loadMissing(['category', 'tags']);
            $reviewStream = $stream;
            $reviewFilename = $file->original_name;
            $readerSourceStream = null;
            $readerSourceFilename = null;
            $sourceExtension = strtolower(pathinfo($file->original_name, PATHINFO_EXTENSION));
            $readerPdfBytes = null;
            $readerPdfExists = false;
            if ($sourceExtension === 'docx') {
                $docxBytes = stream_get_contents($stream);
                if (! is_string($docxBytes) || $docxBytes === '') {
                    throw new \RuntimeException('product_docx_source_read_failed');
                }
                $readerPdfArtifact = $document->artifacts()
                    ->where('artifact_type', 'reader_pdf')
                    ->where('version', 1)
                    ->first();
                $readerPdfPath = $readerPdfArtifact?->path;
                $readerPdfDisk = $readerPdfArtifact?->disk ?: 'private';
                $readerPdfSourceHash = data_get($readerPdfArtifact?->metadata_json, 'source_sha256');
                $readerPdfExists = $readerPdfArtifact
                    && $readerPdfPath
                    && is_string($readerPdfSourceHash)
                    && hash_equals((string) $document->source_sha256, $readerPdfSourceHash)
                    && $storage->exists($readerPdfDisk, $readerPdfPath);

                $readerPdfBytes = $readerPdfExists
                    ? $storage->get($readerPdfDisk, $readerPdfPath)
                    : app(\App\Http\Controllers\StoreController::class)->prepareDocxPreview($docxBytes);

                if (! is_string($readerPdfBytes)
                    || ! str_starts_with($readerPdfBytes, '%PDF-')
                    || strlen($readerPdfBytes) > 25 * 1024 * 1024) {
                    throw new \RuntimeException('product_docx_conversion_invalid');
                }

                $reviewStream = fopen('php://temp', 'w+b');
                if (! is_resource($reviewStream)) {
                    throw new \RuntimeException('product_docx_review_stream_failed');
                }
                fwrite($reviewStream, $readerPdfBytes);
                rewind($reviewStream);
                $reviewFilename = pathinfo($file->original_name, PATHINFO_FILENAME).'.pdf';
                $readerSourceStream = fopen('php://temp', 'w+b');
                if (! is_resource($readerSourceStream) || fwrite($readerSourceStream, $docxBytes) === false) {
                    throw new \RuntimeException('product_docx_source_stream_failed');
                }
                rewind($readerSourceStream);
                $readerSourceFilename = $file->original_name;
            } else {
                rewind($stream);
            }

            $payload = $supervisor->reviewFile($reviewStream, $reviewFilename, [
                'product_id' => (string) $product->id,
                'product_title' => (string) $product->title,
                'product_type' => (string) $product->type,
                'primary_scan_status' => 'structural_checks_passed',
                'allow_sample_generation' => (bool) $file->is_primary,
                'category_name' => $product->category?->name,
                'tags_json' => json_encode($product->tags->pluck('name')->take(30)->values()->all(), JSON_UNESCAPED_UNICODE),
                'description' => mb_substr((string) $product->description, 0, 8000),
            ], $readerSourceStream, $readerSourceFilename);
        } catch (Throwable $exception) {
            Log::warning('Product document processing failed', [
                'document_id' => $this->documentId,
                'exception' => class_basename($exception),
            ]);
            throw $exception;
        } finally {
            if (isset($readerSourceStream) && is_resource($readerSourceStream)) {
                fclose($readerSourceStream);
            }
            if (isset($reviewStream) && is_resource($reviewStream) && $reviewStream !== $stream) {
                fclose($reviewStream);
            }
            fclose($stream);
            if ($sourceTemporaryPath) @unlink($sourceTemporaryPath);
        }

        $chunks = is_array($payload['content_chunks'] ?? null) ? array_slice($payload['content_chunks'], 0, 300) : [];
        $totalCharacters = 0;
        $totalWords = 0;
        $readerPdfManaged = null;
        $readerPdfManagedBound = false;
        $sampleManaged = null;
        $sampleManagedBound = false;
        $sampleHash = null;
        $samplePageNumbers = [];

        try {
            if ($sourceExtension === 'docx' && ! $readerPdfExists && is_string($readerPdfBytes)) {
                $readerPdfManaged = $storage->storeContents(
                    $readerPdfBytes,
                    'reader-v1.pdf',
                    'application/pdf',
                    StorageManager::NON_CRITICAL,
                    'store-product-artifact',
                    StoreProductDocumentArtifact::class,
                    null,
                    (int) $product->id,
                    'private'
                );
            }

            $sampleBase64 = $payload['sample_pdf_base64'] ?? null;
            $existingSampleBefore = $document->artifacts()
                ->where('artifact_type', 'sample_pdf')
                ->where('version', 1)
                ->first();
            $existingSampleSourceHash = data_get($existingSampleBefore?->metadata_json, 'source_sha256');
            $existingSampleAvailable = $existingSampleBefore
                && is_string($existingSampleSourceHash)
                && hash_equals((string) $document->source_sha256, $existingSampleSourceHash)
                && $storage->exists($existingSampleBefore->disk ?: 'private', $existingSampleBefore->path);

            if ($file->is_primary && ! $existingSampleAvailable && is_string($sampleBase64) && $sampleBase64 !== '') {
                $sampleBytes = base64_decode($sampleBase64, true);
                if (is_string($sampleBytes) && strlen($sampleBytes) <= 8 * 1024 * 1024 && str_starts_with($sampleBytes, '%PDF-')) {
                    $sampleHash = hash('sha256', $sampleBytes);
                    $samplePageNumbers = array_values(array_filter($payload['sample_page_numbers'] ?? [], 'is_int'));
                    $sampleManaged = $storage->storeContents(
                        $sampleBytes,
                        'sample-v1.pdf',
                        'application/pdf',
                        StorageManager::NON_CRITICAL,
                        'store-product-artifact',
                        StoreProductDocumentArtifact::class,
                        null,
                        (int) $product->id,
                        'private'
                    );
                }
            }
        } catch (Throwable $exception) {
            $this->cleanupManagedArtifact($storage, $readerPdfManaged, 'reader_pdf');
            $this->cleanupManagedArtifact($storage, $sampleManaged, 'sample_pdf');
            throw $exception;
        }

        try {
        $committed = DB::transaction(function () use ($document, $file, $product, $sourceExtension, $sourceDisk, $sourcePath, $currentHash, $payload, $chunks, $storage, $readerPdfManaged, $readerPdfBytes, &$readerPdfManagedBound, $sampleManaged, $sampleHash, $samplePageNumbers, &$sampleManagedBound, &$totalCharacters, &$totalWords): bool {
            $locked = StoreProductDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $file = StoreProductFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();

            // Revalidate the source after the external provider call and while both
            // the document and file rows are locked, before deleting published data.
            $sourceStillCurrent = (int) $locked->product_file_id === (int) $file->id
                && (int) $locked->product_id === (int) $file->product_id
                && (bool) $file->is_active
                && $file->scan_status === 'clean'
                && (string) ($file->disk ?: 'private') === $sourceDisk
                && (string) $file->path === $sourcePath
                && hash_equals((string) $locked->source_sha256, $currentHash)
                && hash_equals((string) $file->sha256, $currentHash);

            if (! $sourceStillCurrent) {
                $locked->update([
                    'processing_status' => 'stale',
                    'failure_code' => 'source_changed_during_processing',
                    'updated_at' => now(),
                ]);

                return false;
            }

            $locked->chunks()->delete();
            $locked->facts()->delete();

            foreach ($chunks as $index => $chunk) {
                if (! is_array($chunk)) continue;
                $text = mb_substr((string) ($chunk['content_text'] ?? ''), 0, 1800);
                if ($text === '') continue;
                $locator = is_array($chunk['locator'] ?? null) ? $chunk['locator'] : [];
                $chunkHash = (string) ($chunk['content_sha256'] ?? hash('sha256', $text));
                $locked->chunks()->create([
                    'chunk_index' => (int) $index,
                    'chunk_type' => preg_replace('/[^a-z0-9_]/i', '', (string) ($chunk['chunk_type'] ?? 'text')) ?: 'text',
                    'locator_json' => $locator,
                    'content_text' => $text,
                    'content_sha256' => strlen($chunkHash) === 64 ? $chunkHash : hash('sha256', $text),
                    'metadata_json' => [
                        'redacted_sensitive_items' => (int) ($chunk['redacted_sensitive_items'] ?? 0),
                    ],
                ]);
                $totalCharacters += mb_strlen($text);
                $totalWords += preg_match_all('/[\p{L}\p{N}]+/u', $text);
            }

            $facts = is_array($payload['facts'] ?? null) ? array_slice($payload['facts'], 0, 100) : [];
            $storedFactCount = 0;
            $allowedFactTypes = ['definition','concept','quantity','date','feature','requirement','warning','other'];
            foreach ($facts as $fact) {
                if (! is_array($fact)) continue;
                $factKey = mb_substr(trim((string) ($fact['fact_key'] ?? '')), 0, 160);
                $factValue = mb_substr(trim((string) ($fact['fact_value'] ?? '')), 0, 1000);
                $evidence = mb_substr(trim((string) ($fact['evidence_text'] ?? '')), 0, 700);
                if ($factKey === '' || $factValue === '' || mb_strlen($evidence) < 6) continue;

                $normalizedEvidence = mb_strtolower((string) preg_replace('/\\s+/u', ' ', $evidence));
                $matchedChunk = null;
                foreach ($chunks as $sourceChunk) {
                    if (! is_array($sourceChunk)) continue;
                    $sourceText = mb_strtolower((string) preg_replace('/\\s+/u', ' ', (string) ($sourceChunk['content_text'] ?? '')));
                    if ($normalizedEvidence !== '' && str_contains($sourceText, $normalizedEvidence)) {
                        $matchedChunk = $sourceChunk;
                        break;
                    }
                }
                if (! is_array($matchedChunk)) continue;

                $factType = strtolower((string) ($fact['fact_type'] ?? 'other'));
                $factType = in_array($factType, $allowedFactTypes, true) ? $factType : 'other';
                $locked->facts()->create([
                    'source_sha256' => $locked->source_sha256,
                    'fact_type' => $factType,
                    'fact_key' => $factKey,
                    'fact_value' => $factValue,
                    'evidence_text' => $evidence,
                    'locator_json' => is_array($matchedChunk['locator'] ?? null) ? $matchedChunk['locator'] : [],
                    'verification_status' => 'evidence_backed',
                ]);
                $storedFactCount++;
            }

            $inspection = is_array($payload['inspection'] ?? null) ? $payload['inspection'] : [];
            $isPdfSource = strtolower((string) ($inspection['detected_type'] ?? '')) === 'pdf'
                || $sourceExtension === 'pdf'
                || strtolower((string) $file->mime) === 'application/pdf';
            $pageBuild = app(\App\Services\StoreProductDocumentPageBuilder::class)->build(
                $chunks,
                array_merge($inspection, ['reader_source_is_pdf' => $isPdfSource])
            );
            $locked->pages()->delete();
            foreach ($pageBuild['pages'] as $page) {
                $locked->pages()->create($page);
            }
            foreach ($pageBuild['chunk_locators'] as $chunkIndex => $locator) {
                $locked->chunks()->where('chunk_index', (int) $chunkIndex)->update(['locator_json' => $locator]);
            }

            $structure = (array) ($locked->structure_json ?? []);

            $readerPdfPathForReader = null;
            $readerPdfDiskForReader = 'private';
            if ($sourceExtension === 'docx') {
                $existingReader = $locked->artifacts()
                    ->where('artifact_type', 'reader_pdf')
                    ->where('version', 1)
                    ->lockForUpdate()
                    ->first();
                $existingReaderPath = $existingReader?->path;
                $existingReaderDisk = $existingReader?->disk ?: 'private';
                $existingReaderSourceHash = data_get($existingReader?->metadata_json, 'source_sha256');
                $existingReaderIsCurrent = $existingReader
                    && $existingReaderPath
                    && is_string($existingReaderSourceHash)
                    && hash_equals((string) $locked->source_sha256, $existingReaderSourceHash)
                    && $storage->exists($existingReaderDisk, $existingReaderPath);

                if ($existingReaderIsCurrent) {
                    $readerPdfPathForReader = $existingReaderPath;
                    $readerPdfDiskForReader = $existingReaderDisk;
                } elseif ($readerPdfManaged && is_string($readerPdfBytes)) {
                    $artifact = $locked->artifacts()->updateOrCreate(
                        ['artifact_type' => 'reader_pdf', 'version' => 1],
                        [
                            'disk' => $readerPdfManaged['disk'],
                            'path' => $readerPdfManaged['path'],
                            'mime' => 'application/pdf',
                            'size_bytes' => strlen($readerPdfBytes),
                            'sha256' => hash('sha256', $readerPdfBytes),
                            'metadata_json' => [
                                'source_sha256' => $locked->source_sha256,
                                'conversion_engine' => 'phpword_dompdf',
                                'generated_once' => true,
                            ],
                        ]
                    );
                    $storage->bindReference(
                        (int) $readerPdfManaged['managed_file_id'],
                        StoreProductDocumentArtifact::class,
                        (int) $artifact->id,
                        (int) $locked->product_id
                    );
                    $readerPdfManagedBound = true;

                    if ($existingReaderPath
                        && ($existingReaderPath !== $artifact->path || $existingReaderDisk !== $artifact->disk)) {
                        $oldReaderPreviewQuery = StoreProductPreview::query()
                            ->where('product_id', $locked->product_id)
                            ->where('path', $existingReaderPath);
                        if ($existingReaderDisk === 'private') {
                            $oldReaderPreviewQuery->where(fn ($query) => $query->where('disk', 'private')->orWhereNull('disk'));
                        } else {
                            $oldReaderPreviewQuery->where('disk', $existingReaderDisk);
                        }
                        $oldReaderPreviewQuery->update(['disk' => $artifact->disk, 'path' => $artifact->path]);
                    }

                    $readerPdfPathForReader = $artifact->path;
                    $readerPdfDiskForReader = $artifact->disk ?: 'private';
                } else {
                    throw new \RuntimeException('product_docx_reader_artifact_unavailable');
                }
            }

            $structure['inspection'] = $inspection;
            $structure['reader'] = [
                'ready' => $pageBuild['page_count'] > 0,
                'page_count' => (int) $pageBuild['page_count'],
                'representation' => $isPdfSource ? 'pdfjs_original' : 'server_generated_html',
                'source_sha256' => $locked->source_sha256,
            ];
            $structure['analysis_representation'] = $sourceExtension === 'docx'
                ? 'docx_structured_with_converted_pdf'
                : ($inspection['detected_type'] ?? 'unknown');
            $structure['fact_count'] = $storedFactCount;
            $structure['ai_review'] = [
                'review_id' => $payload['review_id'] ?? null,
                'summary' => $payload['summary'] ?? null,
                'findings' => $payload['findings'] ?? [],
                'warnings' => $payload['warnings'] ?? [],
                'provider_status' => $payload['provider_status'] ?? [],
                'processing_mode' => ($payload['processing_mode'] ?? null) === 'offline_structural_only'
                    ? 'offline_structural_only'
                    : 'provider_assisted',
                'offline_retry_after' => ($payload['processing_mode'] ?? null) === 'offline_structural_only'
                    ? now()->addHours(6)->timestamp
                    : null,
                'media_reports' => (array) ($payload['media_reports'] ?? []),
                'analysis_batch_count' => (int) ($payload['analysis_batch_count'] ?? 0),
                'successful_analysis_batches' => (int) ($payload['successful_analysis_batches'] ?? 0),
                'analyzed_characters' => (int) ($payload['analyzed_characters'] ?? 0),
                'security_gate' => $payload['security_gate'] ?? null,
                'publication_authorized' => false,
            ];

            if ($file->is_primary && ($sampleManaged || $locked->artifacts()->where('artifact_type', 'sample_pdf')->where('version', 1)->exists())) {
                $existingSample = $locked->artifacts()->where('artifact_type', 'sample_pdf')->where('version', 1)->lockForUpdate()->first();
                $samplePathForReader = null;
                $sampleDiskForReader = 'private';
                $existingSampleSourceHash = data_get($existingSample?->metadata_json, 'source_sha256');
                if ($existingSample
                    && is_string($existingSampleSourceHash)
                    && hash_equals((string) $locked->source_sha256, $existingSampleSourceHash)
                    && $storage->exists($existingSample->disk ?: 'private', $existingSample->path)) {
                    $samplePathForReader = $existingSample->path;
                    $sampleDiskForReader = $existingSample->disk ?: 'private';
                    $structure['sample'] = [
                        'artifact_type' => 'sample_pdf',
                        'selected_pages' => (array) data_get($existingSample->metadata_json, 'selected_pages', []),
                        'sha256' => $existingSample->sha256,
                        'generated_once' => true,
                    ];
                } elseif ($sampleManaged) {
                    $existingSampleOldPath = $existingSample?->path;
                    $existingSampleOldDisk = $existingSample?->disk ?: 'private';
                    $artifact = $locked->artifacts()->updateOrCreate(
                        ['artifact_type' => 'sample_pdf', 'version' => 1],
                        [
                            'disk' => $sampleManaged['disk'],
                            'path' => $sampleManaged['path'],
                            'mime' => 'application/pdf',
                            'size_bytes' => (int) data_get($sampleManaged, 'size_bytes', 0),
                            'sha256' => $sampleHash,
                            'metadata_json' => [
                                'selected_pages' => $samplePageNumbers,
                                'source_sha256' => $locked->source_sha256,
                                'generated_once' => true,
                            ],
                        ]
                    );
                    $storage->bindReference((int) $sampleManaged['managed_file_id'], StoreProductDocumentArtifact::class, (int) $artifact->id, (int) $locked->product_id);
                    $sampleManagedBound = true;
                    if ($existingSampleOldPath && ($existingSampleOldPath !== $artifact->path || $existingSampleOldDisk !== $artifact->disk)) {
                        $oldPreviewQuery = StoreProductPreview::query()
                            ->where('product_id', $locked->product_id)
                            ->where('path', $existingSampleOldPath);
                        if ($existingSampleOldDisk === 'private') {
                            $oldPreviewQuery->where(fn ($query) => $query->where('disk', 'private')->orWhereNull('disk'));
                        } else {
                            $oldPreviewQuery->where('disk', $existingSampleOldDisk);
                        }
                        $oldPreviewQuery->update(['disk' => $artifact->disk, 'path' => $artifact->path]);
                    }
                    $samplePathForReader = $artifact->path;
                    $sampleDiskForReader = $artifact->disk;
                    $structure['sample'] = [
                        'artifact_type' => 'sample_pdf',
                        'selected_pages' => $samplePageNumbers,
                        'sha256' => $artifact->sha256,
                        'generated_once' => true,
                    ];
                }

                if ($samplePathForReader) {
                    StoreProductPreview::query()->updateOrCreate(
                        ['product_id' => $locked->product_id, 'path' => $samplePathForReader],
                        [
                            'disk' => $sampleDiskForReader,
                            'mime' => 'application/pdf',
                            'page_number' => 1,
                            'kind' => 'pdf',
                            'access_level' => 'sample',
                            'watermarked' => true,
                            'is_active' => true,
                            'sort_order' => 0,
                        ]
                    );
                }
            }

            if ($file->is_primary && ($product->download_policy ?? 'signed') === 'reader_only') {
                $fullReaderPath = null;
                $fullReaderDisk = 'private';
                if ($sourceExtension === 'pdf') {
                    $fullReaderPath = $file->path;
                    $fullReaderDisk = $file->disk ?: 'private';
                } elseif ($sourceExtension === 'docx') {
                    $fullReaderPath = $readerPdfPathForReader;
                    $fullReaderDisk = $readerPdfDiskForReader;
                }

                if ($fullReaderPath && $storage->exists($fullReaderDisk, $fullReaderPath)) {
                    StoreProductPreview::query()->updateOrCreate(
                        ['product_id' => $locked->product_id, 'path' => $fullReaderPath],
                        [
                            'disk' => $fullReaderDisk,
                            'mime' => 'application/pdf',
                            'page_number' => 1,
                            'kind' => 'pdf',
                            'access_level' => 'full',
                            'watermarked' => true,
                            'is_active' => true,
                            'sort_order' => 1,
                        ]
                    );
                }
            }

            $processingState = app(\App\Services\ProductDocumentProcessingState::class)->derive(
                (array) $inspection,
                (array) ($payload['provider_status'] ?? []),
                (int) ($payload['analysis_batch_count'] ?? 0),
                (int) ($payload['successful_analysis_batches'] ?? 0),
                $locked->chunks()->exists(),
                (int) ($pageBuild['page_count'] ?? 0),
            );

            $structure['completeness'] = $processingState['completeness'];
            $structure['reader']['ready'] = $processingState['reader_ready'];
            $structure['reader']['status'] = $processingState['status'];
            if ($file->purpose === 'product_download'
                && (bool) $processingState['reader_ready']
                && $locked->chunks()->exists()) {
                // Keep an older playable artifact available while a newer version is generated.
                $hasExistingAudioArtifact = $locked->artifacts()
                    ->where('artifact_type', 'audio_full_wav')
                    ->where('version', '>=', 2)
                    ->exists();
                $structure['audio'] = ['status' => $hasExistingAudioArtifact ? 'upgrading' : 'pending'];
            }

            $locked->update([
                'processing_status' => $processingState['status'],
                'detected_type' => $sourceExtension === 'docx' ? 'docx' : ($inspection['detected_type'] ?? $locked->detected_type),
                'page_count' => isset($inspection['page_count']) ? (int) $inspection['page_count'] : $locked->page_count,
                'character_count' => $totalCharacters,
                'word_count' => $totalWords,
                'structure_json' => $structure,
                'failure_code' => null,
                'processed_at' => now(),
            ]);

            return true;
        });
        } catch (Throwable $exception) {
            $this->cleanupManagedArtifact($storage, $readerPdfManaged, 'reader_pdf');
            $this->cleanupManagedArtifact($storage, $sampleManaged, 'sample_pdf');
            throw $exception;
        }

        if (! $committed) {
            $this->cleanupManagedArtifact($storage, $readerPdfManaged, 'reader_pdf');
            $this->cleanupManagedArtifact($storage, $sampleManaged, 'sample_pdf');
            return;
        }

        if ($readerPdfManaged && ! $readerPdfManagedBound) {
            $this->cleanupManagedArtifact($storage, $readerPdfManaged, 'reader_pdf');
        }
        if ($sampleManaged && ! $sampleManagedBound) {
            $this->cleanupManagedArtifact($storage, $sampleManaged, 'sample_pdf');
        }

        $processedDocument = $document->fresh();
        if ($processedDocument && $processedDocument->processing_status === 'completed') {
            PublishProductKnowledgeBundle::dispatch($processedDocument->id);
        }

        if ($processedDocument
            && $file->purpose === 'product_download'
            && (bool) data_get($processedDocument->structure_json, 'reader.ready', false)
            && $processedDocument->chunks()->exists()) {
            GenerateProductDocumentAudio::dispatch($processedDocument->id);
        } elseif ($processedDocument && $file->purpose === 'product_download' && $processedDocument->chunks()->exists()) {
            $structure = (array) ($processedDocument->structure_json ?? []);
            $structure['audio'] = ['status' => 'awaiting_extraction_completion'];
            $processedDocument->update(['structure_json' => $structure]);
        } elseif ($processedDocument) {
            $structure = (array) ($processedDocument->structure_json ?? []);
            $structure['audio'] = ['status' => 'not_applicable'];
            $processedDocument->update(['structure_json' => $structure]);
        }
    }

    public function failed(Throwable $exception): void
    {
        DB::transaction(function (): void {
            $document = StoreProductDocument::query()->lockForUpdate()->find($this->documentId);
            if (! $document) {
                return;
            }

            $structure = (array) ($document->structure_json ?? []);
            if (in_array(data_get($structure, 'audio.status'), ['pending', 'upgrading'], true)) {
                $structure['audio'] = ['status' => 'failed'];
            }

            // A retry/reprocessing failure must not invalidate already-published reader content.
            // The reader controller still verifies the source hash before serving any page.
            $hasReadyContent = in_array($document->processing_status, ['completed', 'extracted'], true)
                && (bool) data_get($structure, 'reader.ready', false)
                && $document->pages()->exists();

            $document->update([
                'processing_status' => $hasReadyContent ? $document->processing_status : 'failed',
                'failure_code' => $hasReadyContent ? $document->failure_code : 'document_processing_failed',
                'structure_json' => $structure,
                'updated_at' => now(),
            ]);
        });
    }
    /**
     * Best-effort cleanup for staged managed objects. Cleanup must never replace
     * the primary processing exception or turn a committed document into a failed job.
     */
    private function cleanupManagedArtifact(StorageManager $storage, ?array $managed, string $artifactType): void
    {
        if (! is_array($managed) || empty($managed['disk']) || empty($managed['path'])) {
            return;
        }

        try {
            $storage->delete((string) $managed['disk'], (string) $managed['path']);
        } catch (Throwable $cleanupException) {
            try {
                Log::warning('Product document managed artifact cleanup failed', [
                    'document_id' => $this->documentId,
                    'artifact_type' => $artifactType,
                    'managed_file_id' => $managed['managed_file_id'] ?? null,
                    'exception' => class_basename($cleanupException),
                ]);
            } catch (Throwable) {
                // The original processing result takes precedence over cleanup/logging failures.
            }
        }
    }

}
