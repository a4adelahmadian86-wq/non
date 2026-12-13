<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLabActivity;
use App\Models\StoreCourseLabSubmission;
use App\Models\StoreCourseLesson;
use App\Models\StoreLibraryItem;
use App\Models\StoreProduct;
use App\Services\StoreCourseEnrollmentService;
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

        $data = $request->validate([
            'source_html' => 'required|string|max:50000',
            'activity_version' => 'required|integer|min:1',
        ]);

        [$submission, $enrollment] = DB::transaction(function () use ($product, $lesson, $request, $data, $progress): array {
            $libraryItems = StoreLibraryItem::query()
                ->where('user_id', $request->user()->id)
                ->where('product_id', $product->id)
                ->whereNull('revoked_at')
                ->orderByDesc('granted_at')
                ->get();

            $enrollment = null;
            foreach ($libraryItems as $libraryItem) {
                try {
                    // Reuse the canonical order/payment/library entitlement verifier.
                    // The nested transaction keeps its row locks until this outer
                    // submission transaction commits.
                    $candidate = app(StoreCourseEnrollmentService::class)->grant($libraryItem, $product);
                } catch (\RuntimeException $exception) {
                    report($exception);

                    continue;
                }

                if (
                    $candidate
                    && (int) $candidate->user_id === (int) $request->user()->id
                    && (int) $candidate->product_id === (int) $product->id
                    && (int) $candidate->course_id === (int) $product->course->id
                    && $candidate->starts_at->lessThanOrEqualTo(now())
                    && (! $candidate->expires_at || $candidate->expires_at->isFuture())
                ) {
                    $enrollment = $candidate;
                    break;
                }
            }

            abort_if(! $enrollment, 404);
            abort_unless($progress->lessonAvailable($enrollment, $lesson), 403, 'این تمرین هنوز طبق برنامه آموزشی آزاد نشده است.');

            // Canonical entitlement/payment locks are acquired before the activity
            // lock; concurrent revocation cannot leave a stale enrollment able to submit.
            $activity = StoreCourseLabActivity::query()
                ->where('course_id', $enrollment->course_id)
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($activity->is_active && $activity->currentVersionRecord(), 404);
            if ((int) $data['activity_version'] !== (int) $activity->current_version) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'activity_version' => 'نسخه تمرین تغییر کرده است؛ صفحه را تازه‌سازی کنید و سپس پاسخ را دوباره ثبت کنید.',
                ]);
            }

            $revision = ((int) StoreCourseLabSubmission::query()
                ->where('activity_id', $activity->id)
                ->where('enrollment_id', $enrollment->id)
                ->max('revision')) + 1;

            $submission = StoreCourseLabSubmission::create([
                'activity_id' => $activity->id,
                'enrollment_id' => $enrollment->id,
                'user_id' => $request->user()->id,
                'activity_version' => $activity->current_version,
                'revision' => $revision,
                'source_html' => $data['source_html'],
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

            return [$submission, $enrollment];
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

        return back()
            ->with('status', 'نسخه تمرین شما با موفقیت در سوابق آموزشی ثبت شد.')
            ->with('course_lab_submission_succeeded', true);
    }
}
