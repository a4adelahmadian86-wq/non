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
        $review = (array) data_get($settings, 'last_review', []);
        if (($review['verdict'] ?? null) !== 'approved') {
            return ['approved' => false, 'reason' => 'product_metadata_not_approved'];
        }

        $reviewedChecks = array_values(array_unique(array_filter(
            (array) ($review['reviewed_checks'] ?? []),
            static fn ($check) => is_string($check) && $check !== ''
        )));
        $requiredChecks = ['content', 'pricing', 'seo', 'media', 'policy'];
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
}
