<?php

namespace App\Http\Controllers;

use App\Models\StoreCourse;
use App\Models\StoreCourseLesson;
use App\Models\StoreProduct;
use Illuminate\Http\Request;
use RuntimeException;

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

        return view('admin.store.course-prerequisites', compact('product', 'course'));
    }

    public function update(Request $request, StoreProduct $product, StoreCourseLesson $lesson)
    {
        $course = $this->course($product);
        abort_unless((int) $lesson->section()->value('course_id') === (int) $course->id, 404);

        $data = $request->validate([
            'prerequisite_lesson_id' => 'nullable|integer|exists:store_course_lessons,id',
        ]);
        $prerequisiteId = $data['prerequisite_lesson_id'] ?? null;

        if ($prerequisiteId) {
            $cursor = StoreCourseLesson::query()
                ->whereKey($prerequisiteId)
                ->whereHas('section', fn ($query) => $query->where('course_id', $course->id))
                ->firstOrFail();

            $visited = [];
            while ($cursor) {
                if ((int) $cursor->id === (int) $lesson->id || in_array((int) $cursor->id, $visited, true)) {
                    abort(422, 'این پیش‌نیاز باعث ایجاد چرخه در مسیر آموزشی می‌شود.');
                }
                $visited[] = (int) $cursor->id;
                $cursor = $cursor->prerequisite;
            }
        }

        $lesson->update(['prerequisite_lesson_id' => $prerequisiteId]);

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
