<?php

namespace App\Services;

use App\Models\User;
use App\Services\Concerns\RecordsGovernanceAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * حاکمیت: پیشنهاد/تأیید تغییر دسترسی (D-07)، دپارتمان سلسله‌مراتبی (D-08)،
 * مسئولیت اصلی یکتا + فرعی‌های متعدد (D-05)، و برکناری با حفظ داده‌ها (بخش ۷).
 */
class GovernanceService
{
    use RecordsGovernanceAudit;

    public const ACTIONS = ['assign_role', 'grant_permission', 'revoke_role', 'revoke_permission'];

    public function __construct(private readonly AuthorizationService $authorization, private readonly StaffLifecycleService $staffLifecycle)
    {
    }

    public function isSenior(User $user): bool
    {
        if ($user->isAdmin()) {
            return false;
        }

        $seniorRoles = (array) config('governance.senior_roles', []);
        if (in_array((string) $user->role, $seniorRoles, true)) {
            return true;
        }
        if (! Schema::hasTable('role_assignments') || ! Schema::hasTable('roles')) {
            return false;
        }

        $normalize = static fn (string $value): string => preg_replace('/[\\s\\x{200c}]+/u', '', trim($value)) ?? trim($value);
        $primaryResponsibilities = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('roles.is_active', true)
            ->where('role_assignments.user_id', $user->id)
            ->where('role_assignments.is_primary', true)
            ->whereNull('role_assignments.ended_at')
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.expires_at')->orWhere('role_assignments.expires_at', '>', now()))
            ->get(['roles.key as role_key', 'role_assignments.title']);

        return $primaryResponsibilities->contains(fn (object $assignment): bool =>
            in_array((string) $assignment->role_key, $seniorRoles, true)
            || str_starts_with($normalize((string) $assignment->title), $normalize('مدیر ارشد'))
        );
    }

    /** مدیر ارشد مستقیماً مجوز نهایی نمی‌دهد/نمی‌گیرد؛ فقط پیشنهاد ثبت می‌کند. */
    public function requiresApproval(User $actor): bool
    {
        // Fail closed: a missing proposal table must never turn a senior manager's
        // approval requirement into direct permission to change access.
        return $this->isSenior($actor);
    }

    public function canAccessPanel(User $user): bool
    {
        return $user->isAdmin() || $this->isSenior($user);
    }

    public function actionLabel(string $action): string
    {
        return [
            'assign_role' => 'اعطای نقش',
            'grant_permission' => 'اعطای مجوز مستقیم',
            'revoke_role' => 'لغو نقش',
            'revoke_permission' => 'لغو مجوز مستقیم',
        ][$action] ?? $action;
    }

    // ───────────── پیشنهاد و تأیید ─────────────

