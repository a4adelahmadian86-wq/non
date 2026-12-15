<?php

namespace App\Services;

use App\Http\Middleware\ResolveAdminScope;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AdminConsoleService — لایهٔ مرکزی «کنسول واحد چنددامنه‌ای».
 *
 * به‌جای داشبوردهای جدا برای هر نقش، همه از همین کنسول استفاده می‌کنند و
 * این سرویس مشخص می‌کند که کاربر جاری:
 *   ۱) چه دامنهٔ داده‌ای دارد (global / organization / team / own)
 *   ۲) کدام بخش‌های کنسول برایش باز است (RBAC + جدول config('farast_admin.sections'))
 *   ۳) کوئری‌ها باید با چه فیلتر دامنه‌ای اجرا شوند.
 */
class AdminConsoleService
{
    /**
     * ثابت‌های دامنه — هم‌ارز با ResolveAdminScope (برای استفادهٔ راحت در کنترلرها/ویوها).
     */
    public const SCOPE_GLOBAL = ResolveAdminScope::SCOPE_GLOBAL;
    public const SCOPE_ORGANIZATION = ResolveAdminScope::SCOPE_ORGANIZATION;
    public const SCOPE_TEAM = ResolveAdminScope::SCOPE_TEAM;
    public const SCOPE_OWN = ResolveAdminScope::SCOPE_OWN;

    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    public static function scopeOf(?User $user): string
    {
        return ResolveAdminScope::scopeFor($user);
    }

    /**
     * آیا بخش X برای کاربر مجاز است؟ (مجوز RBAC + حداقل دامنه لازم)
     */
    public function sectionAllowed(?User $user, string $section): bool
    {
        if (! $user) {
            return false;
        }

        // Middleware scope belongs only to the authenticated request actor.
        // When this service inspects another user, never reuse stale request scope.
        $scopeUserId = request()->attributes->get('farast.scope_user_id');
        $scope = $scopeUserId !== null && (int) $scopeUserId === (int) $user->id
            ? (request()->attributes->get('farast.scope') ?? self::scopeOf($user))
            : ResolveAdminScope::scopeWithConfiguredOverride($user);
        $def = config("farast_admin.sections.$section");
        if (! is_array($def)) {
            return $user->isAdmin() && $scope === self::SCOPE_GLOBAL;
        }

        if (! $this->authorization->allowsWithinEffectiveScope($user, $def['permission'], $scope)) {
            return false;
        }

        $rank = config('farast_admin.scope_rank', ['global' => 0, 'organization' => 1, 'team' => 2, 'own' => 3]);
        $userRank = $rank[$scope] ?? 3;
        $requiredRank = $rank[$def['min_scope']] ?? 3;

        // نقش مدیر نیز از scope محدودترِ تنظیم‌شده در middleware تبعیت می‌کند.
        return $userRank <= $requiredRank;
    }

    /**
     * فهرست بخش‌های مجاز — برای رندر ناوبری و کنترل‌های رابط.
     *
     * @return array<string,string> section => permission
     */
    public function allowedSections(?User $user): array
    {
        $out = [];
        foreach ((array) config('farast_admin.sections', []) as $section => $def) {
            if ($this->sectionAllowed($user, (string) $section)) {
                $out[(string) $section] = $def['permission'] ?? '';
            }
        }

        return $out;
    }

    /**
     * شناسه کاربران قابل‌مشاهده در دامنهٔ کاربر جاری.
     * null یعنی بدون محدودیت.
     */
    public function visibleUserIds(?User $user): ?array
    {
        $scope = request()->attributes->get('farast.scope');

        return ResolveAdminScope::visibleUserIds($user, is_string($scope) ? $scope : null);
    }

