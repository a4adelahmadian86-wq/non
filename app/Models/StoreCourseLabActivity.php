<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StoreCourseLabActivity extends Model
{
    protected $fillable = ['course_id', 'lesson_id', 'current_version', 'is_active'];

    protected $casts = [
        'current_version' => 'integer',
        'is_active' => 'boolean',
    ];

    public function course(): BelongsTo { return $this->belongsTo(StoreCourse::class, 'course_id'); }
    public function lesson(): BelongsTo { return $this->belongsTo(StoreCourseLesson::class, 'lesson_id'); }
    public function versions(): HasMany { return $this->hasMany(StoreCourseLabActivityVersion::class, 'activity_id')->orderByDesc('version'); }
    public function submissions(): HasMany { return $this->hasMany(StoreCourseLabSubmission::class, 'activity_id'); }

    public function currentVersionRecord(): ?StoreCourseLabActivityVersion
    {
        return $this->versions()->where('version', $this->current_version)->first();
    }
}
