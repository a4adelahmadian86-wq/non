<?php

namespace App\Services;

use App\Models\StorageManagedFile;
use App\Models\StoreProductDocument;
use App\Models\StoreProductDocumentChunk;
use App\Models\StoreProductDocumentFact;
use App\Models\StoreProductDocumentPage;
use App\Services\Storage\KnowledgeBundleCipher;
use App\Services\Storage\KnowledgeBundleLocalCache;
use App\Services\Storage\StorageManager;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProductKnowledgeBundleReader
{
    public function __construct(
        private readonly StorageManager $storage,
        private readonly ProductMetadataReviewGate $reviewGate
    ) {}

    /**
     * Read an active, private, encrypted bundle. Stale approval is allowed only for
     * internal re-review and the purchased-document reader; AI consumers pass a
     * current approval and never fall back to SQL staging.
     */
    public function read(StoreProductDocument $document, ?array $validatedApproval = null, bool $allowStaleApproval = false): ?array
    {
        try {
            $document = $document->fresh(['file', 'product']) ?? $document;
            $pointer = (array) data_get($document->structure_json, 'knowledge_bundle', []);
            $managedId = (int) ($pointer['managed_file_id'] ?? 0);
            if ($managedId < 1 || ! $document->file || ! $document->product) {
                return null;
            }

            $managed = StorageManagedFile::query()->with('volume')->find($managedId);
            if (! $managed
                || $managed->status !== 'active'
                || $managed->storage_volume_id === null
                || $managed->drive_key !== 'iran_primary'
                || $managed->classification !== 'critical'
                || $managed->source_module !== 'ai-knowledge-bundle'
                || $managed->source_type !== StoreProductDocument::class
                || (int) $managed->source_id !== (int) $document->id
                || (int) $managed->product_id !== (int) $document->product_id
                || $managed->visibility !== 'private'
                || (bool) data_get($managed->metadata, 'reference_pending', false)
                || $managed->mime !== 'application/vnd.farast.knowledge-bundle'
                || (int) data_get($managed->metadata, 'knowledge_bundle_encryption_version', 0) !== 1
                || ! $managed->volume
                || $managed->volume->drive_key !== 'iran_primary'
                || ! $managed->volume->is_active
                || $managed->volume->status !== 'healthy'
                || (! app()->environment('testing') && (
                    $managed->volume->driver !== 's3'
                    || strtolower((string) $managed->volume->provider) !== 'arvan'
                    || strtolower((string) $managed->volume->region) !== 'ir-central1'
                    || strtolower((string) parse_url((string) $managed->volume->endpoint, PHP_URL_HOST)) !== 's3.ir-central1.arvanstorage.ir'
                    || (string) $managed->volume->bucket !== 'farast-knowledge-ir'
                ))) {
                return null;
            }

            $version = (int) ($pointer['version'] ?? 0);
            $disk = 'storage_volume:'.$managed->storage_volume_id;
            if ($version < 1
                || (string) ($pointer['disk'] ?? '') !== $disk
                || (string) ($pointer['path'] ?? '') !== (string) $managed->file_key
                || ! hash_equals(strtolower((string) $managed->checksum), strtolower((string) ($pointer['checksum'] ?? '')))
                || ! hash_equals(strtolower((string) $document->source_sha256), strtolower((string) ($pointer['source_sha256'] ?? '')))
                || (int) ($pointer['size_bytes'] ?? 0) !== (int) $managed->size_bytes
                || (int) data_get($managed->metadata, 'knowledge_bundle_version', 0) !== $version
                || ! hash_equals(strtolower((string) ($pointer['content_sha256'] ?? '')), strtolower((string) data_get($managed->metadata, 'knowledge_bundle_content_sha256', '')))
                || ! hash_equals(strtolower((string) $document->source_sha256), strtolower((string) $document->file->sha256))
                || (int) $document->product_file_id !== (int) $document->file->id
                || (int) $document->file->product_id !== (int) $document->product_id
                || ! $document->file->is_active
                || $document->file->scan_status !== 'clean'
                || $document->processing_status !== 'completed') {
                return null;
            }

            $storedReviewId = (string) data_get($managed->metadata, 'knowledge_bundle_review_id', '');
            $storedSnapshotHash = strtolower((string) data_get($managed->metadata, 'knowledge_bundle_review_snapshot_sha256', ''));
            if ($storedReviewId === '' || ! preg_match('/^[a-f0-9]{64}$/', $storedSnapshotHash)) {
                return null;
            }

            $approval = $validatedApproval;
            if (! $allowStaleApproval) {
                $approval ??= $this->reviewGate->checkKnowledge($document->product);
                if (! ($approval['approved'] ?? false)
                    || ! hash_equals($storedReviewId, (string) ($approval['review_id'] ?? ''))
                    || ! hash_equals($storedSnapshotHash, strtolower((string) ($approval['snapshot_sha256'] ?? '')))) {
                    return null;
                }
            }

            // Resolve optional bundle helpers only after an approved bundle is actually needed.
            $bundleCache = app(KnowledgeBundleLocalCache::class);
            $cipher = app(KnowledgeBundleCipher::class);
            $encrypted = $bundleCache->get(
                'managed:'.$managed->id.':'.$managed->file_key,
                strtolower((string) $managed->checksum),
                fn (): string => $this->storage->get($disk, (string) $managed->file_key)
            );
            if (! hash_equals(strtolower((string) $managed->checksum), hash('sha256', $encrypted))) {
                throw new \RuntimeException('checksum بسته رمزنگاری‌شده با رکورد ذخیره‌سازی مطابقت ندارد.');
            }

            $compressed = $cipher->decrypt($encrypted);
            $json = gzdecode($compressed, 64 * 1024 * 1024);
            if (! is_string($json) || $json === '') {
                throw new \RuntimeException('بازکردن بسته فشرده دانش ناموفق بود.');
            }

            $bundle = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($bundle)
                || (int) ($bundle['schema_version'] ?? 0) !== 1
                || (int) ($bundle['bundle_version'] ?? 0) !== $version
                || (int) ($bundle['document_id'] ?? 0) !== (int) $document->id
                || (int) ($bundle['product_id'] ?? 0) !== (int) $document->product_id
                || (int) ($bundle['source_file_id'] ?? 0) !== (int) $document->product_file_id
                || ! hash_equals(strtolower((string) $document->source_sha256), strtolower((string) ($bundle['source_sha256'] ?? '')))
                || ! hash_equals(strtolower((string) ($pointer['content_sha256'] ?? '')), strtolower((string) ($bundle['content_sha256'] ?? '')))
                || ! is_array($bundle['chunks'] ?? null)
                || ! is_array($bundle['facts'] ?? null)
                || ! is_array($bundle['pages'] ?? null)
                || ! is_array($bundle['review'] ?? null)
                || ! is_array(data_get($bundle, 'review.media_reports', []))
                || ! is_array(data_get($bundle, 'review.warnings', []))
                || (data_get($bundle, 'review.semantic_review_complete') !== true)
                || (data_get($bundle, 'review.extraction_complete') !== true)) {
                throw new \RuntimeException('شناسه یا نسخه بسته دانش با سند جاری مطابقت ندارد.');
            }

            $fingerprintPayload = $bundle;
            unset($fingerprintPayload['bundle_version'], $fingerprintPayload['content_sha256'], $fingerprintPayload['created_at']);
            $fingerprint = hash('sha256', json_encode($fingerprintPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (! hash_equals(strtolower((string) $bundle['content_sha256']), $fingerprint)
                || ! hash_equals($storedReviewId, (string) data_get($bundle, 'review.product_supervisor_review_id', ''))
                || ! hash_equals($storedSnapshotHash, strtolower((string) data_get($bundle, 'review.product_supervisor_snapshot_sha256', '')))
                || (! $allowStaleApproval && (! hash_equals((string) ($approval['review_id'] ?? ''), (string) data_get($bundle, 'review.product_supervisor_review_id', ''))
                    || ! hash_equals((string) ($approval['snapshot_sha256'] ?? ''), (string) data_get($bundle, 'review.product_supervisor_snapshot_sha256', ''))))) {
                throw new \RuntimeException('اثر انگشت محتوا یا تأیید ناظر بسته دانش معتبر نیست.');
            }

            foreach ((array) ($bundle['chunks'] ?? []) as $chunk) {
                if (! is_array($chunk)
                    || ! is_string($chunk['content'] ?? null)
                    || ! hash_equals(strtolower((string) ($chunk['content_sha256'] ?? '')), hash('sha256', (string) $chunk['content']))) {
                    throw new \RuntimeException('checksum یکی از قطعه‌های دانش معتبر نیست.');
                }
            }

            foreach ((array) ($bundle['facts'] ?? []) as $fact) {
                if (! is_array($fact)
                    || ($fact['verification_status'] ?? null) !== 'evidence_backed'
                    || ! is_string($fact['evidence'] ?? null)
                    || trim((string) $fact['evidence']) === ''
                    || ! hash_equals(strtolower((string) $bundle['source_sha256']), strtolower((string) ($fact['source_sha256'] ?? '')))) {
                    throw new \RuntimeException('یکی از factهای بسته دانش فاقد evidence یا منبع معتبر است.');
                }
            }

            foreach ((array) ($bundle['pages'] ?? []) as $page) {
                if (! is_array($page)
                    || ! is_string($page['content'] ?? null)
                    || ((string) $page['content'] !== ''
                        && ! hash_equals(strtolower((string) ($page['content_sha256'] ?? '')), hash('sha256', (string) $page['content'])))) {
                    throw new \RuntimeException('checksum یکی از صفحه‌های بسته دانش معتبر نیست.');
                }
            }

            return $bundle;
        } catch (Throwable $exception) {
            Log::warning('Product knowledge bundle read failed; AI knowledge remains unavailable until the private bundle is restored.', [
                'document_id' => (int) $document->id,
                'exception' => class_basename($exception),
            ]);
            return null;
        }
    }

    /**
     * Hydrate in-memory relations from the private bundle. SQL rows are only transient
     * processing/review staging and are pruned after an active bundle is committed.
     */
    public function hydrateDocument(StoreProductDocument $document, ?array $validatedApproval = null, bool $allowStaleApproval = false): bool
    {
        if (! $allowStaleApproval && $validatedApproval === null) {
            $document->loadMissing('product');
            if (! $document->product) {
                return false;
            }
            $validatedApproval = $this->reviewGate->checkKnowledge($document->product);
            if (! ($validatedApproval['approved'] ?? false)) {
                return false;
            }
        }

        $bundle = $this->read($document, $validatedApproval, $allowStaleApproval);
        if ($bundle === null) {
            return false;
        }

        $document->setRelation('chunks', collect((array) ($bundle['chunks'] ?? []))->map(
            fn (array $chunk) => new StoreProductDocumentChunk([
                'document_id' => $document->id,
                'chunk_index' => (int) ($chunk['chunk_index'] ?? 0),
                'chunk_type' => (string) ($chunk['chunk_type'] ?? 'text'),
                'locator_json' => (array) ($chunk['locator'] ?? []),
                'content_text' => (string) ($chunk['content'] ?? ''),
                'content_sha256' => (string) ($chunk['content_sha256'] ?? ''),
            ])
        )->values());

        $document->setRelation('facts', collect((array) ($bundle['facts'] ?? []))->map(
            fn (array $fact) => new StoreProductDocumentFact([
                'document_id' => $document->id,
                'source_sha256' => (string) ($fact['source_sha256'] ?? $bundle['source_sha256']),
                'fact_type' => (string) ($fact['type'] ?? ''),
                'fact_key' => (string) ($fact['key'] ?? ''),
                'fact_value' => (string) ($fact['value'] ?? ''),
                'evidence_text' => (string) ($fact['evidence'] ?? ''),
                'locator_json' => (array) ($fact['locator'] ?? []),
                'verification_status' => (string) ($fact['verification_status'] ?? ''),
            ])
        )->values());

        $structure = (array) ($document->structure_json ?? []);
        $review = (array) ($structure['ai_review'] ?? []);
        $review['summary'] = $bundle['summary'] ?? null;
        $review['findings'] = (array) ($bundle['findings'] ?? []);
        $review['warnings'] = (array) data_get($bundle, 'review.warnings', []);
        $review['media_reports'] = (array) data_get($bundle, 'review.media_reports', []);
        $review['provider_status'] = (array) data_get($bundle, 'review.reviewed_provider_status', []);
        $structure['ai_review'] = $review;
        $analysis = (array) ($bundle['document_analysis'] ?? []);
        $structure['completeness'] = (array) ($analysis['completeness'] ?? []);
        $inspection = array_merge((array) data_get($structure, 'inspection', []), (array) ($analysis['inspection'] ?? []));
        $inspection['detected_type'] = (string) ($analysis['detected_type'] ?? $document->detected_type ?? '');
        $structure['inspection'] = $inspection;
        $document->setAttribute('structure_json', $structure);

        $document->setRelation('pages', collect((array) ($bundle['pages'] ?? []))->map(
            fn (array $page) => new StoreProductDocumentPage([
                'document_id' => $document->id,
                'page_number' => (int) ($page['page_number'] ?? 0),
                'page_kind' => (string) ($page['page_kind'] ?? 'section'),
                'locator_key' => (string) ($page['locator_key'] ?? ''),
                'locator_json' => (array) ($page['locator'] ?? []),
                'content_text' => (string) ($page['content'] ?? ''),
                'content_sha256' => (string) ($page['content_sha256'] ?? ''),
                'has_extracted_text' => (bool) ($page['has_extracted_text'] ?? false),
            ])
        )->sortBy('page_number')->values());

        return true;
    }
}
