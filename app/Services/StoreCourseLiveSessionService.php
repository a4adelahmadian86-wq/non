<?php

namespace App\Services;

use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLiveAttendance;
use App\Models\StoreCourseLiveSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StoreCourseLiveSessionService
{
    public function markAttendance(
        StoreCourseLiveSession $session,
        StoreCourseEnrollment $enrollment,
        string $status,
        ?int $actorId = null,
        ?string $note = null,
        ?int $durationSeconds = null
    ): StoreCourseLiveAttendance {
        if (! in_array($status, [
            StoreCourseLiveAttendance::STATUS_PRESENT,
            StoreCourseLiveAttendance::STATUS_ABSENT,
            StoreCourseLiveAttendance::STATUS_LATE,
            StoreCourseLiveAttendance::STATUS_EXCUSED,
        ], true)) {
            throw ValidationException::withMessages(['status' => 'وضعیت حضور معتبر نیست.']);
        }

        return DB::transaction(function () use ($session, $enrollment, $status, $actorId, $note, $durationSeconds) {
            $lockedSession = StoreCourseLiveSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $lockedEnrollment = StoreCourseEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();

            if ($lockedSession->status === StoreCourseLiveSession::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['session' => 'برای جلسه لغوشده امکان ثبت حضور وجود ندارد.']);
            }

            if ((int) $lockedSession->course_id !== (int) $lockedEnrollment->course_id) {
                throw ValidationException::withMessages(['enrollment' => 'ثبت‌نام انتخاب‌شده متعلق به این دوره نیست.']);
            }

            if (
                $lockedSession->starts_at->lt($lockedEnrollment->starts_at)
                || ($lockedEnrollment->expires_at && $lockedSession->starts_at->gt($lockedEnrollment->expires_at))
            ) {
                throw ValidationException::withMessages(['enrollment' => 'در زمان برگزاری جلسه، دسترسی این ثبت‌نام معتبر نیست.']);
            }

            $present = in_array($status, [
                StoreCourseLiveAttendance::STATUS_PRESENT,
                StoreCourseLiveAttendance::STATUS_LATE,
            ], true);
            $existing = StoreCourseLiveAttendance::query()
                ->where('live_session_id', $lockedSession->id)
                ->where('enrollment_id', $lockedEnrollment->id)
                ->first();

            return StoreCourseLiveAttendance::query()->updateOrCreate(
                ['live_session_id' => $lockedSession->id, 'enrollment_id' => $lockedEnrollment->id],
                [
                    'user_id' => $lockedEnrollment->user_id,
                    'marked_by' => $actorId,
                    'status' => $status,
                    'source' => 'manual',
                    'joined_at' => $existing?->joined_at,
                    'left_at' => $existing?->left_at,
                    'duration_seconds' => $present ? max(0, $durationSeconds ?? 0) : 0,
                    'note' => $note,
                ]
            );
        }, 3);
    }
}
