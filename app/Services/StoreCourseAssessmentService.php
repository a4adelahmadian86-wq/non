<?php

namespace App\Services;

use App\Models\StoreCourseAssessment;
use App\Models\StoreCourseAssessmentAttempt;
use App\Models\StoreCourseEnrollment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class StoreCourseAssessmentService
{
    public function start(StoreCourseAssessment $assessment, StoreCourseEnrollment $enrollment): StoreCourseAssessmentAttempt
    {
        return DB::transaction(function () use ($assessment, $enrollment): StoreCourseAssessmentAttempt {
            $lockedEnrollment = StoreCourseEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            $lockedAssessment = StoreCourseAssessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($lockedAssessment, $lockedEnrollment);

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
            $lockedAttempt = StoreCourseAssessmentAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $assessment = StoreCourseAssessment::query()->with('questions')->whereKey($lockedAttempt->assessment_id)->firstOrFail();

            if (
                (int) $lockedAttempt->enrollment_id !== (int) $enrollment->id
                || (int) $lockedAttempt->user_id !== (int) $enrollment->user_id
                || (int) $lockedAttempt->assessment_id !== (int) $assessment->id
            ) {
                throw new RuntimeException('assessment_attempt_owner_mismatch');
            }
            if ($lockedAttempt->submitted_at !== null) {
                throw new RuntimeException('assessment_attempt_already_submitted');
            }
            $this->assertEligible($assessment, $enrollment);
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
            $normalized = [];
            foreach ($assessment->questions as $question) {
                $possible += (int) $question->points;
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

            $percentage = $possible > 0 ? (int) floor(($earned * 100) / $possible) : 0;
            $lockedAttempt->forceFill([
                'answers' => $normalized,
                'earned_points' => $earned,
                'total_points' => $possible,
                'score_percentage' => $percentage,
                'passed' => $percentage >= (int) $assessment->pass_percentage,
                'submitted_at' => now(),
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
    }
}
