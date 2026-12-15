<?php

namespace App\Services\Storage;

use App\Models\StorageManagedFile;
use App\Models\StorageBackupRun;
use App\Models\StorageVolume;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class StorageManager
{
    public const CRITICAL = 'critical';
    public const NON_CRITICAL = 'non_critical';

    private const DEFAULT_ARVAN_KNOWLEDGE_CAPACITY_BYTES = 4_500_000_000;

    public function __construct(
        private readonly S3CompatibleAdapter $s3,
        private readonly ?FilesIrAdapter $filesIr = null
    ) {}

    private function filesIr(): FilesIrAdapter
    {
        return $this->filesIr ?? app(FilesIrAdapter::class);
    }

    public function storeUploadedFile(
        UploadedFile $file,
        string $classification,
        string $sourceModule,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?int $productId = null,
        string $visibility = 'private'
    ): array {
        return $this->storeUploadedFileInternal(
            $file,
            $classification,
            $sourceModule,
            $sourceType,
            $sourceId,
            $productId,
            $visibility,
            false
        );
    }

    private function storeUploadedFileInternal(
        UploadedFile $file,
        string $classification,
        string $sourceModule,
        ?string $sourceType,
        ?int $sourceId,
        ?int $productId,
        string $visibility,
        bool $validatedKnowledgeBundle
    ): array {
        if (! in_array($classification, [self::CRITICAL, self::NON_CRITICAL], true)) {
            throw new \InvalidArgumentException('طبقه‌بندی فایل برای تعیین محل نگهداری معتبر نیست.');
        }

        $drive = $this->resolveDrive(
            $classification,
            $sourceModule,
            $sourceType,
            $sourceId,
            $productId,
            $visibility,
            $file->getClientOriginalName(),
            $file->getClientMimeType(),
            $validatedKnowledgeBundle
        );
        $key = trim($sourceModule, '/').'/'.now()->format('Y/m').'/'.Str::uuid().'-'.Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)).'.'.strtolower($file->getClientOriginalExtension());
        $checksum = hash_file('sha256', $file->getRealPath());
        $volumes = $drive === 'local_private' ? collect() : $this->selectVolumes($drive, (int) $file->getSize());

        // Fail over only within the policy-selected drive. A critical file can
        // never spill into a foreign region, and a non-critical file cannot
        // consume the Iranian primary pool.
        foreach ($volumes as $volume) {
            // Reserve capacity atomically before the first remote/local write.
            // A capacity conflict is not a provider-health failure; try the next
            // volume in the same policy-selected drive or stage locally.
            try {
                $reservationKey = $this->reserveVolumeUpload($volume, $key, (int) $file->getSize(), 'managed_file_upload', $drive);
            } catch (\Throwable $reservationException) {
                report($reservationException);
                continue;
            }
            if (! is_string($reservationKey) || $reservationKey === '') {
                continue;
            }

            $writeVerified = false;
            try {
                $this->writeToVolume($volume, $key, $file->getRealPath());
                $this->verifyWrittenObject($volume, $key, $checksum, (int) $file->getSize());
                $writeVerified = true;

                return $this->register(
                    $volume,
                    $key,
                    $file,
                    $checksum,
                    $classification,
                    $drive,
                    $sourceModule,
                    $sourceType,
                    $sourceId,
                    $productId,
                    $visibility,
                    'active',
                    [],
                    $reservationKey
                );
            } catch (\Throwable $exception) {
                $this->rollbackVolumeUploadReservation($reservationKey, $volume, StoragePath::normalizeObjectKey($key));
                if (! $writeVerified) {
                    $volume->forceFill([
                        'status' => 'error',
                        'last_checked_at' => now(),
                        'metadata' => array_merge((array) $volume->metadata, ['last_error' => mb_substr($exception->getMessage(), 0, 400)]),
                    ])->save();
                }
                report($exception);
            }
        }

        if ($drive === 'local_private') {
            if (! Storage::disk('private')->putFileAs(dirname($key), $file, basename($key))) {
                throw new RuntimeException('ذخیره فایل محرمانه در فضای خصوصی محلی ناموفق بود.');
            }

            return $this->register(null, $key, $file, $checksum, $classification, $drive, $sourceModule, $sourceType, $sourceId, $productId, $visibility, 'active', [
                'local_only' => true,
            ]);
        }

        // Keep the upload locally until its policy-selected remote drive is available.
        if (! Storage::disk('private')->putFileAs(dirname($key), $file, basename($key))) {
            throw new RuntimeException('ذخیره موقت فایل در فضای امن محلی ناموفق بود.');
        }
        return $this->register(null, $key, $file, $checksum, $classification, $drive, $sourceModule, $sourceType, $sourceId, $productId, $visibility, 'pending_transfer', [
            'staging_disk' => 'private',
            'target_drive' => $drive,
        ]);
    }

    public function storeContents(
        string $contents,
        string $originalName,
        string $mime,
        string $classification,
        string $sourceModule,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?int $productId = null,
        string $visibility = 'private'
    ): array {
        return $this->storeContentsInternal(
            $contents,
            $originalName,
            $mime,
            $classification,
            $sourceModule,
            $sourceType,
            $sourceId,
            $productId,
            $visibility,
            false
        );
    }

    private function storeContentsInternal(
        string $contents,
        string $originalName,
        string $mime,
        string $classification,
        string $sourceModule,
        ?string $sourceType,
        ?int $sourceId,
        ?int $productId,
        string $visibility,
        bool $validatedKnowledgeBundle
    ): array {
        $originalName = basename(str_replace(chr(92), '/', trim($originalName)));
        if ($originalName === '' || $originalName === '.' || $originalName === '..') {
            throw new RuntimeException('نام فایل برای ذخیره‌سازی معتبر نیست.');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'farast-storage-content-');
        if (! is_string($temporaryPath)) {
            throw new RuntimeException('ساخت فایل موقت برای ذخیره محتوا ناموفق بود.');
        }

        try {
            $written = file_put_contents($temporaryPath, $contents, LOCK_EX);
            if (! is_int($written) || $written !== strlen($contents)) {
                throw new RuntimeException('نوشتن کامل محتوای فایل موقت ناموفق بود.');
            }

            $upload = new UploadedFile(
                $temporaryPath,
                $originalName,
                $mime !== '' ? $mime : 'application/octet-stream',
                UPLOAD_ERR_OK,
                true
            );

            return $this->storeUploadedFileInternal(
                $upload,
                $classification,
                $sourceModule,
                $sourceType,
                $sourceId,
                $productId,
                $visibility,
                $validatedKnowledgeBundle
            );
        } finally {
            @unlink($temporaryPath);
        }
    }

    public function storeKnowledgeBundle(string $compressedJson, int $documentId, int $productId, int $version): array
    {
        if ($documentId < 1 || $productId < 1 || $version < 1) {
            throw new \InvalidArgumentException('شناسه و نسخه بسته دانش معتبر نیست.');
        }

        if ($compressedJson === '' || strlen($compressedJson) > 16 * 1024 * 1024) {
            throw new RuntimeException('اندازه بسته دانش فشرده خارج از محدوده مجاز است.');
        }

        $decoded = gzdecode($compressedJson, 64 * 1024 * 1024);
        if (! is_string($decoded) || $decoded === '') {
            throw new RuntimeException('بسته دانش فشرده معتبر نیست.');
        }
        $bundle = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($bundle)
            || (int) ($bundle['schema_version'] ?? 0) < 1
            || (int) ($bundle['bundle_version'] ?? 0) !== $version
            || (int) ($bundle['document_id'] ?? 0) !== $documentId
            || (int) ($bundle['product_id'] ?? 0) !== $productId
            || (int) ($bundle['source_file_id'] ?? 0) < 1
            || ! is_array($bundle['chunks'] ?? null)
            || ! is_array($bundle['facts'] ?? null)
            || ! is_array($bundle['pages'] ?? null)
            || ! is_array($bundle['review'] ?? null)
            || ! preg_match('/^[a-f0-9]{64}$/i', (string) ($bundle['source_sha256'] ?? ''))) {
            throw new RuntimeException('ساختار یا شناسه‌های بسته دانش با سند مبدأ مطابقت ندارند.');
        }

        $document = \App\Models\StoreProductDocument::query()
            ->with(['file', 'product.category', 'product.tags'])
            ->whereKey($documentId)
            ->where('product_id', $productId)
            ->first();
        if (! $document
            || ! $document->file
            || (int) $document->product_file_id !== (int) $bundle['source_file_id']
            || (int) $document->file->product_id !== $productId
            || ! (bool) $document->file->is_active
            || $document->file->scan_status !== 'clean'
            || ! hash_equals(strtolower((string) $document->source_sha256), strtolower((string) $bundle['source_sha256']))
            || ! hash_equals(strtolower((string) $document->file->sha256), strtolower((string) $bundle['source_sha256']))) {
            throw new RuntimeException('سند مبدأ بسته دانش پیدا نشد یا checksum آن تغییر کرده است.');
        }

        $knowledgeApproval = app(\App\Services\ProductMetadataReviewGate::class)->checkKnowledge($document->product);
        if (! ($knowledgeApproval['approved'] ?? false)
            || ! hash_equals((string) ($knowledgeApproval['review_id'] ?? ''), (string) data_get($bundle, 'review.product_supervisor_review_id', ''))
            || ! hash_equals((string) ($knowledgeApproval['snapshot_sha256'] ?? ''), (string) data_get($bundle, 'review.product_supervisor_snapshot_sha256', ''))) {
            throw new RuntimeException('تأیید ناظر محصول برای snapshot جاری بسته دانش معتبر نیست.');
        }

        $allowedBundleKeys = [
            'schema_version', 'bundle_version', 'content_sha256', 'document_id', 'product_id', 'source_file_id',
            'source_sha256', 'created_at', 'review', 'product_metadata', 'document_analysis',
            'summary', 'findings', 'chunks', 'facts', 'pages',
        ];
        if (! preg_match('/^[a-f0-9]{64}$/i', (string) ($bundle['content_sha256'] ?? ''))) {
            throw new RuntimeException('اثر انگشت محتوای بسته دانش معتبر نیست.');
        }
        $fingerprintPayload = $bundle;
        unset($fingerprintPayload['bundle_version'], $fingerprintPayload['content_sha256'], $fingerprintPayload['created_at']);
        $actualContentFingerprint = hash('sha256', json_encode($fingerprintPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if (! hash_equals(strtolower((string) $bundle['content_sha256']), $actualContentFingerprint)) {
            throw new RuntimeException('اثر انگشت محتوای بسته دانش با محتوای آن مطابقت ندارد.');
        }

        if (array_diff(array_keys($bundle), $allowedBundleKeys) !== []) {
            throw new RuntimeException('بسته دانش شامل فیلدهای غیرمجاز یا محتوای فایل خام است.');
        }

        $allowedChunkKeys = ['chunk_index', 'chunk_type', 'locator', 'content', 'content_sha256'];
        foreach ($bundle['chunks'] as $chunk) {
            if (! is_array($chunk)
                || array_diff(array_keys($chunk), $allowedChunkKeys) !== []
                || ! is_string($chunk['content'] ?? null)
                || ! is_array($chunk['locator'] ?? null)
                || ! preg_match('/^[a-f0-9]{64}$/i', (string) ($chunk['content_sha256'] ?? ''))
                || ! hash_equals(strtolower((string) $chunk['content_sha256']), hash('sha256', (string) $chunk['content']))) {
                throw new RuntimeException('ساختار یا checksum یکی از قطعه‌های دانش معتبر نیست.');
            }
        }

        $allowedFactKeys = ['type', 'key', 'value', 'evidence', 'locator', 'verification_status', 'source_sha256'];
        foreach ($bundle['facts'] as $fact) {
            if (! is_array($fact)
                || array_diff(array_keys($fact), $allowedFactKeys) !== []
                || ($fact['verification_status'] ?? null) !== 'evidence_backed'
                || ! is_string($fact['evidence'] ?? null)
                || trim((string) $fact['evidence']) === ''
                || ! is_array($fact['locator'] ?? null)
                || ! hash_equals(strtolower((string) $bundle['source_sha256']), strtolower((string) ($fact['source_sha256'] ?? '')))) {
                throw new RuntimeException('فقط fact دارای evidence و checksum منطبق مجاز به ذخیره است.');
            }
        }

        $allowedPageKeys = ['page_number', 'page_kind', 'locator_key', 'locator', 'content', 'content_sha256', 'has_extracted_text'];
        foreach ($bundle['pages'] as $page) {
            if (! is_array($page)
                || array_diff(array_keys($page), $allowedPageKeys) !== []
                || ! is_string($page['content'] ?? null)
                || ! is_array($page['locator'] ?? null)) {
                throw new RuntimeException('ساختار صفحه استخراج‌شده در بسته دانش معتبر نیست.');
            }
            if ((string) ($page['content'] ?? '') !== ''
                && ! hash_equals(strtolower((string) ($page['content_sha256'] ?? '')), hash('sha256', (string) $page['content']))) {
                throw new RuntimeException('checksum متن صفحه استخراج‌شده با محتوا مطابقت ندارد.');
            }
        }

        if (array_key_exists('product_metadata', $bundle) && $bundle['product_metadata'] !== null) {
            $metadata = $bundle['product_metadata'];
            $allowedMetadataKeys = ['title', 'type', 'short_description', 'description', 'category', 'tags', 'approval_status'];
            if (! is_array($metadata) || array_diff(array_keys($metadata), $allowedMetadataKeys) !== []) {
                throw new RuntimeException('ساختار اطلاعات محصول در بسته دانش مجاز نیست.');
            }
            $approval = app(\App\Services\ProductMetadataReviewGate::class)->check($document->product);
            $expectedMetadata = [
                'title' => (string) $document->product->title,
                'type' => (string) $document->product->type,
                'short_description' => (string) ($document->product->short_description ?? ''),
                'description' => (string) ($document->product->description ?? ''),
                'category' => (string) ($document->product->category?->name ?? ''),
                'tags' => $document->product->tags->pluck('name')->map(fn ($name) => (string) $name)->values()->all(),
                'approval_status' => 'approved',
            ];
            if (! ($approval['approved'] ?? false) || $metadata !== $expectedMetadata) {
                throw new RuntimeException('اطلاعات محصول پیش از تأیید نسخه جاری قابل ذخیره در بسته دانش نیست.');
            }
        }

        $structure = (array) ($document->structure_json ?? []);
        $reviewState = (array) data_get($structure, 'ai_review', []);
        $completeness = (array) data_get($structure, 'completeness', []);
        $inspection = (array) data_get($structure, 'inspection', []);
        $providers = (array) ($reviewState['provider_status'] ?? []);
        $detectedType = (string) ($inspection['detected_type'] ?? $document->detected_type ?? '');
        $expectedBatches = (int) ($completeness['analysis_batch_count'] ?? $reviewState['analysis_batch_count'] ?? 0);
        $successfulBatches = (int) ($completeness['successful_analysis_batches'] ?? $reviewState['successful_analysis_batches'] ?? 0);
        $textReviewComplete = $expectedBatches > 0
            && $successfulBatches >= $expectedBatches
            && in_array('completed', [$providers['provider_broker_text'] ?? null, $providers['cloudflare_text'] ?? null, $providers['groq_text'] ?? null, $providers['gemini'] ?? null], true)
            && (bool) ($completeness['analysis_batches_complete'] ?? false);
        $visionReviewCompleted = in_array('completed', [$providers['provider_broker_vision'] ?? null, $providers['cloudflare_vision'] ?? null, $providers['groq_vision'] ?? null], true);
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

        if ($document->processing_status !== 'completed'
            || ! $extractionComplete
            || ! $semanticReviewComplete
            || ($bundle['review']['semantic_review_complete'] ?? false) !== true
            || ($bundle['review']['extraction_complete'] ?? false) !== true) {
            throw new RuntimeException('تحلیل یا بازبینی هوش مصنوعی برای ذخیره بسته دانش کامل و تأیید نشده است.');
        }

        $legacyProductObjects = StorageManagedFile::query()
            ->where('drive_key', 'iran_primary')
            ->where('status', '!=', 'deleted')
            ->where(function ($query): void {
                $query->where(function ($productRows): void {
                    $productRows->whereNotNull('product_id')
                        ->where(function ($module): void {
                            $module->whereNull('source_module')
                                ->orWhere('source_module', '!=', 'ai-knowledge-bundle');
                        });
                })
                    ->orWhere('source_module', 'like', '%product%')
                    ->orWhereIn('source_module', ['products', 'store-cover'])
                    ->orWhereIn('source_type', [
                        \App\Models\StoreProduct::class,
                        \App\Models\StoreProductFile::class,
                        \App\Models\StoreProductDocumentArtifact::class,
                        \App\Models\StoreProductImage::class,
                        \App\Models\StoreProductPreview::class,
                    ]);
            })
            ->exists();

        if ($legacyProductObjects) {
            throw new RuntimeException('تا زمان خروج فایل‌های محصول قدیمی از درایو ایران، انتشار بسته دانش روی آن مجاز نیست.');
        }

        $encryptedBundle = app(KnowledgeBundleCipher::class)->encrypt($compressedJson);
        $stored = app(KnowledgeBundleStorageBudget::class)->store(strlen($encryptedBundle), function () use ($encryptedBundle, $documentId, $productId, $version): array {
            return $this->storeContentsInternal(
            $encryptedBundle,
            "document-{$documentId}-v{$version}.json.gz",
            'application/vnd.farast.knowledge-bundle',
            self::CRITICAL,
            'ai-knowledge-bundle',
            \App\Models\StoreProductDocument::class,
            $documentId,
            $productId,
            'private',
            true
            );
        });
        $managedBundle = StorageManagedFile::query()->findOrFail((int) $stored['managed_file_id']);
        $bundleMetadata = (array) $managedBundle->metadata;
        $bundleMetadata['knowledge_bundle_encryption_version'] = 1;
        $bundleMetadata['knowledge_bundle_plaintext_sha256'] = hash('sha256', $compressedJson);
        $bundleMetadata['knowledge_bundle_version'] = $version;
        $bundleMetadata['knowledge_bundle_source_sha256'] = strtolower((string) $bundle['source_sha256']);
        $bundleMetadata['knowledge_bundle_content_sha256'] = strtolower((string) $bundle['content_sha256']);
        $bundleMetadata['knowledge_bundle_review_id'] = (string) data_get($bundle, 'review.product_supervisor_review_id', '');
        $bundleMetadata['knowledge_bundle_review_snapshot_sha256'] = (string) data_get($bundle, 'review.product_supervisor_snapshot_sha256', '');
        if (is_array($bundle['product_metadata'] ?? null)) {
            $bundleMetadata['knowledge_bundle_product_metadata_sha256'] = hash('sha256', json_encode($bundle['product_metadata'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }
        $managedBundle->update(['mime' => 'application/vnd.farast.knowledge-bundle', 'metadata' => $bundleMetadata]);

        // Keep reference_pending=true until the publisher atomically commits the document pointer.
        return $stored;
    }

    public function adoptExistingPrivate(
        string $path,
        string $originalName,
        string $mime,
        int $size,
        string $sourceModule,
        string $sourceType,
        ?int $sourceId = null,
        ?int $productId = null,
        string $classification = self::NON_CRITICAL
    ): array {
        $disk = Storage::disk('private');
        if (! $disk->exists($path)) throw new RuntimeException('فایل موقت برای انتقال وجود ندارد.');
        $absolute = $disk->path($path);
        $upload = new UploadedFile($absolute, $originalName, $mime ?: null, UPLOAD_ERR_OK, true);
        $stored = $this->storeUploadedFile($upload, $classification, $sourceModule, $sourceType, $sourceId, $productId, 'private');
        return $stored;
    }

    public function bindReference(int $managedFileId, string $sourceType, int $sourceId, ?int $productId = null): void
    {
        $file = StorageManagedFile::findOrFail($managedFileId);
        $metadata = (array) $file->metadata;
        $metadata['reference_pending'] = false;
        $file->update([
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'product_id' => $productId ?? $file->product_id,
            'metadata' => $metadata,
        ]);
    }

    public function exists(string $disk, string $path): bool
    {
        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::find((int) substr($disk, 15));
            if (! $volume) return false;
            if ($volume->driver === 'local') return is_file($this->localVolumePath($volume, $path));
            if ($volume->driver === 'filesir') return $this->filesIr()->exists($volume, $path);
            return $this->s3->exists($volume, $path);
        }
        return Storage::disk($disk ?: 'private')->exists($path);
    }

    public function get(string $disk, string $path): string
    {
        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::findOrFail((int) substr($disk, 15));
            if ($volume->driver === 'local') {
                $contents = @file_get_contents($this->localVolumePath($volume, $path));
                if ($contents === false) throw new RuntimeException('فایل در فضای ذخیره‌سازی موجود نیست.');
                return $contents;
            }
            return $volume->driver === 'filesir'
                ? $this->filesIr()->getContents($volume, $path)
                : $this->s3->getContents($volume, $path);
        }
        return Storage::disk($disk ?: 'private')->get($path);
    }

    public function delete(string $disk, string $path): void
    {
        $volumeId = str_starts_with($disk, 'storage_volume:') ? (int) substr($disk, 15) : null;
        if ($volumeId) $path = StoragePath::normalizeObjectKey($path);
        $managed = StorageManagedFile::query()
            ->when($volumeId, fn ($q) => $q->where('storage_volume_id', $volumeId), fn ($q) => $q->whereNull('storage_volume_id'))
            ->where('file_key', $path)
            ->whereNotIn('status', ['deleted'])
            ->first();

        $snapshotInProgress = StorageBackupRun::query()
            ->where('source_name', 'snapshot_lock')
            ->where('status', 'running')
            ->where('started_at', '>=', now()->subHours(8))
            ->exists();

        if ($managed && $snapshotInProgress) {
            $metadata = (array) $managed->metadata;
            $metadata['delete_after_snapshot'] = true;
            $managed->update(['status' => 'delete_pending', 'metadata' => $metadata]);
            return;
        }

        if ($volumeId) {
            $volume = StorageVolume::find($volumeId);
            if ($volume) {
                if ($volume->driver === 'local') {
                    $localPath = $this->localVolumePath($volume, $path);
                    if (is_file($localPath) && ! @unlink($localPath)) {
                        throw new RuntimeException('حذف فایل از فضای محلی ناموفق بود.');
                    }
                } elseif ($volume->driver === 'filesir') {
                    $this->filesIr()->delete($volume, $path);
                } else {
                    $this->s3->delete($volume, $path);
                }
            }
        } else {
            $sourceDisk = Storage::disk($disk ?: 'private');
            if ($sourceDisk->exists($path) && ! $sourceDisk->delete($path)) {
                throw new RuntimeException('حذف فایل از فضای خصوصی ناموفق بود.');
            }
        }

        if ($managed) {
            DB::transaction(function () use ($managed, $volumeId): void {
                $locked = StorageManagedFile::query()->lockForUpdate()->find($managed->id);
                if (! $locked || $locked->status === 'deleted') return;
                if ($volumeId) {
                    DB::table('storage_volumes')->where('id', $volumeId)->update([
                        'used_bytes' => DB::raw('CASE WHEN used_bytes >= '.(int) $locked->size_bytes.' THEN used_bytes - '.(int) $locked->size_bytes.' ELSE 0 END'),
                        'object_count' => DB::raw('CASE WHEN object_count > 0 THEN object_count - 1 ELSE 0 END'),
                    ]);
                }
                $locked->update(['status' => 'deleted']);
            });
        }
    }

    public function cleanupDeferredDeletes(int $limit = 100): int
    {
        if (StorageBackupRun::query()->where('source_name', 'snapshot_lock')->where('status', 'running')->where('started_at', '>=', now()->subHours(8))->exists()) return 0;
        $files = StorageManagedFile::query()->where('status', 'delete_pending')->orderBy('id')->limit(max(1, $limit))->get();
        foreach ($files as $file) {
            $disk = (string) data_get($file->metadata, 'disk', $file->storage_volume_id ? 'storage_volume:'.$file->storage_volume_id : 'private');
            $this->delete($disk, $file->file_key);
        }
        return $files->count();
    }

    public function downloadTo(string $disk, string $path, string $target): void
    {
        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::findOrFail((int) substr($disk, 15));
            if ($volume->driver === 'local') {
                $source = $this->localVolumePath($volume, $path);
                if (! is_file($source) || ! copy($source, $target)) throw new RuntimeException('دریافت فایل از فضای محلی ناموفق بود.');
                return;
            }
            if ($volume->driver === 'filesir') {
                $this->filesIr()->downloadTo($volume, $path, $target);
            } else {
                $this->s3->downloadTo($volume, $path, $target);
            }
            return;
        }

        $stream = Storage::disk($disk ?: 'private')->readStream($path);
        if (! is_resource($stream)) throw new RuntimeException('جریان فایل برای پشتیبان‌گیری در دسترس نیست.');
        $output = fopen($target, 'wb');
        try {
            if (stream_copy_to_stream($stream, $output) === false) throw new RuntimeException('ذخیره جریان فایل ناموفق بود.');
        } finally {
            fclose($stream);
            fclose($output);
        }
    }

    public function size(string $disk, string $path): int
    {
        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::findOrFail((int) substr($disk, 15));
            if ($volume->driver === 'local') {
                $size = @filesize($this->localVolumePath($volume, $path));
                if (! is_int($size) || $size < 0) throw new RuntimeException('اندازه فایل در فضای محلی دریافت نشد.');
                return $size;
            }
            return $volume->driver === 'filesir'
                ? $this->filesIr()->size($volume, $path)
                : $this->s3->size($volume, $path);
        }
        return (int) Storage::disk($disk ?: 'private')->size($path);
    }

    public function streamRange(string $disk, string $path, int $start, int $length, $output): void
    {
        if ($start < 0 || $length < 1 || ! is_resource($output)) {
            throw new RuntimeException('محدوده دریافت فایل نامعتبر است.');
        }

        if (str_starts_with($disk, 'storage_volume:')) {
            $path = StoragePath::normalizeObjectKey($path);
            $volume = StorageVolume::findOrFail((int) substr($disk, 15));
            if ($volume->driver === 'filesir') {
                $this->filesIr()->streamRange($volume, $path, $start, $length, $output);
                return;
            }
            if ($volume->driver !== 'local') {
                $this->s3->streamRange($volume, $path, $start, $length, $output);
                return;
            }
            $source = @fopen($this->localVolumePath($volume, $path), 'rb');
        } else {
            $source = Storage::disk($disk ?: 'private')->readStream($path);
        }

        if (! is_resource($source)) throw new RuntimeException('جریان فایل برای دریافت بخشی از سند در دسترس نیست.');
        try {
            $skip = $start;
            while ($skip > 0 && ! feof($source)) {
                $chunk = fread($source, min(65536, $skip));
                if (! is_string($chunk) || $chunk === '') break;
                $skip -= strlen($chunk);
            }
            if ($skip !== 0) throw new RuntimeException('پرش به محدوده درخواستی فایل ناموفق بود.');

            $remaining = $length;
            while ($remaining > 0 && ! feof($source)) {
                $chunk = fread($source, min(65536, $remaining));
                if (! is_string($chunk) || $chunk === '') break;
                $written = 0;
                $chunkLength = strlen($chunk);
                while ($written < $chunkLength) {
                    $count = fwrite($output, substr($chunk, $written));
                    if ($count === false || $count === 0) throw new RuntimeException('ارسال بخشی از سند ناموفق بود.');
                    $written += $count;
                }
                if (function_exists('flush')) {
                    flush();
                }
                $remaining -= $chunkLength;
            }
            if ($remaining !== 0) throw new RuntimeException('دریافت بخشی از سند ناقص بود.');
        } finally {
            fclose($source);
        }
    }

    public function uploadBackup(StorageVolume $volume, string $key, string $localPath): void
    {
        $this->writeToVolume($volume, StoragePath::normalizeObjectKey($key), $localPath);
    }

    public function volumeDisk(StorageVolume $volume): string
    {
        return 'storage_volume:'.$volume->id;
    }

    public static function driveForStoragePolicy(string $classification, bool $validatedKnowledgeBundle, bool $productAsset = false): string
    {
        if ($classification === self::CRITICAL && $validatedKnowledgeBundle) {
            return 'iran_primary';
        }
        if ($productAsset) {
            return 'iran_product_primary';
        }
        if ($classification === self::NON_CRITICAL) {
            return 'foreign_primary';
        }

        return 'local_private';
    }

    private function resolveDrive(
        string $classification,
        string $sourceModule,
        ?string $sourceType,
        ?int $sourceId,
        ?int $productId,
        string $visibility,
        string $originalName,
        string $mime,
        bool $validatedKnowledgeBundle
    ): string {
        $knowledgeBundle = $validatedKnowledgeBundle
            && $classification === self::CRITICAL
            && $sourceModule === 'ai-knowledge-bundle'
            && $sourceType === \App\Models\StoreProductDocument::class
            && $sourceId !== null && $sourceId > 0
            && $productId !== null && $productId > 0
            && $visibility === 'private'
            && preg_match('/^document-([1-9][0-9]*)-v[1-9][0-9]*\.json\.gz$/i', $originalName, $nameParts) === 1
            && (int) $nameParts[1] === $sourceId
            && strtolower($mime) === 'application/vnd.farast.knowledge-bundle';

        $productAsset = $productId !== null
            || str_contains(strtolower($sourceModule), 'product')
            || in_array(strtolower($sourceModule), ['products', 'store-cover'], true)
            || in_array($sourceType, [
                \App\Models\StoreProduct::class,
                \App\Models\StoreProductFile::class,
                \App\Models\StoreProductDocumentArtifact::class,
                \App\Models\StoreProductImage::class,
                \App\Models\StoreProductPreview::class,
            ], true)
            || $visibility === 'public';

        return self::driveForStoragePolicy($classification, $knowledgeBundle, $productAsset);
    }


    public function reserveManagedFileTransfer(StorageVolume $volume, StorageManagedFile $file): ?string
    {
        if ($volume->drive_key !== $file->drive_key) {
            throw new RuntimeException('درایو مقصد با درایو رزرو فایل انتقالی مطابقت ندارد.');
        }

        return $this->reserveVolumeUpload($volume, StoragePath::normalizeObjectKey((string) $file->file_key), (int) $file->size_bytes, 'managed_file_upload', $file->drive_key);
    }

    public function reserveBackupObject(StorageVolume $volume, string $key, int $bytes): ?string
    {
        if ($volume->drive_key !== 'foreign_backup') {
            throw new RuntimeException('رزرو ظرفیت بکاپ فقط برای درایو foreign_backup مجاز است.');
        }

        return $this->reserveVolumeUpload($volume, StoragePath::normalizeObjectKey($key), $bytes, 'backup_archive', 'foreign_backup');
    }

    public function commitManagedFileTransferReservation(string $reservationKey, StorageVolume $volume, string $key, int $bytes): void
    {
        $this->commitVolumeCapacityReservation($reservationKey, $volume, $key, $bytes, 'managed_file_upload');
    }

    public function commitVolumeCapacityReservation(string $reservationKey, StorageVolume $volume, string $key, int $bytes, string $purpose = 'backup_archive'): void
    {
        DB::transaction(function () use ($reservationKey, $volume, $key, $bytes, $purpose): void {
            $lockedVolume = $this->lockActiveVolumeReservation($reservationKey, $volume, $key, $bytes, $purpose);
            $lockedVolume->increment('used_bytes', $bytes);
            $lockedVolume->increment('object_count');
            DB::table('storage_volume_reservations')->where('reservation_key', $reservationKey)->delete();
        }, 3);
    }

    public function rollbackVolumeCapacityReservation(string $reservationKey, StorageVolume $volume, string $key): void
    {
        $this->rollbackVolumeUploadReservation($reservationKey, $volume, StoragePath::normalizeObjectKey($key));
    }

    public function releaseVolumeCapacityReservation(string $reservationKey): void
    {
        DB::table('storage_volume_reservations')
            ->where('reservation_key', $reservationKey)
            ->where('status', 'active')
            ->delete();
    }

    public function verifyBackupUpload(StorageVolume $volume, string $key, string $checksum, int $bytes): void
    {
        if ($volume->driver === 'filesir') {
            $this->filesIr()->verifyUploadedObject($volume, StoragePath::normalizeObjectKey($key), $checksum, $bytes);
            return;
        }
        if ($volume->driver === 's3') {
            $this->s3->verifyUploadedObject($volume, StoragePath::normalizeObjectKey($key), $checksum, $bytes);
            return;
        }

        if ($volume->driver !== 'local') {
            throw new RuntimeException('درایور مقصد بکاپ برای تأیید صحت فایل پشتیبان پشتیبانی نمی‌شود.');
        }

        $path = $this->localVolumePath($volume, StoragePath::normalizeObjectKey($key));
        $actualSize = @filesize($path);
        $actualChecksum = @hash_file('sha256', $path);
        if (! is_int($actualSize) || $actualSize !== $bytes
            || ! is_string($actualChecksum) || ! hash_equals($checksum, $actualChecksum)) {
            throw new RuntimeException('اندازه یا checksum فایل بکاپ در مقصد با نسخه محلی مطابقت ندارد.');
        }
    }

    public function releaseManagedFileTransferReservation(string $reservationKey): void
    {
        DB::table('storage_volume_reservations')
            ->where('reservation_key', $reservationKey)
            ->where('status', 'active')
            ->delete();
    }

    public function rollbackManagedFileTransfer(string $reservationKey, StorageVolume $volume, string $key): void
    {
        $this->rollbackVolumeUploadReservation($reservationKey, $volume, $key);
    }

    private function effectiveCapacityLimit(StorageVolume $volume): ?int
    {
        $configured = $volume->capacity_bytes === null ? null : max(0, (int) $volume->capacity_bytes);
        if ($volume->driver === 'filesir') {
            $providerCapacity = data_get($volume->metadata, 'provider_total_bytes');
            $providerCapacity = is_numeric($providerCapacity) ? max(0, (int) $providerCapacity) : null;
            if ($providerCapacity === null) {
                $providerRemaining = data_get($volume->metadata, 'provider_remaining_bytes');
                if (is_numeric($providerRemaining)) {
                    $providerCapacity = max(0, (int) $volume->used_bytes) + max(0, (int) $providerRemaining);
                }
            }
            if ($configured === null) return $providerCapacity;
            if ($providerCapacity === null) return $configured;
            return min($configured, $providerCapacity);
        }
        $isArvanKnowledge = $volume->drive_key === 'iran_primary'
            && $volume->driver === 's3'
            && strtolower((string) $volume->provider) === 'arvan'
            && $volume->bucket === 'farast-knowledge-ir';

        if (! $isArvanKnowledge) {
            return $configured;
        }

        $safetyLimit = max(1, (int) config('storage_management.arvan.knowledge_capacity_bytes', self::DEFAULT_ARVAN_KNOWLEDGE_CAPACITY_BYTES));

        return $configured === null
            ? $safetyLimit
            : min($configured, $safetyLimit);
    }

    private function reservationConnectionFingerprint(StorageVolume $volume): string
    {
        $credentials = (array) $volume->credentials;
        ksort($credentials);

        $identity = [
            'drive_key' => (string) $volume->drive_key,
            'driver' => (string) $volume->driver,
            'provider' => strtolower((string) $volume->provider),
            'region' => strtolower((string) $volume->region),
            'endpoint' => strtolower(rtrim(trim((string) $volume->endpoint), '/')),
            'bucket' => strtolower(trim((string) $volume->bucket)),
            'credentials_sha256' => hash('sha256', json_encode($credentials, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ];

        return hash('sha256', json_encode($identity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function reserveVolumeUpload(StorageVolume $candidate, string $key, int $bytes, string $purpose = 'managed_file_upload', ?string $expectedDrive = null): ?string
    {
        if ($bytes < 0) {
            throw new RuntimeException('اندازه فایل برای رزرو فضای ذخیره‌سازی نمی‌تواند منفی باشد.');
        }

        $this->cleanupStaleUploadReservations(2, $candidate->id);

        return DB::transaction(function () use ($candidate, $key, $bytes, $purpose, $expectedDrive): ?string {
            $volume = StorageVolume::query()->lockForUpdate()->find($candidate->id);
            if (! $volume || ! $volume->is_active || $volume->status !== 'healthy'
                || ! in_array($volume->driver, ['s3', 'filesir', 'local'], true)
                || ($expectedDrive !== null && $volume->drive_key !== $expectedDrive)) {
                return null;
            }

            // A Files.ir account-usage failure makes its quota unknown. Keep the last snapshot for display,
            // but do not reserve new writes until a later health check refreshes it successfully.
            if ($volume->driver === 'filesir') {
                if (filled(data_get($volume->metadata, 'inventory_error'))) {
                    return null;
                }

                try {
                    $quotaCheckedAt = data_get($volume->metadata, 'inventory_checked_at');
                    $quotaCheckedAt = $quotaCheckedAt ? \Illuminate\Support\Carbon::parse($quotaCheckedAt) : null;
                } catch (\Throwable) {
                    $quotaCheckedAt = null;
                }
                $configuredInterval = data_get($volume->metadata, 'health_check_interval_minutes', $volume->health_check_interval_minutes);
                $quotaMaxAgeMinutes = max(15, (int) ($configuredInterval ?: 60) * 2);
                if (! $quotaCheckedAt || $quotaCheckedAt->lt(now()->subMinutes($quotaMaxAgeMinutes))) {
                    return null;
                }
            }

            // The Iran knowledge bucket must have a verified starting inventory
            // before any write can reserve capacity. A successful HEAD health
            // probe alone cannot establish that pre-existing objects fit the
            // conservative free-tier ceiling.
            if ($volume->drive_key === 'iran_primary' && $volume->driver === 's3') {
                $metadata = (array) $volume->metadata;
                $inventoryVerified = $volume->driver === 's3'
                    && strtolower((string) $volume->provider) === 'arvan'
                    && strtolower(rtrim(trim((string) $volume->endpoint), '/')) === 'https://s3.ir-central1.arvanstorage.ir'
                    && strtolower((string) $volume->region) === 'ir-central1'
                    && $volume->bucket === 'farast-knowledge-ir'
                    && filled(data_get($metadata, 'inventory_checked_at'))
                    && is_numeric(data_get($metadata, 'inventory_snapshot_used_bytes'))
                    && is_numeric(data_get($metadata, 'inventory_snapshot_object_count'))
                    && in_array(data_get($metadata, 'inventory_source'), ['arvan_bucket_metrics', 's3_list_objects_v2'], true)
                    && ! filled(data_get($metadata, 'inventory_error'));

                if (! $inventoryVerified) {
                    return null;
                }
            }

            if ($volume->max_file_bytes !== null && $bytes > (int) $volume->max_file_bytes) {
                return null;
            }

            $reserved = DB::table('storage_volume_reservations')
                ->where('storage_volume_id', $volume->id)
                ->where(function ($query): void {
                    $query->whereIn('status', ['cleanup_pending', 'cleaning'])
                        ->orWhere(function ($active): void {
                            $active->where('status', 'active')
                                ->where(function ($expiry): void {
                                    $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now());
                                });
                        });
                });
            $reservedBytes = (int) (clone $reserved)->sum('bytes');
            $reservedObjects = (int) (clone $reserved)->sum('objects');

            $capacityLimit = $this->effectiveCapacityLimit($volume);
            // Never treat an unknown Files.ir account quota as unlimited capacity.
            if ($volume->driver === 'filesir' && $capacityLimit === null) {
                return null;
            }
            if ($capacityLimit !== null
                && ((int) $volume->used_bytes + $reservedBytes + $bytes) > $capacityLimit) {
                return null;
            }
            if ($volume->file_limit !== null
                && ((int) $volume->object_count + $reservedObjects + 1) > (int) $volume->file_limit) {
                return null;
            }

            $reservationKey = (string) Str::uuid();
            DB::table('storage_volume_reservations')->insert([
                'storage_volume_id' => $volume->id,
                'reservation_key' => $reservationKey,
                'object_key' => $key,
                'bytes' => $bytes,
                'objects' => 1,
                'status' => 'active',
                'expires_at' => now()->addHours(48),
                'metadata' => json_encode(['purpose' => $purpose, 'connection_fingerprint' => $this->reservationConnectionFingerprint($volume)], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $reservationKey;
        }, 3);
    }

    private function lockActiveVolumeReservation(string $reservationKey, StorageVolume $volume, string $key, int $bytes, string $expectedPurpose): StorageVolume
    {
        $reservation = DB::table('storage_volume_reservations')
            ->where('reservation_key', $reservationKey)
            ->lockForUpdate()
            ->first();

        if (! $reservation
            || (int) $reservation->storage_volume_id !== (int) $volume->id
            || $reservation->status !== 'active'
            || (string) $reservation->object_key !== $key
            || (int) $reservation->bytes !== $bytes
            || (int) $reservation->objects !== 1
            || $reservation->expires_at === null
            || now()->greaterThanOrEqualTo($reservation->expires_at)) {
            throw new RuntimeException('رزرو ظرفیت آپلود منقضی یا نامعتبر شده است.');
        }

        $lockedVolume = StorageVolume::query()->lockForUpdate()->findOrFail($volume->id);
        $reservationMetadata = json_decode((string) $reservation->metadata, true);
        if (data_get($reservationMetadata, 'purpose') !== $expectedPurpose) {
            throw new RuntimeException('نوع رزرو ظرفیت با عملیات ثبت فعلی مطابقت ندارد.');
        }
        $expectedFingerprint = data_get($reservationMetadata, 'connection_fingerprint');
        if (! is_string($expectedFingerprint)
            || ! hash_equals($expectedFingerprint, $this->reservationConnectionFingerprint($lockedVolume))) {
            throw new RuntimeException('هویت اتصال حجم پس از رزرو تغییر کرده است؛ ثبت فایل متوقف شد.');
        }
        if (! $lockedVolume->is_active || $lockedVolume->status !== 'healthy') {
            throw new RuntimeException('حجم ذخیره‌سازی هنگام ثبت آپلود دیگر فعال و سالم نیست.');
        }
        if ($lockedVolume->max_file_bytes !== null && $bytes > (int) $lockedVolume->max_file_bytes) {
            throw new RuntimeException('حداکثر اندازه مجاز فایل پس از رزرو کاهش یافته است.');
        }

        $otherReservations = DB::table('storage_volume_reservations')
            ->where('storage_volume_id', $lockedVolume->id)
            ->where('id', '!=', $reservation->id)
            ->where(function ($query): void {
                $query->whereIn('status', ['cleanup_pending', 'cleaning'])
                    ->orWhere(function ($active): void {
                        $active->where('status', 'active')
                            ->where(function ($expiry): void {
                                $expiry->whereNull('expires_at')->orWhere('expires_at', '>', now());
                            });
                    });
            });
        $otherBytes = (int) (clone $otherReservations)->sum('bytes');
        $otherObjects = (int) (clone $otherReservations)->sum('objects');

        $capacityLimit = $this->effectiveCapacityLimit($lockedVolume);
        if ($capacityLimit !== null
            && ((int) $lockedVolume->used_bytes + $otherBytes + $bytes) > $capacityLimit) {
            throw new RuntimeException('ظرفیت واقعی حجم پس از رزرو تغییر کرده و ثبت فایل مجاز نیست.');
        }
        if ($lockedVolume->file_limit !== null
            && ((int) $lockedVolume->object_count + $otherObjects + 1) > (int) $lockedVolume->file_limit) {
            throw new RuntimeException('سقف تعداد فایل حجم پس از رزرو تغییر کرده و ثبت فایل مجاز نیست.');
        }

        return $lockedVolume;
    }

    private function rollbackVolumeUploadReservation(string $reservationKey, StorageVolume $volume, string $key): void
    {
        $claimed = DB::transaction(function () use ($reservationKey): ?object {
            $reservation = DB::table('storage_volume_reservations')
                ->where('reservation_key', $reservationKey)
                ->lockForUpdate()
                ->first();
            if (! $reservation || ! in_array($reservation->status, ['active', 'cleanup_pending'], true)) {
                return null;
            }

            DB::table('storage_volume_reservations')
                ->where('id', $reservation->id)
                ->update(['status' => 'cleaning', 'expires_at' => null, 'updated_at' => now()]);

            return $reservation;
        }, 3);

        if (! $claimed) {
            return;
        }

        try {
            $claimedMetadata = json_decode((string) $claimed->metadata, true);
            $expectedFingerprint = data_get($claimedMetadata, 'connection_fingerprint');
            if (! is_string($expectedFingerprint)
                || ! hash_equals($expectedFingerprint, $this->reservationConnectionFingerprint($volume))) {
                throw new RuntimeException('هویت اتصال حجم تغییر کرده است؛ پاک‌سازی شیء رزروشده تا بازگرداندن اتصال قبلی متوقف شد.');
            }

            if ($volume->driver === 'local') {
                $localPath = $this->localVolumePath($volume, $key);
                if (is_file($localPath) && ! @unlink($localPath)) {
                    throw new RuntimeException('حذف فایل ناقص از فضای محلی ناموفق بود.');
                }
            } elseif ($volume->driver === 'filesir') {
                $this->filesIr()->delete($volume, $key);
            } elseif ($volume->driver === 's3') {
                $this->s3->delete($volume, $key);
            } else {
                throw new RuntimeException('درایور حجم برای پاک‌سازی رزرو پشتیبانی نمی‌شود.');
            }

            DB::table('storage_volume_reservations')
                ->where('reservation_key', $reservationKey)
                ->where('status', 'cleaning')
                ->delete();
        } catch (\Throwable $exception) {
            DB::table('storage_volume_reservations')
                ->where('reservation_key', $reservationKey)
                ->where('status', 'cleaning')
                ->update([
                    'status' => 'cleanup_pending',
                    'expires_at' => null,
                    'metadata' => json_encode(array_merge(
                        (array) json_decode((string) $claimed->metadata, true),
                        ['cleanup_error' => mb_substr($exception->getMessage(), 0, 400)]
                    ), JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            report($exception);
        }
    }

    public function cleanupStaleUploadReservations(int $limit = 100, ?int $volumeId = null): int
    {
        $query = DB::table('storage_volume_reservations')
            ->where(function ($builder): void {
                $builder->where('status', 'cleanup_pending')
                    ->orWhere(function ($active): void {
                        $active->where('status', 'active')->whereNotNull('expires_at')->where('expires_at', '<=', now());
                    })
                    ->orWhere(function ($staleCleaning): void {
                        $staleCleaning->where('status', 'cleaning')->where('updated_at', '<=', now()->subMinutes(10));
                    });
            })
            ->orderBy('id')
            ->limit(max(1, min(500, $limit)));
        if ($volumeId !== null) {
            $query->where('storage_volume_id', $volumeId);
        }

        $candidateIds = $query->pluck('id');
        $cleaned = 0;
        foreach ($candidateIds as $candidateId) {
            $reservation = DB::transaction(function () use ($candidateId): ?object {
                $locked = DB::table('storage_volume_reservations')->where('id', $candidateId)->lockForUpdate()->first();
                if (! $locked) return null;

                $eligible = $locked->status === 'cleanup_pending'
                    || ($locked->status === 'active' && $locked->expires_at !== null && now()->greaterThanOrEqualTo($locked->expires_at))
                    || ($locked->status === 'cleaning' && $locked->updated_at !== null && now()->subMinutes(10)->greaterThanOrEqualTo($locked->updated_at));
                if (! $eligible) return null;

                DB::table('storage_volume_reservations')->where('id', $candidateId)->update([
                    'status' => 'cleaning',
                    'expires_at' => null,
                    'updated_at' => now(),
                ]);

                return $locked;
            }, 3);

            if (! $reservation) continue;

            try {
                $volume = StorageVolume::query()->find((int) $reservation->storage_volume_id);
                if (! $volume) {
                    DB::table('storage_volume_reservations')->where('id', $candidateId)->delete();
                    $cleaned++;
                    continue;
                }

                $reservationMetadata = json_decode((string) $reservation->metadata, true);
                $expectedFingerprint = data_get($reservationMetadata, 'connection_fingerprint');
                if (! is_string($expectedFingerprint)
                    || ! hash_equals($expectedFingerprint, $this->reservationConnectionFingerprint($volume))) {
                    throw new RuntimeException('هویت اتصال حجم تغییر کرده است؛ پاک‌سازی رزرو تا بازگرداندن اتصال قبلی متوقف شد.');
                }

                if ($volume->driver === 'local') {
                    $localPath = $this->localVolumePath($volume, $reservation->object_key);
                    if (is_file($localPath) && ! @unlink($localPath)) {
                        throw new RuntimeException('حذف فایل رزرو منقضی‌شده از فضای محلی ناموفق بود.');
                    }
                } elseif ($volume->driver === 'filesir') {
                    $this->filesIr()->delete($volume, $reservation->object_key);
                } elseif ($volume->driver === 's3') {
                    $this->s3->delete($volume, $reservation->object_key);
                } else {
                    throw new RuntimeException('درایور حجم برای پاک‌سازی رزرو پشتیبانی نمی‌شود.');
                }

                DB::table('storage_volume_reservations')
                    ->where('id', $candidateId)
                    ->where('status', 'cleaning')
                    ->delete();
                $cleaned++;
            } catch (\Throwable $exception) {
                DB::table('storage_volume_reservations')
                    ->where('id', $candidateId)
                    ->where('status', 'cleaning')
                    ->update([
                        'status' => 'cleanup_pending',
                        'expires_at' => null,
                        'metadata' => json_encode(array_merge(
                            (array) json_decode((string) $reservation->metadata, true),
                            ['cleanup_error' => mb_substr($exception->getMessage(), 0, 400)]
                        ), JSON_THROW_ON_ERROR),
                        'updated_at' => now(),
                    ]);
                report($exception);
            }
        }

        return $cleaned;
    }

    private function selectVolumes(string $drive, int $bytes)
    {
        $candidates = StorageVolume::query()
            ->where('drive_key', $drive)
            ->where('is_active', true)
            ->where('status', 'healthy')
            ->where(fn ($q) => $q->whereNull('capacity_bytes')->orWhereRaw('(capacity_bytes - used_bytes) >= ?', [$bytes]))
            ->where(fn ($q) => $q->whereNull('max_file_bytes')->orWhere('max_file_bytes', '>=', $bytes))
            ->where(fn ($q) => $q->whereNull('file_limit')->orWhereRaw('object_count < file_limit'))
            ->orderBy('priority')
            ->orderBy('used_bytes')
            ->get();

        // Older deployments may contain several logical rows for one physical
        // bucket. Write to that bucket once, using its best verified row.
        return StorageVolume::uniquePhysicalConnections($candidates);
    }

    private function localVolumePath(StorageVolume $volume, string $key): string
    {
        return StoragePath::localVolumePath($volume, $key);
    }

    private function writeToVolume(StorageVolume $volume, string $key, string $localPath): void
    {
        if ($volume->driver === 'local') {
            $target = $this->localVolumePath($volume, $key);
            if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0750, true) && ! is_dir(dirname($target))) {
                throw new RuntimeException('ساخت مسیر فایل روی فضای محلی هاست ناموفق بود.');
            }
            $temporary = dirname($target).'/.farast-upload-'.Str::uuid().'.tmp';
            try {
                if (! copy($localPath, $temporary)) throw new RuntimeException('کپی فایل موقت روی فضای محلی هاست ناموفق بود.');
                if (! rename($temporary, $target)) throw new RuntimeException('ثبت اتمیک فایل روی فضای محلی هاست ناموفق بود.');
            } finally {
                if (is_file($temporary)) @unlink($temporary);
            }
            return;
        }
        if ($volume->driver === 'filesir') {
            $this->filesIr()->putFile($volume, $key, $localPath);
            return;
        }
        if ($volume->driver !== 's3') throw new RuntimeException('آداپتور این نوع سرویس هنوز نصب نشده است.');
        $this->s3->putFile($volume, $key, $localPath);
    }

    private function verifyWrittenObject(StorageVolume $volume, string $key, string $expectedChecksum, int $expectedSize): void
    {
        if ($volume->driver === 'filesir') {
            $this->filesIr()->verifyUploadedObject($volume, $key, $expectedChecksum, $expectedSize);
            return;
        }
        if ($volume->driver === 's3') {
            $this->s3->verifyUploadedObject($volume, $key, $expectedChecksum, $expectedSize);
            return;
        }

        $temporary = tempnam(sys_get_temp_dir(), 'farast-storage-verify');
        if (! is_string($temporary)) {
            throw new RuntimeException('ساخت فایل موقت برای تأیید صحت آپلود ناموفق بود.');
        }

        try {
            $this->downloadTo($this->volumeDisk($volume), $key, $temporary);
            $actualChecksum = hash_file('sha256', $temporary);
            if (! is_string($actualChecksum) || ! hash_equals($expectedChecksum, $actualChecksum)) {
                throw new RuntimeException('Checksum فایل ذخیره‌شده با فایل اصلی مطابقت ندارد.');
            }
        } finally {
            @unlink($temporary);
        }
    }

    private function register(
        ?StorageVolume $volume,
        string $key,
        UploadedFile $file,
        string $checksum,
        string $classification,
        string $drive,
        string $sourceModule,
        ?string $sourceType,
        ?int $sourceId,
        ?int $productId,
        string $visibility,
        string $status,
        array $metadata = [],
        ?string $reservationKey = null
    ): array {
        return DB::transaction(function () use ($volume, $key, $file, $checksum, $classification, $drive, $sourceModule, $sourceType, $sourceId, $productId, $visibility, $status, $metadata, $reservationKey): array {
            $lockedVolume = $volume;
            if ($volume && $reservationKey !== null) {
                $lockedVolume = $this->lockActiveVolumeReservation($reservationKey, $volume, $key, (int) $file->getSize(), 'managed_file_upload');
            }
            $disk = $lockedVolume ? $this->volumeDisk($lockedVolume) : 'private';
            $record = StorageManagedFile::create([
                'storage_volume_id' => $lockedVolume?->id,
                'drive_key' => $drive,
                'file_key' => $key,
                'file_key_hash' => hash('sha256', $key),
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getMimeType(),
                'size_bytes' => (int) $file->getSize(),
                'checksum' => $checksum,
                'classification' => $classification,
                'source_module' => $sourceModule,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'product_id' => $productId,
                'visibility' => $visibility,
                'status' => $status,
                'metadata' => array_merge($metadata, ['disk' => $disk, 'original_extension' => $file->getClientOriginalExtension(), 'reference_pending' => true]),
            ]);

            if ($lockedVolume) {
                $lockedVolume->increment('used_bytes', (int) $file->getSize());
                $lockedVolume->increment('object_count');
                if ($reservationKey !== null) {
                    DB::table('storage_volume_reservations')->where('reservation_key', $reservationKey)->delete();
                }
            }

            return [
                'managed_file_id' => $record->id,
                'disk' => $disk,
                'path' => $key,
                'volume_id' => $lockedVolume?->id,
                'size_bytes' => (int) $file->getSize(),
                'mime' => $file->getMimeType(),
                'sha256' => $checksum,
                'status' => $status,
            ];
        });
    }
}