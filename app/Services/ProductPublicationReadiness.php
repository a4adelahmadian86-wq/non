<?php

namespace App\Services;

use App\Models\StoreProduct;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ProductPublicationReadiness
{
    public function publicationBlockers(StoreProduct $product, bool $allowStructuralOnly = false): array
    {
        $blockers = [];

        if (! filled($product->title)) {
            $blockers[] = 'عنوان محصول ثبت نشده است.';
        }
        if (! $product->category || ! $product->category->is_active) {
            $blockers[] = 'دسته‌بندی فعال برای محصول انتخاب نشده است.';
        }
        if ($product->price_rials === null || (int) $product->price_rials < 0) {
            $blockers[] = 'قیمت معتبر برای محصول ثبت نشده است.';
        }

        if ($product->type === 'digital_file') {
            $allowedScanStatuses = $allowStructuralOnly ? ['clean', 'structural'] : ['clean'];
            $hasPrimary = $product->files()
                ->where('purpose', 'product_download')
                ->where('is_active', true)
                ->where('is_primary', true)
                ->whereIn('scan_status', $allowedScanStatuses)
                ->exists();

            if (! $hasPrimary) {
                $blockers[] = $allowStructuralOnly
                    ? 'فایل اصلی فعال با بررسی ساختاری معتبر وجود ندارد.'
                    : 'فایل اصلی فعال با وضعیت پاک آنتی‌ویروس وجود ندارد.';
            } elseif (($product->download_policy ?? 'signed') === 'reader_only' && ! $this->hasReadyPrimaryReader($product)) {
                $blockers[] = 'نسخه کامل و آماده خوانشگر برای محصول فقط‌خواندنی موجود نیست.';
            }
        } elseif ($product->type === 'course') {
            $blockers = array_merge($blockers, $this->courseOwnershipBlockers($product));

            $hasPublishableLesson = $product->course()
                ->whereHas('sections.lessons', fn ($query) => $query->publishable())
                ->exists();

            if (! $hasPublishableLesson) {
                $blockers[] = 'دوره هنوز جلسه معتبر و قابل انتشار ندارد.';
            }

            $allowedResourceScanStatuses = $allowStructuralOnly ? ['clean', 'structural'] : ['clean'];
            $hasUnverifiedPublishedLessonResource = $product->files()
                ->where('purpose', 'lesson_resource')
                ->where('is_active', true)
                ->whereHas('lesson', fn ($query) => $query->where('is_published', true))
                ->where(function ($query) use ($allowedResourceScanStatuses) {
                    $query->whereNull('scan_status')
                        ->orWhereNotIn('scan_status', $allowedResourceScanStatuses);
                })
                ->exists();

            if ($hasUnverifiedPublishedLessonResource) {
                $blockers[] = $allowStructuralOnly
                    ? 'منابع فعال جلسات منتشرشده دوره باید دست‌کم بررسی ساختاری معتبر داشته باشند.'
                    : 'منابع فعال جلسات منتشرشده دوره باید وضعیت پاک آنتی‌ویروس داشته باشند.';
            }
        } else {
            $blockers[] = 'نوع محصول پشتیبانی نمی‌شود.';
        }

        return $blockers;
    }

    /**
     * Whether a manager manually approved publication of this product even
     * though its primary file (or a published lesson resource) only passed
     * the static structural checks ('structural' scan status). The approval
     * is audited with approver, timestamp and mandatory reason in the
     * publication workflow metadata (see AdminStoreController).
     */
    public function hasManualStructuralScanOverride(StoreProduct $product): bool
    {
        return (bool) data_get($product->metadata ?? [], 'publication_workflow.manual_structural_scan_override', false);
    }

    /**
     * Single delivery policy for file scan statuses:
     * - 'clean' always, for every surface;
     * - 'legacy' (files that predate the scanner) only for product-download
     *   delivery to existing buyers, never for reader/lesson surfaces;
     * - 'structural' only when a manager recorded the audited manual
     *   override above. Automated publication still requires 'clean'.
     *
     * @return array<int, string>
     */
    public function acceptedScanStatuses(StoreProduct $product, bool $includeLegacy = false): array
    {
        $statuses = ['clean'];

        if ($includeLegacy) {
            $statuses[] = 'legacy';
        }

        if ($this->hasManualStructuralScanOverride($product)) {
            $statuses[] = 'structural';
        }

        return $statuses;
    }

    public function isDeliverableFile(StoreProduct $product, $file): bool
    {
        if (! $file) {
            return false;
        }

        return $file->is_active
            && in_array($file->scan_status, $this->acceptedScanStatuses($product, true), true);
    }

    public function courseOwnershipBlockers(StoreProduct $product): array
    {
        if ($product->type !== 'course') {
            return [];
        }

        $blockers = [];
        $course = $product->course()->first();
        if (! $course
            || ! $course->owner_user_id
            || ! DB::table('users')->where('id', $course->owner_user_id)->where('is_blocked', false)->exists()) {
            $blockers[] = 'مالک دوره تعیین نشده یا حساب مالک غیرفعال است.';
        }
        if (! $course || ! $this->hasActiveInstructor($course->id)) {
            $blockers[] = 'حداقل یک مدرس مسئول با نقش فعال و انتساب معتبر برای دوره تعیین نشده است.';
        }

        return $blockers;
    }

    private function hasActiveInstructor(int $courseId): bool
    {
        $instructorIds = DB::table('store_course_instructors')
            ->where('course_id', $courseId)
            ->whereNull('revoked_at')
            ->pluck('user_id');

        $authorization = app(AuthorizationService::class);
        foreach ($instructorIds as $instructorId) {
            $instructor = User::query()
                ->whereKey($instructorId)
                ->where('is_blocked', false)
                ->first();

            if ($instructor
                && $authorization->hasActiveRole($instructor, 'course_instructor')
                && $authorization->allows($instructor, 'courses.manage_assigned')) {
                return true;
            }
        }

        return false;
    }

    public function hasReadyPrimaryReader(StoreProduct $product): bool
    {
        $isEligible = static fn ($file): bool => $file->purpose === 'product_download'
            && $file->is_active
            && $file->is_primary
            && in_array($file->scan_status, ['clean', 'structural'], true);

        $file = $product->relationLoaded('files')
            ? $product->files->first($isEligible)
            : $product->files()
                ->where('purpose', 'product_download')
                ->where('is_active', true)
                ->where('is_primary', true)
                ->whereIn('scan_status', ['clean', 'structural'])
                ->first();

        $document = $file?->document;
        if (! $file || ! $document
            || (int) $document->product_id !== (int) $product->id
            || (int) $document->product_file_id !== (int) $file->id) {
            return false;
        }

        $hasPages = array_key_exists('pages_count', $document->getAttributes())
            ? (int) $document->pages_count > 0
            : ($document->relationLoaded('pages')
                ? $document->pages->isNotEmpty()
                : $document->pages()->exists());

        return filled($file->sha256)
            && hash_equals((string) $file->sha256, (string) $document->source_sha256)
            && in_array($document->processing_status, ['completed', 'extracted'], true)
            && (bool) data_get($document->structure_json, 'reader.ready', false)
            && $hasPages;
    }
}
