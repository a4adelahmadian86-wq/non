<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DashboardNavigationService;
use App\Services\DashboardWorkbenchService;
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

    public function test_regular_customer_cannot_reset_personalization_preferences(): void
    {
        $customer = User::factory()->create(['role' => 'user']);

        DB::table('dashboard_workbench_profiles')->insert([
            'scope_type' => 'user',
            'scope_key' => (string) $customer->id,
            'extra_items' => json_encode(['workspace.overview']),
            'hidden_items' => json_encode([]),
            'updated_by' => $customer->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($customer)
            ->delete(route('dashboard.workbench.reset'))
            ->assertForbidden();

        $this->assertDatabaseHas('dashboard_workbench_profiles', [
            'scope_type' => 'user',
            'scope_key' => (string) $customer->id,
        ]);
    }

    public function test_eligible_employee_can_reset_own_personalization_preferences(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        DB::table('dashboard_workbench_profiles')->insert([
            'scope_type' => 'user',
            'scope_key' => (string) $employee->id,
            'extra_items' => json_encode(['workspace.overview']),
            'hidden_items' => json_encode([]),
            'updated_by' => $employee->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($employee)
            ->delete(route('dashboard.workbench.reset'))
            ->assertRedirect(route('dashboard.workbench'));

        $this->assertDatabaseMissing('dashboard_workbench_profiles', [
            'scope_type' => 'user',
            'scope_key' => (string) $employee->id,
        ]);
    }

    public function test_admin_navigation_is_never_restricted_by_role_defaults(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $before = $this->navKeys($admin);

        $this->actingAs($admin)->post(route('dashboard.workbench.roles.update', ['role' => 'user']), ['enabled' => []]);

        $this->assertSame($before, $this->navKeys($admin->fresh()));
    }
    public function test_active_role_defaults_are_composed_for_multi_role_users(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $employee = User::factory()->create(['role' => 'user', 'access_control_managed' => true]);

        $employeeRole = DB::table('roles')->where('key', User::ROLE_EMPLOYEE)->firstOrFail();
        $observerRole = DB::table('roles')->where('key', User::ROLE_OBSERVER)->firstOrFail();

        DB::table('role_assignments')->insert([
            ['user_id' => $employee->id, 'role_id' => $employeeRole->id, 'scope' => 'own', 'assigned_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $employee->id, 'role_id' => $observerRole->id, 'scope' => 'own', 'assigned_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $workbench = app(DashboardWorkbenchService::class);
        $workbench->saveRoleDefaults($admin, User::ROLE_EMPLOYEE, ['workspace.overview'], ['workspace.overview']);
        $workbench->saveRoleDefaults($admin, User::ROLE_OBSERVER, ['notifications.inbox'], ['notifications.inbox']);

        $authorized = ['workspace.overview', 'notifications.inbox', 'workspace.shortcuts'];
        $this->assertSame(['workspace.overview', 'notifications.inbox'], $workbench->visibleKeys($employee->fresh(), $authorized));

        $workbench->saveUserPreferences($employee->fresh(), $authorized, $authorized);
        $this->assertSame($authorized, $workbench->visibleKeys($employee->fresh(), $authorized));
    }

    public function test_admin_routes_render_the_same_dashboard_navigation_shell_without_legacy_sidebar(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->get(route('admin.index'))
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertDontSee('class="farast-admin-nav"')
            ->assertSee(route('admin.storage.index'))
            ->assertSee(route('admin.crm.projects.index'));
    }

    public function test_private_workspace_pages_share_the_unified_dashboard_shell(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        foreach ([
            'platform.documents',
            'platform.workflows',
            'platform.billing',
            'announcements',
            'library',
            'community.mine',
            'wishlist',
            'wallet',
            'projects.create',
            'account.marketing-preferences.edit',
        ] as $routeName) {
            $response = $this->actingAs($admin)->get(route($routeName));

            $response->assertOk()
                ->assertSee('farast-dashboard-nav')
                ->assertDontSee('class="top premium-header"');
        }
    }


    public function test_parent_navigation_item_stays_active_on_nested_named_routes(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        Route::get('/__navigation-test/admin-users/edit', fn () => 'ok')
            ->name('admin.users.__navigation_test');
        app('router')->getRoutes()->refreshNameLookups();

        $route = app('router')->getRoutes()->getByName('admin.users.__navigation_test');
        $this->assertNotNull($route);
        request()->setRouteResolver(fn () => $route);

        $navigation = app(DashboardNavigationService::class)->forUser($admin);
        $items = collect($navigation)->flatMap(fn ($group) => $group['items']);
        $usersItem = $items->firstWhere('key', 'access.users');

        $this->assertNotNull($usersItem);
        $this->assertTrue($usersItem['active']);
    }

}
