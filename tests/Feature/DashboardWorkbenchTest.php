<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\DashboardNavigationService;
use App\Services\DashboardWorkbenchService;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class DashboardWorkbenchTest extends TestCase
{
    use RefreshDatabase;

    private function navKeys(User $user): array
    {
        return collect(app(DashboardNavigationService::class)->forUser($user))
            ->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();
    }

    public function test_role_default_hides_items_but_mandatory_items_stay_and_cannot_be_hidden_by_user(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->assertContains('workspace.overview', $this->navKeys($employee));
        $this->assertContains('notifications.inbox', $this->navKeys($employee));

        $this->actingAs($admin)->post(route('dashboard.workbench.roles.update', ['role' => User::ROLE_EMPLOYEE]), [
            'enabled' => ['workspace.overview'],
            'mandatory' => ['workspace.overview'],
        ])->assertRedirect();

        $keys = $this->navKeys($employee->fresh());
        $this->assertContains('workspace.overview', $keys);
        $this->assertNotContains('notifications.inbox', $keys);

        // کاربر نمی‌تواند مورد اجباری را حذف کند.
        $this->actingAs($employee)->post(route('dashboard.workbench.update'), ['selected' => []])->assertRedirect();
        $this->assertContains('workspace.overview', $this->navKeys($employee->fresh()));
    }

    public function test_user_can_add_back_an_authorized_item_hidden_by_role_default(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->actingAs($admin)->post(route('dashboard.workbench.roles.update', ['role' => User::ROLE_EMPLOYEE]), [
            'enabled' => ['workspace.overview'],
        ]);

        $this->actingAs($employee)->post(route('dashboard.workbench.update'), [
            'selected' => ['workspace.overview', 'notifications.inbox'],
        ])->assertRedirect();

        $this->assertContains('notifications.inbox', $this->navKeys($employee->fresh()));
    }

    public function test_user_cannot_add_an_item_without_real_permission(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->actingAs($employee)->post(route('dashboard.workbench.update'), [
            'selected' => ['workspace.overview', 'access.roles', 'security.audit'],
        ])->assertRedirect();

        $keys = $this->navKeys($employee->fresh());
        $this->assertNotContains('access.roles', $keys);
        $this->assertNotContains('security.audit', $keys);
    }

    public function test_only_main_admin_can_change_role_defaults(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $customer = User::factory()->create(['role' => 'user']);

        $this->actingAs($employee)->post(route('dashboard.workbench.roles.update', ['role' => 'user']), ['enabled' => []])->assertForbidden();
        $this->actingAs($customer)->post(route('dashboard.workbench.roles.update', ['role' => 'user']), ['enabled' => []])->assertForbidden();
    }

    public function test_regular_customer_cannot_personalize_but_follows_role_default(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create(['role' => 'user']);

        $this->actingAs($customer)->post(route('dashboard.workbench.update'), ['selected' => ['workspace.overview']])->assertForbidden();

        $this->actingAs($admin)->post(route('dashboard.workbench.roles.update', ['role' => 'user']), [
            'enabled' => ['workspace.overview'],
        ]);

        $keys = $this->navKeys($customer->fresh());
        $this->assertContains('workspace.overview', $keys);
        $this->assertNotContains('notifications.inbox', $keys);
    }

    public function test_hidden_widget_is_not_rendered_on_dashboard_and_page_is_reachable(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create(['role' => 'user']);

        $this->actingAs($customer)->get(route('dashboard'))->assertOk()->assertSee('پروژه‌های اخیر');

        $widgets = array_values(array_diff(app(DashboardWorkbenchService::class)->catalogKeys(), ['widget.projects']));
        $this->actingAs($admin)->post(route('dashboard.workbench.roles.update', ['role' => 'user']), ['enabled' => $widgets]);

        $this->actingAs($customer->fresh())->get(route('dashboard'))->assertOk()->assertDontSee('پروژه‌های اخیر');
        $this->actingAs($customer->fresh())->get(route('dashboard.workbench'))->assertOk();
        $this->actingAs($admin)->get(route('dashboard.workbench'))->assertOk()->assertSee('میزکار پیش‌فرض نقش‌ها');
    }

    public function test_admin_navigation_is_never_restricted_by_role_defaults(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $before = $this->navKeys($admin);

        $this->actingAs($admin)->post(route('dashboard.workbench.roles.update', ['role' => 'user']), ['enabled' => []]);

        $this->assertSame($before, $this->navKeys($admin->fresh()));
    }

    public function test_scoped_admin_navigation_hides_items_outside_the_assigned_scope(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $roleKey = 'dashboard_navigation_scope_test';
        $roleId = DB::table('roles')->insertGetId([
            'key' => $roleKey,
            'name' => 'Dashboard navigation scope test',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $permission = Permission::query()->where('key', 'workflows.view')->firstOrFail();
        RolePermission::firstOrCreate([
            'role' => $roleKey,
            'permission_id' => $permission->id,
        ]);

        DB::table('users')->where('id', $admin->id)->update([
            'access_control_managed' => true,
            'updated_at' => now(),
        ]);
        DB::table('role_assignments')->insert([
            'user_id' => $admin->id,
            'role_id' => $roleId,
            'scope' => 'own',
            'organization_id' => null,
            'team_id' => null,
            'assigned_by' => null,
            'starts_at' => now()->subMinute(),
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $admin->refresh();
        $this->assertTrue($authorization->allows($admin, 'workflows.view'));
        $this->assertFalse($authorization->allowsWithinEffectiveScope($admin, 'workflows.view', 'team'));
        $this->assertTrue(Route::has('platform.workflows'));
        $this->assertNotContains('automation.workflows', $this->navKeys($admin));
    }

    public function test_unrestricted_main_admin_keeps_existing_navigation_access(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->assertContains('automation.workflows', $this->navKeys($admin));
    }


    public function test_every_live_admin_navigation_item_declares_its_required_permission_and_scope(): void
    {
        foreach ((array) config('dashboard.navigation', []) as $group) {
            foreach ((array) ($group['items'] ?? []) as $item) {
                if (empty($item['admin_only']) || ! empty($item['planned']) || ! is_string($item['route'] ?? null)) {
                    continue;
                }

                $this->assertNotEmpty($item['permission'] ?? null, 'Admin navigation item '.$item['key'].' must declare a permission.');
                $this->assertContains($item['scope'] ?? null, AuthorizationService::SCOPES, 'Admin navigation item '.$item['key'].' must declare a valid scope.');
            }
        }
    }


    public function test_legacy_own_scope_user_does_not_see_team_navigation_even_with_role_permission(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $permission = Permission::query()->where('key', 'workflows.view')->firstOrFail();
        RolePermission::firstOrCreate([
            'role' => User::ROLE_EMPLOYEE,
            'permission_id' => $permission->id,
        ]);

        $this->assertTrue($authorization->allows($employee, 'workflows.view'));
        $this->assertSame('own', $authorization->effectiveScope($employee));
        $this->assertNotContains('automation.workflows', $this->navKeys($employee));
    }


    public function test_document_subnavigation_requires_view_even_when_share_or_delete_is_allowed(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization->grantDirectPermission($admin, $user, 'documents.share', 'allow', 'own');
        $authorization->grantDirectPermission($admin, $user, 'documents.delete', 'allow', 'own');
        $authorization->grantDirectPermission($admin, $user, 'documents.view', 'deny', 'own');

        $keys = $this->navKeys($user);

        $this->assertNotContains('documents.mine', $keys);
        $this->assertNotContains('documents.shared', $keys);
        $this->assertNotContains('documents.deleted', $keys);
    }


    public function test_narrowest_active_assignment_wins_when_multiple_roles_have_different_scopes(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization->createRole($admin, 'dashboard_wide_scope_test', 'Wide scope test', ['workflows.view']);
        $authorization->createRole($admin, 'dashboard_own_scope_test', 'Own scope test', ['dashboard.view']);

        $authorization->assignRole($admin, $user, 'dashboard_wide_scope_test', 'global');
        $authorization->assignRole($admin, $user, 'dashboard_own_scope_test', 'own');

        $this->assertSame('own', $authorization->effectiveScope($user));
        $this->assertTrue($authorization->allows($user, 'workflows.view'));
        $this->assertNotContains('automation.workflows', $this->navKeys($user));
    }

}
