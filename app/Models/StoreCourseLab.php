<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreCourseLab extends Model
{
    protected $fillable = [
        'lesson_id', 'runtime', 'mode', 'instructions', 'starter_code', 'config',
        'time_limit_seconds', 'max_attempts', 'pass_percentage',
        'is_required_for_completion', 'is_enabled',
    ];

    protected $casts = [
        'config' => 'array',
        'time_limit_seconds' => 'integer',
        'max_attempts' => 'integer',
        'pass_percentage' => 'integer',
        'is_required_for_completion' => 'boolean',
        'is_enabled' => 'boolean',
    ];

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(StoreCourseLesson::class, 'lesson_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(StoreCourseLabAttempt::class, 'lab_id');
    }
}
