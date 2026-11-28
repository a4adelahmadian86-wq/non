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
            'role_key' => ['required', 'string', 'max:100'],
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
            'role_key' => ['required', 'string', 'max:100'],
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

    public function storeDepartment(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'key' => ['required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_-]{1,99}$/', 'unique:departments,key'],
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
        ]);
        $department = $this->staff->createDepartment($request->user(), $data['name'], $data['key'], isset($data['organization_id']) ? (int) $data['organization_id'] : null);

        return $request->expectsJson()
            ? response()->json(['department' => $department], 201)
            : back()->with('status', 'دپارتمان جدید ایجاد شد.');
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
