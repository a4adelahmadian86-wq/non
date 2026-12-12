<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreCourseAssessment extends Model
{
    protected $fillable = [
        'course_id', 'lesson_id', 'title', 'description', 'pass_percentage',
        'max_attempts', 'time_limit_minutes', 'is_published', 'is_required_for_certificate', 'sort_order',
    ];

    protected $casts = [
        'pass_percentage' => 'integer',
        'max_attempts' => 'integer',
        'time_limit_minutes' => 'integer',
        'is_published' => 'boolean',
        'is_required_for_certificate' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function course(): BelongsTo
    {
        return $this->belongsTo(StoreCourse::class, 'course_id');
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(StoreCourseLesson::class, 'lesson_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(StoreCourseAssessmentQuestion::class, 'assessment_id')
            ->orderBy('sort_order')->orderBy('id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(StoreCourseAssessmentAttempt::class, 'assessment_id');
    }
}
