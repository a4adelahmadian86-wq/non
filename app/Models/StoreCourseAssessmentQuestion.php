<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCourseAssessmentQuestion extends Model
{
    protected $fillable = [
        'assessment_id', 'prompt', 'question_type', 'options',
        'correct_answers', 'points', 'sort_order',
    ];

    protected $hidden = ['correct_answers'];

    protected $casts = [
        'options' => 'array',
        'correct_answers' => 'array',
        'points' => 'integer',
        'sort_order' => 'integer',
    ];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(StoreCourseAssessment::class, 'assessment_id');
    }
}
