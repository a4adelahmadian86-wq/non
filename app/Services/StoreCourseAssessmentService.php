<?php

namespace App\Services;

use App\Models\StoreCourseAssessment;
use App\Models\StoreCourseAssessmentAttempt;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLabSubmission;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class StoreCourseAssessmentService
{
    public function start(StoreCourseAssessment $assessment, StoreCourseEnrollment $enrollment): StoreCourseAssessmentAttempt
    {
        return DB::transaction(function () use ($assessment, $enrollment): StoreCourseAssessmentAttempt {
            $lockedEnrollment = app(StoreCourseEnrollmentService::class)->lockActiveEnrollment($enrollment);
            if (! $lockedEnrollment) {
                throw new RuntimeException('assessment_enrollment_not_active');
            }
            $lockedAssessment = StoreCourseAssessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($lockedAssessment, $lockedEnrollment);

            foreach ($lockedAssessment->questions->where('question_type', 'practical_submission') as $question) {
                $activity = $question->labActivity;
                $hasSubmission = $activity && StoreCourseLabSubmission::query()
                    ->where('activity_id', $activity->id)
                    ->where('enrollment_id', $lockedEnrollment->id)
                    ->where('user_id', $lockedEnrollment->user_id)
                    ->where('activity_version', $activity->current_version)
                    ->where('status', 'submitted')
                    ->whereNotNull('submitted_at')
                    ->exists();
                if (! $hasSubmission) {
                    throw new RuntimeException('assessment_practical_submission_required');
                }
            }

            $attempts = StoreCourseAssessmentAttempt::query()
                ->where('assessment_id', $lockedAssessment->id)
                ->where('enrollment_id', $lockedEnrollment->id)
                ->lockForUpdate()
                ->get();

            $active = $attempts->first(fn ($attempt) => $attempt->submitted_at === null);
            if ($active && $this->isExpired($lockedAssessment, $active)) {
                $this->expire($active, $lockedAssessment);
                $active = null;
            }
            if ($active) {
                return $active;
            }

            $attemptNumber = StoreCourseAssessmentAttempt::query()
                ->where('assessment_id', $lockedAssessment->id)
                ->where('enrollment_id', $lockedEnrollment->id)
                ->count() + 1;
            if ($lockedAssessment->max_attempts && $attemptNumber > $lockedAssessment->max_attempts) {
                throw new RuntimeException('assessment_attempt_limit_reached');
            }
            if ($lockedAssessment->questions()->count() < 1) {
                throw new RuntimeException('assessment_has_no_questions');
            }

            return StoreCourseAssessmentAttempt::create([
                'assessment_id' => $lockedAssessment->id,
                'enrollment_id' => $lockedEnrollment->id,
                'user_id' => $lockedEnrollment->user_id,
                'attempt_number' => $attemptNumber,
                'answers' => [],
                'started_at' => now(),
            ]);
        }, 3);
    }

    public function submit(StoreCourseAssessmentAttempt $attempt, StoreCourseEnrollment $enrollment, array $answers): StoreCourseAssessmentAttempt
    {
        return DB::transaction(function () use ($attempt, $enrollment, $answers): StoreCourseAssessmentAttempt {
            $lockedEnrollment = app(StoreCourseEnrollmentService::class)->lockActiveEnrollment($enrollment);
            if (! $lockedEnrollment) {
                throw new RuntimeException('assessment_enrollment_not_active');
            }

            $lockedAttempt = StoreCourseAssessmentAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $assessment = StoreCourseAssessment::query()->with('questions')->whereKey($lockedAttempt->assessment_id)->firstOrFail();

            if (
                (int) $lockedAttempt->enrollment_id !== (int) $lockedEnrollment->id
                || (int) $lockedAttempt->user_id !== (int) $lockedEnrollment->user_id
                || (int) $lockedAttempt->assessment_id !== (int) $assessment->id
            ) {
                throw new RuntimeException('assessment_attempt_owner_mismatch');
            }
            if ($lockedAttempt->submitted_at !== null) {
                throw new RuntimeException('assessment_attempt_already_submitted');
            }
            $this->assertEligible($assessment, $lockedEnrollment);
            if ($this->isExpired($assessment, $lockedAttempt)) {
                return $this->expire($lockedAttempt, $assessment);
            }

            $questionIds = $assessment->questions->pluck('id')->map(fn ($id) => (string) $id)->all();
            foreach (array_keys($answers) as $questionId) {
                if (! in_array((string) $questionId, $questionIds, true)) {
                    throw new RuntimeException('assessment_answer_contains_unknown_question');
                }
            }

            $earned = 0;
            $possible = 0;
            $requiresManualReview = false;
            $normalized = [];

            foreach ($assessment->questions as $question) {
                $possible += (int) $question->points;

                if ($question->question_type === 'short_answer') {
                    $response = $answers[$question->id] ?? '';
                    if (is_array($response)) {
                        throw new RuntimeException('assessment_short_answer_invalid');
                    }
                    $response = trim((string) $response);
                    if (mb_strlen($response) > 10000) {
                        throw new RuntimeException('assessment_short_answer_too_long');
                    }
                    $normalized[(string) $question->id] = [
                        'response' => $response,
                        'manual_review' => true,
                        'awarded_points' => null,
                    ];
                    $requiresManualReview = true;
                    continue;
                }

                if ($question->question_type === 'practical_submission') {
                    $submissionId = $answers[$question->id] ?? null;
                    if (! is_scalar($submissionId) || ! ctype_digit((string) $submissionId)) {
                        throw new RuntimeException('assessment_practical_submission_required');
                    }

                    $activity = $question->labActivity;
                    $submission = StoreCourseLabSubmission::query()
                        ->whereKey((int) $submissionId)
                        ->where('activity_id', $activity?->id)
                        ->where('enrollment_id', $lockedEnrollment->id)
                        ->where('user_id', $lockedEnrollment->user_id)
                        ->where('activity_version', $activity?->current_version)
                        ->where('status', 'submitted')
                        ->whereNotNull('submitted_at')
                        ->first();

                    if (! $activity || ! $submission) {
                        throw new RuntimeException('assessment_practical_submission_mismatch');
                    }

                    $normalized[(string) $question->id] = [
                        'submission_id' => (int) $submission->id,
                        'activity_id' => (int) $activity->id,
                        'activity_version' => (int) $submission->activity_version,
                        'manual_review' => true,
                        'awarded_points' => null,
                    ];
                    $requiresManualReview = true;
                    continue;
                }

                $provided = $answers[$question->id] ?? [];
                $provided = is_array($provided) ? array_map('strval', $provided) : [(string) $provided];
                $provided = array_values(array_unique(array_filter($provided, fn ($value) => $value !== '')));
                $validOptionIds = collect($question->options)->pluck('id')->map('strval')->all();
                if (array_diff($provided, $validOptionIds)) {
                    throw new RuntimeException('assessment_answer_contains_unknown_option');
                }

                $correct = array_values(array_unique(array_map('strval', $question->correct_answers ?? [])));
                sort($provided);
                sort($correct);
                $isCorrect = $provided === $correct;
                $awarded = $isCorrect ? (int) $question->points : 0;
                $earned += $awarded;
                $normalized[(string) $question->id] = [
                    'selected' => $provided,
                    'correct' => $isCorrect,
                    'awarded_points' => $awarded,
                ];
            }

            $percentage = ! $requiresManualReview && $possible > 0
                ? (int) floor(($earned * 100) / $possible)
                : null;

            $lockedAttempt->forceFill([
                'answers' => $normalized,
                'earned_points' => $earned,
                'total_points' => $possible,
                'score_percentage' => $percentage,
                'passed' => $percentage === null ? null : $percentage >= (int) $assessment->pass_percentage,
                'review_status' => $requiresManualReview ? 'pending_review' : 'auto_graded',
                'submitted_at' => now(),
            ])->save();

            return $lockedAttempt->fresh();
        }, 3);
    }

    public function grade(
        StoreCourseAssessmentAttempt $attempt,
        array $grades,
        int $reviewerId,
        ?string $feedback = null
    ): StoreCourseAssessmentAttempt {
        return DB::transaction(function () use ($attempt, $grades, $reviewerId, $feedback): StoreCourseAssessmentAttempt {
            $lockedAttempt = StoreCourseAssessmentAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($lockedAttempt->submitted_at === null || $lockedAttempt->review_status !== 'pending_review') {
                throw new RuntimeException('assessment_attempt_not_pending_review');
            }

            $assessment = StoreCourseAssessment::query()->with('questions')->whereKey($lockedAttempt->assessment_id)->firstOrFail();
            $answers = (array) $lockedAttempt->answers;
            $manualQuestions = $assessment->questions->whereIn('question_type', ['short_answer', 'practical_submission']);
            $manualIds = $manualQuestions->pluck('id')->map(fn ($id) => (string) $id)->all();

            if (array_diff(array_map('strval', array_keys($grades)), $manualIds)) {
                throw new RuntimeException('assessment_grade_contains_unknown_question');
            }

            $earned = 0;
            $possible = 0;
            foreach ($assessment->questions as $question) {
                $possible += (int) $question->points;
                $key = (string) $question->id;
                $answer = $answers[$key] ?? [];

                if (in_array($question->question_type, ['short_answer', 'practical_submission'], true)) {
                    if (! array_key_exists($question->id, $grades) && ! array_key_exists($key, $grades)) {
                        throw new RuntimeException('assessment_manual_grade_incomplete');
                    }

                    if ($question->question_type === 'practical_submission') {
                        $submission = StoreCourseLabSubmission::query()
                            ->whereKey((int) ($answer['submission_id'] ?? 0))
                            ->where('activity_id', $question->lab_activity_id)
                            ->where('enrollment_id', $lockedAttempt->enrollment_id)
                            ->where('user_id', $lockedAttempt->user_id)
                            ->where('activity_version', $answer['activity_version'] ?? null)
                            ->where('status', 'submitted')
                            ->whereNotNull('submitted_at')
                            ->first();
                        if (! $submission || (int) ($answer['activity_id'] ?? 0) !== (int) $question->lab_activity_id) {
                            throw new RuntimeException('assessment_practical_submission_mismatch');
                        }
                    }

                    $points = (int) ($grades[$question->id] ?? $grades[$key]);
                    if ($points < 0 || $points > (int) $question->points) {
                        throw new RuntimeException('assessment_manual_grade_out_of_range');
                    }
                    $answer['awarded_points'] = $points;
                    $answer['reviewed'] = true;
                    $earned += $points;
                } else {
                    $earned += (int) ($answer['awarded_points'] ?? 0);
                }

                $answers[$key] = $answer;
            }

            $percentage = $possible > 0 ? (int) floor(($earned * 100) / $possible) : 0;
            $lockedAttempt->forceFill([
                'answers' => $answers,
                'earned_points' => $earned,
                'total_points' => $possible,
                'score_percentage' => $percentage,
                'passed' => $percentage >= (int) $assessment->pass_percentage,
                'review_status' => 'graded',
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'review_feedback' => $feedback,
            ])->save();

            return $lockedAttempt->fresh();
        }, 3);
    }

    private function isExpired(StoreCourseAssessment $assessment, StoreCourseAssessmentAttempt $attempt): bool
    {
        return (bool) $assessment->time_limit_minutes
            && now()->greaterThan($attempt->started_at->copy()->addMinutes((int) $assessment->time_limit_minutes));
    }

    private function expire(StoreCourseAssessmentAttempt $attempt, StoreCourseAssessment $assessment): StoreCourseAssessmentAttempt
    {
        $attempt->forceFill([
            'answers' => [],
            'earned_points' => 0,
            'total_points' => (int) $assessment->questions()->sum('points'),
            'score_percentage' => 0,
            'passed' => false,
            'review_status' => 'auto_graded',
            'submitted_at' => now(),
        ])->save();

        return $attempt->fresh();
    }

    private function assertEligible(StoreCourseAssessment $assessment, StoreCourseEnrollment $enrollment): void
    {
        if (! $assessment->is_published) {
            throw new RuntimeException('assessment_not_published');
        }
        if (
            (int) $assessment->course_id !== (int) $enrollment->course_id
            || $enrollment->starts_at->isFuture()
            || ($enrollment->expires_at && $enrollment->expires_at->isPast())
        ) {
            throw new RuntimeException('assessment_enrollment_not_active');
        }

        if ($assessment->lesson_id) {
            $lesson = $assessment->lesson;
            if (! $lesson || ! $lesson->is_published || ! app(StoreCourseProgressService::class)->lessonAvailable($enrollment, $lesson)) {
                throw new RuntimeException('assessment_lesson_not_available');
            }
        }

        $assessment->loadMissing('questions.labActivity.lesson');
        foreach ($assessment->questions->where('question_type', 'practical_submission') as $question) {
            $activity = $question->labActivity;
            $lesson = $activity?->lesson;
            if (
                ! $activity || ! $activity->is_active
                || (int) $activity->course_id !== (int) $enrollment->course_id
                || ! $activity->currentVersionRecord()
                || ! $lesson || ! $lesson->is_published
                || ($assessment->lesson_id && (int) $assessment->lesson_id !== (int) $lesson->id)
                || ! app(StoreCourseProgressService::class)->lessonAvailable($enrollment, $lesson)
            ) {
                throw new RuntimeException('assessment_practical_activity_unavailable');
            }
        }
    }
}
