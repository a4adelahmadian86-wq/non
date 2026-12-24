<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class StoreCourseLiveSession extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $session): void {
            if (! $session->attendance()->exists()) {
                return;
            }

            $dirty = array_keys($session->getDirty());
            $allowed = ['recording_url', 'status', 'updated_at'];
            if (array_diff($dirty, $allowed)) {
                throw new LogicException('course_live_session_details_locked_after_attendance');
            }

            if ($session->isDirty('status')
                && ($session->getOriginal('status') !== self::STATUS_SCHEDULED
                    || $session->status !== self::STATUS_COMPLETED)) {
                throw new LogicException('course_live_session_status_transition_invalid_after_attendance');
            }
        });
    }

    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'course_id', 'lesson_id', 'created_by', 'title', 'description',
        'starts_at', 'ends_at', 'timezone', 'meeting_url', 'recording_url',
        'capacity', 'status',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'capacity' => 'integer',
    ];

    public function course(): BelongsTo { return $this->belongsTo(StoreCourse::class, 'course_id'); }
    public function lesson(): BelongsTo { return $this->belongsTo(StoreCourseLesson::class, 'lesson_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
    public function attendance(): HasMany { return $this->hasMany(StoreCourseLiveAttendance::class, 'live_session_id'); }
}
