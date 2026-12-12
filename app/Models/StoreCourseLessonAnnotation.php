<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCourseLessonAnnotation extends Model
{
    protected $fillable = ['enrollment_id', 'lesson_id', 'note', 'is_bookmarked'];

    protected $casts = ['is_bookmarked' => 'boolean'];

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StoreCourseEnrollment::class, 'enrollment_id');
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(StoreCourseLesson::class, 'lesson_id');
    }
}
