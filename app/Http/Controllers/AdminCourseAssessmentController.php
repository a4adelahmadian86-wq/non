<?php

namespace App\Http\Controllers;

use App\Models\StoreCourse;
use App\Models\StoreCourseAssessment;
use App\Models\StoreCourseAssessmentAttempt;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLabActivity;
use App\Models\StoreCourseLabSubmission;
use App\Models\StoreProduct;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Services\StoreCourseAssessmentService;
use RuntimeException;
use Illuminate\Support\Facades\DB;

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
        $assessments = $course->assessments()->withCount(['questions', 'attempts'])->orderBy('sort_order')->orderBy('id')->get();
        $labActivities = StoreCourseLabActivity::query()
            ->where('course_id', $course->id)
            ->where('is_active', true)
            ->with('lesson')
            ->orderBy('lesson_id')
            ->get();

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return view('admin.store.course-assessments', compact('product', 'course', 'assessments', 'labActivities', 'routePrefix'));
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
            'is_required_for_certificate' => 'nullable|boolean',
        ]);
        $data['is_published'] = false;
        if ($request->has('is_required_for_certificate')) {
            $data['is_required_for_certificate'] = $request->boolean('is_required_for_certificate');
        }

        $assessment = DB::transaction(function () use ($course, $product, $data): StoreCourseAssessment {
            $lockedCourse = StoreCourse::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            abort_if(
                DB::table('store_course_enrollments')->where('course_id', $lockedCourse->id)->exists(),
                409,
                'پس از نخستین ثبت‌نام، ساختار ارزیابی دوره قفل است؛ برای افزودن آزمون به نسخه جدید دوره نیاز است.'
            );

            if (! empty($data['lesson_id'])) {
                abort_unless(
                    StoreCourseLesson::query()->whereKey($data['lesson_id'])
                        ->whereHas('section', fn ($query) => $query->where('course_id', $lockedCourse->id))
                        ->exists(),
                    404
                );
            }

            $assessment = $lockedCourse->assessments()->create($data + ['sort_order' => 0]);
            app(\App\Services\AuditEventService::class)->record(
                'store.course.assessment_created',
                auth()->id(),
                null,
                'store_product',
                $product->id,
                ['assessment_id' => $assessment->id],
                'admin_console'
            );

            return $assessment;
        }, 3);

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return redirect()->route($routePrefix.'.store.course.assessments.index', $product)
            ->with('status', 'آزمون ایجاد شد؛ پس از افزودن سؤال‌ها می‌توانید آن را منتشر کنید.');
    }

    public function storeQuestion(Request $request, StoreProduct $product, StoreCourseAssessment $assessment)
    {
        $course = $this->course($product);
        abort_unless((int) $assessment->course_id === (int) $course->id, 404);

        $data = $request->validate([
            'prompt' => 'required|string|max:5000',
            'question_type' => ['required', Rule::in(['single_choice', 'multiple_choice', 'short_answer', 'practical_submission'])],
            'lab_activity_id' => 'nullable|integer',
            'options' => 'nullable|array|max:8',
            'options.*' => 'nullable|string|max:500',
            'correct_options' => 'nullable|array',
            'correct_options.*' => 'integer|min:0|max:7',
            'points' => 'required|integer|min:1|max:1000',
            'sort_order' => 'nullable|integer|min:0|max:999999',
        ]);

        $options = collect();
        $correctIds = [];
        if ($data['question_type'] === 'practical_submission') {
            $options = collect();
            $correctIds = [];
        } elseif ($data['question_type'] !== 'short_answer') {
            $options = collect($data['options'] ?? [])
                ->values()
                ->map(fn (?string $text, int $index): array => ['id' => (string) ($index + 1), 'text' => trim((string) $text)])
                ->filter(fn (array $option): bool => $option['text'] !== '')
                ->values();

            abort_if($options->count() < 2, 422, 'حداقل دو گزینه غیرخالی برای سؤال لازم است.');
            $correctIndexes = array_values(array_unique(array_map('intval', $data['correct_options'] ?? [])));
            if ($data['question_type'] === 'single_choice' && count($correctIndexes) !== 1) {
                abort(422, 'برای سؤال تک‌گزینه‌ای دقیقاً یک پاسخ صحیح انتخاب کنید.');
            }
            abort_if(count($correctIndexes) < 1, 422, 'حداقل یک گزینه صحیح انتخاب کنید.');

            $correctIds = collect($correctIndexes)
                ->map(fn (int $index): string => (string) ($index + 1))
                ->all();
            abort_if(array_diff($correctIds, $options->pluck('id')->all()), 422, 'گزینه صحیح انتخاب‌شده معتبر نیست.');
        }

        DB::transaction(function () use ($assessment, $course, $data, $options, $correctIds, $product): void {
            $lockedCourse = StoreCourse::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $lockedAssessment = StoreCourseAssessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedAssessment->course_id === (int) $lockedCourse->id, 404);
            abort_if($lockedAssessment->is_published, 409, 'برای حفظ سوابق، سؤال آزمون منتشرشده قابل تغییر نیست.');
            abort_if($lockedAssessment->attempts()->exists(), 409, 'پس از شروع تلاش فراگیران، ساختار سؤال‌های آزمون برای حفظ سوابق قفل می‌شود. برای تغییر آزمون، یک آزمون جدید بسازید.');

            $labActivityId = null;
            if ($data['question_type'] === 'practical_submission') {
                abort_unless(! empty($data['lab_activity_id']), 422, 'برای سؤال عملی، انتخاب فعالیت محیط تمرین الزامی است.');
                $labActivity = StoreCourseLabActivity::query()
                    ->whereKey((int) $data['lab_activity_id'])
                    ->where('course_id', $lockedCourse->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->firstOrFail();
                abort_if(! $labActivity->currentVersionRecord(), 409, 'فعالیت عملی هنوز نسخه قابل استفاده ندارد.');
                if ($lockedAssessment->lesson_id) {
                    abort_unless((int) $labActivity->lesson_id === (int) $lockedAssessment->lesson_id, 422, 'فعالیت عملی باید به همان درس آزمون متصل باشد.');
                }
                $labActivityId = $labActivity->id;
            }

            $question = $lockedAssessment->questions()->create([
                'lab_activity_id' => $labActivityId,
                'prompt' => $data['prompt'],
                'question_type' => $data['question_type'],
                'options' => $options->all(),
                'correct_answers' => $correctIds,
                'points' => $data['points'],
                'sort_order' => $data['sort_order'] ?? 0,
            ]);

            app(\App\Services\AuditEventService::class)->record(
                'store.course.assessment_question_created',
                auth()->id(),
                null,
                'store_product',
                $product->id,
                ['assessment_id' => $lockedAssessment->id, 'question_id' => $question->id, 'question_type' => $question->question_type, 'lab_activity_id' => $labActivityId],
                'admin_console'
            );
        }, 3);

        return back()->with('status', 'سؤال به آزمون اضافه شد.');
    }


    public function reviewIndex(StoreProduct $product)
    {
        $course = $this->course($product);
        $attempts = StoreCourseAssessmentAttempt::query()
            ->where('review_status', 'pending_review')
            ->whereHas('assessment', fn ($query) => $query->where('course_id', $course->id))
            ->with(['assessment.questions.labActivity.lesson', 'user'])
            ->orderBy('submitted_at')
            ->get();

        $submissionIds = $attempts
            ->flatMap(fn ($attempt) => collect((array) $attempt->answers)->pluck('submission_id'))
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $labSubmissions = $submissionIds->isEmpty()
            ? collect()
            : StoreCourseLabSubmission::query()
                ->whereIn('id', $submissionIds)
                ->with('activity.lesson')
                ->get()
                ->keyBy('id');

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return view('admin.store.course-assessment-review', compact('product', 'course', 'attempts', 'labSubmissions', 'routePrefix'));
    }

    public function grade(Request $request, StoreProduct $product, StoreCourseAssessmentAttempt $attempt, StoreCourseAssessmentService $service)
    {
        $course = $this->course($product);
        abort_unless($attempt->assessment()->where('course_id', $course->id)->exists(), 404);

        $data = $request->validate([
            'grades' => 'required|array|min:1',
            'grades.*' => 'required|integer|min:0|max:1000',
            'feedback' => 'nullable|string|max:5000',
        ]);

        try {
            DB::transaction(function () use ($service, $attempt, $data, $product): void {
                $service->grade($attempt, $data['grades'], (int) auth()->id(), $data['feedback'] ?? null);
                app(\App\Services\AuditEventService::class)->record(
                    'store.course.assessment_attempt_graded',
                    auth()->id(),
                    null,
                    'store_product',
                    $product->id,
                    ['attempt_id' => $attempt->id],
                    'admin_console'
                );
            }, 3);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['review' => match ($exception->getMessage()) {
                'assessment_manual_grade_incomplete' => 'برای تمام پاسخ‌های تشریحی باید نمره ثبت شود.',
                'assessment_manual_grade_out_of_range' => 'نمره واردشده از سقف امتیاز سؤال بیشتر است.',
                'assessment_practical_submission_mismatch' => 'ارسال عملی با سوابق آزمون مطابقت ندارد؛ نمره‌دهی متوقف شد.',
                default => 'این پاسخ قبلاً بررسی شده یا دیگر در صف بررسی قرار ندارد.',
            }]);
        }

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return redirect()->route($routePrefix.'.store.course.assessments.review', $product)
            ->with('status', 'ارزیابی دستی ثبت شد و نتیجه نهایی برای فراگیر قابل مشاهده است.');
    }

    public function updateCertificatePolicy(Request $request, StoreProduct $product, StoreCourseAssessment $assessment)
    {
        $course = $this->course($product);
        abort_unless((int) $assessment->course_id === (int) $course->id, 404);
        $data = $request->validate(['is_required_for_certificate' => 'required|boolean']);
        $actorId = (int) auth()->id();

        DB::transaction(function () use ($assessment, $course, $data, $product, $actorId): void {
            $lockedCourse = StoreCourse::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $locked = StoreCourseAssessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->course_id === (int) $lockedCourse->id, 404);

            $nextValue = (bool) $data['is_required_for_certificate'];
            $changed = (bool) $locked->is_required_for_certificate !== $nextValue;
            if ($changed) {
                abort_if(
                    DB::table('store_course_enrollments')->where('course_id', $lockedCourse->id)->exists(),
                    409,
                    'سیاست گواهی آزمون پس از ثبت‌نام فراگیران قابل تغییر نیست.'
                );
                abort_if($locked->attempts()->exists(), 409, 'پس از شروع آزمون توسط فراگیران، سیاست گواهی آن قابل تغییر نیست.');
                $locked->update(['is_required_for_certificate' => $nextValue]);
                app(\App\Services\AuditEventService::class)->record(
                    'store.course.assessment_certificate_policy_updated',
                    $actorId,
                    null,
                    'store_product',
                    $product->id,
                    ['assessment_id' => $assessment->id, 'is_required_for_certificate' => $nextValue],
                    'admin_console'
                );
            }
        }, 3);

        return back()->with('status', 'الزام آزمون برای گواهی به‌روزرسانی شد.');
    }

    public function publish(StoreProduct $product, StoreCourseAssessment $assessment)
    {
        $course = $this->course($product);
        $actorId = (int) auth()->id();

        DB::transaction(function () use ($assessment, $course, $product, $actorId): void {
            $lockedCourse = StoreCourse::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $lockedAssessment = StoreCourseAssessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedAssessment->course_id === (int) $lockedCourse->id, 404);

            if (! $lockedAssessment->is_published) {
                abort_if(
                    DB::table('store_course_enrollments')->where('course_id', $lockedCourse->id)->exists(),
                    409,
                    'پس از نخستین ثبت‌نام، انتشار آزمون تازه برای این دوره مجاز نیست؛ برای تغییر ارزیابی به نسخه جدید دوره نیاز است.'
                );
                abort_if($lockedAssessment->questions()->count() < 1, 422, 'برای انتشار آزمون ابتدا حداقل یک سؤال اضافه کنید.');

                $practicalQuestions = $lockedAssessment->questions()
                    ->where('question_type', 'practical_submission')
                    ->get();
                foreach ($practicalQuestions as $question) {
                    $activity = StoreCourseLabActivity::query()
                        ->whereKey($question->lab_activity_id)
                        ->where('course_id', $lockedCourse->id)
                        ->lockForUpdate()
                        ->first();
                    abort_unless(
                        $activity && $activity->is_active && $activity->currentVersionRecord(),
                        409,
                        'پیش از انتشار آزمون، همه فعالیت‌های عملیِ پیوندخورده باید فعال و دارای نسخه معتبر باشند.'
                    );
                    if ($lockedAssessment->lesson_id) {
                        abort_unless(
                            (int) $activity->lesson_id === (int) $lockedAssessment->lesson_id,
                            409,
                            'فعالیت عملی آزمون باید به همان درس آزمون متصل باشد.'
                        );
                    }
                }

                $lockedAssessment->update(['is_published' => true]);
                app(\App\Services\AuditEventService::class)->record(
                    'store.course.assessment_published',
                    $actorId,
                    null,
                    'store_product',
                    $product->id,
                    ['assessment_id' => $assessment->id],
                    'admin_console'
                );
            }
        }, 3);

        return back()->with('status', 'آزمون منتشر شد.');
    }
}
