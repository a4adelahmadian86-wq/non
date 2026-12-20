<?php

namespace App\Http\Controllers;

use App\Models\StoreCourse;
use App\Models\StoreCourseLesson;
use App\Models\StoreProduct;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminCoursePrerequisiteController extends Controller
{
    private function course(StoreProduct $product): StoreCourse
    {
        abort_unless($product->type === 'course', 404);
        return StoreCourse::firstOrCreate(['product_id' => $product->id]);
    }

    public function index(StoreProduct $product)
    {
        $course = $this->course($product);
        $course->load('sections.lessons.prerequisite');

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return view('admin.store.course-prerequisites', compact('product', 'course', 'routePrefix'));
    }

    public function update(Request $request, StoreProduct $product, StoreCourseLesson $lesson)
    {
        $course = $this->course($product);
        $data = $request->validate([
            'prerequisite_lesson_id' => 'nullable|integer|exists:store_course_lessons,id',
        ]);
        $prerequisiteId = $data['prerequisite_lesson_id'] ?? null;

        DB::transaction(function () use ($course, $lesson, $prerequisiteId): void {
            $lockedCourse = StoreCourse::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $lockedLesson = StoreCourseLesson::query()->whereKey($lesson->id)->firstOrFail();
            abort_unless((int) $lockedLesson->section()->value('course_id') === (int) $lockedCourse->id, 404);

            if ($prerequisiteId) {
                $cursor = StoreCourseLesson::query()
                    ->whereKey($prerequisiteId)
                    ->whereHas('section', fn ($query) => $query->where('course_id', $lockedCourse->id))
                    ->firstOrFail();

                $visited = [];
                while ($cursor) {
                    if ((int) $cursor->id === (int) $lockedLesson->id || in_array((int) $cursor->id, $visited, true)) {
                        abort(422, 'این پیش‌نیاز باعث ایجاد چرخه در مسیر آموزشی می‌شود.');
                    }
                    $visited[] = (int) $cursor->id;
                    $cursor = $cursor->prerequisite;
                }
            }

            $lockedLesson->update(['prerequisite_lesson_id' => $prerequisiteId]);
        }, 3);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.lesson_prerequisite_updated',
            auth()->id(),
            null,
            'store_product',
            $product->id,
            ['lesson_id' => $lesson->id, 'prerequisite_lesson_id' => $prerequisiteId],
            'admin_console'
        );

        return back()->with('status', 'پیش‌نیاز جلسه ذخیره شد.');
    }
}
