<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class StoreCourseLesson extends Model
{
    protected $fillable = [
        'section_id', 'prerequisite_lesson_id', 'title', 'slug', 'lesson_type', 'summary', 'content', 'video_url',
        'duration_seconds', 'drip_after_days', 'is_preview', 'is_published', 'sort_order',
    ];

    protected $casts = [
        'prerequisite_lesson_id' => 'integer',
        'duration_seconds' => 'integer',
        'drip_after_days' => 'integer',
        'is_preview' => 'boolean',
        'is_published' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function section(): BelongsTo { return $this->belongsTo(StoreCourseSection::class, 'section_id'); }
    public function prerequisite(): BelongsTo { return $this->belongsTo(self::class, 'prerequisite_lesson_id'); }
    public function labActivity(): HasOne { return $this->hasOne(StoreCourseLabActivity::class, 'lesson_id'); }

    public function resources(): HasMany
    {
        return $this->hasMany(StoreProductFile::class, 'course_lesson_id')
            ->where('purpose', 'lesson_resource')->orderBy('id');
    }

    /**
     * Match the storefront's lesson visibility contract.
     * Drip scheduling controls when an enrolled learner can open a lesson,
     * not whether the lesson is part of the published course curriculum.
     */
    public function scopePublishable($query)
    {
        return $query->where('is_published', true);
    }
}