    public function propose(User $actor, string $action, ?int $subjectUserId, array $payload): int
    {
        abort_unless($this->isSenior($actor), 403);
        if (! Schema::hasTable('access_change_proposals')) {
            abort(503, 'جدول پیشنهادهای دسترسی ایجاد نشده است؛ migration را اجرا کنید.');
        }
        if (! in_array($action, self::ACTIONS, true)) {
            throw ValidationException::withMessages(['action' => 'نوع پیشنهاد نامعتبر است.']);
        }

        $id = (int) DB::table('access_change_proposals')->insertGetId([
            'proposed_by' => $actor->id,
            'action' => $action,
            'subject_user_id' => $subjectUserId,
            'payload' => json_encode($payload),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->auditGovernance('governance.proposal.created', $actor, 'access_change_proposal', $id, ['action' => $action, 'subject_user_id' => $subjectUserId]);

        return $id;
    }

    public function approveProposal(User $admin, int $id, ?string $note, ?Request $request = null): void
    {
        abort_unless($admin->isAdmin(), 403);

        DB::transaction(function () use ($admin, $id, $note, $request): void {
            $row = DB::table('access_change_proposals')->where('id', $id)->lockForUpdate()->first();
            if (! $row) {
                abort(404);
            }
            if ($row->status !== 'pending') {
                throw ValidationException::withMessages(['proposal' => 'این پیشنهاد قبلاً بررسی شده است.']);
            }

            $p = json_decode((string) $row->payload, true) ?: [];
            $date = fn ($v) => ! empty($v) ? Carbon::parse($v) : null;
            $orgId = isset($p['organization_id']) ? (int) $p['organization_id'] : null;
            $teamId = isset($p['team_id']) ? (int) $p['team_id'] : null;

            // اجرا با هویت مدیر اصلی تا همان قواعد و ممیزی موجود اعمال شود.
            switch ($row->action) {
                case 'assign_role':
                    $this->authorization->assignRole(
                        $admin, User::query()->findOrFail((int) $row->subject_user_id),
                        (string) $p['role_key'], (string) $p['scope'], $orgId, $teamId,
                        $date($p['starts_at'] ?? null), $date($p['expires_at'] ?? null), $request,
                    );
                    break;
                case 'grant_permission':
                    $this->authorization->grantDirectPermission(
                        $admin, User::query()->findOrFail((int) $row->subject_user_id),
                        (string) $p['permission'], (string) $p['effect'], (string) $p['scope'], $orgId, $teamId,
                        $date($p['starts_at'] ?? null), $date($p['expires_at'] ?? null), $request,
                    );
                    break;
                case 'revoke_role':
                    $this->authorization->revokeRoleAssignment($admin, (int) $p['assignment_id'], $request);
                    break;
                case 'revoke_permission':
                    $this->authorization->revokeDirectPermission($admin, (int) $p['grant_id'], $request);
                    break;
                default:
                    throw ValidationException::withMessages(['proposal' => 'نوع پیشنهاد نامعتبر است.']);
            }

            DB::table('access_change_proposals')->where('id', $id)->update([
                'status' => 'approved', 'decided_by' => $admin->id, 'decided_at' => now(),
                'decision_note' => $note, 'updated_at' => now(),
            ]);
        });

        $this->auditGovernance('governance.proposal.approved', $admin, 'access_change_proposal', $id, []);
    }

    public function rejectProposal(User $admin, int $id, ?string $note): void
    {
        abort_unless($admin->isAdmin(), 403);

        $updated = DB::table('access_change_proposals')->where('id', $id)->where('status', 'pending')->update([
            'status' => 'rejected', 'decided_by' => $admin->id, 'decided_at' => now(),
            'decision_note' => $note, 'updated_at' => now(),
        ]);
        if ($updated === 0) {
            throw ValidationException::withMessages(['proposal' => 'پیشنهاد در انتظار یافت نشد.']);
        }

        $this->auditGovernance('governance.proposal.rejected', $admin, 'access_change_proposal', $id, []);
    }

    public function pendingProposals(?int $onlyProposedBy = null): \Illuminate\Support\Collection
    {
        if (! Schema::hasTable('access_change_proposals')) {
            return collect();
        }

        $q = DB::table('access_change_proposals as p')
            ->leftJoin('users as u', 'u.id', '=', 'p.proposed_by')
            ->leftJoin('users as s', 's.id', '=', 'p.subject_user_id')
            ->where('p.status', 'pending')
            ->orderBy('p.id')
            ->select('p.id', 'p.action', 'p.payload', 'p.created_at', 'u.name as proposer_name', 'u.mobile as proposer_mobile', 's.name as subject_name', 's.mobile as subject_mobile');
        if ($onlyProposedBy !== null) {
            $q->where('p.proposed_by', $onlyProposedBy);
        }

        return $q->limit(100)->get();
    }

    // ───────────── دپارتمان‌ها ─────────────

    /** مدیر اصلی: مستقیم تأیید‌شده؛ مدیر ارشد: در انتظار تأیید مدیر اصلی. */
    public function createDepartment(User $actor, string $name, ?int $parentId): int
    {
        abort_unless($this->canAccessPanel($actor), 403);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 160) {
            throw ValidationException::withMessages(['name' => 'نام دپارتمان معتبر نیست.']);
        }
        $organizationId = null;
        if ($parentId !== null) {
            $parent = DB::table('departments')->where('id', $parentId)->where('status', 'approved')->where('is_active', true)->first();
            if (! $parent) throw ValidationException::withMessages(['parent_id' => 'دپارتمان والد باید وجود داشته و تأیید شده باشد.']);
            if ($this->depth($parentId) + 1 > (int) config('governance.max_department_depth', 8)) {
                throw ValidationException::withMessages(['parent_id' => 'عمق سلسله‌مراتب از حد مجاز بیشتر می‌شود.']);
            }
            $organizationId = $parent->organization_id === null ? null : (int) $parent->organization_id;
        }
        $duplicate = DB::table('departments')->where('name', $name)->where('status', '!=', 'rejected')
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))->exists();
        if ($duplicate) throw ValidationException::withMessages(['name' => 'دپارتمانی با این نام در همین سطح وجود دارد.']);

