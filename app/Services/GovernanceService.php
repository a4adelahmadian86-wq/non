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

    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    public function isSenior(User $user): bool
    {
        if ($user->isAdmin()) {
            return false;
        }

        if (in_array((string) $user->role, (array) config('governance.senior_roles', []), true)) {
            return true;
        }

        // Once a primary responsibility exists, its senior-slot metadata becomes
        // authoritative. Before that migration point, legacy senior role names
        // continue to work; a secondary senior slot can also grant senior status.
        if (Schema::hasTable('user_responsibilities')) {
            $hasPrimary = DB::table('user_responsibilities')
                ->where('user_id', $user->id)
                ->where('kind', 'primary')
                ->exists();
            $hasSeniorSlot = DB::table('user_responsibilities')
                ->where('user_id', $user->id)
                ->where('senior_slot', 1)
                ->exists();

            if ($hasPrimary) {
                return $hasSeniorSlot;
            }
            if ($hasSeniorSlot) {
                return true;
            }
        }

        return in_array((string) $user->role, (array) config('governance.senior_roles', []), true);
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

        if ($parentId !== null) {
            $parent = DB::table('departments')->where('id', $parentId)->first();
            if (! $parent || $parent->status !== 'approved') {
                throw ValidationException::withMessages(['parent_id' => 'دپارتمان والد باید وجود داشته و تأیید شده باشد.']);
            }
            if ($this->depth($parentId) + 1 > (int) config('governance.max_department_depth', 8)) {
                throw ValidationException::withMessages(['parent_id' => 'عمق سلسله‌مراتب از حد مجاز بیشتر می‌شود.']);
            }
        }

        $duplicate = DB::table('departments')->where('name', $name)->where('status', '!=', 'rejected')
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => 'دپارتمانی با این نام در همین سطح وجود دارد.']);
        }

        $approved = $actor->isAdmin();
        $id = (int) DB::table('departments')->insertGetId([
            'parent_id' => $parentId, 'name' => $name,
            'status' => $approved ? 'approved' : 'pending',
            'proposed_by' => $actor->id,
            'approved_by' => $approved ? $actor->id : null,
            'approved_at' => $approved ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->auditGovernance($approved ? 'governance.department.created' : 'governance.department.proposed', $actor, 'department', $id, ['parent_id' => $parentId]);

        return $id;
    }

    public function decideDepartment(User $admin, int $id, bool $approve): void
    {
        abort_unless($admin->isAdmin(), 403);

        $updated = DB::table('departments')->where('id', $id)->where('status', 'pending')->update([
            'status' => $approve ? 'approved' : 'rejected',
            'approved_by' => $admin->id, 'approved_at' => now(), 'updated_at' => now(),
        ]);
        if ($updated === 0) {
            throw ValidationException::withMessages(['department' => 'دپارتمان در انتظار یافت نشد.']);
        }

        $this->auditGovernance($approve ? 'governance.department.approved' : 'governance.department.rejected', $admin, 'department', $id, []);
    }

    public function approvedDepartments(): \Illuminate\Support\Collection
    {
        return Schema::hasTable('departments') ? DB::table('departments')->where('status', 'approved')->orderBy('name')->get(['id', 'parent_id', 'name']) : collect();
    }

    public function pendingDepartments(): \Illuminate\Support\Collection
    {
        return Schema::hasTable('departments') ? DB::table('departments')->where('status', 'pending')->orderBy('id')->get(['id', 'parent_id', 'name']) : collect();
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

        return (int) DB::transaction(function () use ($admin, $subject, $title, $departmentId, $seniorPost): int {
            $existing = DB::table('user_responsibilities')->where('user_id', $subject->id)->where('kind', 'primary')->lockForUpdate()->first();
            $this->assertSeniorSlotFree($subject->id, $seniorPost, $existing->id ?? null);

            $values = [
                'department_id' => $departmentId, 'title' => trim($title),
                'senior_slot' => $seniorPost ? 1 : null, 'assigned_by' => $admin->id, 'updated_at' => now(),
            ];

            if ($existing) {
                DB::table('user_responsibilities')->where('id', $existing->id)->update($values);
                $id = (int) $existing->id;
            } else {
                $id = (int) DB::table('user_responsibilities')->insertGetId($values + [
                    'user_id' => $subject->id, 'kind' => 'primary', 'primary_slot' => 1, 'created_at' => now(),
                ]);
            }

            $this->auditGovernance('governance.responsibility.primary_set', $admin, 'user_responsibility', $id, ['user_id' => $subject->id, 'senior' => $seniorPost]);

            return $id;
        });
    }

    public function addSecondary(User $admin, User $subject, string $title, ?int $departmentId, bool $seniorPost): int
    {
        abort_unless($admin->isAdmin(), 403);
        $this->assertDepartment($departmentId);
        $title = trim($title);

        return (int) DB::transaction(function () use ($admin, $subject, $title, $departmentId, $seniorPost): int {
            $this->assertSeniorSlotFree($subject->id, $seniorPost, null);

            $dup = DB::table('user_responsibilities')->where('user_id', $subject->id)->where('title', $title)
                ->when($departmentId === null, fn ($q) => $q->whereNull('department_id'), fn ($q) => $q->where('department_id', $departmentId))->exists();
            if ($dup) {
                throw ValidationException::withMessages(['title' => 'این مسئولیت قبلاً برای این فرد ثبت شده است.']);
            }

            $id = (int) DB::table('user_responsibilities')->insertGetId([
                'user_id' => $subject->id, 'department_id' => $departmentId, 'title' => $title, 'kind' => 'secondary',
                'primary_slot' => null, 'senior_slot' => $seniorPost ? 1 : null, 'assigned_by' => $admin->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $this->auditGovernance('governance.responsibility.secondary_added', $admin, 'user_responsibility', $id, ['user_id' => $subject->id, 'senior' => $seniorPost]);

            return $id;
        });
    }

    public function removeSecondary(User $admin, int $id): void
    {
        abort_unless($admin->isAdmin(), 403);

        $row = DB::table('user_responsibilities')->where('id', $id)->first();
        if (! $row) {
            abort(404);
        }
        if ($row->kind === 'primary') {
            throw ValidationException::withMessages(['responsibility' => 'مسئولیت اصلی حذف نمی‌شود؛ فقط می‌توان آن را جایگزین کرد.']);
        }

        DB::table('user_responsibilities')->where('id', $id)->delete();
        $this->auditGovernance('governance.responsibility.secondary_removed', $admin, 'user_responsibility', $id, ['user_id' => $row->user_id]);
    }

    public function recentResponsibilities(): \Illuminate\Support\Collection
    {
        if (! Schema::hasTable('user_responsibilities')) {
            return collect();
        }

        return DB::table('user_responsibilities as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('departments as d', 'd.id', '=', 'r.department_id')
            ->orderByDesc('r.id')->limit(50)
            ->get(['r.id', 'r.kind', 'r.title', 'r.senior_slot', 'u.name as user_name', 'u.mobile', 'd.name as department']);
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
        if ($subject->isAdmin() && User::query()->where('role', User::ROLE_ADMIN)->count() <= 1) {
            throw ValidationException::withMessages(['mobile' => 'آخرین مدیر اصلی را نمی‌توان برکنار کرد.']);
        }

        DB::transaction(function () use ($admin, $subject, $request): void {
            foreach (DB::table('role_assignments')->where('user_id', $subject->id)->pluck('id') as $assignmentId) {
                $this->authorization->revokeRoleAssignment($admin, (int) $assignmentId, $request);
            }
            foreach (DB::table('user_permission_grants')->where('user_id', $subject->id)->pluck('id') as $grantId) {
                $this->authorization->revokeDirectPermission($admin, (int) $grantId, $request);
            }

            DB::table('user_responsibilities')->where('user_id', $subject->id)->delete();
            DB::table('users')->where('id', $subject->id)->update(['role' => 'user', 'updated_at' => now()]);
        });

        $this->auditGovernance('governance.account.dismissed', $admin, 'user', $subject->id, ['reason' => $reason, 'previous_role' => $subject->role]);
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
        if ($departmentId !== null && ! DB::table('departments')->where('id', $departmentId)->where('status', 'approved')->exists()) {
            throw ValidationException::withMessages(['department_id' => 'دپارتمان انتخاب‌شده تأیید‌شده نیست.']);
        }
    }

    /** یک فرد نمی‌تواند هم‌زمان دو پست مدیر ارشد داشته باشد. */
    private function assertSeniorSlotFree(int $userId, bool $wantsSenior, ?int $ignoreId): void
    {
        if (! $wantsSenior) {
            return;
        }

        $taken = DB::table('user_responsibilities')->where('user_id', $userId)->where('senior_slot', 1)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['title' => 'یک فرد نمی‌تواند هم‌زمان دو پست مدیر ارشد داشته باشد.']);
        }
    }
}
