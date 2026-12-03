<?php

namespace App\Services;

use App\Models\StoreProduct;
use App\Models\StoreProductImage;
use App\Models\StorageManagedFile;

class ProductMetadataReviewGate
{
    public function check(StoreProduct $product): array
    {
        $product = $product->fresh();
        if (! $product) {
            return ['approved' => false, 'reason' => 'product_missing', 'media_analysis_approved' => false];
        }

        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $review = (array) data_get($settings, 'last_review', []);
        if (($review['verdict'] ?? null) !== 'approved') {
            return ['approved' => false, 'reason' => 'product_metadata_not_approved', 'media_analysis_approved' => false];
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
            return ['approved' => false, 'reason' => 'product_metadata_review_scope_incomplete', 'media_analysis_approved' => false];
        }

        $storedHash = (string) ($review['metadata_snapshot_hash'] ?? '');
        if ($storedHash === '') {
            return ['approved' => false, 'reason' => 'product_metadata_review_legacy', 'media_analysis_approved' => false];
        }

        $snapshot = ProductSupervisorSnapshotBuilder::buildMetadataSnapshot($product, $settings);
        $currentHash = ProductSupervisorSnapshotBuilder::fingerprintMetadata($snapshot);
        if (! hash_equals($storedHash, $currentHash)) {
            return ['approved' => false, 'reason' => 'product_metadata_review_stale', 'media_analysis_approved' => false];
        }

        return [
            'approved' => true,
            'reason' => null,
            'media_analysis_approved' => $this->mediaAnalysisComplete($product, $settings),
        ];
    }
    private function mediaAnalysisComplete(StoreProduct $product, array $settings): bool
    {
        $requiredAssets = [];

        if (filled($product->cover_path)) {
            $requiredAssets['cover'] = [
                'source_module' => 'store-cover',
                'source_type' => StoreProduct::class,
                'source_id' => (int) $product->id,
            ];
        }

        foreach ($product->images()->where('is_active', true)->get(['id']) as $image) {
            $requiredAssets['image_'.$image->id] = [
                'source_module' => 'store-product-image',
                'source_type' => StoreProductImage::class,
                'source_id' => (int) $image->id,
            ];
        }

        if ($requiredAssets === []) {
            return true;
        }

        $assetReviews = (array) ($settings['asset_reviews'] ?? []);
        foreach ($requiredAssets as $assetKey => $source) {
            $review = (array) ($assetReviews[$assetKey] ?? []);
            $managedFile = StorageManagedFile::query()
                ->where('source_module', $source['source_module'])
                ->where('source_type', $source['source_type'])
                ->where('source_id', $source['source_id'])
                ->latest('id')
                ->first();

            if (
                ! $managedFile
                || empty($review['sha256'])
                || ! hash_equals((string) $managedFile->sha256, (string) $review['sha256'])
                || empty($review['reviewed_at'])
                || (empty($review['summary']) && empty($review['findings']))
            ) {
                return false;
            }
        }

        return true;
    }

}
