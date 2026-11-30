<?php

namespace App\Services;

use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Models\StoreProductDocument;
use App\Models\StoreProductDocumentArtifact;
use App\Services\Storage\StorageManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class ProductKnowledgeBundleService
{
    private const FORMAT = 'farast-product-knowledge-bundle';
    private const SHARD_FORMAT = 'farast-product-knowledge-shard';

    public function __construct(private readonly ProductKnowledgeBundleCipher $cipher) {}

    /**
     * Publish immutable, compressed and encrypted shards to the Iran-primary volume.
     * SQL remains authoritative unless every shard and the final manifest are active
     * on the Iran-primary volume and the artifact pointer commits successfully.
     */
    public function publish(StoreProductDocument $document, StorageManager $storage): array
    {
        $document = StoreProductDocument::query()
            ->with(['file', 'chunks', 'facts', 'pages'])
            ->findOrFail($document->id);

        if (! in_array($document->processing_status, ['completed', 'extracted', 'partial'], true)
            || ! $document->file
            || ! hash_equals((string) $document->source_sha256, (string) $document->file->sha256)) {
            return ['status' => 'not_ready', 'reason' => 'source_or_processing_state_not_current'];
        }

        if (! StorageVolume::query()
            ->where('drive_key', 'iran_primary')
            ->where('is_active', true)
            ->where('status', 'healthy')
            ->exists()) {
            return ['status' => 'pending_storage', 'reason' => 'iran_primary_unavailable'];
        }

        $existing = $document->artifacts()
            ->where('artifact_type', 'knowledge_bundle')
            ->where('version', max(1, (int) $document->extraction_version))
            ->first();
        if ($existing
            && hash_equals((string) data_get($existing->metadata_json, 'source_sha256', ''), (string) $document->source_sha256)
            && $this->readKnowledge($document, $storage) !== null) {
            return ['status' => 'already_published', 'artifact_id' => $existing->id];
        }

        $schemaVersion = max(1, (int) config('storage_management.knowledge.schema_version', 1));
        $stored = [];
        try {
            $sourceItems = [
                'chunks' => $document->chunks->map(fn ($item): array => [
                    'id' => (int) $item->id,
                    'chunk_index' => (int) $item->chunk_index,
                    'chunk_type' => (string) $item->chunk_type,
                    'locator_json' => (array) ($item->locator_json ?? []),
                    'content_text' => (string) $item->content_text,
                    'content_sha256' => (string) $item->content_sha256,
                    'metadata_json' => (array) ($item->metadata_json ?? []),
                ])->all(),
                'facts' => $document->facts
                    ->where('verification_status', 'evidence_backed')
                    ->where('source_sha256', $document->source_sha256)
                    ->map(fn ($item): array => [
                        'id' => (int) $item->id,
                        'source_sha256' => (string) $item->source_sha256,
                        'fact_type' => (string) $item->fact_type,
                        'fact_key' => (string) $item->fact_key,
                        'fact_value' => (string) $item->fact_value,
                        'evidence_text' => (string) $item->evidence_text,
                        'locator_json' => (array) ($item->locator_json ?? []),
                        'verification_status' => (string) $item->verification_status,
                    ])->values()->all(),
                'pages' => $document->pages->map(fn ($item): array => [
                    'id' => (int) $item->id,
                    'page_number' => (int) $item->page_number,
                    'page_kind' => (string) $item->page_kind,
                    'locator_key' => $item->locator_key,
                    'locator_json' => (array) ($item->locator_json ?? []),
                    'content_text' => (string) $item->content_text,
                    'content_html' => (string) $item->content_html,
                    'content_sha256' => (string) $item->content_sha256,
                    'has_extracted_text' => (bool) $item->has_extracted_text,
                ])->all(),
            ];

            $shards = [];
            foreach ($sourceItems as $type => $items) {
                foreach ($this->splitIntoShards($type, $items) as $index => $shardItems) {
                    $payload = [
                        'format' => self::SHARD_FORMAT,
                        'schema_version' => $schemaVersion,
                        'document_id' => (int) $document->id,
                        'source_sha256' => (string) $document->source_sha256,
                        'extraction_version' => (int) $document->extraction_version,
                        'type' => $type,
                        'index' => (int) $index,
                        'items' => $shardItems,
                    ];
                    $plain = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $compressed = gzencode($plain, 9, FORCE_GZIP);
                    if (! is_string($compressed)) {
                        throw new RuntimeException('فشرده‌سازی قطعه دانش محصول ناموفق بود.');
                    }
                    $encrypted = $this->cipher->encrypt($compressed);
                    $managed = $storage->storeContents(
                        $encrypted,
                        'knowledge-'.$type.'-'.$index.'.fkb',
                        'application/octet-stream',
                        StorageManager::CRITICAL,
                        'product-knowledge-bundle',
                        StoreProductDocument::class,
                        (int) $document->id,
                        (int) $document->product_id,
                        'private'
                    );
                    $stored[] = $managed;
                    $this->assertIranPrimaryManagedFile($managed);

                    $range = $this->shardRange($type, $shardItems);
                    $shards[] = [
                        'type' => $type,
                        'index' => (int) $index,
                        'managed_file_id' => (int) $managed['managed_file_id'],
                        'disk' => (string) $managed['disk'],
                        'path' => (string) $managed['path'],
                        'stored_sha256' => (string) $managed['sha256'],
                        'stored_size_bytes' => (int) $managed['size_bytes'],
                        'plain_size_bytes' => strlen($plain),
                        'compressed_size_bytes' => strlen($compressed),
                        'item_count' => count($shardItems),
                        'range' => $range,
                    ];
                    sodium_memzero($plain);
                    sodium_memzero($compressed);
                    sodium_memzero($encrypted);
                }
            }

            $manifest = [
                'format' => self::FORMAT,
                'schema_version' => $schemaVersion,
                'document_id' => (int) $document->id,
                'product_id' => (int) $document->product_id,
                'source_sha256' => (string) $document->source_sha256,
                'extraction_version' => (int) $document->extraction_version,
                'created_at' => now()->toIso8601String(),
                'counts' => [
                    'chunks' => count($sourceItems['chunks']),
                    'facts' => count($sourceItems['facts']),
                    'pages' => count($sourceItems['pages']),
                ],
                'shards' => $shards,
            ];
            $manifestPlain = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $manifestCompressed = gzencode($manifestPlain, 9, FORCE_GZIP);
            if (! is_string($manifestCompressed)) {
                throw new RuntimeException('فشرده‌سازی فهرست دانش محصول ناموفق بود.');
            }
            $manifestEncrypted = $this->cipher->encrypt($manifestCompressed);
            $manifestManaged = $storage->storeContents(
                $manifestEncrypted,
                'knowledge-manifest.fkb',
                'application/octet-stream',
                StorageManager::CRITICAL,
                'product-knowledge-bundle',
                StoreProductDocument::class,
                (int) $document->id,
                (int) $document->product_id,
                'private'
            );
            $stored[] = $manifestManaged;
            $this->assertIranPrimaryManagedFile($manifestManaged);

            $artifact = DB::transaction(function () use ($document, $manifestManaged, $manifest, $schemaVersion, $shards, $stored, $storage): StoreProductDocumentArtifact {
                $locked = StoreProductDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
                $file = $locked->file()->lockForUpdate()->first();
                if (! $file
                    || ! hash_equals((string) $locked->source_sha256, (string) $document->source_sha256)
                    || ! hash_equals((string) $file->sha256, (string) $locked->source_sha256)
                    || (int) $locked->extraction_version !== (int) $document->extraction_version) {
                    throw new RuntimeException('منبع سند هنگام انتشار بسته دانش تغییر کرده است.');
                }

                $artifact = $locked->artifacts()->updateOrCreate(
                    [
                        'artifact_type' => 'knowledge_bundle',
                        'version' => max(1, (int) $locked->extraction_version),
                    ],
                    [
                        'disk' => (string) $manifestManaged['disk'],
                        'path' => (string) $manifestManaged['path'],
                        'mime' => 'application/vnd.farast.knowledge-bundle',
                        'size_bytes' => (int) $manifestManaged['size_bytes'],
                        'sha256' => (string) $manifestManaged['sha256'],
                        'metadata_json' => [
                            'source_sha256' => (string) $locked->source_sha256,
                            'schema_version' => $schemaVersion,
                            'extraction_version' => (int) $locked->extraction_version,
                            'manifest_plain_sha256' => hash('sha256', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
                            'shard_count' => count($shards),
                            'counts' => $manifest['counts'],
                            'published_at' => now()->toIso8601String(),
                            'storage_tier' => 'iran_primary',
                        ],
                    ]
                );

                foreach ($stored as $managed) {
                    $storage->bindReference(
                        (int) $managed['managed_file_id'],
                        StoreProductDocumentArtifact::class,
                        (int) $artifact->id,
                        (int) $locked->product_id
                    );
                }

                $structure = (array) ($locked->structure_json ?? []);
                $structure['knowledge_bundle'] = [
                    'status' => 'ready',
                    'artifact_id' => (int) $artifact->id,
                    'schema_version' => $schemaVersion,
                    'extraction_version' => (int) $locked->extraction_version,
                    'source_sha256' => (string) $locked->source_sha256,
                    'shard_count' => count($shards),
                    'published_at' => now()->toIso8601String(),
                ];
                $locked->update(['structure_json' => $structure]);

                return $artifact;
            }, 3);

            return [
                'status' => 'published',
                'artifact_id' => (int) $artifact->id,
                'shard_count' => count($shards),
                'counts' => $manifest['counts'],
            ];
        } catch (Throwable $exception) {
            foreach ($stored as $managed) {
                try {
                    $storage->delete((string) $managed['disk'], (string) $managed['path']);
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }
            report($exception);

            return ['status' => 'failed', 'reason' => 'bundle_publish_failed'];
        }
    }

    /**
     * Return bundle arrays only when every requested shard is authenticated and
     * belongs to the current source/extraction version. Null means SQL fallback.
     */
    public function readKnowledge(StoreProductDocument $document, StorageManager $storage): ?array
    {
        return $this->readTypes($document, $storage, ['chunks', 'facts']);
    }

    public function readChunks(StoreProductDocument $document, StorageManager $storage): ?array
    {
        $bundle = $this->readTypes($document, $storage, ['chunks']);

        return $bundle['chunks'] ?? null;
    }

    public function readFacts(StoreProductDocument $document, StorageManager $storage): ?array
    {
        $bundle = $this->readTypes($document, $storage, ['facts']);

        return $bundle['facts'] ?? null;
    }

    public function readPage(StoreProductDocument $document, int $pageNumber, StorageManager $storage): ?object
    {
        if ($pageNumber < 1) {
            return null;
        }

        $manifest = $this->loadManifest($document, $storage);
        if (! $manifest) {
            return null;
        }

        foreach ((array) $manifest['shards'] as $shard) {
            if (($shard['type'] ?? null) !== 'pages'
                || $pageNumber < (int) data_get($shard, 'range.first', 0)
                || $pageNumber > (int) data_get($shard, 'range.last', 0)) {
                continue;
            }

            $items = $this->loadShard($document, $storage, $shard);
            if ($items === null) {
                return null;
            }
            foreach ($items as $item) {
                if ((int) ($item['page_number'] ?? 0) === $pageNumber) {
                    return (object) [
                        'id' => (int) ($item['id'] ?? 0),
                        'page_number' => (int) $item['page_number'],
                        'page_kind' => (string) ($item['page_kind'] ?? 'document_page'),
                        'locator_key' => $item['locator_key'] ?? null,
                        'locator_json' => (array) ($item['locator_json'] ?? []),
                        'content_text' => (string) ($item['content_text'] ?? ''),
                        'content_html' => (string) ($item['content_html'] ?? ''),
                        'content_sha256' => (string) ($item['content_sha256'] ?? ''),
                        'has_extracted_text' => (bool) ($item['has_extracted_text'] ?? false),
                    ];
                }
            }
        }

        return null;
    }

    private function readTypes(StoreProductDocument $document, StorageManager $storage, array $types): ?array
    {
        $manifest = $this->loadManifest($document, $storage);
        if (! $manifest) {
            return null;
        }

        $result = [];
        foreach ($types as $type) {
            $result[$type] = [];
            foreach ((array) $manifest['shards'] as $shard) {
                if (($shard['type'] ?? null) !== $type) {
                    continue;
                }
                $items = $this->loadShard($document, $storage, $shard);
                if ($items === null) {
                    return null;
                }
                foreach ($items as $item) {
                    $result[$type][] = (object) $item;
                }
            }
            if (count($result[$type]) !== (int) data_get($manifest, 'counts.'.$type, -1)) {
                return null;
            }
        }

        return $result;
    }

    private function loadManifest(StoreProductDocument $document, StorageManager $storage): ?array
    {
        try {
            $artifact = $document->artifacts()
                ->where('artifact_type', 'knowledge_bundle')
                ->where('version', max(1, (int) $document->extraction_version))
                ->first();
            if (! $artifact
                || ! hash_equals((string) data_get($artifact->metadata_json, 'source_sha256', ''), (string) $document->source_sha256)
                || ! hash_equals((string) $document->source_sha256, (string) ($document->file?->sha256 ?? ''))) {
                return null;
            }

            $encrypted = $storage->get($artifact->disk ?: 'private', $artifact->path);
            if (! hash_equals((string) $artifact->sha256, hash('sha256', $encrypted))) {
                return null;
            }

            $compressed = $this->cipher->decrypt($encrypted);
            $plain = gzdecode($compressed);
            if (! is_string($plain)) {
                return null;
            }
            $manifest = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($manifest)
                || ($manifest['format'] ?? null) !== self::FORMAT
                || (int) ($manifest['schema_version'] ?? 0) !== (int) data_get($artifact->metadata_json, 'schema_version', 0)
                || (int) ($manifest['document_id'] ?? 0) !== (int) $document->id
                || (int) ($manifest['extraction_version'] ?? 0) !== (int) $document->extraction_version
                || ! hash_equals((string) ($manifest['source_sha256'] ?? ''), (string) $document->source_sha256)
                || ! is_array($manifest['shards'] ?? null)) {
                return null;
            }

            return $manifest;
        } catch (Throwable $exception) {
            Log::warning('Product knowledge bundle manifest could not be read', [
                'document_id' => $document->id,
                'exception' => class_basename($exception),
            ]);

            return null;
        }
    }

    private function loadShard(StoreProductDocument $document, StorageManager $storage, array $shard): ?array
    {
        try {
            $managedFileId = (int) ($shard['managed_file_id'] ?? 0);
            $disk = (string) ($shard['disk'] ?? '');
            $path = (string) ($shard['path'] ?? '');
            $expectedHash = (string) ($shard['stored_sha256'] ?? '');
            if ($managedFileId < 1 || ! str_starts_with($disk, 'storage_volume:') || $path === '' || ! preg_match('/^[a-f0-9]{64}$/i', $expectedHash)) {
                return null;
            }

            $managed = StorageManagedFile::query()->find($managedFileId);
            if (! $managed
                || $managed->status !== 'active'
                || $managed->drive_key !== 'iran_primary'
                || (int) $managed->storage_volume_id !== (int) substr($disk, 15)
                || ! hash_equals((string) $managed->checksum, $expectedHash)) {
                return null;
            }

            $encrypted = $storage->get($disk, $path);
            if (! hash_equals($expectedHash, hash('sha256', $encrypted))) {
                return null;
            }
            $compressed = $this->cipher->decrypt($encrypted);
            $plain = gzdecode($compressed);
            if (! is_string($plain)) {
                return null;
            }
            $payload = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($payload)
                || ($payload['format'] ?? null) !== self::SHARD_FORMAT
                || (int) ($payload['document_id'] ?? 0) !== (int) $document->id
                || ! hash_equals((string) ($payload['source_sha256'] ?? ''), (string) $document->source_sha256)
                || (int) ($payload['extraction_version'] ?? 0) !== (int) $document->extraction_version
                || ($payload['type'] ?? null) !== ($shard['type'] ?? null)
                || ! is_array($payload['items'] ?? null)
                || count($payload['items']) !== (int) ($shard['item_count'] ?? -1)) {
                return null;
            }

            return $payload['items'];
        } catch (Throwable $exception) {
            Log::warning('Product knowledge bundle shard could not be read', [
                'document_id' => $document->id,
                'shard_type' => $shard['type'] ?? 'unknown',
                'shard_index' => $shard['index'] ?? null,
                'exception' => class_basename($exception),
            ]);

            return null;
        }
    }

    private function assertIranPrimaryManagedFile(array $managed): void
    {
        if (($managed['status'] ?? null) !== 'active'
            || ! str_starts_with((string) ($managed['disk'] ?? ''), 'storage_volume:')) {
            throw new RuntimeException('بسته دانش محصول فقط پس از انتقال کامل به فضای اصلی ایران قابل انتشار است.');
        }

        $file = StorageManagedFile::query()->find((int) ($managed['managed_file_id'] ?? 0));
        if (! $file
            || $file->status !== 'active'
            || $file->drive_key !== 'iran_primary'
            || ! $file->storage_volume_id) {
            throw new RuntimeException('فایل بسته دانش محصول در فضای اصلی ایران تأیید نشد.');
        }

        $volume = $file->volume;
        if (! $volume || $volume->drive_key !== 'iran_primary') {
            throw new RuntimeException('مقصد بسته دانش محصول فضای اصلی ایران نیست.');
        }
    }

    private function splitIntoShards(string $type, array $items): array
    {
        if ($items === []) {
            return [];
        }

        $targetBytes = (int) config('storage_management.knowledge.target_shard_bytes', 262144);
        $maxItems = (int) config('storage_management.knowledge.max_shard_items', 50);
        if ($type === 'pages') {
            $maxItems = min($maxItems, 10);
        }

        $shards = [];
        $current = [];
        $currentBytes = 0;
        foreach ($items as $item) {
            $encoded = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $itemBytes = strlen($encoded);
            if ($current !== [] && (count($current) >= $maxItems || ($currentBytes + $itemBytes) > $targetBytes)) {
                $shards[] = $current;
                $current = [];
                $currentBytes = 0;
            }
            $current[] = $item;
            $currentBytes += $itemBytes;
        }
        if ($current !== []) {
            $shards[] = $current;
        }

        return $shards;
    }

    private function shardRange(string $type, array $items): array
    {
        $key = match ($type) {
            'chunks' => 'chunk_index',
            'pages' => 'page_number',
            default => 'id',
        };
        $values = array_values(array_filter(array_map(static fn ($item) => isset($item[$key]) ? (int) $item[$key] : null, $items), static fn ($value) => is_int($value)));
        sort($values);

        return [
            'first' => $values[0] ?? 0,
            'last' => $values !== [] ? $values[count($values) - 1] : 0,
        ];
    }
}
