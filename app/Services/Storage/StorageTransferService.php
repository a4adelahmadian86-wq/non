<?php

namespace App\Services\Storage;

use App\Jobs\PublishProductKnowledgeBundle;
use App\Models\StorageManagedFile;
use App\Models\FarastStorageObject;
use App\Models\StorageBackupRun;
use App\Models\StorageVolume;
use App\Models\UserFile;
use App\Models\StoreProductFile;
use App\Models\StoreProductPreview;
use App\Models\StoreProductDocumentArtifact;
use App\Models\StoreProductDocument;
use App\Models\ConversationMessage;
use App\Models\TicketMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class StorageTransferService
{
    private readonly StorageManager $storage;

    public function __construct(
        private readonly S3CompatibleAdapter $s3,
        ?StorageManager $storage = null,
        private readonly ?FilesIrAdapter $filesIr = null
    ) {
        $this->storage = $storage ?? new StorageManager($s3, $this->filesIr);
    }

    private function filesIr(): FilesIrAdapter
    {
        return $this->filesIr ?? app(FilesIrAdapter::class);
    }

    private function isKnowledgeBundleCandidate(StorageManagedFile $file): bool
    {
        $productAssetTypes = [
            \App\Models\StoreProduct::class,
            \App\Models\StoreProductFile::class,
            StoreProductDocumentArtifact::class,
            \App\Models\StoreProductImage::class,
            StoreProductPreview::class,
        ];

        if (in_array((string) $file->source_type, $productAssetTypes, true)) {
            return false;
        }

        return $file->source_module === 'ai-knowledge-bundle'
            || $file->source_type === StoreProductDocument::class;
    }

    private function isValidatedKnowledgeBundle(StorageManagedFile $file): bool
    {
        $nameMatches = preg_match(
            '/^document-([1-9][0-9]*)-v([1-9][0-9]*)\\.json\\.gz$/i',
            (string) $file->original_name,
            $nameParts
        ) === 1;

        if (! $nameMatches
            || $file->classification !== 'critical'
            || $file->source_module !== 'ai-knowledge-bundle'
            || $file->source_type !== StoreProductDocument::class
            || $file->source_id === null
            || $file->product_id === null
            || $file->visibility !== 'private'
            || strtolower((string) $file->mime) !== 'application/vnd.farast.knowledge-bundle'
            || (int) data_get($file->metadata, 'knowledge_bundle_encryption_version', 0) !== 1
            || (int) $nameParts[1] !== (int) $file->source_id) {
            return false;
        }

        $document = StoreProductDocument::query()
            ->with(['file', 'product'])
            ->whereKey((int) $file->source_id)
            ->where('product_id', (int) $file->product_id)
            ->first();

        if (! $document
            || ! $document->file
            || $document->processing_status !== 'completed'
            || (int) $document->product_file_id < 1
            || (int) $document->file->id !== (int) $document->product_file_id
            || (int) $document->file->product_id !== (int) $file->product_id
            || ! (bool) $document->file->is_active
            || $document->file->scan_status !== 'clean'
            || ! hash_equals(strtolower((string) $document->source_sha256), strtolower((string) $document->file->sha256))) {
            return false;
        }

        $metadata = (array) $file->metadata;
        $bundlePointer = (array) data_get($document->structure_json, 'knowledge_bundle', []);
        $knowledgeApproval = $document->product
            ? app(\App\Services\ProductMetadataReviewGate::class)->checkKnowledge($document->product)
            : ['approved' => false];

        return ($knowledgeApproval['approved'] ?? false)
            && hash_equals((string) ($knowledgeApproval['review_id'] ?? ''), (string) ($metadata['knowledge_bundle_review_id'] ?? ''))
            && hash_equals((string) ($knowledgeApproval['snapshot_sha256'] ?? ''), (string) ($metadata['knowledge_bundle_review_snapshot_sha256'] ?? ''))
            && (int) ($metadata['knowledge_bundle_version'] ?? 0) === (int) $nameParts[2]
            && is_string($metadata['knowledge_bundle_source_sha256'] ?? null)
            && hash_equals(
                strtolower((string) $document->source_sha256),
                strtolower((string) $metadata['knowledge_bundle_source_sha256'])
            )
            && (int) ($bundlePointer['managed_file_id'] ?? 0) === (int) $file->id
            && (int) ($bundlePointer['version'] ?? 0) === (int) $nameParts[2]
            && is_string($bundlePointer['source_sha256'] ?? null)
            && hash_equals(
                strtolower((string) $document->source_sha256),
                strtolower((string) $bundlePointer['source_sha256'])
            )
            && is_string($bundlePointer['checksum'] ?? null)
            && hash_equals(
                strtolower((string) $file->checksum),
                strtolower((string) $bundlePointer['checksum'])
            );
    }

    private function lockedKnowledgeBundleMatches(
        StorageManagedFile $managed,
        StoreProductDocument $document,
        ?StoreProductFile $sourceFile
    ): bool {
        if (! preg_match('/^document-([1-9][0-9]*)-v([1-9][0-9]*)\\.json\\.gz$/i', (string) $managed->original_name, $parts)) {
            return false;
        }

        $version = (int) $parts[2];
        $metadata = (array) $managed->metadata;
        $pointer = (array) data_get($document->structure_json, 'knowledge_bundle', []);
        $product = \App\Models\StoreProduct::query()->whereKey((int) $document->product_id)->lockForUpdate()->first();
        $knowledgeApproval = $product
            ? app(\App\Services\ProductMetadataReviewGate::class)->checkKnowledge($product)
            : ['approved' => false];

        return ($knowledgeApproval['approved'] ?? false)
            && hash_equals((string) ($knowledgeApproval['review_id'] ?? ''), (string) ($metadata['knowledge_bundle_review_id'] ?? ''))
            && hash_equals((string) ($knowledgeApproval['snapshot_sha256'] ?? ''), (string) ($metadata['knowledge_bundle_review_snapshot_sha256'] ?? ''))
            && $managed->status === 'transferring'
            && $managed->storage_volume_id === null
            && $managed->classification === 'critical'
            && (int) data_get($metadata, 'knowledge_bundle_encryption_version', 0) === 1
            && $managed->source_module === 'ai-knowledge-bundle'
            && $managed->source_type === StoreProductDocument::class
            && (int) $managed->source_id === (int) $document->id
            && (int) $managed->product_id === (int) $document->product_id
            && (int) $parts[1] === (int) $document->id
            && $document->processing_status === 'completed'
            && $sourceFile !== null
            && (int) $document->product_file_id === (int) $sourceFile->id
            && (int) $sourceFile->product_id === (int) $document->product_id
            && (bool) $sourceFile->is_active
            && $sourceFile->scan_status === 'clean'
            && hash_equals(strtolower((string) $document->source_sha256), strtolower((string) $sourceFile->sha256))
            && (int) ($metadata['knowledge_bundle_version'] ?? 0) === $version
            && is_string($metadata['knowledge_bundle_source_sha256'] ?? null)
            && hash_equals(strtolower((string) $document->source_sha256), strtolower((string) $metadata['knowledge_bundle_source_sha256']))
            && (int) ($pointer['managed_file_id'] ?? 0) === (int) $managed->id
            && (int) ($pointer['version'] ?? 0) === $version
            && is_string($pointer['source_sha256'] ?? null)
            && hash_equals(strtolower((string) $document->source_sha256), strtolower((string) $pointer['source_sha256']))
            && is_string($pointer['checksum'] ?? null)
            && hash_equals(strtolower((string) $managed->checksum), strtolower((string) $pointer['checksum']))
            && (string) ($pointer['path'] ?? '') === (string) $managed->file_key;
    }

    private function targetDriveFor(StorageManagedFile $file): string
    {
        $knowledgeBundle = $this->isValidatedKnowledgeBundle($file);
        $productAsset = ! $knowledgeBundle && (
            $file->product_id !== null
            || str_contains(strtolower((string) $file->source_module), 'product')
            || in_array(strtolower((string) $file->source_module), ['products', 'store-cover'], true)
            || in_array((string) $file->source_type, [
                \App\Models\StoreProduct::class,
                \App\Models\StoreProductFile::class,
                StoreProductDocumentArtifact::class,
                \App\Models\StoreProductImage::class,
                StoreProductPreview::class,
            ], true)
            || $file->visibility === 'public'
        );

        return StorageManager::driveForStoragePolicy((string) $file->classification, $knowledgeBundle, $productAsset);
    }

    public function syncSourceReference(StorageManagedFile $file, string $disk): void
    {
        if (! $file->source_id || ! $file->source_type) return;
        $reference = match ($file->source_type) {
            UserFile::class => UserFile::find($file->source_id),
            StoreProductFile::class => StoreProductFile::find($file->source_id),
            StoreProductDocumentArtifact::class => StoreProductDocumentArtifact::with('document')->whereKey($file->source_id)->lockForUpdate()->first(),
            StoreProductDocument::class => StoreProductDocument::query()->whereKey($file->source_id)->lockForUpdate()->first(),
            ConversationMessage::class => ConversationMessage::find($file->source_id),
            TicketMessage::class => TicketMessage::find($file->source_id),
            FarastStorageObject::class => FarastStorageObject::find($file->source_id),
            default => null,
        };
        if (! $reference) return;

        if ($reference instanceof UserFile) {
            $isRemote = str_starts_with($disk, 'storage_volume:');
            $reference->update([
                'disk' => $disk, 'path' => $file->file_key,
                'status' => $isRemote ? 'remote' : 'pending_transfer',
                'remote_path' => $isRemote ? $file->file_key : null,
                'local_expires_at' => null,
                'remote_expires_at' => null,
                'transferred_at' => $isRemote ? now() : null,
            ]);
            return;
        }
        if ($reference instanceof StoreProductFile) {
            $reference->update(['disk' => $disk, 'path' => $file->file_key]);
            return;
        }

        if ($reference instanceof StoreProductDocument) {
            $structure = (array) ($reference->structure_json ?? []);
            $bundle = (array) data_get($structure, 'knowledge_bundle', []);
            $bundle['managed_file_id'] = (int) $file->id;
            $bundle['disk'] = $disk;
            $bundle['path'] = (string) $file->file_key;
            $bundle['storage_status'] = str_starts_with($disk, 'storage_volume:') ? 'active' : (string) $file->status;
            $bundle['checksum'] = (string) $file->checksum;
            $structure['knowledge_bundle'] = $bundle;
            $reference->update(['structure_json' => $structure]);
            return;
        }

        if ($reference instanceof StoreProductDocumentArtifact) {
            $isRestore = filled(data_get($file->metadata, 'restored_at'));
            if (! $isRestore && (string) $reference->path !== (string) $file->file_key) {
                return;
            }

            $oldDisk = $reference->disk ?: 'private';
            $oldPath = (string) $reference->path;
            $productId = (int) ($reference->document?->product_id ?? 0);
            $reference->update(['disk' => $disk, 'path' => $file->file_key]);
            $this->syncProductPreviewReferences($productId, $oldDisk, $oldPath, $disk, $file->file_key);
            return;
        }

        if ($reference instanceof FarastStorageObject) {
            $reference->update(['disk' => $disk, 'path' => $file->file_key]);
            return;
        }

        $attachments = (array) ($reference->attachments ?? []);
        $changed = false;
        foreach ($attachments as &$attachment) {
            if ((int) ($attachment['managed_file_id'] ?? 0) === (int) $file->id) {
                $attachment['disk'] = $disk;
                $attachment['path'] = $file->file_key;
                $changed = true;
            }
        }
        unset($attachment);
        if ($changed) $reference->update(['attachments' => $attachments]);
    }

    private function syncProductPreviewReferences(int $productId, string $oldDisk, string $oldPath, string $newDisk, string $newPath): void
    {
        if ($productId < 1 || $oldPath === '') return;

        StoreProductPreview::query()
            ->where('product_id', $productId)
            ->where(fn ($query) => $query->where('path', $oldPath)->orWhere('audio_path', $oldPath))
            ->lockForUpdate()
            ->get()
            ->each(function (StoreProductPreview $preview) use ($oldDisk, $oldPath, $newDisk, $newPath): void {
                $changes = [];
                if ((string) $preview->path === $oldPath && ($preview->disk ?: 'private') === $oldDisk) {
                    $changes['disk'] = $newDisk;
                    $changes['path'] = $newPath;
                }
                if ((string) $preview->audio_path === $oldPath && ($preview->audio_disk ?: 'private') === $oldDisk) {
                    $changes['audio_disk'] = $newDisk;
                    $changes['audio_path'] = $newPath;
                }
                if ($changes !== []) $preview->update($changes);
            });
    }

    public function rebindToStaging(StorageManagedFile $file, string $stagingPath): void
    {
        DB::transaction(function () use ($file, $stagingPath) {
            $stagingPath = StoragePath::normalizeObjectKey($stagingPath);
            $metadata = (array) $file->metadata;
            if ($file->storage_volume_id !== null) {
                // Keep the old object accounted for until its deletion is confirmed.
                // It is removed only after the restored staging copy reaches its target.
                $metadata['orphaned_source'] = [
                    'volume_id' => (int) $file->storage_volume_id,
                    'file_key' => (string) $file->file_key,
                    'pending_cleanup' => true,
                ];
            }
            $metadata['disk'] = 'private';
            $metadata['staging_disk'] = 'private';
            $targetDrive = $this->targetDriveFor($file);
            $metadata['target_drive'] = $targetDrive;
            $metadata['reference_pending'] = false;
            $metadata['restored_at'] = now()->toIso8601String();
            $file->update([
                'storage_volume_id' => null,
                'drive_key' => $targetDrive,
                'classification' => $targetDrive === 'foreign_primary' && $file->classification === 'critical'
                    ? StorageManager::NON_CRITICAL
                    : $file->classification,
                'file_key' => $stagingPath,
                'status' => 'pending_transfer',
                'metadata' => $metadata,
            ]);
            $this->syncSourceReference($file->fresh(), 'private');
        });
    }

    public function transferPending(int $limit = 100): int
    {
        if (StorageBackupRun::query()->where('source_name', 'snapshot_lock')->where('status', 'running')->where('started_at', '>=', now()->subHours(8))->exists()) {
            return 0;
        }

        $this->cleanupOrphanedSources(max(1, $limit));

        // Recover abandoned claims. A transfer request has a bounded HTTP timeout,
        // so a four-hour lease is deliberately longer than any valid single attempt.
        StorageManagedFile::query()
            ->where('status', 'transferring')
            ->where('updated_at', '<', now()->subHours(4))
            ->update(['status' => 'transfer_error']);

        // Claim rows in a short transaction. Concurrent scheduler/worker invocations
        // cannot select the same staged file after the claim commits.
        $files = DB::transaction(function () use ($limit) {
            $candidates = StorageManagedFile::query()
                ->whereNull('storage_volume_id')
                ->whereIn('status', ['pending_transfer', 'transfer_error'])
                ->orderBy('id')
                ->lockForUpdate()
                ->limit(max(1, $limit))
                ->get();

            $claimed = collect();
            foreach ($candidates as $file) {
                if (data_get($file->metadata, 'reference_pending', false)) {
                    continue;
                }

                $metadata = (array) $file->metadata;
                $metadata['transfer_started_at'] = now()->toIso8601String();
                $metadata['transfer_attempts'] = (int) ($metadata['transfer_attempts'] ?? 0) + 1;
                $file->update(['status' => 'transferring', 'metadata' => $metadata]);
                $claimed->push($file->fresh());
            }

            return $claimed;
        });

        $moved = 0;
        foreach ($files as $file) {
            if ($this->isKnowledgeBundleCandidate($file) && ! $this->isValidatedKnowledgeBundle($file)) {
                $metadata = (array) $file->metadata;
                $metadata['transfer_error'] = 'knowledge_bundle_validation_failed';
                $metadata['knowledge_bundle_validation_failed_at'] = now()->toIso8601String();
                $file->update(['status' => 'transfer_error', 'metadata' => $metadata]);
                continue;
            }

            $targetDrive = $this->targetDriveFor($file);
            $metadata = (array) $file->metadata;
            $metadata['target_drive'] = $targetDrive;
            if ($targetDrive !== $file->drive_key || data_get($file->metadata, 'target_drive') !== $targetDrive) {
                $file->update([
                    'drive_key' => $targetDrive,
                    'classification' => $targetDrive === 'foreign_primary' && $file->classification === 'critical'
                        ? StorageManager::NON_CRITICAL
                        : $file->classification,
                    'metadata' => $metadata,
                ]);
                $file = $file->fresh();
            }

            if ($targetDrive === 'local_private') {
                $sourceDisk = (string) data_get($file->metadata, 'staging_disk', 'private');
                if (! Storage::disk($sourceDisk)->exists($file->file_key)) {
                    $file->update(['status' => 'transfer_error', 'metadata' => array_merge((array) $file->metadata, ['transfer_error' => 'staging_file_missing'])]);
                    continue;
                }
                $metadata = (array) $file->metadata;
                $metadata['disk'] = $sourceDisk;
                $metadata['local_only'] = true;
                $file->update(['status' => 'active', 'metadata' => $metadata]);
                $this->syncSourceReference($file->fresh(), $sourceDisk);
                continue;
            }

            $targets = StorageVolume::query()
                ->where('drive_key', $targetDrive)
                ->where('is_active', true)
                ->where('status', 'healthy')
                ->where(fn ($q) => $q->whereNull('max_file_bytes')->orWhere('max_file_bytes', '>=', (int) $file->size_bytes))
                ->orderBy('priority')
                ->get();

            $target = null;
            $reservationKey = null;
            foreach ($targets as $candidate) {
                try {
                    $candidateReservation = $this->storage->reserveManagedFileTransfer($candidate, $file);
                    if (is_string($candidateReservation) && $candidateReservation !== '') {
                        $target = $candidate;
                        $reservationKey = $candidateReservation;
                        break;
                    }
                } catch (\Throwable $reservationException) {
                    report($reservationException);
                }
            }

            if (! $target || ! is_string($reservationKey)) {
                $file->update(['status' => 'pending_transfer']);
                continue;
            }

            $sourceDisk = (string) data_get($file->metadata, 'staging_disk', 'private');
            $source = Storage::disk($sourceDisk);
            if (! $source->exists($file->file_key)) {
                $this->storage->releaseManagedFileTransferReservation($reservationKey);
                $file->update([
                    'status' => 'transfer_error',
                    'metadata' => array_merge((array) $file->metadata, ['transfer_error' => 'staging_file_missing']),
                ]);
                continue;
            }

            $temp = tempnam(sys_get_temp_dir(), 'farast-transfer');
            if (! is_string($temp)) {
                $this->storage->releaseManagedFileTransferReservation($reservationKey);
                $file->update(['status' => 'transfer_error']);
                continue;
            }

            $uploaded = false;
            $writeAttempted = false;
            $destinationVerified = false;
            try {
                $stream = $source->readStream($file->file_key);
                if (! is_resource($stream)) {
                    throw new RuntimeException('خواندن جریان فایل موقت ناموفق بود.');
                }
                $out = fopen($temp, 'wb');
                if (! is_resource($out)) {
                    fclose($stream);
                    throw new RuntimeException('ساخت فایل موقت انتقال ناموفق بود.');
                }
                try {
                    if (stream_copy_to_stream($stream, $out) === false) {
                        throw new RuntimeException('انتقال جریان فایل موقت ناموفق بود.');
                    }
                } finally {
                    fclose($out);
                    fclose($stream);
                }

                $sourceHash = hash_file('sha256', $temp);
                if (! is_string($sourceHash) || ! hash_equals((string) $file->checksum, $sourceHash)) {
                    throw new RuntimeException('Checksum فایل مبدأ با رکورد ذخیره‌سازی مطابقت ندارد.');
                }

                $objectKey = StoragePath::normalizeObjectKey($file->file_key);
                if ($target->driver === 's3') {
                    $writeAttempted = true;
                    $this->s3->putFile($target, $objectKey, $temp);
                    $uploaded = true;
                    // Confirm the remote object with one metadata-only HEAD request.
                    // Re-downloading the whole object here needlessly consumes provider egress.
                    $this->s3->verifyUploadedObject(
                        $target,
                        $objectKey,
                        (string) $file->checksum,
                        (int) $file->size_bytes
                    );
                    $destinationHash = (string) $file->checksum;
                } elseif ($target->driver === 'filesir') {
                    $writeAttempted = true;
                    $this->filesIr()->putFile($target, $objectKey, $temp);
                    $uploaded = true;
                    $this->filesIr()->verifyUploadedObject($target, $objectKey, (string) $file->checksum, (int) $file->size_bytes);
                    $destinationHash = (string) $file->checksum;
                } elseif ($target->driver === 'local') {
                    $destination = StoragePath::localVolumePath($target, $objectKey);
                    if (! is_dir(dirname($destination)) && ! mkdir(dirname($destination), 0750, true) && ! is_dir(dirname($destination))) {
                        throw new RuntimeException('ساخت پوشه مقصد ناموفق بود.');
                    }
                    $destinationTemp = dirname($destination).'/.farast-transfer-'.bin2hex(random_bytes(12)).'.tmp';
                    $writeAttempted = true;
                    try {
                        if (! copy($temp, $destinationTemp) || ! rename($destinationTemp, $destination)) {
                            throw new RuntimeException('ثبت اتمیک فایل روی مقصد ناموفق بود.');
                        }
                    } finally {
                        if (is_file($destinationTemp)) @unlink($destinationTemp);
                    }
                    $uploaded = true;
                    $destinationHash = hash_file('sha256', $destination);
                } else {
                    throw new RuntimeException('درایور مقصد برای انتقال فایل پشتیبانی نمی‌شود.');
                }

                if (! is_string($destinationHash) || ! hash_equals((string) $file->checksum, $destinationHash)) {
                    throw new RuntimeException('Checksum فایل مقصد پس از انتقال با نسخه مبدأ مطابقت ندارد.');
                }
                $destinationVerified = true;

                $newDisk = 'storage_volume:'.$target->id;
                $transferResult = DB::transaction(function () use ($file, $target, $newDisk, $reservationKey, $objectKey): string {
                    // Stable lock order: managed object -> original product file -> document.
                    $lockedFile = StorageManagedFile::query()->lockForUpdate()->find($file->id);
                    if (! $lockedFile) {
                        return 'claim_changed';
                    }
                    if ($lockedFile->status !== 'transferring' || $lockedFile->storage_volume_id !== null) {
                        return $lockedFile->status === 'active'
                            && (int) $lockedFile->storage_volume_id === (int) $target->id
                            ? 'claim_changed_shared'
                            : 'claim_changed';
                    }

                    if ($this->isKnowledgeBundleCandidate($lockedFile)) {
                        $documentSnapshot = StoreProductDocument::query()->find((int) $lockedFile->source_id);
                        $sourceFile = $documentSnapshot
                            ? StoreProductFile::query()->whereKey((int) $documentSnapshot->product_file_id)->lockForUpdate()->first()
                            : null;
                        $lockedDocument = StoreProductDocument::query()
                            ->whereKey((int) $lockedFile->source_id)
                            ->lockForUpdate()
                            ->first();

                        if (! $lockedDocument || ! $this->lockedKnowledgeBundleMatches($lockedFile, $lockedDocument, $sourceFile)) {
                            return 'knowledge_stale';
                        }
                    }

                    $lockedFile->update([
                        'storage_volume_id' => $target->id,
                        'status' => 'active',
                        'metadata' => array_merge((array) $lockedFile->metadata, [
                            'disk' => $newDisk,
                            'transferred_at' => now()->toIso8601String(),
                            'transfer_error' => null,
                        ]),
                    ]);
                    $this->syncSourceReference($lockedFile->fresh(), $newDisk);
                    $this->storage->commitManagedFileTransferReservation(
                        $reservationKey,
                        $target,
                        $objectKey,
                        (int) $lockedFile->size_bytes
                    );

                    return 'committed';
                });

                if ($transferResult === 'knowledge_stale') {
                    // The source or versioned pointer changed while the remote write was in flight.
                    // Never activate the stale object or rewrite the document's newer pointer.
                    $cleanupSucceeded = false;
                    try {
                        if ($target->driver === 's3') {
                            $this->s3->delete($target, $objectKey);
                        } elseif ($target->driver === 'filesir') {
                            $this->filesIr()->delete($target, $objectKey);
                        } elseif ($target->driver === 'local') {
                            $destination = StoragePath::localVolumePath($target, $objectKey);
                            if (is_file($destination) && ! @unlink($destination)) {
                                throw new RuntimeException('پاک‌سازی بسته دانش منسوخ از مقصد ناموفق بود.');
                            }
                        }
                        $cleanupSucceeded = true;
                    } catch (\Throwable $cleanupException) {
                        report($cleanupException);
                        $target->update([
                            'status' => 'error',
                            'last_checked_at' => now(),
                            'metadata' => array_merge((array) $target->metadata, [
                                'stale_knowledge_object_cleanup_error' => mb_substr($cleanupException->getMessage(), 0, 300),
                            ]),
                        ]);
                    }

                    if ($cleanupSucceeded) {
                        $this->storage->releaseManagedFileTransferReservation($reservationKey);
                    } else {
                        $this->storage->rollbackManagedFileTransfer($reservationKey, $target, $objectKey);
                    }

                    $freshFile = $file->fresh();
                    if ($freshFile) {
                        $metadata = (array) $freshFile->metadata;
                        $metadata['transfer_error'] = 'knowledge_bundle_source_or_pointer_changed_during_transfer';
                        $metadata['stale_destination_cleanup_succeeded'] = $cleanupSucceeded;
                        $freshFile->update(['status' => 'transfer_error', 'metadata' => $metadata]);
                    }
                    continue;
                }

                if ($transferResult !== 'committed') {
                    if ($transferResult === 'claim_changed_shared') {
                        // Another worker committed the same destination object; release only our duplicate reservation.
                        $this->storage->releaseManagedFileTransferReservation($reservationKey);
                    } else {
                        // The record moved elsewhere or disappeared; remove our unreferenced destination object.
                        $this->storage->rollbackManagedFileTransfer($reservationKey, $target, $objectKey);
                    }
                    continue;
                }

                try {
                    if ($source->exists($file->file_key) && ! $source->delete($file->file_key)) {
                        throw new RuntimeException('پاک‌سازی نسخه موقت پس از انتقال ناموفق بود.');
                    }
                } catch (\Throwable $cleanupException) {
                    report($cleanupException);
                    $file->update(['metadata' => array_merge((array) $file->fresh()->metadata, [
                        'staging_cleanup_pending' => true,
                        'staging_cleanup_error' => mb_substr($cleanupException->getMessage(), 0, 300),
                    ])]);
                }

                $this->cleanupOrphanedSource($file->fresh());

                // This follow-up is best-effort: a synchronous queue failure must
                // never roll back an already committed remote object.
                try {
                    $committedFile = $file->fresh();
                    if ($committedFile && $this->isKnowledgeBundleCandidate($committedFile)) {
                        PublishProductKnowledgeBundle::dispatch((int) $committedFile->source_id);
                    }
                } catch (\Throwable $dispatchException) {
                    report($dispatchException);
                }

                $moved++;
            } catch (\Throwable $exception) {
                if ($uploaded || $writeAttempted) {
                    $this->storage->rollbackManagedFileTransfer($reservationKey, $target, $file->file_key);
                } else {
                    $this->storage->releaseManagedFileTransferReservation($reservationKey);
                }
                if ($writeAttempted && ! $destinationVerified) {
                    $target->update([
                        'status' => 'error',
                        'last_checked_at' => now(),
                        'metadata' => array_merge((array) $target->metadata, ['last_error' => mb_substr($exception->getMessage(), 0, 400)]),
                    ]);
                }
                $file->update([
                    'status' => 'transfer_error',
                    'metadata' => array_merge((array) $file->fresh()->metadata, [
                        'transfer_error' => mb_substr($exception->getMessage(), 0, 400),
                    ]),
                ]);
            } finally {
                @unlink($temp);
            }
        }

        return $moved;
    }

    private function cleanupOrphanedSources(int $limit): void
    {
        StorageManagedFile::query()
            ->whereIn('status', ['active', 'deleted'])
            ->whereNotNull('metadata->orphaned_source->volume_id')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (StorageManagedFile $file): void {
                if (data_get($file->metadata, 'orphaned_source.pending_cleanup')) {
                    $this->cleanupOrphanedSource($file);
                }
            });
    }

    private function cleanupOrphanedSource(StorageManagedFile $file): void
    {
        $orphan = data_get($file->metadata, 'orphaned_source');
        $volumeId = (int) data_get($orphan, 'volume_id', 0);
        $key = (string) data_get($orphan, 'file_key', '');
        if ($volumeId < 1 || $key === '') return;

        $claimed = DB::transaction(function () use ($file): bool {
            $locked = StorageManagedFile::query()->lockForUpdate()->find($file->id);
            $orphan = data_get($locked?->metadata, 'orphaned_source');
            if (! $locked || ! data_get($orphan, 'pending_cleanup', false)) return false;
            $retryAfter = data_get($orphan, 'cleanup_retry_after');
            if ($retryAfter && Carbon::parse($retryAfter)->isFuture()) return false;
            $startedAt = data_get($orphan, 'cleanup_started_at');
            if ($startedAt && Carbon::parse($startedAt)->gt(now()->subMinutes(15))) return false;
            $metadata = (array) $locked->metadata;
            $metadata['orphaned_source']['cleanup_started_at'] = now()->toIso8601String();
            $locked->update(['metadata' => $metadata]);
            return true;
        });
        if (! $claimed) return;

        try {
            $volume = StorageVolume::findOrFail($volumeId);
            $key = StoragePath::normalizeObjectKey($key);
            if ($volume->driver === 'local') {
                $path = StoragePath::localVolumePath($volume, $key);
                if (is_file($path) && ! @unlink($path)) {
                    throw new RuntimeException('حذف نسخه قدیمی فایل بازیابی‌شده از فضای محلی ناموفق بود.');
                }
            } elseif ($volume->driver === 'filesir') {
                $this->filesIr()->delete($volume, $key);
            } elseif ($volume->driver === 's3') {
                $this->s3->delete($volume, $key);
            } else {
                throw new RuntimeException('درایور فضای مبدأ برای پاک‌سازی نسخه قدیمی پشتیبانی نمی‌شود.');
            }

            DB::transaction(function () use ($file, $volumeId, $key): void {
                $locked = StorageManagedFile::query()->lockForUpdate()->find($file->id);
                $current = data_get($locked?->metadata, 'orphaned_source');
                if (! $locked || (int) data_get($current, 'volume_id') !== $volumeId || (string) data_get($current, 'file_key') !== $key) return;
                DB::table('storage_volumes')->where('id', $volumeId)->update([
                    'used_bytes' => DB::raw('CASE WHEN used_bytes >= '.(int) $locked->size_bytes.' THEN used_bytes - '.(int) $locked->size_bytes.' ELSE 0 END'),
                    'object_count' => DB::raw('CASE WHEN object_count > 0 THEN object_count - 1 ELSE 0 END'),
                ]);
                $metadata = (array) $locked->metadata;
                unset($metadata['orphaned_source']);
                $locked->update(['metadata' => $metadata]);
            });
        } catch (\Throwable $exception) {
            $locked = StorageManagedFile::find($file->id);
            if ($locked) {
                $metadata = (array) $locked->metadata;
                unset($metadata['orphaned_source']['cleanup_started_at']);
                $metadata['orphaned_source']['last_error'] = mb_substr($exception->getMessage(), 0, 300);
                $metadata['orphaned_source']['last_attempt_at'] = now()->toIso8601String();
                $metadata['orphaned_source']['cleanup_retry_after'] = now()->addMinutes(10)->toIso8601String();
                $locked->update(['metadata' => $metadata]);
            }
            report($exception);
        }
    }

}