<?php

namespace App\Http\Middleware;

use App\Models\Team;
use App\Models\User;
use App\Services\AuthorizationService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

/**
 * ResolveAdminScope — قلب معماری «داشبورد اصلی واحد، نقش‌ها مشتق محدود».
 *
 * به‌جای ساخت داشبوردهای جدا برای هر نقش، همین کنسول مرکزی با یک لایهٔ
 * دامنه (Scope) اجرا می‌شود:
 *   - admin                  → global        (همه داده‌ها، همه ابزارها)
 *   - organization_manager   → organization  (فقط سازمان خودش)
 *   - team_supervisor        → team          (فقط تیم‌های خودش)
 *   - employee / observer    → own           (فقط داده‌های شخصی)
 *
 * علاوه بر دامنه، سطح دسترسی هم از RBAC واقعی (جدول permissions و
 * role_permissions) خوانده می‌شود؛ یعنی ادمین می‌تواند برای هر نقش مشخص کند
 * کدام بخش‌های همین داشبورد باز باشد.
 */
class ResolveAdminScope
{
    public const SCOPE_GLOBAL = 'global';
    public const SCOPE_ORGANIZATION = 'organization';
    public const SCOPE_TEAM = 'team';
    public const SCOPE_OWN = 'own';

    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user) {
            // Public pages and signed-token endpoints may legitimately be guests.
            // Protected routes enforce auth/admin middleware themselves.
            $request->attributes->set('farast.scope', self::SCOPE_OWN);
            view()->share('farastScope', self::SCOPE_OWN);
            view()->share('farastScopeUser', null);

            return $next($request);
        }
        abort_if($user->is_blocked, 403, 'حساب شما مسدود شده است.');

        $scope = self::scopeFor($user);

        // Without an effective organization boundary, an organization-scoped actor fails closed to own.
        if ($scope === self::SCOPE_ORGANIZATION) {
            // An explicit organization-scoped role assignment is a valid
            // boundary for any staff member, even when legacy organization_id
            // is intentionally empty. Fall back to the legacy field only when
            // no assignment defines an organization scope.
            $assignedOrganizationIds = $this->authorization->effectiveOrganizationIds($user);
            $hasOrganizationBoundary = $assignedOrganizationIds !== null
                ? $assignedOrganizationIds !== []
                : (bool) $user->organization_id;

            if (! $hasOrganizationBoundary) {
                $scope = self::SCOPE_OWN;
            }
        }
        if ($scope === self::SCOPE_TEAM) {
            $teamIds = $this->authorization->effectiveTeamIds($user);
            $organizationIds = $this->authorization->effectiveOrganizationIds($user);
            $hasManagedTeams = $this->hasManagedTeams($user);
            $teamAssignmentsStayInsideOrganization = true;

            if ($teamIds !== null && $organizationIds !== null) {
                $validAssignedTeamCount = $teamIds === []
                    ? 0
                    : Team::query()
                        ->whereIn('id', $teamIds)
                        ->whereIn('organization_id', $organizationIds)
                        ->count();
                $teamAssignmentsStayInsideOrganization = $validAssignedTeamCount === count($teamIds);
            }

            if (! $hasManagedTeams || ! $teamAssignmentsStayInsideOrganization) {
                $scope = self::SCOPE_OWN;
            }
        }

        // دامنهٔ قابل‌ویرایش: ادمین می‌تواند دامنهٔ مؤثر را محدودتر کند.
        $scope = self::scopeWithConfiguredOverride($user, $scope);

        $request->attributes->set('farast.scope', $scope);
        $request->attributes->set('farast.scope_user_id', (int) $user->id);
        view()->share('farastScope', $scope);
        view()->share('farastScopeUser', $user);

        return $next($request);
    }

    /**
     * دامنهٔ کاربر جاری (از middleware یا به‌صورت مستقیم قابل محاسبه).
     */
    public static function scopeFor(?User $user): string
    {
        if (! $user) {
            return self::SCOPE_OWN;
        }

        return app(AuthorizationService::class)->effectiveScope($user);
    }
    /**
     * Resolve the configured scope override for a target user, including when
     * checking another agent from the current request (whose request scope belongs
     * to the acting user, not to that candidate).
     */
    public static function scopeWithConfiguredOverride(?User $user, ?string $scope = null): string
    {
        if (! $user) {
            return self::SCOPE_OWN;
        }

        $scope ??= self::scopeFor($user);
        $override = config('farast_admin.scope_override_key');
        if (! is_string($override) || $override === '') {
            return $scope;
        }

        try {
            $configured = trim((string) \App\Models\SiteSetting::read($override, ''));
        } catch (\Throwable) {
            $configured = '';
        }

        $rank = [self::SCOPE_GLOBAL => 0, self::SCOPE_ORGANIZATION => 1, self::SCOPE_TEAM => 2, self::SCOPE_OWN => 3];
        if (isset($rank[$configured]) && $rank[$configured] >= ($rank[$scope] ?? 3)) {
            return $configured;
        }

        return $scope;
    }

    /**
     * برچسب فارسی دامنه برای نمایش در رابط.
     */
    public static function scopeLabel(string $scope): string
    {
        return match ($scope) {
            self::SCOPE_GLOBAL => 'سراسری — همه داده‌ها',
            self::SCOPE_ORGANIZATION => 'سازمانی — فقط سازمان خود',
            self::SCOPE_TEAM => 'تیمی — فقط تیم‌های تحت سرپرستی',
            default => 'شخصی — فقط داده‌های خود',
        };
    }

    /**
     * آیا کاربر حداقل یک تیم را سرپرستی می‌کند یا در آن manager است؟
     */
    private function hasManagedTeams(User $user): bool
    {
        $assignedTeamIds = app(AuthorizationService::class)->effectiveTeamIds($user);
        if ($assignedTeamIds !== null) {
            return $assignedTeamIds !== [];
        }

        $supervised = Team::where('supervisor_id', $user->id)->exists();
        $managerial = $user->teams()
            ->wherePivot('team_role', 'manager')
            ->exists();

        return $supervised || $managerial;
    }

    /**
     * شناسه‌های کاربرانی که کاربر فعلی مجاز به دیدن آن‌هاست.
     * null یعنی «بدون محدودیت» (دامنه سراسری).
     */
    public static function visibleUserIds(?User $user, ?string $scope = null): ?array
    {
        if (! $user) {
            return [];
        }

        $scope ??= self::scopeFor($user);

        return match ($scope) {
            self::SCOPE_GLOBAL => null,
            self::SCOPE_ORGANIZATION => self::organizationUserIds($user),
            self::SCOPE_TEAM => self::teamUserIds($user),
            self::SCOPE_OWN => [$user->id],
            default => [$user->id],
        };
    }

    private static function organizationUserIds(User $user): array
    {
        // Explicit organization assignments define the boundary for all
        // staff identities, not only the canonical root administrator.
        $organizationIds = app(AuthorizationService::class)->effectiveOrganizationIds($user);

        if ($organizationIds === null) {
            $organizationIds = $user->organization_id ? [(int) $user->organization_id] : [];
        }

        if ($organizationIds === []) {
            return [$user->id];
        }

        $query = User::query()->whereIn('organization_id', $organizationIds);
        $masterMobile = trim((string) config('farast_admin.master_admin_mobile', ''));
        if ($masterMobile !== '') {
            $query->where('mobile', '!=', $masterMobile);
        }

        return $query->pluck('id')->all();
    }

    private static function teamUserIds(User $user): array
    {
        $assignedTeamIds = app(AuthorizationService::class)->effectiveTeamIds($user);
        if ($assignedTeamIds !== null) {
            $teamIds = collect($assignedTeamIds);
        } else {
            $teamIds = Team::query()
            ->where('supervisor_id', $user->id)
            ->orWhereIn('id', function ($q) use ($user) {
                $q->select('team_id')->from('team_user')
                    ->where('user_id', $user->id)
                    ->where('team_role', 'manager');
            })
            ->pluck('id');
        }

        if ($teamIds->isEmpty()) {
            return [$user->id];
        }

        $memberQuery = DB::table('team_user')
            ->join('users', 'users.id', '=', 'team_user.user_id')
            ->whereIn('team_user.team_id', $teamIds);
        $masterMobile = trim((string) config('farast_admin.master_admin_mobile', ''));
        if ($masterMobile !== '') {
            $memberQuery->where('users.mobile', '!=', $masterMobile);
        }
        $memberIds = $memberQuery->pluck('team_user.user_id')->all();

        return collect([$user->id])->merge($memberIds)->unique()->values()->all();
    }

    /**
     * بررسی سریع اینکه کاربر جاری اجازهٔ دیدن بخش X از کنسول را دارد یا نه.
     */
    public static function sectionAllowed(?User $user, string $permission): bool
    {
        if (! $user) {
            return false;
        }

        return app(AuthorizationService::class)->allows($user, $permission);
    }
}
