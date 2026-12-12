<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLab;
use App\Models\StoreCourseLabAttempt;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLessonProgress;
use App\Models\StoreProduct;
use App\Services\StoreCourseEnrollmentService;
use App\Services\StoreCourseProgressService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StoreCourseLabController extends Controller
{
    public function start(
        Request $request,
        StoreProduct $product,
        StoreCourseLesson $lesson,
        StoreCourseEnrollmentService $enrollments,
        StoreCourseProgressService $progress
    ) {
        $attempt = DB::transaction(function () use ($request, $product, $lesson, $enrollments, $progress): StoreCourseLabAttempt {
            $enrollment = $enrollments->resolveForUser($product, $request->user());
            $lockedEnrollment = StoreCourseEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();

            abort_unless(
                $lesson->section()->where('course_id', $lockedEnrollment->course_id)->exists() && $lesson->is_published,
                404
            );
            abort_unless($progress->lessonAvailable($lockedEnrollment, $lesson), 403, 'این آزمایشگاه هنوز طبق برنامه آموزشی آزاد نشده است.');

            $lab = StoreCourseLab::query()->where('lesson_id', $lesson->id)->where('is_enabled', true)->lockForUpdate()->firstOrFail();
            $active = StoreCourseLabAttempt::query()
                ->where('lab_id', $lab->id)
                ->where('enrollment_id', $lockedEnrollment->id)
                ->where('user_id', $request->user()->id)
                ->where('status', 'in_progress')
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($active && (! $active->expires_at || $active->expires_at->isFuture())) {
                return $active;
            }
            if ($active) {
                $active->forceFill(['status' => 'expired', 'submitted_at' => $active->submitted_at ?? now()])->save();
            }

            $attemptCount = StoreCourseLabAttempt::query()
                ->where('lab_id', $lab->id)
                ->where('enrollment_id', $lockedEnrollment->id)
                ->count();
            if ($lab->max_attempts !== null && $attemptCount >= $lab->max_attempts) {
                throw ValidationException::withMessages(['attempt' => 'سقف دفعات مجاز برای این آزمایشگاه به پایان رسیده است.']);
            }

            $startedAt = now();
            $expiresAt = $lab->time_limit_seconds
                ? $startedAt->copy()->addSeconds((int) $lab->time_limit_seconds)
                : null;
            $snapshot = [
                'runtime' => $lab->runtime,
                'mode' => $lab->mode,
                'instructions' => $lab->instructions,
                'starter_code' => $lab->starter_code,
                'config' => $lab->config ?? [],
                'time_limit_seconds' => $lab->time_limit_seconds,
                'pass_percentage' => $lab->pass_percentage,
                'is_required_for_completion' => $lab->is_required_for_completion,
            ];

            return StoreCourseLabAttempt::create([
                'lab_id' => $lab->id,
                'enrollment_id' => $lockedEnrollment->id,
                'user_id' => $request->user()->id,
                'attempt_number' => $attemptCount + 1,
                'status' => 'in_progress',
                'lab_config_snapshot' => $snapshot,
                'started_at' => $startedAt,
                'expires_at' => $expiresAt,
            ]);
        }, 3);

        $snapshot = $attempt->lab_config_snapshot ?? [];

        return response()->json([
            'ok' => true,
            'attempt_id' => $attempt->id,
            'attempt_number' => $attempt->attempt_number,
            'status' => $attempt->status,
            'expires_at' => $attempt->expires_at?->toIso8601String(),
            'lab_config' => $snapshot,
        ]);
    }

    public function submit(
        Request $request,
        StoreProduct $product,
        StoreCourseLesson $lesson,
        StoreCourseLabAttempt $attempt,
        StoreCourseEnrollmentService $enrollments,
        StoreCourseProgressService $progress
    ) {
        $data = $request->validate([
            'source_snapshot' => ['required', 'array'],
            'output_snapshot' => ['nullable', 'string', 'max:200000'],
            'runtime_metadata' => ['nullable', 'array'],
        ]);

        $sourceBytes = strlen(json_encode($data['source_snapshot'], JSON_THROW_ON_ERROR));
        $metadataBytes = strlen(json_encode($data['runtime_metadata'] ?? [], JSON_THROW_ON_ERROR));
        abort_if($sourceBytes > 500000 || $metadataBytes > 10000, 413, 'حجم پاسخ آزمایشگاه بیش از حد مجاز است.');

        $result = DB::transaction(function () use ($request, $product, $lesson, $attempt, $enrollments, $progress, $data): string {
            $enrollment = $enrollments->resolveForUser($product, $request->user());
            $lockedEnrollment = StoreCourseEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            abort_unless(
                $lesson->section()->where('course_id', $lockedEnrollment->course_id)->exists() && $lesson->is_published,
                404
            );
            abort_unless($progress->lessonAvailable($lockedEnrollment, $lesson), 403);

            $lab = StoreCourseLab::query()->where('lesson_id', $lesson->id)->firstOrFail();
            $lockedAttempt = StoreCourseLabAttempt::query()
                ->whereKey($attempt->id)
                ->where('lab_id', $lab->id)
                ->where('enrollment_id', $lockedEnrollment->id)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($lockedAttempt->status === 'in_progress', 409, 'این دفعة قبلاً ثبت شده یا دیگر فعال نیست.');
            if ($lockedAttempt->expires_at && $lockedAttempt->expires_at->lessThanOrEqualTo(now())) {
                $lockedAttempt->forceFill(['status' => 'expired', 'submitted_at' => now()])->save();

                return 'expired';
            }

            $snapshot = $lockedAttempt->lab_config_snapshot ?? [];
            $mode = (string) ($snapshot['mode'] ?? 'practice');
            $required = (bool) ($snapshot['is_required_for_completion'] ?? false);
            $status = $mode === 'exam' ? 'pending_review' : 'submitted';

            $lockedAttempt->update([
                'source_snapshot' => $data['source_snapshot'],
                'output_snapshot' => $data['output_snapshot'] ?? null,
                'runtime_metadata' => $data['runtime_metadata'] ?? [],
                'status' => $status,
                'submitted_at' => now(),
            ]);

            if ($mode === 'practice' && $required) {
                StoreCourseLessonProgress::query()->updateOrCreate(
                    ['enrollment_id' => $lockedEnrollment->id, 'lesson_id' => $lesson->id],
                    ['completed_at' => now()]
                );
                $progress->syncCompletion($lockedEnrollment);
            }

            return $status;
        }, 3);

        if ($result === 'expired') {
            abort(422, 'مهلت اجرای این آزمون به پایان رسیده است.');
        }

        return response()->json([
            'ok' => true,
            'status' => $result,
            'requires_review' => $result === 'pending_review',
            'message' => $result === 'pending_review'
                ? 'پاسخ ثبت شد و برای ارزیابی مدرس در صف بررسی قرار گرفت.'
                : 'تمرین ثبت شد و پیشرفت جلسه به‌روزرسانی شد.',
        ]);
    }
}
