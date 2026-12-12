<?php

namespace App\Services;

use App\Models\StoreCourseLesson;
use App\Models\StoreProduct;

class ProductSupervisorSnapshotBuilder
{
    public function __construct(private readonly ProductKnowledgeService $knowledge)
    {
    }

    public function build(StoreProduct $product, array $settings): array
    {
        return self::buildMetadataSnapshot($product, $settings);
    }

    public static function buildMetadataSnapshot(StoreProduct $product, array $settings): array
    {
        $product->loadMissing(['category', 'tags']);
        $checks = collect((array) ($settings['checks'] ?? []))
            ->filter(fn ($enabled) => (bool) $enabled)
            ->keys()
            ->filter(fn ($key) => in_array($key, ['content', 'pricing', 'seo', 'media', 'policy', 'course'], true))
            ->sort()
            ->values()
            ->all();

        $previews = $product->previews()
            ->orderBy('id')
            ->get(['id', 'path', 'mime', 'page_number', 'source_page_count', 'included_page_count', 'kind', 'access_level', 'watermarked', 'is_active', 'sort_order']);
        $assetReviews = (array) data_get($product->metadata, 'ai_supervisor.asset_reviews', []);
        $previewReviews = $previews
            ->where('is_active', true)
            ->mapWithKeys(function ($preview) use ($assetReviews): array {
                $review = (array) ($assetReviews['preview:'.$preview->id] ?? []);
                if ($review === []) {
                    return [];
                }

                return [(string) $preview->id => [
                    'review_id' => (string) ($review['review_id'] ?? ''),
                    'summary' => mb_substr((string) ($review['summary'] ?? ''), 0, 700),
                    'findings' => array_slice((array) ($review['findings'] ?? []), 0, 4),
                    'warnings' => array_slice((array) ($review['warnings'] ?? []), 0, 6),
                    'sha256' => (string) ($review['sha256'] ?? ''),
                    'reviewed_at' => (string) ($review['reviewed_at'] ?? ''),
                ]];
            })
            ->all();
        $mediaParts = [
            'cover' => $product->cover_path,
            'images' => $product->images()->orderBy('id')->get(['id', 'path', 'alt', 'is_active'])->toArray(),
            'previews' => $previews->toArray(),
            'preview_reviews' => $previewReviews,
            'files' => $product->files()
                ->where('purpose', 'product_download')
                ->orderBy('id')
                ->get(['id', 'sha256', 'is_primary', 'is_active', 'scan_status'])
                ->toArray(),
        ];
        $mediaFingerprint = self::fingerprintMetadata($mediaParts);

        // Active seller-authored details are part of the supervisor's immutable review input.
        // Including them here also makes the snapshot fingerprint stale when either list changes.
        $activeFaqs = $product->type === 'digital_file'
            ? $product->faqs()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'question', 'answer', 'sort_order'])
                ->toArray()
            : [];
        $activeAudiences = $product->type === 'digital_file'
            ? $product->audiences()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'name', 'description', 'sort_order'])
                ->toArray()
            : [];

        $publishableLessons = 0;
        $courseFingerprint = null;
        if ($product->type === 'course') {
            $courseId = $product->course()->value('id');
            if ($courseId) {
                $courseLessons = StoreCourseLesson::query()
                    ->whereHas('section', fn ($query) => $query->where('course_id', $courseId))
                    ->with(['resources:id,course_lesson_id,sha256,is_active,scan_status,mime'])
                    ->orderBy('id')
                    ->get(['id', 'section_id', 'title', 'lesson_type', 'content', 'video_url', 'is_published']);
                $courseFingerprint = self::fingerprintMetadata($courseLessons->map(fn ($lesson) => [
                    'id' => $lesson->id,
                    'section_id' => $lesson->section_id,
                    'title' => $lesson->title,
                    'lesson_type' => $lesson->lesson_type,
                    'content' => $lesson->content,
                    'video_url' => $lesson->video_url,
                    'is_published' => $lesson->is_published,
                    'resources' => $lesson->resources->map(fn ($resource) => [
                        'id' => $resource->id,
                        'sha256' => $resource->sha256,
                        'is_active' => $resource->is_active,
                        'scan_status' => $resource->scan_status,
                        'mime' => $resource->mime,
                    ])->all(),
                ])->all());
                $publishableLessons = StoreCourseLesson::query()
                    ->whereHas('section', fn ($query) => $query->where('course_id', $courseId))
                    ->publishable()
                    ->count();
            }
        }

        return [
            'product_id' => (string) $product->id,
            'product_type' => $product->type,
            'title' => $product->title,
            'sku' => $product->sku,
            'short_description' => $product->short_description,
            'description' => mb_substr((string) $product->description, 0, 8000),
            'description_truncated' => mb_strlen((string) $product->description) > 8000,
            'price_rials' => (int) $product->price_rials,
            'compare_at_price_rials' => $product->compare_at_price_rials,
            'download_policy' => $product->download_policy ?? 'signed',
            'seo_title' => $product->seo_title,
            'seo_description' => $product->seo_description,
            'category_name' => $product->category?->name,
            'tags' => $product->tags->pluck('name')->take(30)->values()->all(),
            'faqs' => $activeFaqs,
            'audiences' => $activeAudiences,
            'has_cover' => filled($product->cover_path),
            'media_fingerprint' => $mediaFingerprint,
            'course_fingerprint' => $courseFingerprint,
            'active_image_count' => $product->images()->where('is_active', true)->count(),
            // "clean" means antivirus-clean; structural-only review is a distinct, weaker state.
            'has_clean_primary_file' => $product->files()
                ->where('purpose', 'product_download')
                ->where('is_active', true)
                ->where('is_primary', true)
                ->where('scan_status', 'clean')
                ->exists(),
            'has_antivirus_clean_primary_file' => $product->files()
                ->where('purpose', 'product_download')
                ->where('is_active', true)
                ->where('is_primary', true)
                ->where('scan_status', 'clean')
                ->exists(),
            'has_structurally_valid_primary_file' => $product->files()
                ->where('purpose', 'product_download')
                ->where('is_active', true)
                ->where('is_primary', true)
                ->whereIn('scan_status', ['clean', 'structural'])
                ->exists(),
            'publishable_lesson_count' => $publishableLessons,
            'checks' => $checks,
            'instructions' => mb_substr(trim((string) ($settings['instructions'] ?? '')), 0, 2000),
        ];
    }

    public function buildReviewSnapshot(StoreProduct $product, array $settings, bool $useKnowledgeBundle = true): array
    {
        $checks = [
            'content' => true,
            'pricing' => true,
            'seo' => true,
            'media' => true,
            'policy' => true,
            'course' => true,
        ];
        $settings['enabled'] = true;
        $settings['mode'] = 'review_gate';
        $settings['checks'] = array_replace($checks, (array) ($settings['checks'] ?? []));

        $snapshot = $this->build($product, $settings);
        if (($snapshot['checks'] ?? []) === []) {
            $settings['checks'] = array_fill_keys(array_keys($checks), true);
            $snapshot = $this->build($product, $settings);
        }
        $snapshot['document_knowledge'] = $this->knowledge->contextForProduct($product, 12000, false, true, $useKnowledgeBundle);

        return $snapshot;
    }

    public function fingerprint(array $snapshot): string
    {
        return self::fingerprintMetadata($snapshot);
    }

    public static function fingerprintMetadata(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
