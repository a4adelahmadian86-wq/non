<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use Notifiable, HasFactory;

    public const ROLE_ADMIN = 'admin';
    public const ROLE_USER = 'user';
    public const ROLE_ORGANIZATION_MANAGER = 'organization_manager';
    public const ROLE_TEAM_SUPERVISOR = 'team_supervisor';
    public const ROLE_EMPLOYEE = 'employee';
    public const ROLE_OBSERVER = 'observer';
    public const ROLE_GUEST = 'guest';

    protected static function booted(): void
    {
        static::creating(function (self $user): void {
            // Keep the database's legacy default explicit on the in-memory model too.
            if (blank($user->role)) {
                $user->role = 'user';
            }
        });
    }

    public const DASHBOARD_ROLES = [
        self::ROLE_ADMIN,
        self::ROLE_USER,
        self::ROLE_ORGANIZATION_MANAGER,
        self::ROLE_TEAM_SUPERVISOR,
        self::ROLE_EMPLOYEE,
        self::ROLE_OBSERVER,
        self::ROLE_GUEST,
    ];

    protected $fillable = ['name','mobile','email','password','role','is_verified','is_blocked','organization_id','marketing_consent'];
    protected $hidden = ['password','remember_token','two_factor_secret'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_verified' => 'boolean', 'is_blocked' => 'boolean', 'access_control_managed' => 'boolean', 'marketing_consent' => 'boolean', 'marketing_consent_updated_at' => 'datetime', 'two_factor_enabled_at' => 'datetime'];
    }

    public function documents(): HasMany { return $this->hasMany(TypingDocument::class); }
    public function projects(): HasMany { return $this->hasMany(FarastProject::class); }
    public function knowledge(): HasMany { return $this->hasMany(UserKnowledge::class); }
    public function tickets(): HasMany { return $this->hasMany(Ticket::class); }
    public function wallet(): HasOne { return $this->hasOne(Wallet::class); }
    public function orders(): HasMany { return $this->hasMany(Order::class); }
    public function freeCredits(): HasMany { return $this->hasMany(FreeCredit::class); }
    public function organization(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Organization::class); }
    public function teams(): \Illuminate\Database\Eloquent\Relations\BelongsToMany { return $this->belongsToMany(Team::class)->withPivot('team_role')->withTimestamps(); }
    public function canvaConnection(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(CanvaConnection::class); }

    public function roleAssignments(): HasMany { return $this->hasMany(RoleAssignment::class); }
    public function primaryResponsibility(): HasOne
    {
        return $this->hasOne(RoleAssignment::class)
            ->where('is_primary', true)
            ->whereNull('ended_at')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, 'department_user')
            ->withPivot(['added_by', 'joined_at', 'left_at'])
            ->withTimestamps()
            ->wherePivotNull('left_at');
    }

    public function isAdmin(): bool
    {
        $masterMobile = trim((string) config('farast_admin.master_admin_mobile', ''));
        $mobile = trim((string) $this->mobile);

        return $masterMobile !== ''
            && $mobile !== ''
            && $this->role === self::ROLE_ADMIN
            && hash_equals($masterMobile, $mobile);
    }

    public function hasDashboardRole(string $role): bool
    {
        return $role === self::ROLE_ADMIN ? $this->isAdmin() : $this->role === $role;
    }
}
