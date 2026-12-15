<?php

namespace App\Http\Controllers;

use App\Services\DashboardNavigationService;
use App\Services\DashboardWorkbenchService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\View\View;

class DashboardWorkbenchController extends Controller
{
    public function __construct(
        private readonly DashboardWorkbenchService $workbench,
        private readonly DashboardNavigationService $navigation,
    ) {
    }

    public function show(Request $request): View
    {
        $user = $request->user();
        $roles = $this->workbench->configurableRoles();
        $selectedRole = $request->query('role');
        $selectedRole = in_array($selectedRole, $roles, true) ? $selectedRole : $roles[0];

        $authorizedGroups = $this->authorizedGroups($user);
        $authorizedKeys = collect($authorizedGroups)->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();
        $visible = $this->workbench->visibleKeys($user, $authorizedKeys);

        $roleProfile = $user->isAdmin() ? $this->workbench->roleProfile($selectedRole) : ['enabled' => null, 'mandatory' => []];
        $ownRoleProfile = $this->workbench->combinedRoleProfile($user, $authorizedKeys);

        return view('dashboard.workbench', [
            'isAdmin' => $user->isAdmin(),
            'canPersonalize' => $this->workbench->canPersonalize($user),
            'groups' => $authorizedGroups,
            'visible' => $visible,
            'mandatory' => $user->isAdmin() ? [] : array_values(array_intersect($authorizedKeys, $ownRoleProfile['mandatory'])),
            'roles' => collect($roles)->mapWithKeys(fn ($r) => [$r => $this->workbench->roleLabel($r)])->all(),
            'selectedRole' => $selectedRole,
            'catalog' => $user->isAdmin() ? $this->workbench->catalog() : [],
            'roleProfile' => $roleProfile,
        ]);
    }

    public function updateUser(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->workbench->canPersonalize($user), 403);

        $data = $request->validate(['selected' => ['nullable', 'array'], 'selected.*' => ['string', 'max:100']]);
        $this->workbench->saveUserPreferences($user, $this->authorizedKeys($user), $data['selected'] ?? []);

        return redirect()->route('dashboard.workbench')->with('status', 'میزکار شما ذخیره شد.');
    }

    public function resetUser(Request $request): RedirectResponse
    {
        $this->workbench->resetUserPreferences($request->user());

        return redirect()->route('dashboard.workbench')->with('status', 'میزکار به پیش‌فرض نقش بازگشت.');
    }

    public function updateRole(Request $request, string $role): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $data = $request->validate([
            'enabled' => ['nullable', 'array'], 'enabled.*' => ['string', 'max:100'],
            'mandatory' => ['nullable', 'array'], 'mandatory.*' => ['string', 'max:100'],
        ]);
        $this->workbench->saveRoleDefaults($request->user(), $role, $data['enabled'] ?? [], $data['mandatory'] ?? []);

        return redirect()->route('dashboard.workbench', ['role' => $role])->with('status', 'میزکار پیش‌فرض نقش ذخیره شد.');
    }

    public function resetRole(Request $request, string $role): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $this->workbench->resetRoleDefaults($request->user(), $role);

        return redirect()->route('dashboard.workbench', ['role' => $role])->with('status', 'میزکار نقش به حالت پیش‌فرض سیستم بازگشت.');
    }

    /** منوی مجاز + ویجت‌ها، به‌صورت گروه‌بندی‌شده. */
    private function authorizedGroups($user): array
    {
        $groups = array_map(fn ($g) => [
            'key' => $g['key'], 'label' => $g['label'], 'icon' => $g['icon'],
            'items' => array_map(fn ($i) => ['key' => $i['key'], 'label' => $i['label'], 'icon' => $i['icon']], array_values(array_filter($g['items'], fn ($i) => ! empty($i['key'])))),
        ], $this->navigation->authorizedFor($user));

        $authorizedWidgetKeys = $this->workbench->widgetKeysFor($user);
        $widgets = array_map(
            fn ($w) => ['key' => $w['key'], 'label' => $w['label'], 'icon' => $w['icon'] ?? 'fa-circle'],
            array_values(array_filter((array) config('dashboard.widgets', []), fn ($w) => in_array($w['key'], $authorizedWidgetKeys, true)))
        );
        if ($widgets !== []) {
            $groups[] = ['key' => 'widgets', 'label' => 'ویجت‌های صفحه میزکار', 'icon' => 'fa-table-cells-large', 'items' => $widgets];
        }

        return $groups;
    }

    private function authorizedKeys($user): array
    {
        return collect($this->authorizedGroups($user))->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();
    }
}
