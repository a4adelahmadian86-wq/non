<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLessonAnnotation;
use App\Models\StoreProduct;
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

        DB::transaction(function () use ($request, $product, $lesson, $progress, $data): void {
            $enrollment = StoreCourseEnrollment::query()
                ->where('product_id', $product->id)
                ->where('user_id', $request->user()->id)
                ->where('starts_at', '<=', now())
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $lesson->section()->where('course_id', $enrollment->course_id)->exists()
                    && $lesson->is_published
                    && $progress->lessonAvailable($enrollment, $lesson),
                404
            );

            $note = trim((string) ($data['note'] ?? ''));
            $bookmarked = $request->boolean('is_bookmarked');
            if ($note === '' && ! $bookmarked) {
                StoreCourseLessonAnnotation::query()
                    ->where('enrollment_id', $enrollment->id)
                    ->where('lesson_id', $lesson->id)
                    ->delete();

                return;
            }

            StoreCourseLessonAnnotation::query()->updateOrCreate(
                ['enrollment_id' => $enrollment->id, 'lesson_id' => $lesson->id],
                ['note' => $note !== '' ? $note : null, 'is_bookmarked' => $bookmarked]
            );
        }, 3);

        return back()->with('status', 'یادداشت و نشان‌گذاری جلسه ذخیره شد.');
    }
}
