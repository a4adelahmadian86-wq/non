<?php

namespace App\Http\Controllers;

use App\Jobs\PublishProductKnowledgeBundle;
use App\Models\StoreCourse;
use App\Models\StoreCourseLesson;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Models\StoreProductDocument;
use App\Models\StoreProductImage;
use App\Models\StoreProductPreview;
use App\Models\StorageManagedFile;
use App\Services\Storage\StorageManager;
use App\Services\AuditEventService;
use App\Services\ProductSupervisorClient;
use App\Services\ProductSupervisorSnapshotBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class AdminProductSupervisorController extends Controller
{
    public function review(StoreProduct $product, ProductSupervisorClient $supervisor, ProductSupervisorSnapshotBuilder $snapshotBuilder)
    {
        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $settings['checks'] = (array) ($settings['checks'] ?? []);
        ksort($settings['checks']);
        abort_unless((bool) data_get($settings, 'enabled', false), 409, 'ناظر هوشمند برای این محصول فعال نیست.');
        abort_unless($supervisor->configured(), 503, 'سرویس مستقل ناظر هنوز متصل نشده است.');

        $snapshot = $snapshotBuilder->buildReviewSnapshot($product, $settings);
        if ($snapshot['checks'] === []) {
            return back()->withErrors(['ai_supervisor' => 'حداقل یک حوزه بررسی را فعال کنید.']);
        }
        $snapshotHash = $snapshotBuilder->fingerprint($snapshot);
        $metadataSnapshot = ProductSupervisorSnapshotBuilder::buildMetadataSnapshot($product, $settings);
        $metadataSnapshotHash = ProductSupervisorSnapshotBuilder::fingerprintMetadata($metadataSnapshot);
        $reviewedChecks = array_values((array) ($snapshot['checks'] ?? []));

        try {
            $review = $supervisor->review($snapshot);
            DB::transaction(function () use ($product, $review, $snapshotHash, $metadataSnapshotHash, $reviewedChecks) {
                $locked = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $metadata = $locked->metadata ?? [];
                $supervisorMeta = data_get($metadata, 'ai_supervisor', []);
                $review['snapshot_hash'] = $snapshotHash;
                $review['metadata_snapshot_hash'] = $metadataSnapshotHash;
                $review['reviewed_checks'] = $reviewedChecks;
                $supervisorMeta['last_review'] = $review;
                $supervisorMeta['last_reviewed_at'] = now()->toISOString();
                $metadata['ai_supervisor'] = $supervisorMeta;
                $locked->update(['metadata' => $metadata]);

                app(AuditEventService::class)->record(
                    'store.product.ai_supervisor_reviewed',
                    auth()->id(),
                    null,
                    'store_product',
                    $locked->id,
                    [
                        'review_id' => $review['review_id'],
                        'verdict' => $review['verdict'],
                        'score' => $review['score'],
                        'model' => $review['model'] ?? null,
                    ],
                    'admin_console'
                );
            });
        } catch (Throwable $exception) {
            Log::warning('Product supervisor review failed', [
                'product_id' => $product->id,
                'exception' => class_basename($exception),
            ]);

            return back()->withErrors(['ai_supervisor' => 'بررسی ناظر انجام نشد؛ اتصال سرویس و تنظیمات آن را بررسی و دوباره تلاش کنید.']);
        }

        if (($review['verdict'] ?? null) === 'approved') {
            StoreProductDocument::query()
                ->where('product_id', $product->id)
                ->where('processing_status', 'completed')
                ->orderBy('id')
                ->pluck('id')
                ->each(fn ($documentId) => PublishProductKnowledgeBundle::dispatch((int) $documentId));
        }

        return back()->with('status', 'بررسی ناظر هوشمند تکمیل شد؛ نتیجه برای بازبینی مدیر ذخیره شد.');
    }

    public function reviewFile(StoreProduct $product, StoreProductFile $file, ProductSupervisorClient $supervisor, StorageManager $storage)
    {
        abort_unless((int) $file->product_id === (int) $product->id && $file->purpose === 'product_download' && $file->is_active, 404);
        abort_unless(in_array($file->scan_status, ['clean', 'structural'], true), 409, 'فایل باید ابتدا از اسکنر اصلی فروشگاه وضعیت سالم دریافت کند.');

        return $this->reviewStoredAsset(
            $product,
            $supervisor,
            $file->disk ?: 'private',
            $file->path,
            $file->original_name ?: basename($file->path),
            'file:'.$file->id,
            $file->sha256,
            $storage
        );
    }


    public function reviewPreview(
        StoreProduct $product,
        StoreProductPreview $preview,
        ProductSupervisorClient $supervisor,
        StorageManager $storage
    ) {
        abort_unless(
            (int) $preview->product_id === (int) $product->id
                && $preview->is_active
                && $preview->access_level === 'sample',
            404
        );

        return $this->reviewStoredAsset(
            $product,
            $supervisor,
            $preview->disk ?: 'private',
            $preview->path,
            basename($preview->path),
            'preview:'.$preview->id,
            null,
            $storage
        );
    }

    public function reviewCourseResource(
        StoreProduct $product,
        StoreCourseLesson $lesson,
        StoreProductFile $file,
        ProductSupervisorClient $supervisor,
        StorageManager $storage
    ) {
        abort_unless($product->type === 'course', 404);
        $course = StoreCourse::query()->where('product_id', $product->id)->firstOrFail();
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);
        abort_unless(
            (int) $file->product_id === (int) $product->id
            && (int) $file->course_lesson_id === (int) $lesson->id
            && $file->purpose === 'lesson_resource'
            && $file->is_active
            && in_array($file->scan_status, ['clean', 'structural'], true),
            404
        );

        return $this->reviewStoredAsset(
            $product,
            $supervisor,
            $file->disk ?: 'private',
            $file->path,
            $file->original_name ?: basename($file->path),
            'lesson-resource:'.$file->id,
            $file->sha256,
            $storage
        );
    }

    public function reviewImage(StoreProduct $product, StoreProductImage $image, ProductSupervisorClient $supervisor, StorageManager $storage)
    {
        abort_unless((int) $image->product_id === (int) $product->id && $image->is_active, 404);
        $path = (string) $image->path;

        if (preg_match('#^storage/managed/([0-9]+)$#', $path, $matches)) {
            $managed = StorageManagedFile::query()
                ->whereKey((int) $matches[1])
                ->where('product_id', $product->id)
                ->where('source_type', StoreProductImage::class)
                ->where('source_id', $image->id)
                ->where('visibility', 'public')
                ->firstOrFail();
            abort_if((int) $managed->size_bytes > 25 * 1024 * 1024, 413, 'برای بررسی هوشمند، حجم هر فایل حداکثر ۲۵ مگابایت است.');
            $disk = (string) data_get($managed->metadata, 'disk', $managed->storage_volume_id ? 'storage_volume:'.$managed->storage_volume_id : 'private');
            return $this->reviewStoredAsset($product, $supervisor, $disk, $managed->file_key, $managed->original_name, 'image:'.$image->id, $managed->checksum, $storage);
        }

        abort_unless(Str::startsWith($path, 'storage/store/product-images/'.$product->id.'/'), 404);
        return $this->reviewStoredAsset($product, $supervisor, 'public', Str::after($path, 'storage/'), basename($path), 'image:'.$image->id, null, $storage);
    }

    public function reviewCover(StoreProduct $product, ProductSupervisorClient $supervisor, StorageManager $storage)
    {
        $path = (string) $product->cover_path;
        abort_unless($path !== '', 404);

        if (preg_match('#^storage/managed/([0-9]+)$#', $path, $matches)) {
            $managed = StorageManagedFile::query()
                ->whereKey((int) $matches[1])
                ->where('product_id', $product->id)
                ->where('source_type', StoreProduct::class)
                ->where('source_id', $product->id)
                ->where('visibility', 'public')
                ->firstOrFail();
            abort_if((int) $managed->size_bytes > 25 * 1024 * 1024, 413, 'برای بررسی هوشمند، حجم هر فایل حداکثر ۲۵ مگابایت است.');
            $disk = (string) data_get($managed->metadata, 'disk', $managed->storage_volume_id ? 'storage_volume:'.$managed->storage_volume_id : 'private');
            return $this->reviewStoredAsset($product, $supervisor, $disk, $managed->file_key, $managed->original_name, 'cover', $managed->checksum, $storage);
        }

        abort_unless(Str::startsWith($path, 'storage/store/covers/'.$product->id.'/'), 404);
        return $this->reviewStoredAsset($product, $supervisor, 'public', Str::after($path, 'storage/'), basename($path), 'cover', null, $storage);
    }

    private function reviewStoredAsset(
        StoreProduct $product,
        ProductSupervisorClient $supervisor,
        string $disk,
        string $path,
        string $filename,
        string $assetKey,
        ?string $expectedSha256,
        StorageManager $storageManager
    ) {
        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        abort_unless((bool) data_get($settings, 'enabled', false), 409, 'ناظر هوشمند برای این محصول فعال نیست.');
        abort_unless($supervisor->configured(), 503, 'سرویس مستقل ناظر هنوز متصل نشده است.');

        $temporaryPath = null;
        if (str_starts_with($disk, 'storage_volume:')) {
            $temporaryPath = tempnam(sys_get_temp_dir(), 'farast-supervisor-asset');
            if (! is_string($temporaryPath)) throw new \RuntimeException('temporary_asset_path_unavailable');
            try {
                $storageManager->downloadTo($disk, $path, $temporaryPath);
            } catch (\Throwable $exception) {
                @unlink($temporaryPath);
                throw $exception;
            }
            if ((int) filesize($temporaryPath) > 25 * 1024 * 1024) {
                @unlink($temporaryPath);
                abort(413, 'برای بررسی هوشمند، حجم هر فایل حداکثر ۲۵ مگابایت است.');
            }
            $stream = fopen($temporaryPath, 'rb');
        } else {
            $localDisk = Storage::disk($disk);
            abort_unless($localDisk->exists($path), 404, 'فایل موردنظر در فضای ذخیره‌سازی پیدا نشد.');
            abort_if($localDisk->size($path) > 25 * 1024 * 1024, 413, 'برای بررسی هوشمند، حجم هر فایل حداکثر ۲۵ مگابایت است.');
            $stream = $localDisk->readStream($path);
        }
        if (! is_resource($stream)) {
            if ($temporaryPath) @unlink($temporaryPath);
            return back()->withErrors(['ai_supervisor' => 'خواندن امن فایل برای بررسی ممکن نشد.']);
        }

        try {
            $hashContext = hash_init('sha256');
            hash_update_stream($hashContext, $stream);
            $sha256 = hash_final($hashContext);
            rewind($stream);

            if ($expectedSha256 && ! hash_equals(strtolower($expectedSha256), strtolower($sha256))) {
                throw new \RuntimeException('product_asset_checksum_mismatch');
            }

            $product->loadMissing(['category', 'tags']);
            $review = $supervisor->reviewFile($stream, $filename, [
                'product_id' => (string) $product->id,
                'product_title' => (string) $product->title,
                'product_type' => (string) $product->type,
                'primary_scan_status' => 'structural_checks_passed',
                'category_name' => $product->category?->name,
                'tags_json' => json_encode($product->tags->pluck('name')->take(30)->values()->all(), JSON_UNESCAPED_UNICODE),
                'description' => mb_substr((string) $product->description, 0, 8000),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Product supervisor asset review failed', [
                'product_id' => $product->id,
                'asset_key' => $assetKey,
                'exception' => class_basename($exception),
            ]);

            return back()->withErrors(['ai_supervisor' => 'بررسی فایل انجام نشد؛ وضعیت سرویس و سلامت فایل را بررسی کنید.']);
        } finally {
            fclose($stream);
            if ($temporaryPath) @unlink($temporaryPath);
        }

        $inspection = (array) ($review['inspection'] ?? []);
        $review = [
            'review_id' => (string) ($review['review_id'] ?? ''),
            'summary' => mb_substr((string) ($review['summary'] ?? ''), 0, 700),
            'findings' => array_slice(is_array($review['findings'] ?? null) ? $review['findings'] : [], 0, 4),
            'warnings' => array_map(
                static fn ($warning) => mb_substr((string) $warning, 0, 400),
                array_slice(is_array($review['warnings'] ?? null) ? $review['warnings'] : [], 0, 6)
            ),
            'provider_status' => (array) ($review['provider_status'] ?? []),
            'inspection' => [
                'detected_type' => (string) ($inspection['detected_type'] ?? 'unknown'),
                'extracted_characters' => (int) ($inspection['extracted_characters'] ?? 0),
                'antivirus_status' => (string) ($inspection['antivirus_status'] ?? 'not_configured'),
                'upstream_scan_status' => (string) ($inspection['upstream_scan_status'] ?? 'not_provided'),
                'archive_entries' => array_slice(is_array($inspection['archive_entries'] ?? null) ? $inspection['archive_entries'] : [], 0, 10),
            ],
            'security_gate' => (string) ($review['security_gate'] ?? 'manual_scan_required'),
            'publication_authorized' => false,
            'automated_publication' => false,
            'redacted_sensitive_items' => (int) ($review['redacted_sensitive_items'] ?? 0),
            'sha256' => $sha256,
            'reviewed_at' => now()->toISOString(),
        ];

        DB::transaction(function () use ($product, $review, $assetKey) {
            $locked = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $metadata = $locked->metadata ?? [];
            $supervisorMeta = (array) data_get($metadata, 'ai_supervisor', []);
            $assetReviews = (array) data_get($supervisorMeta, 'asset_reviews', []);
            $assetReviews[$assetKey] = $review;
            if (count($assetReviews) > 100) {
                $assetReviews = array_slice($assetReviews, -100, null, true);
            }
            $supervisorMeta['asset_reviews'] = $assetReviews;
            $metadata['ai_supervisor'] = $supervisorMeta;
            $locked->update(['metadata' => $metadata]);

            app(AuditEventService::class)->record(
                'store.product.ai_supervisor_asset_reviewed',
                auth()->id(),
                null,
                'store_product',
                $locked->id,
                [
                    'review_id' => $review['review_id'],
                    'asset_key' => $assetKey,
                    'detected_type' => data_get($review, 'inspection.detected_type'),
                    'security_gate' => $review['security_gate'],
                ],
                'admin_console'
            );
        });

        return back()->with('status', 'بررسی محتوای فایل تکمیل شد؛ گزارش آن کنار همان دارایی ذخیره شد.');
    }

}
