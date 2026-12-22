<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveAdminScope;
use App\Models\Organization;
use App\Models\Team;
use App\Models\User;
use App\Services\AdminConsoleService;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardMapAndAccessArchitectureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(AuthorizationService::class)->syncDefaults();
    }

    public function test_authenticated_user_sees_textual_map_of_pages_and_own_access(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->actingAs($employee)
            ->get(route('dashboard.map'))
            ->assertOk()
            ->assertSee('نقشه صفحات، دسترسی و چارت سازمانی')
            ->assertSee('معماری فعلی پیاده‌سازی‌شده')
            ->assertSee('وظایف من')
            ->assertSee('برنامه‌ریزی‌شده — صفحه ندارد')
            ->assertSee('پیگیری‌های CRM')
            ->assertSee('دسترسی مؤثر حساب شما');
    }

    public function test_guest_cannot_open_dashboard_map(): void
    {
        $this->get(route('dashboard.map'))->assertRedirect(route('login'));
    }

    public function test_supervisor_team_pivot_is_recognized_as_managerial_scope(): void
    {
        $organization = Organization::create(['name' => 'Map Org', 'slug' => 'map-org', 'status' => 'active']);
        $supervisor = User::factory()->create([
            'role' => User::ROLE_TEAM_SUPERVISOR,
            'organization_id' => $organization->id,
        ]);
        $member = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'organization_id' => $organization->id,
        ]);
        $team = Team::create([
            'organization_id' => $organization->id,
            'name' => ' عملیات',
            'slug' => 'ops',
            'supervisor_id' => null,
        ]);
        $supervisor->teams()->attach($team->id, ['team_role' => 'supervisor']);
        $member->teams()->attach($team->id, ['team_role' => 'employee']);

        $this->assertContains($team->id, app(AdminConsoleService::class)->visibleTeamIds($supervisor));
        $this->assertContains($member->id, ResolveAdminScope::visibleUserIds($supervisor) ?? []);
    }

    public function test_team_member_endpoint_accepts_manager_role(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $organization = Organization::create(['name' => 'Endpoint Org', 'slug' => 'endpoint-org', 'status' => 'active']);
        $team = Team::create([
            'organization_id' => $organization->id,
            'name' => 'پشتیبانی',
            'slug' => 'support',
        ]);
        $member = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->actingAs($admin)
            ->post(route('admin.teams.members.add', $team->id), [
                'user_id' => $member->id,
                'team_role' => 'manager',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('team_user', [
            'team_id' => $team->id,
            'user_id' => $member->id,
            'team_role' => 'manager',
        ]);
    }

    public function test_workflow_page_shows_execution_history(): void
    {
        $manager = User::factory()->create(['role' => User::ROLE_ORGANIZATION_MANAGER]);
        $workflowId = DB::table('farast_workflows')->insertGetId([
            'user_id' => $manager->id,
            'name' => 'History workflow',
            'trigger_type' => 'document.saved',
            'steps' => json_encode([['action' => 'notify', 'message' => 'x']]),
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('farast_workflow_runs')->insert([
            'workflow_id' => $workflowId,
            'status' => 'completed',
            'context' => json_encode(['user_id' => $manager->id]),
            'started_at' => now(),
            'finished_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager)
            ->get(route('platform.workflows'))
            ->assertOk()
            ->assertSee('تاریخچه اجرا')
            ->assertSee('History workflow')
            ->assertSee('completed');
    }
}
