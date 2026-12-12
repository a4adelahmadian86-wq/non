<?php

namespace App\Http\Controllers;

use App\Models\StoreCourse;
use App\Models\StoreCourseLab;
use App\Models\StoreCourseLabAttempt;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLessonProgress;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreProduct;
use App\Services\StoreCourseProgressService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

class AdminCourseLabController extends Controller
{
    private function course(StoreProduct $product): StoreCourse
    {
        abort_unless($product->type === 'course' && $product->course, 404);

        return $product->course;
    }

    public function index(StoreProduct $product)
    {
        $course = $this->course($product);
        $lessons = $course->sections()->with(['lessons.lab'])->orderBy('sort_order')->get()
            ->flatMap(fn ($section) => $section->lessons->map(fn ($lesson) => tap($lesson, fn ($item) => $item->setRelation('section', $section))))
            ->values();

        return view('admin.store.course-labs', compact('product', 'course', 'lessons'));
    }

    public function edit(StoreProduct $product, StoreCourseLesson $lesson)
    {
        $course = $this->course($product);
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);

        $lesson->load('lab');
        $lab = $lesson->lab ?: new StoreCourseLab([
            'runtime' => 'html',
            'mode' => 'practice',
            'pass_percentage' => 70,
            'is_required_for_completion' => true,
            'is_enabled' => false,
        ]);
        $attempts = $lab->exists
            ? $lab->attempts()->with(['user', 'enrollment'])->orderByDesc('id')->limit(50)->get()
            : collect();

        return view('admin.store.course-lab', compact('product', 'course', 'lesson', 'lab', 'attempts'));
    }

    public function update(Request $request, StoreProduct $product, StoreCourseLesson $lesson)
    {
        $course = $this->course($product);
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);

        $data = $request->validate([
            'runtime' => ['required', Rule::in(['html', 'python', 'sql', 'simulation'])],
            'mode' => ['required', Rule::in(['practice', 'exam'])],
            'instructions' => ['nullable', 'string', 'max:12000'],
            'starter_code' => ['nullable', 'string', 'max:100000'],
            'config_json' => ['nullable', 'string', 'max:100000'],
            'time_limit_seconds' => ['nullable', 'integer', 'min:30', 'max:14400'],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:100'],
            'pass_percentage' => ['required', 'integer', 'min:0', 'max:100'],
            'is_required_for_completion' => ['nullable', 'boolean'],
            'is_enabled' => ['nullable', 'boolean'],
        ]);

        $config = [];
        if (trim((string) ($data['config_json'] ?? '')) !== '') {
            try {
                $config = json_decode($data['config_json'], true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw ValidationException::withMessages(['config_json' => 'پیکربندی باید JSON معتبر باشد.']);
            }
            if (! is_array($config)) {
                throw ValidationException::withMessages(['config_json' => 'پیکربندی باید یک شیء یا آرایه JSON باشد.']);
            }
        }

        if ($data['mode'] === 'exam' && empty($data['max_attempts'])) {
            $data['max_attempts'] = 1;
        }

        $lesson->update(['lesson_type' => 'lab']);
        $lesson->lab()->updateOrCreate(
            ['lesson_id' => $lesson->id],
            [
                'runtime' => $data['runtime'],
                'mode' => $data['mode'],
                'instructions' => $data['instructions'] ?? null,
                'starter_code' => $data['starter_code'] ?? null,
                'config' => $config,
                'time_limit_seconds' => $data['time_limit_seconds'] ?? null,
                'max_attempts' => $data['max_attempts'] ?? null,
                'pass_percentage' => $data['pass_percentage'],
                'is_required_for_completion' => $request->boolean('is_required_for_completion'),
                'is_enabled' => $request->boolean('is_enabled'),
            ]
        );

        return redirect()->route('admin.store.course.labs.edit', [$product, $lesson])->with('status', 'تنظیمات آزمایشگاه ذخیره شد.');
    }

    public function grade(
        Request $request,
        StoreProduct $product,
        StoreCourseLesson $lesson,
        StoreCourseLabAttempt $attempt,
        StoreCourseProgressService $progress
    ) {
        $course = $this->course($product);
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);
        $data = $request->validate([
            'score_percentage' => ['required', 'integer', 'min:0', 'max:100'],
            'feedback' => ['nullable', 'string', 'max:20000'],
        ]);

        DB::transaction(function () use ($request, $course, $lesson, $attempt, $data, $progress): void {
            $lab = StoreCourseLab::query()->where('lesson_id', $lesson->id)->lockForUpdate()->firstOrFail();
            $lockedAttempt = StoreCourseLabAttempt::query()
                ->whereKey($attempt->id)
                ->where('lab_id', $lab->id)
                ->lockForUpdate()
                ->firstOrFail();
            $enrollment = StoreCourseEnrollment::query()->whereKey($lockedAttempt->enrollment_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $enrollment->course_id === (int) $course->id, 404);
            abort_unless(in_array($lockedAttempt->status, ['submitted', 'pending_review'], true), 409);

            $snapshot = $lockedAttempt->lab_config_snapshot ?? [];
            $passPercentage = (int) ($snapshot['pass_percentage'] ?? $lab->pass_percentage);
            $passed = (int) $data['score_percentage'] >= $passPercentage;
            $lockedAttempt->update([
                'status' => 'graded',
                'score_percentage' => (int) $data['score_percentage'],
                'passed' => $passed,
                'feedback' => $data['feedback'] ?? null,
                'reviewed_at' => now(),
                'reviewed_by' => $request->user()->id,
            ]);

            if ($passed && (bool) ($snapshot['is_required_for_completion'] ?? false)) {
                StoreCourseLessonProgress::query()->updateOrCreate(
                    ['enrollment_id' => $lockedAttempt->enrollment_id, 'lesson_id' => $lesson->id],
                    ['completed_at' => now()]
                );
                $progress->syncCompletion($enrollment);
            }
        }, 3);

        return back()->with('status', 'ارزیابی پاسخ آزمایشگاه ثبت شد.');
    }
}
