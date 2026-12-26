<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StoreCourseAssessmentQuestion extends Model
{
    protected static function booted(): void
    {
        $assertAssessmentMutable = static function (StoreCourseAssessmentQuestion $question): void {
            $assessmentIds = array_values(array_unique(array_filter([
                $question->assessment_id,
                $question->getOriginal('assessment_id'),
            ], fn ($id): bool => $id !== null)));

            if ($assessmentIds !== [] && StoreCourseAssessmentAttempt::query()->whereIn('assessment_id', $assessmentIds)->exists()) {
                throw new LogicException('course_assessment_questions_locked_after_attempts');
            }
        };

        static::creating($assertAssessmentMutable);
        static::updating($assertAssessmentMutable);
        static::deleting($assertAssessmentMutable);
    }

    protected $fillable = [
        'assessment_id', 'lab_activity_id', 'prompt', 'question_type', 'options',
        'correct_answers', 'points', 'sort_order',
    ];

    protected $hidden = ['correct_answers'];

    protected $casts = [
        'options' => 'array',
        'correct_answers' => 'array',
        'points' => 'integer',
        'sort_order' => 'integer',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(StoreCourseAssessment::class, 'assessment_id');
    }

    public function labActivity(): BelongsTo
    {
        return $this->belongsTo(StoreCourseLabActivity::class, 'lab_activity_id');
    }
}
