<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLabActivity;
use App\Models\StoreCourseLabSubmission;
use App\Models\StoreCourseLesson;
use App\Models\StoreProduct;
use App\Services\StoreCourseProgressService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreCourseLabController extends Controller
{
    public function submit(
        Request $request,
        StoreProduct $product,
        StoreCourseLesson $lesson,
        StoreCourseProgressService $progress
    ) {
        abort_unless($product->type === 'course' && $product->course, 404);
        abort_unless($lesson->section()->where('course_id', $product->course->id)->exists() && $lesson->is_published, 404);

        $enrollment = StoreCourseEnrollment::query()
            ->where('product_id', $product->id)
            ->where('user_id', $request->user()->id)
            ->where('starts_at', '<=', now())
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->firstOrFail();

        abort_unless((int) $enrollment->course_id === (int) $product->course->id, 404);
        abort_unless($progress->lessonAvailable($enrollment, $lesson), 403, 'این تمرین هنوز طبق برنامه آموزشی آزاد نشده است.');

        $data = $request->validate([
            'source_html' => 'required|string|max:50000',
        ]);

        $submission = DB::transaction(function () use ($product, $lesson, $enrollment, $request, $data): StoreCourseLabSubmission {
            $activity = StoreCourseLabActivity::query()
                ->where('course_id', $enrollment->course_id)
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($activity->is_active && $activity->currentVersionRecord(), 404);

            $lockedEnrollment = StoreCourseEnrollment::query()
                ->whereKey($enrollment->id)
                ->where('user_id', $request->user()->id)
                ->where('product_id', $product->id)
                ->where('course_id', $product->course->id)
                ->where('starts_at', '<=', now())
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->lockForUpdate()
                ->firstOrFail();

            $revision = ((int) StoreCourseLabSubmission::query()
                ->where('activity_id', $activity->id)
                ->where('enrollment_id', $lockedEnrollment->id)
                ->max('revision')) + 1;

            return StoreCourseLabSubmission::create([
                'activity_id' => $activity->id,
                'enrollment_id' => $lockedEnrollment->id,
                'user_id' => $request->user()->id,
                'activity_version' => $activity->current_version,
                'revision' => $revision,
                'source_html' => $data['source_html'],
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);
        }, 3);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.lab_submission_created',
            $request->user()->id,
            null,
            'store_product',
            $product->id,
            ['lesson_id' => $lesson->id, 'enrollment_id' => $enrollment->id, 'submission_id' => $submission->id, 'revision' => $submission->revision, 'activity_version' => $submission->activity_version],
            'learner_portal'
        );

        return back()->with('status', 'نسخه تمرین شما با موفقیت در سوابق آموزشی ثبت شد.');
    }
}
