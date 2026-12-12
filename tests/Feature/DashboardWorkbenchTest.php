<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Team;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\DashboardNavigationService;
use App\Services\DashboardWorkbenchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_scoped_administrator_does_not_see_global_access_menu_from_own_scope_grant(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        DB::table('users')->where('id', $admin->id)->update(['access_control_managed' => true]);
        $admin->refresh();

        $permission = Permission::firstOrCreate(
            ['key' => 'access.manage'],
            ['label' => 'Manage access', 'group' => 'test'],
        );

        RolePermission::firstOrCreate([
            'role' => 'dashboard_limited_admin',
            'permission_id' => $permission->id,
        ]);

        $roleId = DB::table('roles')->insertGetId([
            'key' => 'dashboard_limited_admin',
            'name' => 'Dashboard limited administrator',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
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

        $keys = $this->navKeys($admin);

        $this->assertNotContains('access.roles', $keys);
        $this->assertContains('workspace.overview', $keys);
    }

    public function test_scoped_support_administrator_sees_only_menu_items_matching_route_scope(): void
    {
        $organization = Organization::create([
            'name' => 'Support scope organization',
            'slug' => 'support-scope-organization',
            'status' => 'active',
        ]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $team = Team::create([
            'organization_id' => $organization->id,
            'name' => 'Support scope team',
            'slug' => 'support-scope-team',
            'supervisor_id' => $admin->id,
        ]);
        DB::table('users')->where('id', $admin->id)->update(['access_control_managed' => true]);
        $admin->refresh();

        $permission = Permission::firstOrCreate(
            ['key' => 'support.manage'],
            ['label' => 'Manage support', 'group' => 'test'],
        );
        RolePermission::firstOrCreate([
            'role' => 'dashboard_support_admin',
            'permission_id' => $permission->id,
        ]);
        $roleId = DB::table('roles')->insertGetId([
            'key' => 'dashboard_support_admin',
            'name' => 'Dashboard support administrator',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('role_assignments')->insert([
            'user_id' => $admin->id,
            'role_id' => $roleId,
            'scope' => 'team',
            'organization_id' => $organization->id,
            'team_id' => $team->id,
            'assigned_by' => null,
            'starts_at' => now()->subMinute(),
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $keys = $this->navKeys($admin);

        $this->assertContains('support.manage', $keys);
        $this->assertNotContains('support.report', $keys);
        $this->assertNotContains('support.sms', $keys);
    }

    public function test_blocked_administrator_receives_no_dashboard_navigation(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_blocked' => true,
        ]);

        $this->assertSame([], app(DashboardNavigationService::class)->forUser($admin));
    }

    public function test_admin_navigation_is_never_restricted_by_role_defaults(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $before = $this->navKeys($admin);

        $this->actingAs($admin)->post(route('dashboard.workbench.roles.update', ['role' => 'user']), ['enabled' => []]);

        $this->assertSame($before, $this->navKeys($admin->fresh()));
    }
}
