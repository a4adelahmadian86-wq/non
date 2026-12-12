<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountLifecycleService;
use App\Services\AuthorizationService;
use App\Services\GovernanceService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GovernanceController extends Controller
{
    public function __construct(
        private readonly GovernanceService $governance,
        private readonly AccountLifecycleService $lifecycle,
    ) {
    }

    public function show(Request $request): View
    {
        $user = $request->user();
        abort_unless($this->governance->canAccessPanel($user), 403);
        $isAdmin = $user->isAdmin();

        return view('dashboard.governance', [
            'isAdmin' => $isAdmin,
            'isSenior' => $this->governance->isSenior($user),
            'proposalRoles' => DB::table('roles')->where('is_active', true)->whereNotIn('key', ['admin', 'user', 'unassigned', 'responsibility'])->orderBy('name')->get(['key', 'name']),
            'proposalPermissions' => DB::table('permissions')->orderBy('group')->orderBy('key')->get(['key', 'label', 'group']),
            'proposals' => $this->governance->pendingProposals($isAdmin ? null : $user->id),
            'pendingDepartments' => $this->governance->pendingDepartments(),
            'departments' => $this->governance->approvedDepartments(),
            'responsibilities' => $isAdmin ? $this->governance->recentResponsibilities() : collect(),
            'deletionQueue' => $isAdmin ? $this->lifecycle->pendingDeletions() : collect(),
            'actionLabels' => collect(GovernanceService::ACTIONS)->mapWithKeys(fn ($a) => [$a => $this->governance->actionLabel($a)])->all(),
        ]);
    }


    public function proposeAccessChange(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->governance->canAccessPanel($actor) && $this->governance->isSenior($actor), 403);

        $action = (string) $request->input('action');
        if ($action === 'assign_role') {
            $data = $request->validate([
                'mobile' => ['required', 'string', 'max:32'],
                'role_key' => ['required', 'string', 'max:100', 'exists:roles,key', 'not_in:admin,user,unassigned,responsibility'],
                'scope' => ['required', 'in:global,organization,team,own'],
                'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
                'team_id' => ['nullable', 'integer', 'exists:teams,id'],
                'starts_at' => ['nullable', 'date'],
                'expires_at' => ['nullable', 'date', 'after:starts_at'],
                'note' => ['nullable', 'string', 'max:500'],
            ]);
            $mobile = $this->normalizeMobile($data['mobile']);
            if (! preg_match('/^09\d{9}$/', $mobile)) {
                throw ValidationException::withMessages(['mobile' => 'شماره موبایل معتبر نیست.']);
            }
            $subject = $this->governance->findUserByMobile($mobile);
            abort_if($subject->isAdmin(), 403, 'نقش مدیر اصلی قابل تغییر نیست.');
            abort_if(app(AuthorizationService::class)->isOrdinaryCustomer($subject), 422, 'مشتری عادی از مسیر پیشنهاد نقش فرعی ارتقا نمی‌یابد؛ ابتدا مسئولیت اصلی پرسنلی لازم است.');
            $payload = [
                'role_key' => $data['role_key'],
                'scope' => $data['scope'],
                'organization_id' => isset($data['organization_id']) ? (int) $data['organization_id'] : null,
                'team_id' => isset($data['team_id']) ? (int) $data['team_id'] : null,
                'starts_at' => $data['starts_at'] ?? null,
                'expires_at' => $data['expires_at'] ?? null,
                'note' => $data['note'] ?? null,
            ];
        } elseif ($action === 'grant_permission') {
            $data = $request->validate([
                'mobile' => ['required', 'string', 'max:32'],
                'permission' => ['required', 'string', 'exists:permissions,key'],
                'effect' => ['required', 'in:allow,deny'],
                'scope' => ['required', 'in:global,organization,team,own'],
                'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
                'team_id' => ['nullable', 'integer', 'exists:teams,id'],
                'starts_at' => ['nullable', 'date'],
                'expires_at' => ['nullable', 'date', 'after:starts_at'],
                'note' => ['nullable', 'string', 'max:500'],
            ]);
            $mobile = $this->normalizeMobile($data['mobile']);
            if (! preg_match('/^09\d{9}$/', $mobile)) {
                throw ValidationException::withMessages(['mobile' => 'شماره موبایل معتبر نیست.']);
            }
            $subject = $this->governance->findUserByMobile($mobile);
            abort_if($subject->isAdmin(), 403, 'مجوز مستقیم برای مدیر اصلی از این مسیر مجاز نیست.');
            if ($data['effect'] === 'allow' && $data['permission'] === 'access.manage'
                && app(AuthorizationService::class)->isOrdinaryCustomer($subject)) {
                throw ValidationException::withMessages([
                    'permission' => 'مشتری عادی پیش از دریافت مسئولیت اصلی پرسنلی نمی‌تواند مجوز مدیریت دسترسی بگیرد.',
                ]);
            }
            $payload = [
                'permission' => $data['permission'],
                'effect' => $data['effect'],
                'scope' => $data['scope'],
                'organization_id' => isset($data['organization_id']) ? (int) $data['organization_id'] : null,
                'team_id' => isset($data['team_id']) ? (int) $data['team_id'] : null,
                'starts_at' => $data['starts_at'] ?? null,
                'expires_at' => $data['expires_at'] ?? null,
                'note' => $data['note'] ?? null,
            ];
        } else {
            throw ValidationException::withMessages(['action' => 'نوع پیشنهاد معتبر نیست.']);
        }

        $proposalId = $this->governance->propose($actor, $action, $subject->id, $payload);

        return redirect()->route('governance.show')->with('status', 'پیشنهاد تغییر دسترسی برای بررسی مدیر اصلی ثبت شد. شماره پیشنهاد: '.$proposalId);
    }

    private function normalizeMobile(string $mobile): string
    {
        return strtr(trim($mobile), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٬' => '', ' ' => '', '-' => '', '‌' => '',
        ]);
    }

    public function decideProposal(Request $request, int $id): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin->isAdmin(), 403);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);

        $data['decision'] === 'approve'
            ? $this->governance->approveProposal($admin, $id, $data['note'] ?? null, $request)
            : $this->governance->rejectProposal($admin, $id, $data['note'] ?? null);

        return $this->back('تصمیم شما ثبت شد.');
    }

    public function storeDepartment(Request $request): RedirectResponse
    {
        abort_unless($this->governance->canAccessPanel($request->user()), 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'parent_id' => ['nullable', 'integer']]);
        $this->governance->createDepartment($request->user(), $data['name'], isset($data['parent_id']) ? (int) $data['parent_id'] : null);

        return $this->back($request->user()->isAdmin() ? 'دپارتمان ایجاد شد.' : 'پیشنهاد دپارتمان برای تأیید مدیر اصلی ثبت شد.');
    }

    public function decideDepartment(Request $request, int $id): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject']]);
        $this->governance->decideDepartment($request->user(), $id, $data['decision'] === 'approve');

        return $this->back('تصمیم شما ثبت شد.');
    }

    public function storeResponsibility(Request $request): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin->isAdmin(), 403);
        $data = $request->validate([
            'mobile' => ['required', 'string', 'max:20'], 'title' => ['required', 'string', 'max:160'],
            'department_id' => ['nullable', 'integer'], 'kind' => ['required', 'in:primary,secondary'], 'senior' => ['nullable', 'boolean'],
        ]);

        $subject = $this->governance->findUserByMobile($data['mobile']);
        $department = isset($data['department_id']) ? (int) $data['department_id'] : null;
        $senior = (bool) ($data['senior'] ?? false);

        $data['kind'] === 'primary'
            ? $this->governance->setPrimary($admin, $subject, $data['title'], $department, $senior)
            : $this->governance->addSecondary($admin, $subject, $data['title'], $department, $senior);

        return $this->back('مسئولیت ثبت شد.');
    }

    public function removeResponsibility(Request $request, int $id): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $this->governance->removeSecondary($request->user(), $id);

        return $this->back('مسئولیت فرعی حذف شد.');
    }

    /** عملیات چرخه حساب و برکناری؛ فقط مدیر اصلی. */
    public function accountAction(Request $request): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin->isAdmin(), 403);
        $data = $request->validate([
            'mobile' => ['required', 'string', 'max:20'],
            'action' => ['required', 'in:dismiss,suspend,reinstate,request_deletion,cancel_deletion,hold,release_hold'],
            'reason' => ['nullable', 'string', 'max:250'],
        ]);

        $subject = $this->governance->findUserByMobile($data['mobile']);
        $reason = (string) ($data['reason'] ?? '');
        if (in_array($data['action'], ['dismiss', 'suspend', 'request_deletion', 'hold'], true) && trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'برای این عملیات ثبت دلیل الزامی است.']);
        }

        match ($data['action']) {
            'dismiss' => $this->governance->dismiss($admin, $subject, $reason, $request),
            'suspend' => $this->lifecycle->suspend($admin, $subject, $reason),
            'reinstate' => $this->lifecycle->reinstate($admin, $subject),
            'request_deletion' => $this->lifecycle->requestDeletion($admin, $subject, $reason),
            'cancel_deletion' => $this->lifecycle->cancelDeletion($admin, $subject),
            'hold' => $this->lifecycle->placeDeletionHold($admin, $subject, $reason),
            'release_hold' => $this->lifecycle->releaseDeletionHold($admin, $subject),
        };

        return $this->back('عملیات انجام و ثبت شد.');
    }

    /** درخواست حذف حساب توسط خود کاربر؛ نیازمند تأیید رمز. */
    public function requestOwnDeletion(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (blank($user->password)) {
            throw ValidationException::withMessages(['password' => 'ابتدا برای حساب خود رمز عبور تعیین کنید.']);
        }
        $data = $request->validate(['password' => ['required', 'string'], 'reason' => ['nullable', 'string', 'max:250']]);
        if (! Hash::check($data['password'], (string) $user->password)) {
            throw ValidationException::withMessages(['password' => 'رمز عبور نادرست است.']);
        }

        $this->lifecycle->requestDeletion($user, $user, (string) ($data['reason'] ?? 'درخواست کاربر'));

        return redirect()->route('platform.security')->with('status', 'درخواست حذف ثبت شد. تا پایان مهلت می‌توانید آن را لغو کنید.');
    }

    public function cancelOwnDeletion(Request $request): RedirectResponse
    {
        $this->lifecycle->cancelDeletion($request->user(), $request->user());

        return redirect()->route('platform.security')->with('status', 'درخواست حذف لغو شد.');
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('governance.show')->with('status', $message);
    }
}
