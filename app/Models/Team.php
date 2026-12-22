<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
class Team extends Model {
    /** Pivot roles that manage the team (supervisor_id on the team also manages it). */
    public const MANAGERIAL_ROLES = ['manager', 'owner', 'supervisor'];
    public const ALL_ROLES = ['manager', 'owner', 'supervisor', 'employee'];protected $fillable=['organization_id','name','slug','supervisor_id','settings'];protected $casts=['settings'=>'array'];public function organization():BelongsTo{return $this->belongsTo(Organization::class);}public function supervisor():BelongsTo{return $this->belongsTo(User::class,'supervisor_id');}public function members():BelongsToMany{return $this->belongsToMany(User::class)->withPivot('team_role')->withTimestamps();}}