    /**
     * شناسه تیم‌های قابل مشاهده در دامنه جاری؛ null فقط برای دامنه سراسری است.
     */
    public function visibleTeamIds(?User $user): ?array
    {
        if (! $user) {
            return [];
        }

        $scope = request()->attributes->get('farast.scope') ?? self::scopeOf($user);
        if ($scope === self::SCOPE_GLOBAL) {
            return null;
        }
        if ($scope === self::SCOPE_ORGANIZATION) {
            // Explicit organization assignments define the boundary for any
            // staff identity; legacy organization_id is only the fallback.
            $organizationIds = $this->authorization->effectiveOrganizationIds($user);
            if ($organizationIds === null) {
                $organizationIds = $user->organization_id ? [(int) $user->organization_id] : [];
            }

            return $organizationIds === []
                ? []
                : Team::query()->whereIn('organization_id', $organizationIds)->pluck('id')->all();
        }
        if ($scope !== self::SCOPE_TEAM) {
            return [];
        }

        $assignedTeamIds = $this->authorization->effectiveTeamIds($user);
        if ($assignedTeamIds !== null) {
            return $assignedTeamIds;
        }

        return Team::query()
            ->where('supervisor_id', $user->id)
            ->orWhereIn('id', function ($query) use ($user) {
                $query->select('team_id')
                    ->from('team_user')
                    ->where('user_id', $user->id)
                    ->where('team_role', 'manager');
            })
            ->pluck('id')
            ->all();
    }

    /**
     * شناسه سازمان‌های قابل مشاهده در دامنه جاری؛ null فقط برای دامنه سراسری است.
     */
    public function visibleOrganizationIds(?User $user): ?array
    {
        if (! $user) {
            return [];
        }

        $scope = request()->attributes->get('farast.scope') ?? self::scopeOf($user);
        if ($scope === self::SCOPE_GLOBAL) {
            return null;
        }
        if ($scope === self::SCOPE_ORGANIZATION) {
            // Explicit organization assignments define the boundary for any
            // staff identity; legacy organization_id is only the fallback.
            $organizationIds = $this->authorization->effectiveOrganizationIds($user);
            if ($organizationIds === null) {
                $organizationIds = $user->organization_id ? [(int) $user->organization_id] : [];
            }

            return array_values(array_unique(array_map('intval', $organizationIds)));
        }
        if ($scope === self::SCOPE_TEAM) {
            $teamIds = $this->visibleTeamIds($user) ?? [];

            return Team::query()->whereIn('id', $teamIds)->distinct()->pluck('organization_id')->all();
        }

        return [];
    }

    /**
     * اعمال خودکار دامنه روی هر کوئری دارای user_id.
     */
    public function scopedQuery($query, ?User $user, string $column = 'user_id')
    {
        $ids = $this->visibleUserIds($user);
        if ($ids !== null) {
            $query->whereIn($column, $ids);
        }

        return $query;
    }

    /**
     * گارد عملیاتی برای متدهای نوشتاری کنسول:
     * هم بخش و هم مالکیت رکورد هدف بررسی می‌شود.
     */
    public function authorizeAction(?User $user, string $section, ?int $targetUserId = null): void
    {
        abort_unless($this->sectionAllowed($user, $section), 403, 'اجرای این عملیات در کنسول برای حساب شما مجاز نیست.');

        if ($targetUserId !== null && $user) {
            $ids = $this->visibleUserIds($user);
            abort_if($ids !== null && ! in_array($targetUserId, $ids, true), 403, 'این کاربر خارج از دامنهٔ دسترسی شماست.');
        }
    }

    /**
     * خلاصهٔ دامنه برای نمایش/دیباگ (بدون نشت داده حساس).
     */
    public function scopeSummary(?User $user): array
    {
        $scope = request()->attributes->get('farast.scope') ?? self::scopeOf($user);

        return [
            'scope' => $scope,
            'label' => ResolveAdminScope::scopeLabel($scope),
            'role' => $user?->role,
            'visible_users' => $this->visibleUserIds($user) === null
                ? (Schema::hasTable('users') ? User::count() : null)
                : count($this->visibleUserIds($user) ?? []),
        ];
    }
}
