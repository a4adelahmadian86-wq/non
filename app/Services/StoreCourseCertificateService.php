<?php

namespace App\Services;

use App\Models\StoreCourseAssessment;
use App\Models\StoreCourseCertificate;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLiveSession;
use App\Models\StoreCourseLesson;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class StoreCourseCertificateService
{
    public function request(StoreCourseEnrollment $enrollment): StoreCourseCertificate
    {
        return DB::transaction(function () use ($enrollment): StoreCourseCertificate {
            $lockedEnrollment = app(StoreCourseEnrollmentService::class)->lockActiveEnrollment($enrollment);
            if (! $lockedEnrollment) {
                throw ValidationException::withMessages(['certificate' => 'ثبت‌نام معتبر و فعال برای این دوره پیدا نشد.']);
            }
            $course = $lockedEnrollment->course()->lockForUpdate()->firstOrFail();

            if (! $course->certificate_enabled) {
                throw ValidationException::withMessages(['certificate' => 'صدور گواهی برای این دوره فعال نیست.']);
            }
            if ($lockedEnrollment->starts_at->isFuture()
                || ($lockedEnrollment->expires_at && $lockedEnrollment->expires_at->isPast())) {
                throw ValidationException::withMessages(['certificate' => 'دسترسی ثبت‌نام برای درخواست گواهی معتبر نیست.']);
            }

            $existing = StoreCourseCertificate::query()
                ->where('enrollment_id', $lockedEnrollment->id)->first();
            if ($existing) {
                $this->recordCertificateRequestAudit($existing, (int) $lockedEnrollment->user_id, true);

                return $existing;
            }

            $publishedLessonIds = StoreCourseLesson::query()
                ->where('is_published', true)
                ->whereHas('section', fn ($query) => $query->where('course_id', $course->id))
                ->pluck('id');
            $totalPublishedLessons = $publishedLessonIds->count();
            $completedPublishedLessons = $totalPublishedLessons > 0
                ? $lockedEnrollment->progress()
                    ->whereIn('lesson_id', $publishedLessonIds)
                    ->whereNotNull('completed_at')
                    ->count()
                : 0;
            $completionPercent = $totalPublishedLessons > 0
                ? (int) floor($completedPublishedLessons * 100 / $totalPublishedLessons)
                : 0;
            $minimumCompletion = (int) $course->certificate_min_completion_percent;
            if ($completionPercent < $minimumCompletion) {
                throw ValidationException::withMessages(['certificate' => 'درصد تکمیل همه جلسات منتشرشده هنوز به حدنصاب صدور گواهی نرسیده است.']);
            }

            $assessmentSnapshot = [];
            $requiredAssessments = StoreCourseAssessment::query()
                ->where('course_id', $course->id)
                ->where('is_published', true)
                ->where('is_required_for_certificate', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            foreach ($requiredAssessments as $assessment) {
                $attempt = $assessment->attempts()
                    ->where('enrollment_id', $lockedEnrollment->id)
                    ->where('user_id', $lockedEnrollment->user_id)
                    ->whereNotNull('submitted_at')
                    ->orderByDesc('attempt_number')
                    ->first();

                if (! $attempt || $attempt->passed !== true
                    || ! in_array($attempt->review_status, ['auto_graded', 'graded'], true)) {
                    throw ValidationException::withMessages([
                        'certificate' => 'برای صدور گواهی باید همه آزمون‌های الزامی دوره با موفقیت گذرانده شوند.',
                    ]);
                }

                $assessmentSnapshot[] = [
                    'assessment_id' => $assessment->id,
                    'title' => $assessment->title,
                    'score_percentage' => $attempt->score_percentage,
                    'passed' => true,
                    'attempt_number' => $attempt->attempt_number,
                ];
            }

            $attendancePercent = null;
            $minimumAttendance = (int) $course->certificate_min_attendance_percent;
            if ($minimumAttendance > 0) {
                $sessions = StoreCourseLiveSession::query()
                    ->where('course_id', $course->id)
                    ->where('status', StoreCourseLiveSession::STATUS_COMPLETED)
                    ->where('starts_at', '>=', $lockedEnrollment->starts_at)
                    ->when($lockedEnrollment->expires_at, fn ($query) => $query->where('starts_at', '<=', $lockedEnrollment->expires_at))
                    ->get();

                $totalSessions = $sessions->count();
                $attendedSessions = $totalSessions > 0
                    ? DB::table('store_course_live_attendance')
                        ->where('enrollment_id', $lockedEnrollment->id)
                        ->whereIn('live_session_id', $sessions->pluck('id'))
                        ->whereIn('status', ['present', 'late'])
                        ->count()
                    : 0;
                $attendancePercent = $totalSessions > 0
                    ? (int) floor($attendedSessions * 100 / $totalSessions)
                    : 0;

                if ($attendancePercent < $minimumAttendance) {
                    throw ValidationException::withMessages([
                        'certificate' => 'درصد حضور در کلاس‌های زنده هنوز به حدنصاب گواهی نرسیده است.',
                    ]);
                }
            }

            $approvalRequired = (bool) $course->certificate_requires_instructor_approval;
            $status = $approvalRequired
                ? StoreCourseCertificate::STATUS_PENDING_APPROVAL
                : StoreCourseCertificate::STATUS_ISSUED;

            $certificate = StoreCourseCertificate::create([
                'course_id' => $course->id,
                'enrollment_id' => $lockedEnrollment->id,
                'user_id' => $lockedEnrollment->user_id,
                'certificate_number' => $approvalRequired ? null : 'FARAST-'.Str::upper((string) Str::ulid()),
                'verification_code' => $approvalRequired ? null : Str::random(64),
                'status' => $status,
                'issued_to_name' => $lockedEnrollment->user?->name ?: 'فراگیر',
                'course_title' => $course->product?->title ?: 'دوره آموزشی',
                'issuer_name' => 'FARAST',
                'completion_percent' => $completionPercent,
                'attendance_percent' => $attendancePercent,
                'assessment_snapshot' => $assessmentSnapshot,
                'approval_required' => $approvalRequired,
                'issued_at' => $approvalRequired ? null : now(),
            ]);

            $this->recordCertificateRequestAudit($certificate, (int) $lockedEnrollment->user_id, false);

            return $certificate;
        }, 3);
    }

    private function recordCertificateRequestAudit(StoreCourseCertificate $certificate, int $actorId, bool $isRepeat): void
    {
        $event = $isRepeat && $certificate->status !== StoreCourseCertificate::STATUS_REVOKED
            ? 'store.course.certificate_request_repeated'
            : match ($certificate->status) {
            StoreCourseCertificate::STATUS_ISSUED => 'store.course.certificate_issued',
            StoreCourseCertificate::STATUS_PENDING_APPROVAL => 'store.course.certificate_requested',
            default => 'store.course.certificate_request_blocked_by_revocation',
        };

        app(AuditEventService::class)->record(
            $event,
            $actorId,
            null,
            'store_course_certificate',
            $certificate->id,
            ['course_id' => $certificate->course_id, 'status' => $certificate->status],
            'learner_portal'
        );
    }

    public function revoke(StoreCourseCertificate $certificate, int $actorId, string $reason): StoreCourseCertificate
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'دلیل ابطال گواهی باید بین ۱ تا ۵۰۰ نویسه باشد.']);
        }

        return DB::transaction(function () use ($certificate, $actorId, $reason): StoreCourseCertificate {
            $locked = StoreCourseCertificate::query()->whereKey($certificate->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== StoreCourseCertificate::STATUS_ISSUED) {
                throw ValidationException::withMessages(['certificate' => 'فقط گواهی صادرشده و معتبر قابل ابطال است.']);
            }

            $locked->forceFill([
                'status' => StoreCourseCertificate::STATUS_REVOKED,
                'revoked_by' => $actorId,
                'revoked_at' => now(),
                'revocation_reason' => $reason,
            ])->save();

            $locked = $locked->fresh();
            app(AuditEventService::class)->record(
                'store.course.certificate_revoked',
                $actorId,
                null,
                'store_course_certificate',
                $locked->id,
                [
                    'course_id' => $locked->course_id,
                    'learner_id' => $locked->user_id,
                    'certificate_number' => $locked->certificate_number,
                    'reason' => $locked->revocation_reason,
                ],
                'admin_console'
            );

            return $locked;
        }, 3);
    }

    public function approveAfterInstructorReview(StoreCourseCertificate $certificate, int $instructorId): StoreCourseCertificate
    {
        return DB::transaction(function () use ($certificate, $instructorId): StoreCourseCertificate {
            $locked = StoreCourseCertificate::query()->whereKey($certificate->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== StoreCourseCertificate::STATUS_PENDING_APPROVAL || ! $locked->approval_required) {
                throw ValidationException::withMessages(['certificate' => 'این گواهی در انتظار تأیید مدرس نیست.']);
            }

            $locked->forceFill([
                'status' => StoreCourseCertificate::STATUS_ISSUED,
                'approved_by' => $instructorId,
                'approved_at' => now(),
                'certificate_number' => 'FARAST-'.Str::upper((string) Str::ulid()),
                'verification_code' => Str::random(64),
                'issued_at' => now(),
            ])->save();

            $locked = $locked->fresh();
            app(AuditEventService::class)->record(
                'store.course.certificate_approved_by_instructor',
                $instructorId,
                null,
                'store_course_certificate',
                $locked->id,
                ['course_id' => $locked->course_id, 'learner_id' => $locked->user_id],
                'instructor_workspace'
            );

            return $locked;
        }, 3);
    }
}
