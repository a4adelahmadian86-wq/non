<?php

namespace App\Http\Controllers;

use App\Models\Permission;
use App\Models\User;
use App\Services\AuthorizationService;
use App\Services\GovernanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdminAccessController extends Controller
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly GovernanceService $governance,
    ) {
    }

    /** مدیر ارشد مجوز نهایی نمی‌دهد/نمی‌گیرد؛ فقط پیشنهاد برای تأیید مدیر اصلی ثبت می‌شود. */
    private function proposalResponse(Request $request, string $action, ?int $subjectUserId, array $payload): JsonResponse
    {
        $id = $this->governance->propose($request->user(), $action, $subjectUserId, $payload);

        return response()->json(['status' => 'pending_approval', 'proposal_id' => $id], 202);
    }

    public function index(): JsonResponse
    {
        $permissionsByRole = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->select('role_permissions.role', 'permissions.key')
            ->get()
            ->groupBy('role')
            ->map(fn ($rows) => $rows->pluck('key')->values());

        $roles = DB::table('roles')->orderBy('key')->get()->map(function (object $role) use ($permissionsByRole): array {
            return [
                'id' => $role->id,
                'key' => $role->key,
                'name' => $role->name,
                'is_system' => (bool) $role->is_system,
                'is_active' => (bool) $role->is_active,
                'permissions' => $permissionsByRole->get($role->key, collect())->all(),
            ];
        });

        return response()->json([
            'roles' => $roles,
            'permissions' => Permission::query()->orderBy('group')->orderBy('key')->get(['key', 'label', 'group']),
            'scopes' => AuthorizationService::SCOPES,
        ]);
    }

    public function storeRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_.-]{2,99}$/', 'unique:roles,key', 'not_in:admin,user,employee,organization_manager,team_supervisor,observer,guest,responsibility,unassigned'],
            'name' => ['required', 'string', 'max:160'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'exists:permissions,key'],
        ]);

        if ($this->governance->requiresApproval($request->user())) {
            return $this->proposalResponse($request, 'create_role', null, $data);
        }

        $role = $this->authorization->createRole(
            $request->user(),
            $data['key'],
            $data['name'],
            $data['permissions'] ?? [],
            $request,
        );

        return response()->json(['role' => $role], 201);
    }

    public function updateRole(Request $request, string $roleKey): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'exists:permissions,key'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $permissions = array_key_exists('permissions', $data)
            ? $data['permissions']
            : DB::table('role_permissions')
                ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
                ->where('role_permissions.role', $roleKey)
                ->pluck('permissions.key')
                ->all();

        if ($this->governance->requiresApproval($request->user())) {
            $targetRole = DB::table('roles')->where('key', $roleKey)->first();
            abort_unless($targetRole, 404);
            abort_if((bool) $targetRole->is_system, 403, 'نقش سیستمی قابل ویرایش نیست.');

            return $this->proposalResponse($request, 'update_role', null, [
                'role_key' => $roleKey,
                'name' => $data['name'],
                'permissions' => $permissions,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $targetRole->is_active,
            ]);
        }

        $role = $this->authorization->updateRole(
            $request->user(),
            $roleKey,
            $data['name'],
            $permissions,
            isset($data['is_active']) ? (bool) $data['is_active'] : null,
            $request,
        );

        return response()->json(['role' => $role]);
    }

    public function assignRole(Request $request, int $user): JsonResponse
    {
        $data = $request->validate([
            'role_key' => ['required', 'string', 'exists:roles,key'],
            'scope' => ['required', 'string', 'in:global,organization,team,own'],
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
        ]);

        if ($this->governance->requiresApproval($request->user())) {
            $subject = User::query()->findOrFail($user);

            return $this->proposalResponse($request, 'assign_role', $subject->id, $data);
        }

        $assignment = $this->authorization->assignRole(
            $request->user(),
            User::query()->findOrFail($user),
            $data['role_key'],
            $data['scope'],
            isset($data['organization_id']) ? (int) $data['organization_id'] : null,
            isset($data['team_id']) ? (int) $data['team_id'] : null,
            isset($data['starts_at']) ? Carbon::parse($data['starts_at']) : null,
            isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null,
            $request,
        );

        return response()->json(['assignment' => $assignment], 201);
    }

    public function revokeRole(Request $request, int $assignment): JsonResponse
    {
        if ($this->governance->requiresApproval($request->user())) {
            $subjectId = DB::table('role_assignments')->where('id', $assignment)->value('user_id');

            return $this->proposalResponse($request, 'revoke_role', $subjectId ? (int) $subjectId : null, ['assignment_id' => $assignment]);
        }

        $this->authorization->revokeRoleAssignment($request->user(), $assignment, $request);

        return response()->json(['revoked' => true]);
    }

    public function grantPermission(Request $request, int $user): JsonResponse
    {
        $data = $request->validate([
            'permission' => ['required', 'string', 'exists:permissions,key'],
            'effect' => ['required', 'string', 'in:allow,deny'],
            'scope' => ['required', 'string', 'in:global,organization,team,own'],
            'organization_id' => ['nullable', 'integer', 'exists:organizations,id'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
        ]);

        if ($this->governance->requiresApproval($request->user())) {
            $subject = User::query()->findOrFail($user);

            return $this->proposalResponse($request, 'grant_permission', $subject->id, $data);
        }

        $grant = $this->authorization->grantDirectPermission(
            $request->user(),
            User::query()->findOrFail($user),
            $data['permission'],
            $data['effect'],
            $data['scope'],
            isset($data['organization_id']) ? (int) $data['organization_id'] : null,
            isset($data['team_id']) ? (int) $data['team_id'] : null,
            isset($data['starts_at']) ? Carbon::parse($data['starts_at']) : null,
            isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null,
            $request,
        );

        return response()->json(['grant' => $grant], 201);
    }

    public function revokePermission(Request $request, int $grant): JsonResponse
    {
        if ($this->governance->requiresApproval($request->user())) {
            $subjectId = DB::table('user_permission_grants')->where('id', $grant)->value('user_id');

            return $this->proposalResponse($request, 'revoke_permission', $subjectId ? (int) $subjectId : null, ['grant_id' => $grant]);
        }

        $this->authorization->revokeDirectPermission($request->user(), $grant, $request);

        return response()->json(['revoked' => true]);
    }
}
