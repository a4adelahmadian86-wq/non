<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreCourseLabActivityVersion extends Model
{
    protected $fillable = ['activity_id', 'version', 'title', 'instructions', 'starter_html', 'created_by'];

    protected $casts = ['version' => 'integer'];

    public function activity(): BelongsTo { return $this->belongsTo(StoreCourseLabActivity::class, 'activity_id'); }
    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }
}
