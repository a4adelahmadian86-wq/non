<?php

namespace App\Console\Commands;

use App\Jobs\PublishProductKnowledgeBundle;
use App\Models\StorageManagedFile;
use App\Models\StoreProductDocument;
use App\Services\ProductMetadataReviewGate;
use App\Services\ProductKnowledgeBundleReader;
use App\Services\Storage\KnowledgeBundleCipher;
use App\Services\Storage\StorageManager;
use Illuminate\Console\Command;
use Throwable;

class RepublishProductKnowledgeBundles extends Command
{
    protected $signature = 'farast:republish-product-knowledge-bundles {--limit=500} {--dry-run}';
    protected $description = 'Queue approved product knowledge documents for encrypted bundle publication or migration.';

    public function handle(
        KnowledgeBundleCipher $cipher,
        ProductMetadataReviewGate $reviewGate,
        ProductKnowledgeBundleReader $bundleReader,
        StorageManager $storage
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun) {
            try {
                if (! $cipher->configured()) {
                    $this->error('FARAST_KNOWLEDGE_ENCRYPTION_KEY is missing; no jobs were queued.');
                    return self::FAILURE;
                }
            } catch (Throwable $exception) {
                $this->error('FARAST_KNOWLEDGE_ENCRYPTION_KEY is invalid or Sodium is unavailable; no jobs were queued.');
                return self::FAILURE;
            }
        }

        $limit = max(1, min(10000, (int) $this->option('limit')));
        $documents = StoreProductDocument::query()
            ->with(['file', 'product'])
            ->where('processing_status', 'completed')
            ->whereHas('file', fn ($query) => $query
                ->where('is_active', true)
                ->where('scan_status', 'clean'))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $candidates = 0;
        $skipped = 0;
        $alreadyEncrypted = 0;

        foreach ($documents as $document) {
            try {
                $file = $document->file;
                if (! $file
                    || ! $document->product
                    || (int) $document->product_file_id !== (int) $file->id
                    || (int) $file->product_id !== (int) $document->product_id
                    || ! hash_equals(strtolower((string) $document->source_sha256), strtolower((string) $file->sha256))) {
                    $skipped++;
                    continue;
                }

                $approval = $reviewGate->checkKnowledge($document->product);
                if (! ($approval['approved'] ?? false)) {
                    $skipped++;
                    continue;
                }

                $pointer = (array) data_get($document->structure_json, 'knowledge_bundle', []);
                $managed = ! empty($pointer['managed_file_id'])
                    ? StorageManagedFile::find((int) $pointer['managed_file_id'])
                    : null;

                if ($managed
                    && (int) data_get($managed->metadata, 'knowledge_bundle_encryption_version', 0) === 1
                    && hash_equals((string) ($approval['review_id'] ?? ''), (string) data_get($managed->metadata, 'knowledge_bundle_review_id', ''))
                    && hash_equals((string) ($approval['snapshot_sha256'] ?? ''), (string) data_get($managed->metadata, 'knowledge_bundle_review_snapshot_sha256', ''))
                    && hash_equals(strtolower((string) $document->source_sha256), strtolower((string) data_get($managed->metadata, 'knowledge_bundle_source_sha256', '')))
                    && ! (bool) data_get($managed->metadata, 'reference_pending', false)
                    && (($managed->status === 'active' && $bundleReader->read($document, $approval) !== null)
                        || ($managed->status === 'pending_transfer'
                            && $storage->exists((string) data_get($managed->metadata, 'disk', 'private'), (string) $managed->file_key)))) {
                    $alreadyEncrypted++;
                    continue;
                }

                $candidates++;
                if (! $dryRun) {
                    PublishProductKnowledgeBundle::dispatch((int) $document->id);
                }
            } catch (Throwable $exception) {
                report($exception);
                $skipped++;
            }
        }

        $this->info(($dryRun ? 'Dry run: ' : 'Queued: ')
            .$candidates.' eligible document(s); '
            .$alreadyEncrypted.' already have encrypted bundles; '
            .$skipped.' skipped.');

        return self::SUCCESS;
    }
}
