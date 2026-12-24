<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLessonAnnotation;
use App\Models\StoreLibraryItem;
use App\Models\StoreProduct;
use App\Services\StoreCourseEnrollmentService;
use App\Services\StoreCourseProgressService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreCourseLessonAnnotationController extends Controller
{
    public function update(Request $request, StoreProduct $product, StoreCourseLesson $lesson, StoreCourseProgressService $progress)
    {
        abort_unless($product->type === 'course' && $product->course, 404);

        $data = $request->validate([
            'note' => 'nullable|string|max:20000',
            'is_bookmarked' => 'nullable|boolean',
        ]);

        $enrollment = app(StoreCourseEnrollmentService::class)->activeEnrollmentFor($request->user(), $product);
        abort_unless($enrollment, 404);

        DB::transaction(function () use ($request, $product, $lesson, $progress, $data, $enrollment): void {
            // Lock the canonical library entitlement before the enrollment row.
            // A revoked purchase must not keep write access through a stale enrollment.
            $libraryItem = StoreLibraryItem::query()
                ->whereKey($enrollment->library_item_id)
                ->where('user_id', $request->user()->id)
                ->where('product_id', $product->id)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->firstOrFail();

            $lockedEnrollment = StoreCourseEnrollment::query()
                ->whereKey($enrollment->id)
                ->where('library_item_id', $libraryItem->id)
                ->where('user_id', $request->user()->id)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                (! $lockedEnrollment->starts_at || $lockedEnrollment->starts_at->lte(now()))
                    && (! $lockedEnrollment->expires_at || $lockedEnrollment->expires_at->isFuture()),
                404
            );

            abort_unless(
                $lesson->section()->where('course_id', $lockedEnrollment->course_id)->exists()
                    && $lesson->is_published
                    && $progress->lessonAvailable($lockedEnrollment, $lesson),
                404
            );

            $note = trim((string) ($data['note'] ?? ''));
            $bookmarked = $request->boolean('is_bookmarked');
            if ($note === '' && ! $bookmarked) {
                StoreCourseLessonAnnotation::query()
                    ->where('enrollment_id', $lockedEnrollment->id)
                    ->where('lesson_id', $lesson->id)
                    ->delete();

                return;
            }

            StoreCourseLessonAnnotation::query()->updateOrCreate(
                ['enrollment_id' => $lockedEnrollment->id, 'lesson_id' => $lesson->id],
                ['note' => $note !== '' ? $note : null, 'is_bookmarked' => $bookmarked]
            );
        }, 3);

        return back()->with('status', 'یادداشت و نشان‌گذاری جلسه ذخیره شد.');
    }
}
