<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StoreCourseAssessmentAttempt extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $attempt): void {
            if ($attempt->isDirty(['assessment_id', 'enrollment_id', 'user_id', 'attempt_number', 'started_at'])) {
                throw new LogicException('course_assessment_attempt_identity_is_immutable');
            }
            if ($attempt->getOriginal('submitted_at') !== null && $attempt->isDirty()) {
                throw new LogicException('submitted_course_assessment_attempt_is_immutable');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('course_assessment_attempt_history_cannot_be_deleted');
        });
    }

    protected $fillable = [
        'assessment_id', 'enrollment_id', 'user_id', 'attempt_number', 'answers',
        'earned_points', 'total_points', 'score_percentage', 'passed', 'started_at', 'submitted_at',
    ];

    protected $casts = [
        'answers' => 'array',
        'earned_points' => 'integer',
        'total_points' => 'integer',
        'score_percentage' => 'integer',
        'passed' => 'boolean',
        'started_at' => 'datetime',
        'submitted_at' => 'datetime',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(StoreCourseAssessment::class, 'assessment_id');
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StoreCourseEnrollment::class, 'enrollment_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
