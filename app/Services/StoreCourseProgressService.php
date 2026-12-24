<?php

namespace App\Services;

use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLabActivity;
use App\Models\StoreCourseLabSubmission;
use App\Models\StoreCourseLiveSession;
use Illuminate\Support\Collection;

class StoreCourseProgressService
{
    public function lessonAvailable(StoreCourseEnrollment $enrollment, StoreCourseLesson $lesson): bool
    {
        if ($lesson->prerequisite_lesson_id) {
            $prerequisite = $lesson->prerequisite;
            if (
                ! $prerequisite
                || ! $prerequisite->is_published
                || (int) $prerequisite->section()->value('course_id') !== (int) $enrollment->course_id
                || ! $enrollment->progress()->where('lesson_id', $prerequisite->id)->whereNotNull('completed_at')->exists()
            ) {
                return false;
            }
        }

        if (! $enrollment->course?->drip_enabled || $lesson->drip_after_days === null) {
            return true;
        }

        return now()->greaterThanOrEqualTo(
            $enrollment->starts_at->copy()->addDays((int) $lesson->drip_after_days)
        );
    }

    /**
     * Return a learner-facing reason when a lesson has required completion
     * evidence that has not yet been recorded.
     *
     * Text, article, video, audio and file lessons retain their existing
     * learner-confirmed completion behavior. Practical labs and explicitly
     * linked live sessions require their canonical review/attendance records.
     */
    public function completionBlockReason(StoreCourseEnrollment $enrollment, StoreCourseLesson $lesson): ?string
    {
        $activity = StoreCourseLabActivity::query()
            ->where('lesson_id', $lesson->id)
            ->where('course_id', $enrollment->course_id)
            ->where('is_active', true)
            ->first();

        if ($activity) {
            $latestSubmission = StoreCourseLabSubmission::query()
                ->where('activity_id', $activity->id)
                ->where('enrollment_id', $enrollment->id)
                ->with('review')
                ->orderByDesc('revision')
                ->first();

            if (
                ! $latestSubmission
                || (int) $latestSubmission->activity_version !== (int) $activity->current_version
                || $latestSubmission->review?->decision !== 'accepted'
            ) {
                return 'برای تکمیل این جلسه، آخرین ارسال از نسخه فعلی تمرین باید توسط مدرس پذیرفته شود.';
            }
        }

        if ($lesson->lesson_type === 'live') {
            $linkedSessions = StoreCourseLiveSession::query()
                ->where('course_id', $enrollment->course_id)
                ->where('lesson_id', $lesson->id);

            // Older course-level live sessions may intentionally have no
            // lesson link. Preserve their existing manual completion behavior.
            if ((clone $linkedSessions)->exists()) {
                $attendedCompletedSession = (clone $linkedSessions)
                    ->where('status', StoreCourseLiveSession::STATUS_COMPLETED)
                    ->where('ends_at', '<=', now())
                    ->whereHas('attendance', fn ($query) => $query
                        ->where('enrollment_id', $enrollment->id)
                        ->whereIn('status', ['present', 'late']))
                    ->exists();

                if (! $attendedCompletedSession) {
                    return 'تکمیل این جلسه پس از پایان کلاس و ثبت حضور شما توسط مدرس امکان‌پذیر است.';
                }
            }
        }

        return null;
    }

    /**
     * Return the published lessons currently released to this enrollment.
     *
     * @return Collection<int, StoreCourseLesson>
     */
    public function availableLessons(StoreCourseEnrollment $enrollment): Collection
    {
        $enrollment->loadMissing(['course.sections.lessons']);

        if (! $enrollment->course) {
            return collect();
        }

        return $enrollment->course->sections
            ->flatMap(fn ($section) => $section->lessons
                ->filter(fn (StoreCourseLesson $lesson) => $lesson->is_published && $this->lessonAvailable($enrollment, $lesson))
                ->values())
            ->values();
    }

    /**
     * Shared progress calculation for the learner experience and CRM.
     *
     * @return array{total:int,completed:int,progress_percent:int,available_lesson_ids:array<int,int>}
     */
    public function summarize(StoreCourseEnrollment $enrollment): array
    {
        $enrollment->loadMissing(['progress']);
        $availableLessonIds = $this->availableLessons($enrollment)->pluck('id')->map(fn ($id) => (int) $id)->values();
        $total = $availableLessonIds->count();
        $completed = $enrollment->progress
            ->whereIn('lesson_id', $availableLessonIds)
            ->whereNotNull('completed_at')
            ->count();

        return [
            'total' => $total,
            'completed' => $completed,
            'progress_percent' => $total > 0 ? min(100, (int) floor($completed * 100 / $total)) : 0,
            'available_lesson_ids' => $availableLessonIds->all(),
        ];
    }

    public function syncCompletion(StoreCourseEnrollment $enrollment): StoreCourseEnrollment
    {
        $summary = $this->summarize($enrollment);
        $completedAt = $summary['total'] > 0 && $summary['completed'] >= $summary['total']
            ? ($enrollment->completed_at ?? now())
            : null;

        if ($enrollment->completed_at != $completedAt) {
            $enrollment->update(['completed_at' => $completedAt]);
        }

        return $enrollment->fresh();
    }
}
