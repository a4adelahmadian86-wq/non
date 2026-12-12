<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseAssessment;
use App\Models\StoreCourseAssessmentAttempt;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreProduct;
use App\Services\StoreCourseAssessmentService;
use App\Services\StoreCourseProgressService;
use Illuminate\Http\Request;
use RuntimeException;

class StoreCourseAssessmentController extends Controller
{
    private function enrollment(Request $request, StoreProduct $product): StoreCourseEnrollment
    {
        abort_unless($product->type === 'course' && $product->course, 404);

        return StoreCourseEnrollment::query()
            ->where('product_id', $product->id)
            ->where('user_id', $request->user()->id)
            ->where('starts_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->firstOrFail();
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
        return $assessment;
    }

    public function show(Request $request, StoreProduct $product, StoreCourseAssessment $assessment)
    {
        $enrollment = $this->enrollment($request, $product);
        $assessment = $this->assessment($product, $assessment, $enrollment);
        $assessment->load('questions');
        $attempts = $assessment->attempts()->where('enrollment_id', $enrollment->id)->orderByDesc('attempt_number')->get();
        $activeAttempt = $attempts->first(fn ($attempt) => $attempt->submitted_at === null);
        $latestAttempt = $attempts->first();

        return view('store.course-assessment', compact('product', 'assessment', 'enrollment', 'attempts', 'activeAttempt', 'latestAttempt'));
    }

    public function start(Request $request, StoreProduct $product, StoreCourseAssessment $assessment, StoreCourseAssessmentService $service)
    {
        $enrollment = $this->enrollment($request, $product);
        $assessment = $this->assessment($product, $assessment, $enrollment);

        try {
            $attempt = $service->start($assessment, $enrollment);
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
            default => 'ثبت آزمون انجام نشد؛ وضعیت دسترسی و تلاش خود را بررسی کنید.',
        };
    }
}
