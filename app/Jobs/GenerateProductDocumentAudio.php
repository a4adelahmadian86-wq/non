<?php

namespace App\Jobs;

use App\Models\StoreProductDocument;
use App\Models\StoreProductDocumentArtifact;
use App\Models\StoreProductFile;
use App\Models\StoreProductPreview;
use App\Services\ProductDocumentAudioService;
use App\Services\ProductKnowledgeBundleReader;
use App\Services\Storage\StorageManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class GenerateProductDocumentAudio implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Audio generation can depend on local or remote providers that may be
    // temporarily unavailable. Preserve the queued work across short outages.
    public int $tries = 2;
    public int $timeout = 900;
    public int $uniqueFor = 1800;
    public array $backoff = [120, 600, 1800, 3600];

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDay();
    }

    public function uniqueId(): string
    {
        return 'product-document-audio:'.$this->documentId;
    }

    public function __construct(public readonly int $documentId)
    {
        // Reuse the existing shared-hosting database worker; no extra queue consumer is required.
        $this->onQueue('default');
    }

    public function handle(ProductDocumentAudioService $audioService, StorageManager $storage, ProductKnowledgeBundleReader $bundleReader): void
    {
        $document = StoreProductDocument::query()->with(['file'])->find($this->documentId);
        if (! $document) {
            return;
        }

        $sourceFile = $document->file;
        $sourceFileId = (int) ($sourceFile?->id ?? 0);
        $sourceSha = (string) $document->source_sha256;
        if (! $sourceFile
            || $sourceFileId < 1
            || (int) $document->product_file_id !== $sourceFileId
            || (int) $sourceFile->product_id !== (int) $document->product_id
            || ! $sourceFile->is_active
            || $sourceFile->scan_status !== 'clean'
            || ! hash_equals($sourceSha, (string) $sourceFile->sha256)) {
            $this->setAudioState($document, ['status' => 'failed', 'reason' => 'source_file_not_active_or_clean']);
            return;
        }

        $bundleReader->hydrateDocument($document);
        if ($document->chunks->isEmpty()) {
            return;
        }

        $existing = $document->artifacts()->where('artifact_type', 'audio_full_wav')->where('version', 3)->first();
        if ($existing && $storage->exists($existing->disk ?: 'private', $existing->path)) {
            $existingMetadata = (array) ($existing->metadata_json ?? []);
            $granularity = $this->granularityForSegments((array) ($existingMetadata['segments'] ?? []));
            if (($existingMetadata['granularity'] ?? null) !== $granularity) {
                $existingMetadata['granularity'] = $granularity;
                $existing->update(['metadata_json' => $existingMetadata]);
            }

            $this->setAudioState($document, [
                'status' => 'completed',
                'artifact_type' => 'audio_full_wav',
                'engine' => 'farast-document-audio',
                'sha256' => $existing->sha256,
                'duration_ms' => (int) data_get($existing->metadata_json, 'duration_ms', 0),
                'segment_count' => count(data_get($existing->metadata_json, 'segments', [])),
                'granularity' => $granularity,
                'generated_once' => true,
            ]);
            return;
        }

        if (! $audioService->configured()) {
            $this->setAudioState($document, ['status' => 'awaiting_provider', 'reason' => 'document_audio_not_configured']);
            // Keep the job in the durable queue; it will retry when the local
            // speech service is configured or connectivity is restored.
            throw new \RuntimeException('document_audio_provider_not_configured');
        }

        try {
            $chunks = $document->chunks->map(fn ($chunk) => [
                'chunk_index' => $chunk->chunk_index,
                'chunk_type' => $chunk->chunk_type,
                'locator' => $chunk->locator_json ?? [],
                'content_text' => $chunk->content_text,
            ])->all();

            $generated = $audioService->generate($chunks);
            if (! $generated || empty($generated['audio'])) {
                $this->setAudioState($document, ['status' => 'partial', 'reason' => 'no_audio_segments']);
                return;
            }

            $bytes = $generated['audio'];
            $sha256 = hash('sha256', $bytes);
            $managed = $storage->storeContents(
                $bytes,
                'audio-v3.wav',
                'audio/wav',
                StorageManager::NON_CRITICAL,
                'store-product-artifact',
                StoreProductDocumentArtifact::class,
                null,
                (int) $document->product_id,
                'private'
            );

            $chunkByIndex = collect($chunks)->keyBy('chunk_index');
            $readerTimings = collect($generated['segments'])->map(function (array $segment) use ($chunkByIndex) {
                $chunk = $chunkByIndex->get((int) ($segment['chunk_index'] ?? -1));
                $locator = (array) ($segment['locator'] ?? []);
                $page = (int) ($locator['reader_page'] ?? $locator['page'] ?? $locator['page_start'] ?? 0);
                $text = trim((string) ($segment['text'] ?? $chunk['content_text'] ?? ''));
                if ($page < 1 || $text === '') return null;

                return [
                    'text' => $text,
                    'words' => array_map(static fn (array $word) => [
                        'text' => (string) ($word['text'] ?? ''),
                        'start' => round(((int) ($word['start_ms'] ?? 0)) / 1000, 3),
                        'end' => round(((int) ($word['end_ms'] ?? 0)) / 1000, 3),
                    ], (array) ($segment['words'] ?? [])),
                    'alignment_quality' => (string) ($segment['alignment_quality'] ?? 'estimated'),
                    'start' => round(((int) ($segment['start_ms'] ?? 0)) / 1000, 3),
                    'end' => round(((int) ($segment['end_ms'] ?? 0)) / 1000, 3),
                    'page' => $page,
                ];
            })->filter()->values()->all();

            $granularity = $this->granularityForSegments((array) ($generated['segments'] ?? []));

            try {
                [$artifact, $oldDisk, $oldPath] = DB::transaction(function () use ($document, $managed, $storage, $generated, $bytes, $sha256, $readerTimings, $granularity, $sourceFileId, $sourceSha): array {
                    $lockedDocument = StoreProductDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
                    $lockedSourceFile = StoreProductFile::query()->whereKey($lockedDocument->product_file_id)->lockForUpdate()->first();
                    if (! $lockedSourceFile
                        || (int) $lockedDocument->product_file_id !== $sourceFileId
                        || (int) $lockedSourceFile->product_id !== (int) $lockedDocument->product_id
                        || ! $lockedSourceFile->is_active
                        || $lockedSourceFile->scan_status !== 'clean'
                        || ! hash_equals($sourceSha, (string) $lockedDocument->source_sha256)
                        || ! hash_equals($sourceSha, (string) $lockedSourceFile->sha256)) {
                        throw new \RuntimeException('product_document_audio_source_not_active_or_clean');
                    }

                    $oldArtifact = $lockedDocument->artifacts()
                        ->where('artifact_type', 'audio_full_wav')
                        ->where('version', 3)
                        ->lockForUpdate()
                        ->first();
                    $oldDisk = $oldArtifact?->disk ?: 'private';
                    $oldPath = $oldArtifact?->path;

                    $artifact = $lockedDocument->artifacts()->updateOrCreate(
                        ['artifact_type' => 'audio_full_wav', 'version' => 3],
                        [
                            'disk' => $managed['disk'],
                            'path' => $managed['path'],
                            'mime' => 'audio/wav',
                            'size_bytes' => strlen($bytes),
                            'sha256' => $sha256,
                            'metadata_json' => [
                                'voice_id' => $generated['voice_id'],
                                'duration_ms' => $generated['duration_ms'],
                                'segments' => $generated['segments'],
                                'source_sha256' => $lockedDocument->source_sha256,
                                'generated_once' => true,
                                'granularity' => $granularity,
                            ],
                        ]
                    );
                    $storage->bindReference((int) $managed['managed_file_id'], StoreProductDocumentArtifact::class, (int) $artifact->id, (int) $lockedDocument->product_id);

                    $productPreviews = StoreProductPreview::query()
                        ->where('product_id', $lockedDocument->product_id)
                        ->lockForUpdate()
                        ->get();
                    foreach ($productPreviews as $productPreview) {
                        $isActiveFullReader = $productPreview->access_level === 'full' && $productPreview->is_active;
                        $referencesOldAudio = $oldPath
                            && (string) $productPreview->audio_path === (string) $oldPath
                            && ($productPreview->audio_disk ?: 'private') === $oldDisk;
                        $referencesOldPreview = $oldPath
                            && (string) $productPreview->path === (string) $oldPath
                            && ($productPreview->disk ?: 'private') === $oldDisk;
                        if (! $isActiveFullReader && ! $referencesOldAudio && ! $referencesOldPreview) continue;

                        $changes = [
                            'audio_disk' => $artifact->disk,
                            'audio_path' => $artifact->path,
                            'audio_mime' => 'audio/wav',
                        ];
                        if ($referencesOldPreview) {
                            $changes['disk'] = $artifact->disk;
                            $changes['path'] = $artifact->path;
                        }
                        if ($isActiveFullReader) {
                            $changes['audio_timing'] = $productPreview->kind === 'reader_document'
                                ? array_values(array_filter(
                                    $readerTimings,
                                    static fn (array $timing) => (int) ($timing['page'] ?? 0) === (int) $productPreview->page_number
                                ))
                                : $readerTimings;
                        }
                        $productPreview->update($changes);
                    }

                    return [$artifact, $oldDisk, $oldPath];
                });
            } catch (Throwable $exception) {
                $storage->delete($managed['disk'], $managed['path']);
                throw $exception;
            }

            if ($oldPath && ($oldDisk !== $artifact->disk || $oldPath !== $artifact->path)) {
                $otherArtifactUsesOldPath = StoreProductDocumentArtifact::query()
                    ->where('path', $oldPath)
                    ->where(fn ($query) => $query->whereNull('disk')->orWhere('disk', $oldDisk))
                    ->where('id', '!=', $artifact->id)
                    ->exists();
                $previewStillUsesOldPath = StoreProductPreview::query()
                    ->where(fn ($query) => $query->where('path', $oldPath)->orWhere('audio_path', $oldPath))
                    ->get()
                    ->contains(fn (StoreProductPreview $preview) =>
                        ((string) $preview->path === $oldPath && ($preview->disk ?: 'private') === $oldDisk)
                        || ((string) $preview->audio_path === $oldPath && ($preview->audio_disk ?: 'private') === $oldDisk)
                    );
                if (! $otherArtifactUsesOldPath && ! $previewStillUsesOldPath) {
                    try { $storage->delete($oldDisk, $oldPath); } catch (Throwable $cleanupException) { report($cleanupException); }
                }
            }

            $this->setAudioState($document->fresh(), [
                'status' => 'completed',
                'artifact_type' => 'audio_full_wav',
                'sha256' => $artifact->sha256,
                'duration_ms' => (int) $generated['duration_ms'],
                'segment_count' => count($generated['segments']),
                'voice_id' => $generated['voice_id'],
                'engine' => 'farast-document-audio',
                'granularity' => $granularity,
                'generated_once' => true,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Product document audio generation failed', [
                'document_id' => $this->documentId,
                'exception' => class_basename($exception),
            ]);
            $awaitingProvider = $exception->getMessage() === 'document_audio_provider_not_configured';
            $this->setAudioState($document, [
                'status' => $awaitingProvider ? 'awaiting_provider' : 'failed',
                'reason' => $awaitingProvider ? 'document_audio_not_configured' : 'audio_generation_failed',
            ]);
            throw $exception;
        }
    }

    private function granularityForSegments(array $segments): string
    {
        $hasExactWordTimings = $segments !== []
            && collect($segments)->every(static fn ($segment): bool =>
                is_array($segment)
                && ($segment['alignment_quality'] ?? null) === 'phoneme'
                && is_array($segment['words'] ?? null)
                && $segment['words'] !== []
            );

        return $hasExactWordTimings
            ? 'phoneme_aligned_sentence_word'
            : 'estimated_word_timing';
    }

    private function setAudioState(StoreProductDocument $document, array $audioState): void
    {
        $document->refresh();
        $structure = (array) ($document->structure_json ?? []);
        $structure['audio'] = $audioState;
        $document->update(['structure_json' => $structure]);
    }

    public function failed(Throwable $exception): void
    {
        $document = StoreProductDocument::query()->find($this->documentId);
        if ($document) {
            $this->setAudioState($document, ['status' => 'failed', 'reason' => 'audio_job_failed']);
        }
    }
}
