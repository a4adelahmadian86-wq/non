<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCourseLabActivityVersion extends Model
{
    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('course_lab_activity_version_is_immutable');
        });
        static::deleting(function (): void {
            throw new \LogicException('course_lab_activity_version_history_cannot_be_deleted');
        });
    }

    protected $fillable = [
        'activity_id', 'version', 'title', 'device_requirement',
        'instructions', 'runtime', 'starter_html', 'starter_files', 'created_by',
    ];

    protected $casts = [
        'version' => 'integer',
        'starter_files' => 'array',
    ];

    public function activity(): BelongsTo { return $this->belongsTo(StoreCourseLabActivity::class, 'activity_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}
