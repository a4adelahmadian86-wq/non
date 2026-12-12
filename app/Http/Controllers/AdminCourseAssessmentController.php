<?php

namespace App\Http\Controllers;

use App\Models\StoreCourse;
use App\Models\StoreCourseAssessment;
use App\Models\StoreCourseAssessmentQuestion;
use App\Models\StoreCourseLesson;
use App\Models\StoreProduct;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminCourseAssessmentController extends Controller
{
    private function course(StoreProduct $product): StoreCourse
    {
        abort_unless($product->type === 'course', 404);
        return StoreCourse::firstOrCreate(['product_id' => $product->id]);
    }

    public function index(StoreProduct $product)
    {
        $course = $this->course($product);
        $course->load('sections.lessons');
        $assessments = $course->assessments()->withCount('questions')->orderBy('sort_order')->orderBy('id')->get();

        return view('admin.store.course-assessments', compact('product', 'course', 'assessments'));
    }

    public function store(Request $request, StoreProduct $product)
    {
        $course = $this->course($product);
        $data = $request->validate([
            'title' => 'required|string|max:180',
            'description' => 'nullable|string|max:4000',
            'lesson_id' => 'nullable|integer',
            'pass_percentage' => 'required|integer|min:1|max:100',
            'max_attempts' => 'nullable|integer|min:1|max:100',
            'time_limit_minutes' => 'nullable|integer|min:1|max:600',
            'sort_order' => 'nullable|integer|min:0|max:999999',
        ]);
        if (! empty($data['lesson_id'])) {
            abort_unless(
                StoreCourseLesson::query()->whereKey($data['lesson_id'])
                    ->whereHas('section', fn ($query) => $query->where('course_id', $course->id))
                    ->exists(),
                404
            );
        }
        $data['is_published'] = false;
        $assessment = $course->assessments()->create($data + ['sort_order' => 0]);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.assessment_created',
            auth()->id(),
            null,
            'store_product',
            $product->id,
            ['assessment_id' => $assessment->id],
            'admin_console'
        );

        return redirect()->route('admin.store.course.assessments.index', $product)
            ->with('status', 'آزمون ایجاد شد؛ پس از افزودن سؤال‌ها می‌توانید آن را منتشر کنید.');
    }

    public function storeQuestion(Request $request, StoreProduct $product, StoreCourseAssessment $assessment)
    {
        $course = $this->course($product);
        abort_unless((int) $assessment->course_id === (int) $course->id, 404);
        abort_if($assessment->is_published, 409, 'برای حفظ سوابق، سؤال آزمون منتشرشده قابل تغییر نیست.');

        $data = $request->validate([
            'prompt' => 'required|string|max:5000',
            'question_type' => ['required', Rule::in(['single_choice', 'multiple_choice'])],
            'options' => 'required|array|min:2|max:8',
            'options.*' => 'required|string|max:500',
            'correct_options' => 'required|array|min:1',
            'correct_options.*' => 'required|integer|min:0|max:7',
            'points' => 'required|integer|min:1|max:1000',
            'sort_order' => 'nullable|integer|min:0|max:999999',
        ]);

        $options = collect($data['options'])
            ->values()
            ->map(fn (string $text, int $index): array => ['id' => (string) ($index + 1), 'text' => trim($text)])
            ->filter(fn (array $option): bool => $option['text'] !== '')
            ->values();

        abort_if($options->count() < 2, 422, 'حداقل دو گزینه غیرخالی برای سؤال لازم است.');
        $correctIndexes = array_values(array_unique(array_map('intval', $data['correct_options'])));
        if ($data['question_type'] === 'single_choice' && count($correctIndexes) !== 1) {
            abort(422, 'برای سؤال تک‌گزینه‌ای دقیقاً یک پاسخ صحیح انتخاب کنید.');
        }

        $correctIds = collect($correctIndexes)
            ->map(fn (int $index): string => (string) ($index + 1))
            ->all();
        abort_if(array_diff($correctIds, $options->pluck('id')->all()), 422, 'گزینه صحیح انتخاب‌شده معتبر نیست.');

        $assessment->questions()->create([
            'prompt' => $data['prompt'],
            'question_type' => $data['question_type'],
            'options' => $options->all(),
            'correct_answers' => $correctIds,
            'points' => $data['points'],
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        return back()->with('status', 'سؤال به آزمون اضافه شد.');
    }

    public function publish(StoreProduct $product, StoreCourseAssessment $assessment)
    {
        $course = $this->course($product);
        abort_unless((int) $assessment->course_id === (int) $course->id, 404);
        abort_if($assessment->questions()->count() < 1, 422, 'برای انتشار آزمون ابتدا حداقل یک سؤال اضافه کنید.');

        $assessment->update(['is_published' => true]);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.assessment_published',
            auth()->id(),
            null,
            'store_product',
            $product->id,
            ['assessment_id' => $assessment->id],
            'admin_console'
        );

        return back()->with('status', 'آزمون منتشر شد.');
    }
}
