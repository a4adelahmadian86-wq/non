<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseAssessment;
use App\Models\StoreCourseAssessmentAttempt;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLabSubmission;
use App\Models\StoreProduct;
use App\Services\StoreCourseAssessmentService;
use App\Services\StoreCourseEnrollmentService;
use App\Services\StoreCourseProgressService;
use Illuminate\Http\Request;
use RuntimeException;

class StoreCourseAssessmentController extends Controller
{
    private function enrollment(Request $request, StoreProduct $product): StoreCourseEnrollment
    {
        abort_unless($product->type === 'course' && $product->course, 404);

        $enrollment = app(StoreCourseEnrollmentService::class)
            ->activeEnrollmentFor($request->user(), $product);

        abort_unless($enrollment, 404);

        return $enrollment;
    }

    private function assessment(StoreProduct $product, StoreCourseAssessment $assessment, StoreCourseEnrollment $enrollment): StoreCourseAssessment
    {
        abort_unless((int) $assessment->course_id === (int) $product->course?->id && $assessment->is_published, 404);
        if ($assessment->lesson_id) {
            $lesson = $assessment->lesson;
            abort_unless(
                $lesson && $lesson->is_published
                    && app(StoreCourseProgressService::class)->lessonAvailable($enrollment, $lesson),
                403,
                'این ارزیابی هنوز طبق برنامه آموزشی آزاد نشده است.'
            );
        }

        $assessment->loadMissing('questions.labActivity.lesson');
        foreach ($assessment->questions->where('question_type', 'practical_submission') as $question) {
            $activity = $question->labActivity;
            $lesson = $activity?->lesson;
            abort_unless(
                $activity && $activity->is_active
                    && (int) $activity->course_id === (int) $enrollment->course_id
                    && $activity->currentVersionRecord()
                    && $lesson && $lesson->is_published
                    && (! $assessment->lesson_id || (int) $assessment->lesson_id === (int) $lesson->id)
                    && $lesson->section()->where('course_id', $enrollment->course_id)->exists(),
                404
            );
            abort_unless(
                app(StoreCourseProgressService::class)->lessonAvailable($enrollment, $lesson),
                403,
                'درس محیط تمرین این ارزیابی هنوز طبق برنامه آموزشی آزاد نشده است.'
            );
        }

        return $assessment;
    }

    public function show(Request $request, StoreProduct $product, StoreCourseAssessment $assessment)
    {
        $enrollment = $this->enrollment($request, $product);
        $assessment = $this->assessment($product, $assessment, $enrollment);
        $assessment->load('questions.labActivity.lesson');
        $attempts = $assessment->attempts()->where('enrollment_id', $enrollment->id)->orderByDesc('attempt_number')->get();
        $activeAttempt = $attempts->first(fn ($attempt) => $attempt->submitted_at === null);
        $latestAttempt = $attempts->first();

        $labActivityIds = $assessment->questions
            ->where('question_type', 'practical_submission')
            ->pluck('lab_activity_id')
            ->filter()
            ->unique()
            ->values();
        $latestLabSubmissions = $labActivityIds->isEmpty()
            ? collect()
            : StoreCourseLabSubmission::query()
                ->whereIn('activity_id', $labActivityIds)
                ->where('enrollment_id', $enrollment->id)
                ->where('user_id', $request->user()->id)
                ->where('status', 'submitted')
                ->whereNotNull('submitted_at')
                ->orderByDesc('revision')
                ->get()
                ->groupBy('activity_id')
                ->map(function ($submissions) use ($assessment): ?StoreCourseLabSubmission {
                    $activityId = (int) $submissions->first()->activity_id;
                    $activity = $assessment->questions
                        ->first(fn ($question) => (int) $question->lab_activity_id === $activityId)
                        ?->labActivity;
                    return $submissions->first(fn ($submission) => $activity
                        && (int) $submission->activity_version === (int) $activity->current_version);
                })
                ->filter();

        $missingPracticalSubmission = $assessment->questions->contains(function ($question) use ($latestLabSubmissions): bool {
            return $question->question_type === 'practical_submission'
                && ! $latestLabSubmissions->has((int) $question->lab_activity_id);
        });

        return view('store.course-assessment', compact('product', 'assessment', 'enrollment', 'attempts', 'activeAttempt', 'latestAttempt', 'latestLabSubmissions', 'missingPracticalSubmission'));
    }

    public function start(Request $request, StoreProduct $product, StoreCourseAssessment $assessment, StoreCourseAssessmentService $service)
    {
        $enrollment = $this->enrollment($request, $product);
        $assessment = $this->assessment($product, $assessment, $enrollment);

        try {
            $service->start($assessment, $enrollment);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['assessment' => $this->message($exception->getMessage())]);
        }

        return redirect()->route('store.course.assessment.show', [$product, $assessment]);
    }

    public function submit(Request $request, StoreProduct $product, StoreCourseAssessment $assessment, StoreCourseAssessmentService $service)
    {
        $enrollment = $this->enrollment($request, $product);
        $assessment = $this->assessment($product, $assessment, $enrollment);
        $data = $request->validate(['answers' => 'required|array']);

        $attempt = StoreCourseAssessmentAttempt::query()
            ->where('assessment_id', $assessment->id)
            ->where('enrollment_id', $enrollment->id)
            ->where('user_id', $request->user()->id)
            ->whereNull('submitted_at')
            ->latest('id')
            ->firstOrFail();

        $timedOut = $assessment->time_limit_minutes
            && now()->greaterThan($attempt->started_at->copy()->addMinutes((int) $assessment->time_limit_minutes));

        try {
            $service->submit($attempt, $enrollment, $data['answers']);
        } catch (RuntimeException $exception) {
            return back()->withErrors(['assessment' => $this->message($exception->getMessage())]);
        }

        return redirect()->route('store.course.assessment.show', [$product, $assessment])
            ->with('status', $timedOut
                ? 'زمان آزمون به پایان رسیده بود؛ این تلاش با نمره صفر ثبت شد.'
                : 'پاسخ‌های آزمون ثبت و ارزیابی شد.');
    }

    private function message(string $code): string
    {
        return match ($code) {
            'assessment_attempt_limit_reached' => 'تعداد مجاز دفعات شرکت در این آزمون به پایان رسیده است.',
            'assessment_has_no_questions' => 'این آزمون هنوز سؤالی ندارد.',
            'assessment_time_limit_exceeded' => 'زمان مجاز آزمون به پایان رسیده است.',
            'assessment_attempt_already_submitted' => 'این تلاش قبلاً ثبت نهایی شده است.',
            'assessment_enrollment_not_active' => 'دسترسی فعال به این دوره برای شرکت در آزمون لازم است.',
            'assessment_practical_submission_required' => 'برای سؤال عملی ابتدا باید تمرین مرتبط را ثبت نهایی کنید.',
            'assessment_practical_submission_mismatch' => 'ارسال تمرین با این ثبت‌نام یا نسخه فعالیت مطابقت ندارد؛ دوباره از محیط تمرین ارسال کنید.',
            'assessment_practical_activity_unavailable' => 'فعالیت عملی مرتبط با این آزمون اکنون در دسترس نیست؛ وضعیت درس و ثبت‌نام را بررسی کنید.',
            default => 'ثبت آزمون انجام نشد؛ وضعیت دسترسی و تلاش خود را بررسی کنید.',
        };
    }
}
