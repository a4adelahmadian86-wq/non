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

            $dirty = array_keys($certificate->getDirty());
            if ($original === self::STATUS_ISSUED) {
                $allowed = ['status', 'revoked_by', 'revoked_at', 'revocation_reason', 'updated_at'];
                if (array_diff($dirty, $allowed) || $certificate->status !== self::STATUS_REVOKED
                    || ! $certificate->revoked_by || ! $certificate->revoked_at) {
                    throw new LogicException('issued_course_certificate_can_only_be_revoked');
                }
                return;
            }

            if ($original === self::STATUS_PENDING_APPROVAL) {
                if ($certificate->status === self::STATUS_PENDING_APPROVAL) {
                    if (array_diff($dirty, ['updated_at'])) {
                        throw new LogicException('pending_course_certificate_is_immutable_until_review');
                    }
                    return;
                }

                if ($certificate->status === self::STATUS_ISSUED) {
                    $allowed = ['status', 'approved_by', 'approved_at', 'certificate_number', 'verification_code', 'issued_at', 'updated_at'];
                    if (array_diff($dirty, $allowed)) {
                        throw new LogicException('course_certificate_issue_transition_invalid');
                    }
                    if (blank($certificate->certificate_number) || blank($certificate->verification_code) || ! $certificate->issued_at) {
                        throw new LogicException('issued_course_certificate_requires_public_identity');
                    }
                    if ($certificate->approval_required && (! $certificate->approved_by || ! $certificate->approved_at)) {
                        throw new LogicException('instructor_approval_required_before_certificate_issue');
                    }
                    return;
                }

                if ($certificate->status === self::STATUS_REVOKED) {
                    $allowed = ['status', 'revoked_by', 'revoked_at', 'revocation_reason', 'updated_at'];
                    if (array_diff($dirty, $allowed) || ! $certificate->revoked_by || ! $certificate->revoked_at) {
                        throw new LogicException('course_certificate_revocation_transition_invalid');
                    }
                    return;
                }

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
