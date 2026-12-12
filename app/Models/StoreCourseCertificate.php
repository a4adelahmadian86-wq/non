<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StoreCourseCertificate extends Model
{
    public const STATUS_PENDING_APPROVAL = 'pending_approval';
    public const STATUS_ISSUED = 'issued';
    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'course_id', 'enrollment_id', 'user_id', 'certificate_number', 'verification_code',
        'status', 'issued_to_name', 'course_title', 'issuer_name', 'completion_percent',
        'attendance_percent', 'assessment_snapshot', 'approval_required', 'approved_by',
        'approved_at', 'issued_at', 'revoked_by', 'revoked_at', 'revocation_reason',
    ];

    protected $casts = [
        'completion_percent' => 'integer',
        'attendance_percent' => 'integer',
        'assessment_snapshot' => 'array',
        'approval_required' => 'boolean',
        'approved_at' => 'datetime',
        'issued_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $certificate): void {
            $immutable = [
                'course_id', 'enrollment_id', 'user_id', 'issued_to_name', 'course_title',
                'issuer_name', 'completion_percent', 'attendance_percent', 'assessment_snapshot',
                'approval_required',
            ];
            if ($certificate->isDirty($immutable)) {
                throw new LogicException('course_certificate_snapshot_is_immutable');
            }

            $original = $certificate->getOriginal('status');
            if ($original === self::STATUS_REVOKED) {
                throw new LogicException('revoked_course_certificate_is_immutable');
            }
            if ($original === self::STATUS_ISSUED && $certificate->status !== self::STATUS_REVOKED) {
                throw new LogicException('issued_course_certificate_can_only_be_revoked');
            }
            if ($original === self::STATUS_PENDING_APPROVAL
                && ! in_array($certificate->status, [self::STATUS_PENDING_APPROVAL, self::STATUS_ISSUED, self::STATUS_REVOKED], true)) {
                throw new LogicException('course_certificate_transition_invalid');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('course_certificate_history_cannot_be_deleted');
        });
    }

    public function course(): BelongsTo { return $this->belongsTo(StoreCourse::class, 'course_id'); }
    public function enrollment(): BelongsTo { return $this->belongsTo(StoreCourseEnrollment::class, 'enrollment_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class, 'user_id'); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }
    public function revoker(): BelongsTo { return $this->belongsTo(User::class, 'revoked_by'); }
}
