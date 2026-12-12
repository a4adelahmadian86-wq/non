<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\StaffLifecycleService;
use Illuminate\Http\Request;

class StaffLifecycleController extends Controller
{
    public function __construct(private readonly StaffLifecycleService $staff) {}

    public function primary(Request $request, User $user)
    {
        $data = $request->validate([
            'role_key' => ['required', 'string', 'max:100', 'exists:roles,key', 'not_in:admin,user,unassigned,responsibility'],
            'title' => ['required', 'string', 'max:160'],
            'scope' => ['required', 'in:global,organization,team,own'],
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);
        $assignment = $this->staff->setPrimaryResponsibility($request->user(), $user, $data['role_key'], $data['title'], $data['scope'], $data['organization_id'] ?? null, $data['team_id'] ?? null, $data['department_id'] ?? null);
        return $request->expectsJson() ? response()->json(['assignment' => $assignment], 201) : back()->with('status', 'مسئولیت ثبت شد.');
    }

    public function secondary(Request $request, User $user)
    {
        $data = $request->validate([
            'role_key' => ['required', 'string', 'max:100', 'exists:roles,key', 'not_in:admin,user,unassigned'],
            'title' => ['required', 'string', 'max:160'],
            'scope' => ['required', 'in:global,organization,team,own'],
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);
        $assignment = $this->staff->addSecondaryResponsibility($request->user(), $user, $data['role_key'], $data['title'], $data['scope'], $data['organization_id'] ?? null, $data['team_id'] ?? null, $data['department_id'] ?? null);
        return $request->expectsJson() ? response()->json(['assignment' => $assignment], 201) : back()->with('status', 'مسئولیت ثبت شد.');
    }

    public function endResponsibility(Request $request, int $assignment)
    {
        $this->staff->endResponsibility($request->user(), $assignment);
        return $request->expectsJson() ? response()->json(['ended' => true]) : back()->with('status', 'مسئولیت فرعی پایان یافت.');
    }

    public function storeStaffAccount(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'mobile' => ['required', 'string', 'max:32'],
            'role_key' => ['required', 'string', 'max:100', 'exists:roles,key', 'not_in:admin,user,unassigned,responsibility'],
            'title' => ['required', 'string', 'max:160'],
            'scope' => ['required', 'in:own,organization,team,global'],
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);

        $data['mobile'] = $this->normalizeMobile($data['mobile']);
        \Illuminate\Support\Facades\Validator::make(
            ['mobile' => $data['mobile']],
            ['mobile' => ['required', 'regex:/^09\d{9}$/', 'unique:users,mobile']]
        )->validate();

        $user = $this->staff->createStaffAccount(
            $request->user(),
            $data['name'],
            $data['mobile'],
            $data['role_key'],
            $data['title'],
            $data['scope'],
            isset($data['organization_id']) ? (int) $data['organization_id'] : null,
            isset($data['team_id']) ? (int) $data['team_id'] : null,
            isset($data['department_id']) ? (int) $data['department_id'] : null,
        );

        return $request->expectsJson()
            ? response()->json(['user' => $user, 'activation_required' => true], 201)
            : back()->with('status', 'حساب نیروی جدید ساخته شد؛ فرد باید با شماره موبایل خود کد تأیید دریافت و سپس رمز عبور تعیین کند.');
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

    public function storeDepartment(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'key' => ['required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_-]{1,99}$/', 'unique:departments,key'],
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'parent_id' => ['nullable', 'integer', 'exists:departments,id'],
        ]);
        $department = $this->staff->createDepartment($request->user(), $data['name'], $data['key'], isset($data['organization_id']) ? (int) $data['organization_id'] : null, isset($data['parent_id']) ? (int) $data['parent_id'] : null);

        return $request->expectsJson()
            ? response()->json(['department' => $department], 201)
            : back()->with('status', $department->status === 'approved' ? 'دپارتمان جدید ایجاد شد.' : 'پیشنهاد دپارتمان ثبت شد و پس از تأیید مدیر اصلی فعال می‌شود.');
    }

    public function department(Request $request, User $user)
    {
        $data = $request->validate([
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'member' => ['required', 'boolean'],
        ]);
        $this->staff->setDepartmentMembership($request->user(), $user, (int) $data['department_id'], (bool) $data['member']);
        return $request->expectsJson() ? response()->json(['updated' => true]) : back()->with('status', $data['member'] ? 'عضویت دپارتمان ثبت شد.' : 'عضویت دپارتمان پایان یافت.');
    }

    public function dismiss(Request $request, User $user)
    {
        $this->staff->dismissToCustomer($request->user(), $user);
        return $request->expectsJson() ? response()->json(['dismissed' => true, 'customer_access' => true]) : back()->with('status', 'همکاری پایان یافت و دسترسی مشتری عادی حفظ شد.');
    }
}
