<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCourseLabSubmissionReview extends Model
{
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('course_lab_submission_review_is_immutable');
        });
        static::deleting(function (): void {
            throw new \LogicException('course_lab_submission_review_history_cannot_be_deleted');
        });
    }

    protected $fillable = ['submission_id', 'reviewer_id', 'decision', 'feedback', 'reviewed_at'];

    protected $casts = ['reviewed_at' => 'datetime'];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(StoreCourseLabSubmission::class, 'submission_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
