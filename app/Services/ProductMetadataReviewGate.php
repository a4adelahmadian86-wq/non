<?php

namespace App\Services;

use App\Models\StoreProduct;

class ProductMetadataReviewGate
{
    public function check(StoreProduct $product): array
    {
        $product = $product->fresh();
        if (! $product) {
            return ['approved' => false, 'reason' => 'product_missing'];
        }

        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $settings['checks'] = (array) ($settings['checks'] ?? []);
        ksort($settings['checks']);
        $review = (array) data_get($settings, 'last_review', []);
        if (($review['verdict'] ?? null) !== 'approved') {
            return ['approved' => false, 'reason' => 'product_metadata_not_approved'];
        }

        $reviewedChecks = array_values(array_unique(array_filter(
            (array) ($review['reviewed_checks'] ?? []),
            static fn ($check) => is_string($check) && $check !== ''
        )));
        $requiredChecks = ['content', 'policy'];
        if ($product->type === 'course') {
            $requiredChecks[] = 'course';
        }
        if (array_diff($requiredChecks, $reviewedChecks) !== []) {
            return ['approved' => false, 'reason' => 'product_metadata_review_scope_incomplete'];
        }

        $storedHash = (string) ($review['metadata_snapshot_hash'] ?? '');
        if ($storedHash === '') {
            return ['approved' => false, 'reason' => 'product_metadata_review_legacy'];
        }

        $snapshot = ProductSupervisorSnapshotBuilder::buildMetadataSnapshot($product, $settings);
        $currentHash = ProductSupervisorSnapshotBuilder::fingerprintMetadata($snapshot);
        if (! hash_equals($storedHash, $currentHash)) {
            return ['approved' => false, 'reason' => 'product_metadata_review_stale'];
        }

        return ['approved' => true, 'reason' => null];
    }

    /**
     * A document's provider calls completing is not approval. The product
     * supervisor must approve the exact combined product + document-knowledge
     * snapshot before any derived knowledge bundle can be published.
     */
    public function checkKnowledge(StoreProduct $product, bool $useKnowledgeBundle = true): array
    {
        $product = $product->fresh();
        if (! $product) {
            return ['approved' => false, 'reason' => 'product_missing'];
        }

        $metadataApproval = $this->check($product);
        if (! ($metadataApproval['approved'] ?? false)) {
            return $metadataApproval;
        }

        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $settings['checks'] = (array) ($settings['checks'] ?? []);
        ksort($settings['checks']);
        $review = (array) data_get($settings, 'last_review', []);
        $reviewId = trim((string) ($review['review_id'] ?? ''));
        $storedSnapshotHash = strtolower((string) ($review['snapshot_hash'] ?? ''));
        if (($review['verdict'] ?? null) !== 'approved' || $reviewId === ''
            || ! preg_match('/^[a-f0-9]{64}$/', $storedSnapshotHash)) {
            return ['approved' => false, 'reason' => 'product_knowledge_review_missing'];
        }

        $snapshot = app(ProductSupervisorSnapshotBuilder::class)->buildReviewSnapshot($product, $settings, $useKnowledgeBundle);
        $documentKnowledge = (array) ($snapshot['document_knowledge'] ?? []);
        $sources = (array) ($documentKnowledge['sources'] ?? []);
        $hasReviewedContent = collect($sources)->contains(static function ($source): bool {
            if (! is_array($source)) {
                return false;
            }

            return trim((string) ($source['summary'] ?? '')) !== ''
                || (array) ($source['findings'] ?? []) !== []
                || (array) ($source['facts'] ?? []) !== []
                || (array) ($source['chunks'] ?? []) !== []
                || (array) ($source['media_reports'] ?? []) !== [];
        });
        if (($documentKnowledge['knowledge_status'] ?? null) !== 'available'
            || (int) ($documentKnowledge['source_count'] ?? 0) < 1
            || ! $hasReviewedContent) {
            return ['approved' => false, 'reason' => 'product_knowledge_review_incomplete'];
        }

        $currentSnapshotHash = strtolower(ProductSupervisorSnapshotBuilder::fingerprintMetadata($snapshot));
        if (! hash_equals($storedSnapshotHash, $currentSnapshotHash)) {
            return ['approved' => false, 'reason' => 'product_knowledge_review_stale'];
        }

        return [
            'approved' => true,
            'reason' => null,
            'review_id' => $reviewId,
            'snapshot_sha256' => $currentSnapshotHash,
        ];
    }
}
