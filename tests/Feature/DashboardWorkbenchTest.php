<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Organization;
use App\Models\Team;
use App\Services\DashboardNavigationService;
use App\Services\DashboardWorkbenchService;
use App\Services\AuthorizationService;
use App\Services\StaffLifecycleService;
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
        $admin = $this->mainAdmin();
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
        $admin = $this->mainAdmin();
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
        $this->assertNotContains('organization.profile', $keys);
        $this->assertNotContains('reports.admin_overview', $keys);
        $this->assertNotContains('security.audit', $keys);
    }

    public function test_only_main_admin_can_change_role_defaults(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $customer = User::factory()->create(['role' => 'user']);

        $this->actingAs($employee)->post(route('dashboard.workbench.roles.update', ['role' => 'user']), ['enabled' => []])->assertForbidden();
        $this->actingAs($customer)->post(route('dashboard.workbench.roles.update', ['role' => 'user']), ['enabled' => []])->assertForbidden();
    }


    public function test_admin_user_directory_uses_the_shared_shell_and_keeps_staff_lifecycle_controls(): void
    {
        $admin = $this->mainAdmin();
        User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $response = $this->actingAs($admin)->get(route('admin.users'))->assertOk();

        $response->assertDontSee('<header class="farast-admin-topbar">', false);
        $response->assertDontSee('<aside class="farast-admin-nav"', false);
        $response->assertSee('فهرست کاربران');
        $response->assertSee('ایجاد حساب نیروی جدید');
        $response->assertSee('تعیین مسئولیت اصلی');
        $response->assertSee('farast-dashboard-nav', false);
    }


    public function test_regular_customer_cannot_personalize_but_follows_role_default(): void
    {
        $admin = $this->mainAdmin();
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
        $admin = $this->mainAdmin();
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
        $admin = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'access_control_managed' => true,
        ]);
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


    public function test_legacy_admin_pages_use_one_shared_workspace_navigation(): void
    {
        $admin = $this->mainAdmin();

        foreach ([
            route('admin.index'),
            route('admin.emails'),
            route('admin.support.report'),
            route('admin.support.sms'),
        ] as $url) {
            $response = $this->actingAs($admin)->get($url)->assertOk()->assertSee('farast-dashboard-nav');
            $html = $response->getContent();

            $this->assertSame(1, substr_count($html, '<aside class="farast-dashboard-nav"'));
            $this->assertStringNotContainsString('class="master-admin"', $html);
            $this->assertStringNotContainsString('class="admin-sidebar"', $html);
            $this->assertStringNotContainsString('<header class="farast-admin-topbar"', $html);
            $this->assertStringNotContainsString('<aside class="farast-admin-nav"', $html);
            $this->assertStringNotContainsString('<main class="tk-main', $html);
        }
    }


    public function test_admin_console_navigation_uses_section_scopes_and_restores_legacy_destinations(): void
    {
        $admin = $this->mainAdmin();
        $customer = User::factory()->create(['role' => User::ROLE_USER]);

        $this->assertTrue(\Illuminate\Support\Facades\Route::has('admin.store.index'));
        $this->assertTrue(app(\App\Services\AdminConsoleService::class)->sectionAllowed($admin, 'store'));
        $authorizedAdminKeys = collect(app(DashboardNavigationService::class)->authorizedFor($admin))
            ->flatMap(fn (array $group) => $group['items'] ?? [])
            ->pluck('key')
            ->all();
        $this->assertContains('store.products', $authorizedAdminKeys);
        $adminKeys = $this->navKeys($admin);
        $customerKeys = $this->navKeys($customer);

        foreach ([
            'reports.admin_overview',
            'settings.storage',
            'access.users',
            'access.crm_projects',
            'access.crm_customers',
            'access.crm_followups',
            'access.crm_marketing',
            'access.store_coupons',
            'store.products',
            'store.operations',
            'store.discussions',
            'store.discussion_reports',
            'store.create',
            'ai.providers',
            'ai.pricing',
            'reports.observability',
            'settings.social',
            'notifications.admin_communications',
            'reports.finance',
            'settings.integrations',
            'ai.models',
            'settings.providers',
            'reports.overview',
            'security.audit',
            'access.roles',
            'organization.profile',
            'notifications.manage',
            'support.manage',
            'organization.plans',
            'settings.cms',
            'settings.email',
            'settings.social',
        ] as $key) {
            $this->assertContains($key, $adminKeys, "Expected main admin to see {$key} when its route and section are available.");
            $this->assertNotContains($key, $customerKeys, "Ordinary customers must not see admin destination {$key}.");
        }
    }



    public function test_admin_section_scope_is_resolved_for_the_target_user_not_a_stale_request_actor(): void
    {
        $manager = User::factory()->create(['role' => User::ROLE_ORGANIZATION_MANAGER]);
        $admin = $this->mainAdmin();

        request()->attributes->set('farast.scope', 'own');
        request()->attributes->set('farast.scope_user_id', (int) $manager->id);

        $this->assertTrue(app(\App\Services\AdminConsoleService::class)->sectionAllowed($admin, 'store'));
    }

    // Scoped senior roles must not inherit main-admin-only menu destinations.
    public function test_governance_proposal_panel_is_mandatory_for_senior_managers_and_hidden_from_customers(): void
    {
        $admin = $this->mainAdmin();
        $senior = User::factory()->create(['role' => User::ROLE_ORGANIZATION_MANAGER]);
        $customer = User::factory()->create(['role' => User::ROLE_USER]);

        $this->assertContains('collaboration.proposals', $this->navKeys($admin));
        $this->assertContains('collaboration.proposals', $this->navKeys($senior));
        $this->assertNotContains('collaboration.proposals', $this->navKeys($customer));

        $this->actingAs($senior)->get(route('governance.show'))->assertOk();
        $this->actingAs($customer)->get(route('governance.show'))->assertForbidden();
    }

    public function test_scoped_organization_manager_sees_only_console_sections_allowed_by_scope(): void
    {
        $admin = $this->mainAdmin();
        $organization = Organization::query()->create([
            'name' => 'Dashboard Scope Test',
            'slug' => 'dashboard-scope-test',
            'status' => 'active',
        ]);
        $manager = User::factory()->create([
            'role' => User::ROLE_ORGANIZATION_MANAGER,
            'organization_id' => $organization->id,
        ]);
        $managedEmployee = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'organization_id' => $organization->id,
        ]);
        $keys = $this->navKeys($manager);

        // Organization managers have reports.team and support.manage, but not
        // global access, storage, AI-provider, or other global console grants.
        $this->assertContains('reports.overview', $keys);
        $this->assertContains('support.manage', $keys);
        $this->assertContains('collaboration.members', $keys);
        $this->assertNotContains('access.users', $keys);
        $this->assertContains('collaboration.teams', $keys);
        $this->assertNotContains('support.report', $keys);
        $this->assertNotContains('support.sms', $keys);
        $this->assertNotContains('access.crm_marketing', $keys);
        $this->assertNotContains('access.store_coupons', $keys);
        $this->assertNotContains('access.roles', $keys);
        $this->assertNotContains('settings.storage', $keys);
        $this->assertNotContains('ai.providers', $keys);

        // A narrowly scoped marketing grant is explicit delegation, not an
        // accidental side effect of merely being allowed to view users.
        $this->assertDatabaseHas('permissions', ['key' => 'marketing.manage']);
        app(AuthorizationService::class)->grantDirectPermission(
            $admin,
            $manager,
            'marketing.manage',
            'allow',
            'organization',
            (int) $organization->id
        );
        $delegatedKeys = $this->navKeys($manager->fresh());
        $this->assertContains('access.crm_marketing', $delegatedKeys);
        $this->assertContains('access.store_coupons', $delegatedKeys);

        $directory = $this->actingAs($manager->fresh())
            ->get(route('admin.users'))
            ->assertOk()
            ->assertSee('user-modern-controls');
        $this->actingAs($manager->fresh())
            ->post(route('admin.user.capabilities', $managedEmployee), ['can_ai' => '1'])
            ->assertRedirect();
        $this->assertDatabaseHas('user_capabilities', [
            'user_id' => $managedEmployee->id,
            'can_ai' => true,
        ]);
        $this->actingAs($manager->fresh())
            ->post(route('admin.user.toggle', $managedEmployee))
            ->assertForbidden();
    }



    public function test_team_supervisor_can_open_only_their_team_member_directory(): void
    {
        $admin = $this->mainAdmin();
        $organization = Organization::query()->create([
            'name' => 'Team Scope Test',
            'slug' => 'team-scope-test',
            'status' => 'active',
        ]);
        $supervisor = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'organization_id' => $organization->id,
        ]);
        $member = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'organization_id' => $organization->id,
        ]);
        $outsideMember = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'organization_id' => $organization->id,
        ]);
        $team = Team::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Scoped Team',
            'slug' => 'scoped-team',
            'supervisor_id' => $supervisor->id,
        ]);
        $otherTeam = Team::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Other Team',
            'slug' => 'other-team',
        ]);
        $team->members()->attach($member->id, ['team_role' => 'member']);
        $otherTeam->members()->attach($outsideMember->id, ['team_role' => 'member']);

        app(AuthorizationService::class)->syncDefaults();
        app(StaffLifecycleService::class)->setPrimaryResponsibility(
            $admin,
            $supervisor,
            'team_supervisor',
            'سرپرست تیم',
            'team',
            (int) $organization->id,
            (int) $team->id
        );

        $keys = $this->navKeys($supervisor->fresh());
        $this->assertContains('collaboration.members', $keys);
        $this->assertNotContains('collaboration.teams', $keys);
        $this->assertNotContains('access.users', $keys);
        $this->assertNotContains('support.report', $keys);
        $this->assertNotContains('support.sms', $keys);

        $response = $this->actingAs($supervisor->fresh())->get(route('admin.users'));
        $response->assertOk()->assertSee($member->name)->assertDontSee($outsideMember->name);
        $response->assertDontSee('مدیریت مسئولیت و عضویت دپارتمان');
        $response->assertDontSee('user-modern-controls', false);
        $response->assertDontSee('مسدود کردن');
        $this->actingAs($supervisor->fresh())
            ->post(route('admin.user.capabilities', $member), ['can_ai' => '1'])
            ->assertForbidden();
        $this->actingAs($supervisor->fresh())
            ->post(route('admin.user.toggle', $member))
            ->assertForbidden();
    }


    public function test_blocked_administrator_receives_no_dashboard_navigation(): void
    {
        $admin = $this->mainAdmin();
        $admin->forceFill(['is_blocked' => true])->save();

        $this->assertSame([], app(DashboardNavigationService::class)->forUser($admin));

        config(['farast_admin.multi_role_console' => false]);
        $this->actingAs($admin)->get('/admin')->assertStatus(302); // blocked accounts are redirected before the console renders.
    }

    public function test_main_admin_always_sees_every_authorized_destination_despite_saved_hide_preferences(): void
    {
        $admin = $this->mainAdmin();
        $before = $this->navKeys($admin);

        DB::table('dashboard_workbench_profiles')->insert([
            'scope_type' => 'user',
            'scope_key' => (string) $admin->id,
            'extra_items' => json_encode([]),
            'hidden_items' => json_encode($before),
            'updated_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame($before, $this->navKeys($admin->fresh()));
    }
}