        $approved = $actor->isAdmin();
        $key = 'department-'.bin2hex(random_bytes(6));
        $id = (int) DB::table('departments')->insertGetId([
            'parent_id' => $parentId, 'name' => $name, 'key' => $key, 'organization_id' => $organizationId,
            'status' => $approved ? 'approved' : 'pending', 'proposed_by' => $actor->id,
            'approved_by' => $approved ? $actor->id : null, 'approved_at' => $approved ? now() : null,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->auditGovernance($approved ? 'governance.department.created' : 'governance.department.proposed', $actor, 'department', $id, ['parent_id' => $parentId, 'key' => $key, 'organization_id' => $organizationId]);
        return $id;
    }

    public function decideDepartment(User $admin, int $id, bool $approve): void
    {
        abort_unless($admin->isAdmin(), 403);
        $updated = DB::table('departments')->where('id', $id)->where('status', 'pending')->update([
            'status' => $approve ? 'approved' : 'rejected',
            'is_active' => $approve,
            'approved_by' => $admin->id, 'approved_at' => now(), 'updated_at' => now(),
        ]);
        if ($updated === 0) throw ValidationException::withMessages(['department' => 'دپارتمان در انتظار یافت نشد.']);
        $this->auditGovernance($approve ? 'governance.department.approved' : 'governance.department.rejected', $admin, 'department', $id, []);
    }

    public function approvedDepartments(): \Illuminate\Support\Collection
    {
        return Schema::hasTable('departments') ? DB::table('departments')->where('status', 'approved')->where('is_active', true)->orderBy('name')->get(['id', 'parent_id', 'name']) : collect();
    }

    public function pendingDepartments(): \Illuminate\Support\Collection
    {
        return Schema::hasTable('departments') ? DB::table('departments')->where('status', 'pending')->where('is_active', true)->orderBy('id')->get(['id', 'parent_id', 'name']) : collect();
    }

    private function depth(int $departmentId): int
    {
        $depth = 0;
        $current = $departmentId;
        while ($current !== null && $depth < 50) {
            $parent = DB::table('departments')->where('id', $current)->value('parent_id');
            $depth++;
            $current = $parent === null ? null : (int) $parent;
        }

        return $depth;
    }

    // ───────────── مسئولیت‌ها ─────────────

    /** هر فرد دقیقاً یک مسئولیت اصلی دارد؛ ثبت دوباره، مسئولیت اصلی قبلی را جایگزین می‌کند. */
    public function setPrimary(User $admin, User $subject, string $title, ?int $departmentId, bool $seniorPost): int
    {
        abort_unless($admin->isAdmin(), 403);
        $this->assertDepartment($departmentId);
        $authorization = app(AuthorizationService::class);
        $roleKey = $authorization->primaryRoleKeyFor($subject) ?? (string) $subject->role;
        if ($subject->isAdmin() || $authorization->isOrdinaryCustomer($subject) || in_array($roleKey, [User::ROLE_USER, 'unassigned', 'responsibility'], true)) {
            throw ValidationException::withMessages(['responsibility' => 'برای تعیین مسئولیت اصلی، ابتدا حساب نیروی اجرایی و نقش پایه معتبر آن را مشخص کنید.']);
        }
        [$scope, $organizationId, $teamId] = $this->responsibilityScopeContext($subject);
        $assignment = $this->staffLifecycle->setPrimaryResponsibility(
            $admin, $subject, $roleKey, $this->seniorTitle($title, $seniorPost),
            $scope, $organizationId, $teamId, $departmentId,
        );
        $this->auditGovernance('governance.responsibility.primary_set', $admin, 'role_assignment', (int) $assignment->id, ['user_id' => $subject->id, 'senior' => $seniorPost]);
        return (int) $assignment->id;
    }

    public function addSecondary(User $admin, User $subject, string $title, ?int $departmentId, bool $seniorPost): int
    {
        abort_unless($admin->isAdmin(), 403);
        $this->assertDepartment($departmentId);
        abort_if(app(AuthorizationService::class)->isOrdinaryCustomer($subject), 422, 'مشتری عادی نمی‌تواند مسئولیت ثانویه دریافت کند.');
        [$scope, $organizationId, $teamId] = $this->responsibilityScopeContext($subject);
        $assignment = $this->staffLifecycle->addSecondaryResponsibility(
            $admin, $subject, 'responsibility', $this->seniorTitle($title, $seniorPost),
            $scope, $organizationId, $teamId, $departmentId,
        );
        $this->auditGovernance('governance.responsibility.secondary_added', $admin, 'role_assignment', (int) $assignment->id, ['user_id' => $subject->id, 'senior' => $seniorPost]);
        return (int) $assignment->id;
    }

    public function removeSecondary(User $admin, int $id): void
    {
        abort_unless($admin->isAdmin(), 403);
        $row = DB::table('role_assignments')->where('id', $id)->first();
        if (! $row) abort(404);
        if ((bool) $row->is_primary) {
            throw ValidationException::withMessages(['responsibility' => 'مسئولیت اصلی حذف نمی‌شود؛ فقط می‌توان آن را جایگزین کرد.']);
        }
        $this->staffLifecycle->endResponsibility($admin, $id);
        $this->auditGovernance('governance.responsibility.secondary_removed', $admin, 'role_assignment', $id, ['user_id' => $row->user_id]);
    }

    public function recentResponsibilities(): \Illuminate\Support\Collection
    {
        if (! Schema::hasTable('role_assignments')) return collect();
        return DB::table('role_assignments as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->join('roles as ro', 'ro.id', '=', 'r.role_id')
            ->leftJoin('departments as d', 'd.id', '=', 'r.department_id')
            ->whereNull('r.ended_at')->whereNotIn('ro.key', ['user', 'admin', 'unassigned'])
            ->orderByDesc('r.id')->limit(50)
            ->get(['r.id', 'r.is_primary', 'r.title', 'r.ended_at', 'r.created_at', 'u.name as user_name', 'u.mobile', 'd.name as department', 'ro.key as role_key'])
            ->map(function ($row) {
                $row->kind = $row->is_primary ? 'primary' : 'secondary';
                $row->senior_slot = str_starts_with(trim((string) $row->title), 'مدیر ارشد') ? 1 : null;
                return $row;
            });
    }

    // ───────────── برکناری ─────────────

    /**
     * برکناری: نقش به «مشتری عادی» برمی‌گردد، مسئولیت‌ها و نقش/مجوزهای مدیریتی لغو می‌شوند.
     * خریدها، کیف پول، اسناد و سایر داده‌های مالک دست‌نخورده می‌مانند.
     */
    public function dismiss(User $admin, User $subject, string $reason, ?Request $request = null): void
    {
        abort_unless($admin->isAdmin(), 403);
        if ($subject->id === $admin->id) {
            throw ValidationException::withMessages(['mobile' => 'برکناری خود امکان‌پذیر نیست.']);
        }
        $previousRole = $subject->role;
        $this->staffLifecycle->dismissToCustomer($admin, $subject);
        $this->auditGovernance('governance.account.dismissed', $admin, 'user', $subject->id, ['reason' => $reason, 'previous_role' => $previousRole]);
    }

    // ───────────── کمکی‌ها ─────────────

    public function findUserByMobile(string $mobile, string $field = 'mobile'): User
    {
        $user = User::query()->where('mobile', trim($mobile))->first();
        if (! $user) {
            throw ValidationException::withMessages([$field => 'کاربری با این شماره موبایل یافت نشد.']);
        }

        return $user;
    }

    private function assertDepartment(?int $departmentId): void
    {
        if ($departmentId !== null && ! DB::table('departments')->where('id', $departmentId)->where('status', 'approved')->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['department_id' => 'دپارتمان انتخاب‌شده فعال و تأیید‌شده نیست.']);
        }
    }

    private function responsibilityScopeContext(User $subject): array
    {
        $primary = DB::table('role_assignments')
            ->where('user_id', $subject->id)
            ->where('is_primary', true)
            ->whereNull('ended_at')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();
        if ($primary) {
            return [
                $primary->scope,
                $primary->organization_id === null ? null : (int) $primary->organization_id,
                $primary->team_id === null ? null : (int) $primary->team_id,
            ];
        }
        if ($subject->role === User::ROLE_ORGANIZATION_MANAGER) {
            if (! $subject->organization_id) throw ValidationException::withMessages(['organization_id' => 'برای مسئولیت مدیر سازمان، سازمان باید مشخص باشد.']);
            return ['organization', (int) $subject->organization_id, null];
        }
        if ($subject->role === User::ROLE_TEAM_SUPERVISOR) {
            $team = DB::table('teams')->where('supervisor_id', $subject->id)->orderBy('id')->first();
            if (! $team) throw ValidationException::withMessages(['team_id' => 'برای مسئولیت سرپرست، تیم فعال باید مشخص باشد.']);
            return ['team', (int) $team->organization_id, (int) $team->id];
        }
        return ['own', null, null];
    }

    private function seniorTitle(string $title, bool $seniorPost): string
    {
        $title = trim($title);
        if ($title === '') throw ValidationException::withMessages(['title' => 'عنوان مسئولیت الزامی است.']);
        if ($seniorPost && ! str_starts_with($title, 'مدیر ارشد')) $title = 'مدیر ارشد '.$title;
        return $title;
    }


}
