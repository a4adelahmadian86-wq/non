<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffLifecycleService
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    private function assertPersonnelManagementAccess(User $actor): void
    {
        abort_unless($actor->isAdmin() || ($this->authorization->effectiveScope($actor) === 'global' && $this->authorization->allows($actor, 'access.manage')), 403);
    }

    public function setPrimaryResponsibility(User $actor, User $subject, string $roleKey, string $title, string $scope = 'own', ?int $organizationId = null, ?int $teamId = null, ?int $departmentId = null): object
    {
        $this->assertPersonnelManagementAccess($actor);
        return DB::transaction(function () use ($actor, $subject, $roleKey, $title, $scope, $organizationId, $teamId, $departmentId): object {
            User::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            if ($subject->isAdmin()) {
                throw ValidationException::withMessages(['user' => 'تغییر مسئولیت مدیر اصلی از این مسیر مجاز نیست.']);
            }
            if ($roleKey === 'admin') {
                throw ValidationException::withMessages(['role_key' => 'انتساب مسئولیت مدیر اصلی از مسیر عادی مجاز نیست.']);
            }
            if ($roleKey === User::ROLE_USER) {
                throw ValidationException::withMessages(['role_key' => 'تبدیل به مشتری عادی باید از مسیر پایان همکاری انجام شود.']);
            }
            if ($roleKey === 'unassigned') {
                throw ValidationException::withMessages(['role_key' => 'مسئولیت بدون مجوز فقط برای تکمیل محافظه‌کارانه داده‌های قدیمی استفاده می‌شود.']);
            }
            $role = DB::table('roles')->where('key', $roleKey)->where('is_active', true)->first();
            if (! $role) {
                throw ValidationException::withMessages(['role_key' => 'عنوان مسئولیت معتبر و فعال نیست.']);
            }
            $this->validateScope($scope, $organizationId, $teamId);
            $this->validateDepartment($departmentId, $organizationId, $subject);
            $this->ensureTeamMembership($subject, $roleKey, $scope, $teamId);
            $this->assertNoDuplicateSeniorPost($subject, $roleKey, $title, true);

            DB::table('role_assignments')->where('user_id', $subject->id)
                ->where('is_primary', true)->whereNull('ended_at')
                ->update(['is_primary' => false, 'ended_at' => now(), 'active_primary_user_id' => null, 'updated_at' => now()]);

            $id = DB::table('role_assignments')->insertGetId([
                'user_id' => $subject->id, 'role_id' => $role->id, 'scope' => $scope,
                'organization_id' => $organizationId, 'team_id' => $teamId, 'department_id' => $departmentId,
                'assigned_by' => $actor->id, 'is_primary' => true, 'active_primary_user_id' => $subject->id, 'title' => $title,
                'starts_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Keep legacy dashboard routing aligned with the new primary responsibility.
            // The master-admin key is deliberately excluded from this promotion path.
            if (in_array($roleKey, ['user', 'employee', 'organization_manager', 'team_supervisor', 'observer', 'guest'], true)) {
                $subject->forceFill(['role' => $roleKey, 'access_control_managed' => true])->save();
            }
            $this->audit($actor, $subject, 'responsibility.primary.assigned', ['assignment_id' => $id, 'role_key' => $roleKey, 'title' => $title]);

            return DB::table('role_assignments')->where('id', $id)->first();
        }, 3);
    }

    public function addSecondaryResponsibility(User $actor, User $subject, string $roleKey, string $title, string $scope = 'own', ?int $organizationId = null, ?int $teamId = null, ?int $departmentId = null): object
    {
        $this->assertPersonnelManagementAccess($actor);
        return DB::transaction(function () use ($actor, $subject, $roleKey, $title, $scope, $organizationId, $teamId, $departmentId): object {
            $subject = User::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            if ($subject->isAdmin()) {
                throw ValidationException::withMessages(['user' => 'مدیر اصلی هویت سیستمی محافظت‌شده است و مسئولیت دیگری نمی‌پذیرد.']);
            }
            $this->ensurePrimaryBeforeSecondary($actor, $subject);
<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StaffLifecycleService
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    private function assertPersonnelManagementAccess(User $actor): void
    {
        abort_unless($actor->isAdmin() || ($this->authorization->effectiveScope($actor) === 'global' && $this->authorization->allows($actor, 'access.manage')), 403);
    }

    public function setPrimaryResponsibility(User $actor, User $subject, string $roleKey, string $title, string $scope = 'own', ?int $organizationId = null, ?int $teamId = null, ?int $departmentId = null): object
    {
        $this->assertPersonnelManagementAccess($actor);
        return DB::transaction(function () use ($actor, $subject, $roleKey, $title, $scope, $organizationId, $teamId, $departmentId): object {
            User::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            if ($subject->isAdmin()) {
                throw ValidationException::withMessages(['user' => 'تغییر مسئولیت مدیر اصلی از این مسیر مجاز نیست.']);
            }
            if ($roleKey === 'admin') {
                throw ValidationException::withMessages(['role_key' => 'انتساب مسئولیت مدیر اصلی از مسیر عادی مجاز نیست.']);
            }
            if ($roleKey === User::ROLE_USER) {
                throw ValidationException::withMessages(['role_key' => 'تبدیل به مشتری عادی باید از مسیر پایان همکاری انجام شود.']);
            }
            if ($roleKey === 'unassigned') {
                throw ValidationException::withMessages(['role_key' => 'مسئولیت بدون مجوز فقط برای تکمیل محافظه‌کارانه داده‌های قدیمی استفاده می‌شود.']);
            }
            $role = DB::table('roles')->where('key', $roleKey)->where('is_active', true)->first();
            if (! $role) {
                throw ValidationException::withMessages(['role_key' => 'عنوان مسئولیت معتبر و فعال نیست.']);
            }
            $this->validateScope($scope, $organizationId, $teamId);
            $this->validateDepartment($departmentId, $organizationId, $subject);
            $this->ensureTeamMembership($subject, $roleKey, $scope, $teamId);
            $this->assertNoDuplicateSeniorPost($subject, $roleKey, $title, true);

            DB::table('role_assignments')->where('user_id', $subject->id)
                ->where('is_primary', true)->whereNull('ended_at')
                ->update(['is_primary' => false, 'ended_at' => now(), 'active_primary_user_id' => null, 'updated_at' => now()]);

            $id = DB::table('role_assignments')->insertGetId([
                'user_id' => $subject->id, 'role_id' => $role->id, 'scope' => $scope,
                'organization_id' => $organizationId, 'team_id' => $teamId, 'department_id' => $departmentId,
                'assigned_by' => $actor->id, 'is_primary' => true, 'active_primary_user_id' => $subject->id, 'title' => $title,
                'starts_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Keep legacy dashboard routing aligned with the new primary responsibility.
            // The master-admin key is deliberately excluded from this promotion path.
            if (in_array($roleKey, ['user', 'employee', 'organization_manager', 'team_supervisor', 'observer', 'guest'], true)) {
                $subject->forceFill(['role' => $roleKey, 'access_control_managed' => true])->save();
            }
            $this->audit($actor, $subject, 'responsibility.primary.assigned', ['assignment_id' => $id, 'role_key' => $roleKey, 'title' => $title]);

            return DB::table('role_assignments')->where('id', $id)->first();
        }, 3);
    }

    public function addSecondaryResponsibility(User $actor, User $subject, string $roleKey, string $title, string $scope = 'own', ?int $organizationId = null, ?int $teamId = null, ?int $departmentId = null): object
    {
        $this->assertPersonnelManagementAccess($actor);
        return DB::transaction(function () use ($actor, $subject, $roleKey, $title, $scope, $organizationId, $teamId, $departmentId): object {
            $subject = User::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            if ($subject->isAdmin()) {
                throw ValidationException::withMessages(['user' => 'مدیر اصلی هویت سیستمی محافظت‌شده است و مسئولیت دیگری نمی‌پذیرد.']);
            }
            $this->ensurePrimaryBeforeSecondary($actor, $subject);
            if ($roleKey === 'admin') {
                throw ValidationException::withMessages(['role_key' => 'انتساب مسئولیت مدیر اصلی از مسیر عادی مجاز نیست.']);
            }
            if ($roleKey === User::ROLE_USER) {
                throw ValidationException::withMessages(['role_key' => 'مسئولیت مشتری عادی را نمی‌توان به‌عنوان مسئولیت فرعی ثبت کرد.']);
            }
            if ($roleKey === 'unassigned') {
                throw ValidationException::withMessages(['role_key' => 'مسئولیت بدون مجوز فقط برای تکمیل محافظه‌کارانه داده‌های قدیمی استفاده می‌شود.']);
            }
            $role = DB::table('roles')->where('key', $roleKey)->where('is_active', true)->first();
            if (! $role) {
                throw ValidationException::withMessages(['role_key' => 'عنوان مسئولیت معتبر و فعال نیست.']);
            }
            $this->validateScope($scope, $organizationId, $teamId);
            $this->validateDepartment($departmentId, $organizationId, $subject);
            $this->ensureTeamMembership($subject, $roleKey, $scope, $teamId);
            $this->assertNoDuplicateSeniorPost($subject, $roleKey, $title, false);
            $id = DB::table('role_assignments')->insertGetId([
                'user_id' => $subject->id, 'role_id' => $role->id, 'scope' => $scope,
                'organization_id' => $organizationId, 'team_id' => $teamId, 'department_id' => $departmentId,
                'assigned_by' => $actor->id, 'is_primary' => false, 'active_primary_user_id' => null, 'title' => $title,
                'starts_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit($actor, $subject, 'responsibility.secondary.assigned', ['assignment_id' => $id, 'role_key' => $roleKey, 'title' => $title]);

            return DB::table('role_assignments')->where('id', $id)->first();
        }, 3);
    }

    public function endResponsibility(User $actor, int $assignmentId): void
    {
        $this->assertPersonnelManagementAccess($actor);
        DB::transaction(function () use ($actor, $assignmentId): void {
            $preview = DB::table('role_assignments')->where('id', $assignmentId)->first();
            if (! $preview) {
                throw ValidationException::withMessages(['assignment' => 'مسئولیت فعال پیدا نشد.']);
            }
            $subject = User::query()->whereKey($preview->user_id)->lockForUpdate()->firstOrFail();
            $assignment = DB::table('role_assignments')->where('id', $assignmentId)->lockForUpdate()->first();
            if (! $assignment || $assignment->ended_at !== null) {
                throw ValidationException::withMessages(['assignment' => 'مسئولیت فعال پیدا نشد.']);
            }
            if ((bool) $assignment->is_primary) {
                throw ValidationException::withMessages(['assignment' => 'مسئولیت اصلی باید با مسئولیت اصلی دیگری جایگزین شود.']);
            }
            DB::table('role_assignments')->where('id', $assignmentId)->update([
                'ended_at' => now(), 'expires_at' => now(), 'updated_at' => now(), 'is_primary' => false, 'active_primary_user_id' => null,
            ]);
            $this->audit($actor, $subject, 'responsibility.ended', ['assignment_id' => $assignmentId]);
        }, 3);
    }

    public function createStaffAccount(
        User $actor,
        string $name,
        string $mobile,
        string $roleKey,
        string $title,
        string $scope = 'own',
        ?int $organizationId = null,
        ?int $teamId = null,
        ?int $departmentId = null
    ): User {
        $this->assertPersonnelManagementAccess($actor);
        $name = trim($name);
        $mobile = trim($mobile);

        if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'نام نیروی جدید معتبر نیست.']);
        }
        if (! preg_match('/^09\d{9}$/', $mobile)) {
            throw ValidationException::withMessages(['mobile' => 'شماره موبایل معتبر نیست.']);
        }
        if (DB::table('users')->where('mobile', $mobile)->exists()) {
            throw ValidationException::withMessages(['mobile' => 'این شماره قبلاً حساب دارد؛ همان حساب را بازیابی و فعال کنید.']);
        }
        if (in_array($roleKey, ['admin', 'user', 'unassigned'], true)) {
            throw ValidationException::withMessages(['role_key' => 'برای ساخت حساب نیروی جدید، یک مسئولیت پرسنلی معتبر انتخاب کنید.']);
        }
        $role = DB::table('roles')->where('key', $roleKey)->where('is_active', true)->first();
        if (! $role) {
            throw ValidationException::withMessages(['role_key' => 'مسئولیت انتخاب‌شده فعال نیست.']);
        }
        if ($roleKey === User::ROLE_ORGANIZATION_MANAGER && $scope !== 'organization') {
            throw ValidationException::withMessages(['scope' => 'مدیر سازمان باید با محدوده سازمانی ایجاد شود.']);
        }
        if ($roleKey === User::ROLE_TEAM_SUPERVISOR && $scope !== 'team') {
            throw ValidationException::withMessages(['scope' => 'سرپرست تیم باید با محدوده تیمی ایجاد شود.']);
        }

        return DB::transaction(function () use ($actor, $name, $mobile, $roleKey, $title, $scope, $organizationId, $teamId, $departmentId): User {
            if (DB::table('users')->where('mobile', $mobile)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['mobile' => 'این شماره هم‌زمان توسط حساب دیگری ثبت شده است.']);
            }

            $user = User::query()->create([
                'name' => $name,
                'mobile' => $mobile,
                'email' => null,
                'password' => null,
                'role' => 'user',
                'is_verified' => false,
                'is_blocked' => false,
                'organization_id' => $organizationId,
            ]);

            if ($scope === 'team' && $teamId !== null) {
                $teamRole = $roleKey === User::ROLE_TEAM_SUPERVISOR ? 'supervisor' : 'employee';
                DB::table('team_user')->insertOrIgnore([
                    'team_id' => $teamId,
                    'user_id' => $user->id,
                    'team_role' => $teamRole,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->setPrimaryResponsibility($actor, $user, $roleKey, $title, $scope, $organizationId, $teamId, $departmentId);

            if (DB::getSchemaBuilder()->hasTable('access_audit_logs')) {
                DB::table('access_audit_logs')->insert([
                    'actor_id' => $actor->id,
                    'subject_id' => $user->id,
                    'event' => 'staff.account.created',
                    'subject_type' => 'user',
                    'subject_record_id' => $user->id,
                    'context' => json_encode([
                        'role_key' => $roleKey,
                        'scope' => $scope,
                        'organization_id' => $organizationId,
                        'team_id' => $teamId,
                    ], JSON_UNESCAPED_UNICODE),
                    'ip_address' => request()->ip(),
                    'user_agent' => substr((string) request()->userAgent(), 0, 500),
                    'created_at' => now(),
                ]);
            }

            return $user->fresh();
        }, 3);
    }

    public function createDepartment(User $actor, string $name, string $key, ?int $organizationId = null): object
    {
        $this->assertPersonnelManagementAccess($actor);
        $name = trim($name);
        $key = trim($key);

        if ($name === '' || mb_strlen($name) > 160) {
            throw ValidationException::withMessages(['name' => 'نام دپارتمان معتبر نیست.']);
        }
        if (! preg_match('/^[a-z][a-z0-9_-]{1,99}$/', $key)) {
            throw ValidationException::withMessages(['key' => 'کلید دپارتمان باید با حرف لاتین شروع شود و فقط شامل حروف کوچک، عدد، خط تیره یا زیرخط باشد.']);
        }
        if (DB::table('departments')->where('key', $key)->exists()) {
            throw ValidationException::withMessages(['key' => 'این کلید دپارتمان قبلاً استفاده شده است.']);
        }
        if ($organizationId !== null && ! DB::table('organizations')->where('id', $organizationId)->exists()) {
            throw ValidationException::withMessages(['organization_id' => 'سازمان انتخاب‌شده پیدا نشد.']);
        }

        return DB::transaction(function () use ($actor, $name, $key, $organizationId): object {
            $id = DB::table('departments')->insertGetId([
                'name' => $name,
                'key' => $key,
                'organization_id' => $organizationId,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if (DB::getSchemaBuilder()->hasTable('access_audit_logs')) {
                DB::table('access_audit_logs')->insert([
                    'actor_id' => $actor->id,
                    'subject_id' => null,
                    'event' => 'department.created',
                    'subject_type' => 'department',
                    'subject_record_id' => $id,
                    'context' => json_encode(['name' => $name, 'key' => $key, 'organization_id' => $organizationId], JSON_UNESCAPED_UNICODE),
                    'ip_address' => request()->ip(),
                    'user_agent' => substr((string) request()->userAgent(), 0, 500),
                    'created_at' => now(),
                ]);
            }

            return DB::table('departments')->where('id', $id)->first();
        }, 3);
    }

    public function setDepartmentMembership(User $actor, User $subject, int $departmentId, bool $member): void
    {
        $this->assertPersonnelManagementAccess($actor);
        DB::transaction(function () use ($actor, $subject, $departmentId, $member): void {
            User::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            $department = DB::table('departments')->where('id', $departmentId)->first();
            if (! $department || ($member && ! $department->is_active)) {
                throw ValidationException::withMessages(['department_id' => 'برای افزودن عضو، دپارتمان باید موجود و فعال باشد.']);
            }
            if ($member && $department->organization_id !== null) {
                $organizationId = (int) $department->organization_id;
                $hasOrganizationMembership = (int) ($subject->organization_id ?? 0) === $organizationId
                    || DB::table('role_assignments')->where('user_id', $subject->id)->where('organization_id', $organizationId)->whereNull('ended_at')
                        ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                        ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                        ->exists()
                    || DB::table('teams')->where('organization_id', $organizationId)->where('supervisor_id', $subject->id)->exists();
                if (! $hasOrganizationMembership && DB::getSchemaBuilder()->hasTable('team_user')) {
                    $hasOrganizationMembership = DB::table('team_user')
                        ->join('teams', 'teams.id', '=', 'team_user.team_id')
                        ->where('team_user.user_id', $subject->id)
                        ->where('teams.organization_id', $organizationId)
                        ->exists();
                }
                if (! $hasOrganizationMembership) {
                    throw ValidationException::withMessages(['department_id' => 'ابتدا عضویت کاربر در سازمان مربوط به این دپارتمان را مشخص کنید.']);
                }
            }
            $activeMembership = DB::table('department_user')
                ->where('department_id', $departmentId)->where('user_id', $subject->id)
                ->whereNull('left_at')->latest('joined_at')->first();
            $changed = false;
            if ($member && ! $activeMembership) {
                // Rejoining creates a new historical membership row; prior periods remain immutable.
                DB::table('department_user')->insert([
                    'department_id' => $departmentId, 'user_id' => $subject->id,
                    'added_by' => $actor->id, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $changed = true;
            } elseif (! $member && $activeMembership) {
                DB::table('department_user')->where('id', $activeMembership->id)->update(['left_at' => now(), 'updated_at' => now()]);
                $changed = true;
            }

            if ($changed) {
                $this->audit($actor, $subject, $member ? 'department.joined' : 'department.left', ['department_id' => $departmentId]);
            }
        }, 3);
    }

    public function dismissToCustomer(User $actor, User $subject): void
    {
        $this->assertPersonnelManagementAccess($actor);
        DB::transaction(function () use ($actor, $subject): void {
            $subject = User::query()->whereKey($subject->id)->lockForUpdate()->firstOrFail();
            $holdsAdminResponsibility = DB::table('role_assignments')->join('roles', 'roles.id', '=', 'role_assignments.role_id')
                ->where('role_assignments.user_id', $subject->id)->where('roles.key', 'admin')->whereNull('role_assignments.ended_at')->exists();
            if ($subject->isAdmin() || $holdsAdminResponsibility) {
                throw ValidationException::withMessages(['user' => 'برکناری مدیر اصلی از این مسیر مجاز نیست.']);
            }
            $previousRole = $subject->role;
            DB::table('role_assignments')->where('user_id', $subject->id)->whereNull('ended_at')->update([
                'ended_at' => now(), 'is_primary' => false, 'active_primary_user_id' => null, 'updated_at' => now(),
            ]);
            if (DB::getSchemaBuilder()->hasTable('department_user')) {
                DB::table('department_user')->where('user_id', $subject->id)->whereNull('left_at')->update(['left_at' => now(), 'updated_at' => now()]);
            }
            if (DB::getSchemaBuilder()->hasTable('team_user')) {
                DB::table('team_user')->where('user_id', $subject->id)->delete();
            }
            if (DB::getSchemaBuilder()->hasTable('teams')) {
                DB::table('teams')->where('supervisor_id', $subject->id)->update(['supervisor_id' => null, 'updated_at' => now()]);
            }
            if (DB::getSchemaBuilder()->hasTable('user_permission_grants')) {
                DB::table('user_permission_grants')->where('user_id', $subject->id)->where(function ($query): void {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })->update(['expires_at' => now(), 'updated_at' => now()]);
            }
            $customerRole = DB::table('roles')->where('key', 'user')->where('is_active', true)->first();
            if (! $customerRole) {
                throw ValidationException::withMessages(['role' => 'نقش پایه مشتری در سامانه تعریف نشده است.']);
            }
            DB::table('role_assignments')->insert([
                'user_id' => $subject->id, 'role_id' => $customerRole->id, 'scope' => 'own',
                'assigned_by' => $actor->id, 'is_primary' => true, 'active_primary_user_id' => $subject->id,
                'title' => 'مشتری عادی', 'starts_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $subject->forceFill(['role' => 'user', 'access_control_managed' => false])->save();
            $this->audit($actor, $subject, 'staff.dismissed_to_customer', ['legacy_role_before' => $previousRole]);
        }, 3);
    }

    private function ensureTeamMembership(User $subject, string $roleKey, string $scope, ?int $teamId): void
    {
        if ($scope !== 'team' || $teamId === null || ! DB::getSchemaBuilder()->hasTable('team_user')) {
            return;
        }

        DB::table('team_user')->insertOrIgnore([
            'team_id' => $teamId,
            'user_id' => $subject->id,
            'team_role' => $roleKey === User::ROLE_TEAM_SUPERVISOR ? 'supervisor' : 'employee',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($roleKey === User::ROLE_TEAM_SUPERVISOR) {
            DB::table('teams')->where('id', $teamId)->whereNull('supervisor_id')->update([
                'supervisor_id' => $subject->id,
                'updated_at' => now(),
            ]);
        }
    }

    private function ensurePrimaryBeforeSecondary(User $actor, User $subject): void
    {
        $hasCurrentPrimary = DB::table('role_assignments')
            ->where('user_id', $subject->id)
            ->where('is_primary', true)
            ->whereNull('ended_at')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
        if ($subject->isAdmin() || $hasCurrentPrimary) {
            return;
        }

        if ($subject->role === User::ROLE_USER) {
            throw ValidationException::withMessages(['primary' => 'برای افزودن مسئولیت فرعی، ابتدا مسئولیت اصلی پرسنلی را تعیین کنید.']);
        }
        if ($subject->access_control_managed) {
            throw ValidationException::withMessages(['primary' => 'برای این حساب ابتدا مسئولیت اصلی را به‌صورت صریح تعیین کنید.']);
        }

        $role = DB::table('roles')->where('key', $subject->role)->where('is_active', true)->first();
        if (! $role) {
            throw ValidationException::withMessages(['primary' => 'نقش پایه فعال این حساب پیدا نشد؛ ابتدا مسئولیت اصلی را تعیین کنید.']);
        }

        $scope = 'own';
        $organizationId = null;
        $teamId = null;
        if ($subject->role === User::ROLE_ORGANIZATION_MANAGER && $subject->organization_id) {
            $scope = 'organization';
            $organizationId = (int) $subject->organization_id;
        } elseif ($subject->role === User::ROLE_TEAM_SUPERVISOR) {
            $team = DB::table('teams')->where('supervisor_id', $subject->id)->orderBy('id')->first();
            if (! $team && DB::getSchemaBuilder()->hasTable('team_user')) {
                $team = DB::table('team_user')->join('teams', 'teams.id', '=', 'team_user.team_id')
                    ->where('team_user.user_id', $subject->id)
                    ->whereIn('team_user.team_role', ['manager', 'owner', 'supervisor'])
                    ->orderBy('teams.id')->select('teams.*')->first();
            }
            if ($team && $team->organization_id) {
                $scope = 'team';
                $teamId = (int) $team->id;
                $organizationId = (int) $team->organization_id;
            }
        }

        $this->setPrimaryResponsibility($actor, $subject, (string) $subject->role, (string) $role->name, $scope, $organizationId, $teamId);
    }

    private function assertNoDuplicateSeniorPost(User $subject, string $roleKey, string $title, bool $ignoreCurrentPrimary): void
    {
        $normalize = static fn (string $value): string => preg_replace('/[\\s\\x{200c}]+/u', '', trim($value)) ?? trim($value);
        $isSeniorTitle = $roleKey === 'senior_manager' || str_starts_with($normalize($title), $normalize('مدیر ارشد'));
        if (! $isSeniorTitle) {
            return;
        }

        $existing = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $subject->id)
            ->whereNull('role_assignments.ended_at')
            ->get(['roles.key as role_key', 'role_assignments.title', 'role_assignments.is_primary']);

        $duplicate = $existing->contains(function (object $assignment) use ($normalize, $ignoreCurrentPrimary): bool {
            if ($ignoreCurrentPrimary && (bool) $assignment->is_primary) {
                return false;
            }

            return $assignment->role_key === 'senior_manager'
                || str_starts_with($normalize((string) $assignment->title), $normalize('مدیر ارشد'));
        });

        if ($duplicate) {
            throw ValidationException::withMessages(['title' => 'این فرد هم‌اکنون یک مسئولیت مدیر ارشد فعال دارد.']);
        }
    }

    private function validateDepartment(?int $departmentId, ?int $organizationId = null, ?User $subject = null): void
    {
        if ($departmentId === null) return;
        $department = DB::table('departments')->where('id', $departmentId)->where('is_active', true)->first();
        if (! $department) throw ValidationException::withMessages(['department_id' => 'دپارتمان فعال پیدا نشد.']);
        if ($department->organization_id === null) return;

        $departmentOrganizationId = (int) $department->organization_id;
        if ($organizationId !== null) {
            if ((int) $organizationId !== $departmentOrganizationId) {
                throw ValidationException::withMessages(['department_id' => 'دپارتمان انتخاب‌شده متعلق به سازمان این مسئولیت نیست.']);
            }
            return;
        }

        $belongsToOrganization = $subject !== null && (int) ($subject->organization_id ?? 0) === $departmentOrganizationId;
        if (! $belongsToOrganization && $subject !== null) {
            $belongsToOrganization = DB::table('role_assignments')
                ->where('user_id', $subject->id)->where('organization_id', $departmentOrganizationId)
                ->whereNull('ended_at')
                ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->exists()
                || DB::table('teams')->where('organization_id', $departmentOrganizationId)
                    ->where('supervisor_id', $subject->id)->exists();
        }
        if (! $belongsToOrganization && $subject !== null && DB::getSchemaBuilder()->hasTable('team_user')) {
            $belongsToOrganization = DB::table('team_user')
                ->join('teams', 'teams.id', '=', 'team_user.team_id')
                ->where('team_user.user_id', $subject->id)
                ->where('teams.organization_id', $departmentOrganizationId)->exists();
        }
        if (! $belongsToOrganization) {
            throw ValidationException::withMessages(['department_id' => 'ابتدا عضویت کاربر در سازمان مربوط به این دپارتمان را مشخص کنید.']);
        }
    }
    private function validateScope(string $scope, ?int $organizationId, ?int $teamId): void
    {
        if (! in_array($scope, AuthorizationService::SCOPES, true)) {
            throw ValidationException::withMessages(['scope' => 'دامنه دسترسی معتبر نیست.']);
        }

        if (in_array($scope, ['global', 'own'], true) && ($organizationId !== null || $teamId !== null)) {
            throw ValidationException::withMessages(['scope' => 'دامنه سراسری یا شخصی نباید سازمان یا تیم داشته باشد.']);
        }

        if ($scope === 'organization') {
            if ($organizationId === null || $teamId !== null) {
                throw ValidationException::withMessages(['organization_id' => 'برای دامنه سازمان فقط شناسه سازمان الزامی است.']);
            }
            if (! DB::table('organizations')->where('id', $organizationId)->exists()) {
                throw ValidationException::withMessages(['organization_id' => 'سازمان انتخاب‌شده پیدا نشد.']);
            }
        }

        if ($scope === 'team') {
            if ($teamId === null || $organizationId === null) {
                throw ValidationException::withMessages(['team_id' => 'برای دامنه تیم، سازمان و تیم الزامی است.']);
            }
            if (! DB::table('teams')->where('id', $teamId)->where('organization_id', $organizationId)->exists()) {
                throw ValidationException::withMessages(['team_id' => 'تیم با سازمان انتخاب‌شده تطبیق ندارد.']);
            }
        }
    }

    private function audit(User $actor, User $subject, string $event, array $context): void
    {
        if (! DB::getSchemaBuilder()->hasTable('access_audit_logs')) {
            return;
        }
        DB::table('access_audit_logs')->insert([
            'actor_id' => $actor->id, 'subject_id' => $subject->id, 'event' => $event,
            'subject_type' => 'user', 'subject_record_id' => $subject->id,
            'context' => json_encode($context, JSON_UNESCAPED_UNICODE),
            'ip_address' => request()->ip(), 'user_agent' => substr((string) request()->userAgent(), 0, 500),
            'created_at' => now(),
        ]);
    }
}
