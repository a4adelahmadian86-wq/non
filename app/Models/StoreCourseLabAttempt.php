<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StoreCourseLabAttempt extends Model
{
    protected static function booted(): void
    {
        static::updating(function (StoreCourseLabAttempt $attempt): void {
            if ($attempt->isDirty(['lab_id', 'enrollment_id', 'user_id', 'attempt_number', 'started_at', 'expires_at'])) {
                throw new LogicException('course_lab_attempt_identity_is_immutable');
            }

            $originalStatus = (string) $attempt->getOriginal('status');
            $nextStatus = (string) $attempt->status;
            if ($attempt->isDirty('status')) {
                $allowed = match ($originalStatus) {
                    'in_progress' => ['submitted', 'pending_review', 'expired'],
                    'submitted', 'pending_review' => ['graded'],
                    default => [],
                };
                if (! in_array($nextStatus, $allowed, true)) {
                    throw new LogicException('course_lab_attempt_status_transition_is_invalid');
                }
            }

            if ($originalStatus !== 'in_progress' && $attempt->isDirty(['source_snapshot', 'output_snapshot', 'runtime_metadata', 'lab_config_snapshot'])) {
                throw new LogicException('course_lab_submitted_evidence_is_immutable');
            }
        });

        static::deleting(function (StoreCourseLabAttempt $attempt): void {
            throw new LogicException('course_lab_attempt_history_cannot_be_deleted');
        });
    }

    protected $fillable = [
        'lab_id', 'enrollment_id', 'user_id', 'attempt_number', 'status',
        'lab_config_snapshot', 'source_snapshot', 'output_snapshot', 'runtime_metadata',
        'score_percentage', 'passed', 'feedback', 'started_at', 'expires_at',
        'submitted_at', 'reviewed_at', 'reviewed_by',
    ];

    protected $casts = [
        'lab_config_snapshot' => 'array',
        'source_snapshot' => 'array',
        'runtime_metadata' => 'array',
        'attempt_number' => 'integer',
        'score_percentage' => 'integer',
        'passed' => 'boolean',
        'started_at' => 'datetime',
        'expires_at' => 'datetime',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    public function lab(): BelongsTo { return $this->belongsTo(StoreCourseLab::class, 'lab_id'); }
    public function enrollment(): BelongsTo { return $this->belongsTo(StoreCourseEnrollment::class, 'enrollment_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class, 'user_id'); }
    public function reviewer(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by'); }
}
