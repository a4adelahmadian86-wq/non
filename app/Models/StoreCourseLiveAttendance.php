<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCourseLiveAttendance extends Model
{
    protected $table = 'store_course_live_attendance';

    public const STATUS_PRESENT = 'present';
    public const STATUS_ABSENT = 'absent';
    public const STATUS_LATE = 'late';
    public const STATUS_EXCUSED = 'excused';

    protected $fillable = [
        'live_session_id', 'enrollment_id', 'user_id', 'marked_by',
        'status', 'source', 'joined_at', 'left_at', 'duration_seconds', 'note',
    ];

    protected $casts = [
        'joined_at' => 'datetime',
        'left_at' => 'datetime',
        'duration_seconds' => 'integer',
    ];

    public function session(): BelongsTo { return $this->belongsTo(StoreCourseLiveSession::class, 'live_session_id'); }
    public function enrollment(): BelongsTo { return $this->belongsTo(StoreCourseEnrollment::class, 'enrollment_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class, 'user_id'); }
    public function marker(): BelongsTo { return $this->belongsTo(User::class, 'marked_by'); }
}
