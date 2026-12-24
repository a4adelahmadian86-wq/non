<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class StoreCourseContentAccessEvent extends Model
{
    protected static function booted(): void
    {
        static::updating(function (StoreCourseContentAccessEvent $event): void {
            throw new LogicException('course_content_access_events_are_immutable');
        });

        static::deleting(function (StoreCourseContentAccessEvent $event): void {
            throw new LogicException('course_content_access_events_are_immutable');
        });
    }

    protected $fillable = [
        'enrollment_id',
        'product_id',
        'lesson_id',
        'resource_id',
        'session_key',
        'device_key_hash',
        'device_label',
        'access_type',
        'delivery_policy',
        'content_bytes',
        'accessed_at',
    ];

    protected function casts(): array
    {
        return [
            'content_bytes' => 'integer',
            'accessed_at' => 'datetime',
        ];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StoreCourseEnrollment::class, 'enrollment_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(StoreProduct::class, 'product_id');
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(StoreCourseLesson::class, 'lesson_id');
    }

    public function resource(): BelongsTo
    {
        return $this->belongsTo(StoreProductFile::class, 'resource_id');
    }
}
