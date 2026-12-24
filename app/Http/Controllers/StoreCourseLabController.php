<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseLabActivity;
use App\Models\StoreCourseLabSubmission;
use App\Models\StoreCourseLesson;
use App\Models\StoreProduct;
use App\Services\CourseLabFileSet;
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
        StoreCourseProgressService $progress,
        CourseLabFileSet $fileSet
    ) {
        abort_unless($product->type === 'course' && $product->course, 404);
        abort_unless($lesson->section()->where('course_id', $product->course->id)->exists() && $lesson->is_published, 404);

        $data = $request->validate([
            'source_html' => 'required|string|max:50000',
            'source_files_json' => 'nullable|string|max:'.CourseLabFileSet::MAX_JSON_CHARACTERS,
            'activity_version' => 'required|integer|min:1',
        ]);
        [$submission, $enrollment, $runtime, $sourceFiles] = DB::transaction(function () use ($product, $lesson, $request, $data, $progress, $fileSet): array {
            // The canonical resolver verifies the same paid order, library
            // entitlement, enrollment ownership and active access window used
            // by the learner area and course-review policy.
            $enrollment = app(StoreCourseEnrollmentService::class)
                ->activeEnrollmentFor($request->user(), $product);

            abort_if(! $enrollment, 404);
            abort_unless($progress->lessonAvailable($enrollment, $lesson), 403, 'این تمرین هنوز طبق برنامه آموزشی آزاد نشده است.');

            // Canonical entitlement/payment locks are acquired before the activity
            // lock; concurrent revocation cannot leave a stale enrollment able to submit.
            $activity = StoreCourseLabActivity::query()
                ->where('course_id', $enrollment->course_id)
                ->where('lesson_id', $lesson->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentVersion = $activity->currentVersionRecord();
            abort_unless($activity->is_active && $currentVersion, 404);
            if ((int) $data['activity_version'] !== (int) $activity->current_version) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'activity_version' => 'نسخه تمرین تغییر کرده است؛ صفحه را تازه‌سازی کنید و سپس پاسخ را دوباره ثبت کنید.',
                ]);
            }

            $runtime = $currentVersion->runtime ?? 'web';
            $sourceFiles = $fileSet->normalize(
                $data['source_files_json'] ?? null,
                $data['source_html'],
                'source_files_json',
                $runtime
            );
            $entrypoint = CourseLabFileSet::entrypointForRuntime($runtime);
            $sourceHtml = $sourceFiles[$entrypoint];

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
                'source_html' => $sourceHtml,
                'source_files' => $sourceFiles,
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

            return [$submission, $enrollment, $runtime, $sourceFiles];
        }, 3);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.lab_submission_created',
            $request->user()->id,
            null,
            'store_product',
            $product->id,
            ['lesson_id' => $lesson->id, 'enrollment_id' => $enrollment->id, 'submission_id' => $submission->id, 'revision' => $submission->revision, 'activity_version' => $submission->activity_version, 'runtime' => $runtime, 'file_count' => count($sourceFiles)],
            'learner_portal'
        );

        return back()
            ->with('status', 'نسخه تمرین شما با موفقیت در سوابق آموزشی ثبت شد.')
            ->with('course_lab_submission_succeeded', true);
    }
}
