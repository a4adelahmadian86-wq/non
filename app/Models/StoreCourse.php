<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreCourse extends Model
{
    protected $fillable = [
        'product_id', 'owner_user_id', 'subtitle', 'instructor_name', 'level', 'language',
        'duration_minutes', 'access_duration_days', 'certificate_min_completion_percent', 'certificate_min_attendance_percent',
        'certificate_enabled', 'certificate_requires_instructor_approval', 'drip_enabled', 'settings',
    ];

    protected $casts = [
        'duration_minutes' => 'integer',
        'access_duration_days' => 'integer',
        'certificate_min_completion_percent' => 'integer',
        'certificate_min_attendance_percent' => 'integer',
        'certificate_enabled' => 'boolean',
        'certificate_requires_instructor_approval' => 'boolean',
        'drip_enabled' => 'boolean',
        'settings' => 'array',
    ];

    public function product(): BelongsTo { return $this->belongsTo(StoreProduct::class, 'product_id'); }
    public function owner(): BelongsTo { return $this->belongsTo(User::class, 'owner_user_id'); }
    public function instructors(): BelongsToMany { return $this->belongsToMany(User::class, 'store_course_instructors', 'course_id', 'user_id')->withPivot(['assigned_by', 'revoked_by', 'revoked_at'])->withTimestamps()->wherePivotNull('revoked_at'); }
    public function instructorAssignments(): HasMany { return $this->hasMany(StoreCourseInstructor::class, 'course_id'); }
    public function sections(): HasMany { return $this->hasMany(StoreCourseSection::class, 'course_id')->orderBy('sort_order')->orderBy('id'); }
    public function assessments(): HasMany { return $this->hasMany(StoreCourseAssessment::class, 'course_id')->orderBy('sort_order')->orderBy('id'); }
    public function liveSessions(): HasMany { return $this->hasMany(StoreCourseLiveSession::class, 'course_id')->orderBy('starts_at')->orderBy('id'); }
    public function certificates(): HasMany { return $this->hasMany(StoreCourseCertificate::class, 'course_id'); }
}
