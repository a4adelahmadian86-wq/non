<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCourseLabSubmission extends Model
{
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('course_lab_submission_is_immutable');
        });
        static::deleting(function (): void {
            throw new \LogicException('course_lab_submission_history_cannot_be_deleted');
        });
    }

    protected $fillable = [
        'activity_id', 'enrollment_id', 'user_id', 'activity_version',
        'revision', 'source_html', 'source_files', 'status', 'submitted_at',
    ];

    protected $casts = [
        'activity_version' => 'integer',
        'revision' => 'integer',
        'source_files' => 'array',
        'submitted_at' => 'datetime',
    ];

    public function activity(): BelongsTo { return $this->belongsTo(StoreCourseLabActivity::class, 'activity_id'); }
    public function enrollment(): BelongsTo { return $this->belongsTo(StoreCourseEnrollment::class, 'enrollment_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class, 'user_id'); }
    public function review(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(StoreCourseLabSubmissionReview::class, 'submission_id'); }
}
