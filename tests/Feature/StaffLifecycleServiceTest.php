<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\StaffLifecycleService;
use App\Services\AuthorizationService;
use App\Services\GovernanceService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StaffLifecycleServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_has_at_most_one_active_primary_responsibility_and_keeps_history(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        $departmentId = DB::table('departments')->insertGetId([
            'name' => 'عملیات', 'key' => 'operations-primary', 'status' => 'approved', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $service = app(StaffLifecycleService::class);

        $first = $service->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس', 'own', null, null, $departmentId);
        $second = $service->setPrimaryResponsibility($actor, $subject, 'organization_manager', 'مدیر سازمان', 'own', null, null, $departmentId);
        $secondary = $service->addSecondaryResponsibility($actor, $subject, 'employee', 'هماهنگ‌کننده', 'own', null, null, $departmentId);

        $this->assertDatabaseHas('role_assignments', ['id' => $first->id, 'is_primary' => false]);
        $this->assertNotNull(DB::table('role_assignments')->where('id', $first->id)->value('ended_at'));
        $this->assertDatabaseHas('role_assignments', ['id' => $second->id, 'is_primary' => true, 'ended_at' => null]);
        $this->assertSame(1, DB::table('role_assignments')->where('user_id', $subject->id)->where('is_primary', true)->whereNull('ended_at')->count());
        $this->assertSame('organization_manager', $subject->fresh()->role);
        $this->assertSame($departmentId, (int) DB::table('role_assignments')->where('id', $second->id)->value('department_id'));
        $this->assertSame($departmentId, (int) DB::table('role_assignments')->where('id', $secondary->id)->value('department_id'));
    }

    public function test_department_membership_is_independent_and_dismissal_restores_customer_role_without_deleting_history(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $departmentId = DB::table('departments')->insertGetId([
            'name' => 'عملیات', 'key' => 'operations', 'status' => 'approved', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $service = app(StaffLifecycleService::class);
        $assignment = $service->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس');
        $service->setDepartmentMembership($actor, $subject, $departmentId, true);
        $service->dismissToCustomer($actor, $subject);

        $this->assertSame('user', $subject->fresh()->role);
        $this->assertDatabaseHas('role_assignments', ['id' => $assignment->id, 'is_primary' => false]);
        $this->assertNotNull(DB::table('role_assignments')->where('id', $assignment->id)->value('ended_at'));
        $this->assertNotNull(DB::table('department_user')->where('department_id', $departmentId)->where('user_id', $subject->id)->value('left_at'));
        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $subject->id,
            'is_primary' => true,
            'active_primary_user_id' => $subject->id,
            'title' => 'مشتری عادی',
            'ended_at' => null,
        ]);
        $this->assertSame(1, DB::table('role_assignments')->where('user_id', $subject->id)->where('is_primary', true)->whereNull('ended_at')->count());
    }

    public function test_organization_hard_delete_is_restricted_while_its_department_exists(): void
    {
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'سازمان دارای دپارتمان',
            'slug' => 'org-with-department',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        \App\Models\Department::query()->create([
            'name' => 'دپارتمان سازمانی',
            'key' => 'org-protected-department',
            'organization_id' => $organizationId,
            'status' => 'approved',
            'is_active' => true,
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('organizations')->where('id', $organizationId)->delete();
    }

    public function test_user_hard_delete_is_restricted_while_responsibility_history_exists(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        app(StaffLifecycleService::class)->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس اجرایی');

        $this->expectException(\Illuminate\Database\QueryException::class);
        $subject->delete();
    }

    public function test_primary_responsibility_rejects_inconsistent_scope_context(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'سازمان دامنه',
            'slug' => 'scope-org',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(ValidationException::class);
        app(StaffLifecycleService::class)->setPrimaryResponsibility(
            $actor, $subject, 'employee', 'کارشناس', 'own', $organizationId
        );
    }

    public function test_manager_created_staff_account_is_unverified_and_has_primary_responsibility(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $user = app(StaffLifecycleService::class)->createStaffAccount(
            $actor,
            'کارشناس جدید',
            '09123456789',
            'employee',
            'کارشناس اجرایی',
            'own'
        );

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'mobile' => '09123456789',
            'role' => 'employee',
            'is_verified' => false,
            'password' => null,
            'access_control_managed' => true,
        ]);
        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $user->id,
            'is_primary' => true,
            'active_primary_user_id' => $user->id,
            'title' => 'کارشناس اجرایی',
        ]);
    }

    public function test_manager_created_team_supervisor_gets_team_membership_and_scoped_primary(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $now = now();
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'سازمان تیم',
            'slug' => 'team-org',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $teamId = DB::table('teams')->insertGetId([
            'organization_id' => $organizationId,
            'name' => 'تیم پشتیبانی',
            'slug' => 'support',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $user = app(StaffLifecycleService::class)->createStaffAccount(
            $actor,
            'سرپرست جدید',
            '09123456780',
            User::ROLE_TEAM_SUPERVISOR,
            'سرپرست پشتیبانی',
            'team',
            $organizationId,
            $teamId
        );

        $this->assertSame($organizationId, (int) $user->organization_id);
        $this->assertDatabaseHas('team_user', [
            'team_id' => $teamId,
            'user_id' => $user->id,
            'team_role' => 'supervisor',
        ]);
        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $user->id,
            'scope' => 'team',
            'organization_id' => $organizationId,
            'team_id' => $teamId,
            'is_primary' => true,
        ]);
    }

    public function test_department_creation_records_an_audit_event_and_organization_scope(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'سازمان فروش',
            'slug' => 'sales-org',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $department = app(StaffLifecycleService::class)->createDepartment($actor, 'فروش', 'sales', $organizationId);

        $this->assertDatabaseHas('departments', [
            'id' => $department->id,
            'key' => 'sales',
            'organization_id' => $organizationId,
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('access_audit_logs', [
            'actor_id' => $actor->id,
            'event' => 'department.created',
            'subject_record_id' => $department->id,
        ]);
    }

    public function test_department_responsibility_accepts_existing_team_membership_without_user_organization_id(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $organizationId = DB::table('organizations')->insertGetId(['name' => 'سازمان تیمی', 'slug' => 'team-org', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $teamId = DB::table('teams')->insertGetId(['organization_id' => $organizationId, 'name' => 'تیم اجرایی', 'slug' => 'execution', 'created_at' => now(), 'updated_at' => now()]);
        $subject = User::factory()->create(['role' => 'user', 'organization_id' => null]);
        DB::table('team_user')->insert(['team_id' => $teamId, 'user_id' => $subject->id, 'team_role' => 'employee', 'created_at' => now(), 'updated_at' => now()]);
        $department = \App\Models\Department::query()->create(['name' => 'دپارتمان تیم اجرایی', 'key' => 'execution-dept', 'organization_id' => $organizationId, 'status' => 'approved', 'is_active' => true]);

        $assignment = app(StaffLifecycleService::class)->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس تیم', 'own', null, null, $department->id);

        $this->assertSame($department->id, $assignment->department_id);
    }

    public function test_department_membership_cannot_cross_organization_boundaries(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $now = now();
        $organizationA = DB::table('organizations')->insertGetId(['name' => 'سازمان اول', 'slug' => 'org-a', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $organizationB = DB::table('organizations')->insertGetId(['name' => 'سازمان دوم', 'slug' => 'org-b', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $subject = User::factory()->create(['role' => 'user', 'organization_id' => $organizationA]);
        $department = \App\Models\Department::query()->create([
            'name' => 'دپارتمان سازمان دوم',
            'key' => 'org-b-dept',
            'organization_id' => $organizationB,
            'status' => 'approved',
            'is_active' => true,
        ]);

        $this->expectException(ValidationException::class);
        app(StaffLifecycleService::class)->setDepartmentMembership($actor, $subject, $department->id, true);
    }

    public function test_user_hard_delete_is_restricted_while_direct_permission_history_exists(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        app(\App\Services\AuthorizationService::class)->grantDirectPermission($actor, $subject, 'documents.view', 'allow', 'own');

        $this->expectException(\Illuminate\Database\QueryException::class);
        $subject->delete();
    }

    public function test_repeating_department_membership_state_does_not_duplicate_history_or_audit_events(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        $department = \App\Models\Department::query()->create(['name' => 'دپارتمان ثابت', 'key' => 'stable-dept', 'status' => 'approved', 'is_active' => true]);

        $service = app(StaffLifecycleService::class);
        $service->setDepartmentMembership($actor, $subject, $department->id, true);
        $service->setDepartmentMembership($actor, $subject, $department->id, true);
        $this->assertSame(1, DB::table('department_user')->where('department_id', $department->id)->where('user_id', $subject->id)->count());
        $this->assertSame(1, DB::table('access_audit_logs')->where('subject_id', $subject->id)->where('event', 'department.joined')->count());
    }

    public function test_department_membership_can_be_ended_after_organization_membership_is_removed_and_department_is_inactive(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $organizationId = DB::table('organizations')->insertGetId(['name' => 'سازمان موقت', 'slug' => 'temporary-org', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $subject = User::factory()->create(['role' => 'user', 'organization_id' => $organizationId]);
        $department = \App\Models\Department::query()->create(['name' => 'دپارتمان موقت', 'key' => 'temporary-dept', 'organization_id' => $organizationId, 'status' => 'approved', 'is_active' => true]);

        $service = app(StaffLifecycleService::class);
        $service->setDepartmentMembership($actor, $subject, $department->id, true);
        $subject->forceFill(['organization_id' => null])->save();
        $department->forceFill(['is_active' => false])->save();

        $service->setDepartmentMembership($actor, $subject, $department->id, false);

        $this->assertDatabaseHas('department_user', ['department_id' => $department->id, 'user_id' => $subject->id]);
        $this->assertNotNull(DB::table('department_user')->where('department_id', $department->id)->where('user_id', $subject->id)->value('left_at'));
    }

    public function test_department_rejoining_preserves_previous_membership_periods(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        $departmentId = DB::table('departments')->insertGetId([
            'name' => 'آموزش', 'key' => 'education-history', 'status' => 'approved', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $service = app(StaffLifecycleService::class);

        $service->setDepartmentMembership($actor, $subject, $departmentId, true);
        $service->setDepartmentMembership($actor, $subject, $departmentId, false);
        $service->setDepartmentMembership($actor, $subject, $departmentId, true);

        $periods = DB::table('department_user')->where('department_id', $departmentId)->where('user_id', $subject->id)->orderBy('id')->get();
        $this->assertCount(2, $periods);
        $this->assertNotNull($periods[0]->left_at);
        $this->assertNull($periods[1]->left_at);
    }

    public function test_a_primary_responsibility_cannot_be_ended_without_replacement(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        $assignment = app(StaffLifecycleService::class)->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس');

        $this->expectException(ValidationException::class);
        app(StaffLifecycleService::class)->endResponsibility($actor, $assignment->id);
    }

    public function test_primary_responsibility_enables_following_role_assignments_as_secondary(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        $authorization = app(\App\Services\AuthorizationService::class);

        $first = app(StaffLifecycleService::class)->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس', 'own');
        $second = $authorization->assignRole($actor, $subject, 'observer', 'own');

        $this->assertTrue((bool) $first->is_primary);
        $this->assertSame($subject->id, (int) $first->active_primary_user_id);
        $this->assertSame(User::ROLE_EMPLOYEE, $subject->fresh()->role);
        $this->assertFalse((bool) $second->is_primary);
        $this->assertNull($second->active_primary_user_id);
    }

    public function test_master_admin_cannot_be_given_another_role_or_direct_permission(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'access_control_managed' => false]);
        $authorization = app(\App\Services\AuthorizationService::class);

        try {
            $authorization->assignRole($admin, $admin, 'employee', 'global');
            $this->fail('Master admin role assignment should be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertFalse($admin->fresh()->access_control_managed);
        $this->assertTrue($authorization->allows($admin->fresh(), 'access.manage'));
    }

    public function test_legacy_revoke_cannot_end_a_primary_responsibility(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        $assignment = app(StaffLifecycleService::class)->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس اجرایی');

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(\App\Services\AuthorizationService::class)->revokeRoleAssignment($actor, $assignment->id);
    }

    public function test_legacy_revoke_ends_secondary_assignment_without_deleting_history(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        app(StaffLifecycleService::class)->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس اجرایی');
        $assignment = app(\App\Services\AuthorizationService::class)->assignRole($actor, $subject, 'employee', 'own');

        app(\App\Services\AuthorizationService::class)->revokeRoleAssignment($actor, $assignment->id);

        $this->assertDatabaseHas('role_assignments', [
            'id' => $assignment->id,
            'is_primary' => false,
        ]);
        $this->assertNotNull(DB::table('role_assignments')->where('id', $assignment->id)->value('ended_at'));
    }

    public function test_master_admin_cannot_receive_secondary_responsibility(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->expectException(ValidationException::class);
        app(StaffLifecycleService::class)->addSecondaryResponsibility($actor, $subject, 'employee', 'کارشناس');
    }

    public function test_primary_responsibility_of_master_admin_cannot_be_changed(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->expectException(ValidationException::class);
        app(StaffLifecycleService::class)->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس اجرایی');
    }

    public function test_admin_role_cannot_be_assigned_through_regular_responsibility_endpoints(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);

        $this->expectException(ValidationException::class);
        app(StaffLifecycleService::class)->setPrimaryResponsibility($actor, $subject, 'admin', 'مدیر اصلی');
    }

    public function test_senior_manager_title_variants_are_treated_as_the_same_post_family(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'employee']);
        $service = app(StaffLifecycleService::class);
        $service->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس');
        $service->addSecondaryResponsibility($actor, $subject, 'organization_manager', 'مدیر ارشد فروش');

        $this->expectException(ValidationException::class);
        $service->addSecondaryResponsibility($actor, $subject, 'employee', 'مدیر ارشد آموزش');
    }

    public function test_backfill_command_is_dry_run_by_default_and_preserves_legacy_role(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'access_control_managed' => false]);

        $this->artisan('farast:backfill-primary-responsibilities')->assertExitCode(0);
        $this->assertDatabaseMissing('role_assignments', ['user_id' => $user->id, 'is_primary' => true]);

        $this->artisan('farast:backfill-primary-responsibilities', ['--apply' => true])->assertExitCode(0);
        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $user->id,
            'is_primary' => true,
            'active_primary_user_id' => $user->id,
            'title' => 'کارشناس اجرایی',
        ]);
        $this->assertSame(User::ROLE_EMPLOYEE, $user->fresh()->role);
    }

    public function test_backfill_skips_team_supervisor_without_an_organization_backed_team(): void
    {
        User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => User::ROLE_TEAM_SUPERVISOR, 'access_control_managed' => false]);

        $this->artisan('farast:backfill-primary-responsibilities')->assertExitCode(0);
        $this->artisan('farast:backfill-primary-responsibilities', ['--apply' => true])->assertExitCode(0);

        $this->assertDatabaseMissing('role_assignments', ['user_id' => $subject->id, 'is_primary' => true]);
    }

    public function test_backfill_replaces_expired_primary_without_losing_its_history(): void
    {
        $subject = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'access_control_managed' => false]);
        $roleId = DB::table('roles')->where('key', 'employee')->value('id');
        $expiredAt = now()->subDay();
        $oldAssignmentId = DB::table('role_assignments')->insertGetId([
            'user_id' => $subject->id,
            'role_id' => $roleId,
            'scope' => 'own',
            'starts_at' => now()->subDays(3),
            'expires_at' => $expiredAt,
            'is_primary' => true,
            'active_primary_user_id' => $subject->id,
            'title' => 'مسئولیت منقضی',
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ]);

        $this->artisan('farast:backfill-primary-responsibilities', ['--apply' => true])->assertExitCode(0);

        $this->assertDatabaseHas('role_assignments', [
            'id' => $oldAssignmentId,
            'is_primary' => false,
            'active_primary_user_id' => null,
            'ended_at' => $expiredAt,
        ]);
        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $subject->id,
            'is_primary' => true,
            'active_primary_user_id' => $subject->id,
            'ended_at' => null,
        ]);
    }

    public function test_managed_account_gets_no_access_primary_without_losing_explicit_direct_grants(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'access_control_managed' => true]);
        app(\App\Services\AuthorizationService::class)->grantDirectPermission($actor, $subject, 'documents.view', 'allow', 'own');

        $this->artisan('farast:backfill-primary-responsibilities', ['--apply' => true])->assertExitCode(0);

        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $subject->id,
            'is_primary' => true,
            'title' => 'نیازمند تعیین مسئولیت',
        ]);
        $this->assertTrue(app(\App\Services\AuthorizationService::class)->allows($subject->fresh(), 'documents.view'));
        $this->assertFalse(app(\App\Services\AuthorizationService::class)->allows($subject->fresh(), 'billing.manage'));
    }

    public function test_backfill_promotes_existing_secondary_assignment_without_replacing_its_role(): void
    {
        $subject = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'access_control_managed' => true]);
        $roleId = DB::table('roles')->where('key', 'employee')->value('id');
        $assignmentId = DB::table('role_assignments')->insertGetId([
            'user_id' => $subject->id,
            'role_id' => $roleId,
            'scope' => 'own',
            'is_primary' => false,
            'active_primary_user_id' => null,
            'title' => 'کارشناس',
            'starts_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('farast:backfill-primary-responsibilities', ['--apply' => true])->assertExitCode(0);

        $this->assertDatabaseHas('role_assignments', [
            'id' => $assignmentId,
            'is_primary' => true,
            'active_primary_user_id' => $subject->id,
            'role_id' => $roleId,
        ]);
    }

    public function test_legacy_role_dropdown_to_customer_uses_full_dismissal_lifecycle(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $now = now();
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'سازمان عملیات',
            'slug' => 'operations-org',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $teamId = DB::table('teams')->insertGetId([
            'organization_id' => $organizationId,
            'name' => 'تیم عملیات',
            'slug' => 'operations-team',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $subject = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'organization_id' => $organizationId]);
        $lifecycle = app(StaffLifecycleService::class);
        $lifecycle->setPrimaryResponsibility($actor, $subject, 'team_supervisor', 'سرپرست تیم عملیات', 'team', $organizationId, $teamId);
        $lifecycle->addSecondaryResponsibility($actor, $subject, 'observer', 'ناظر');
        $department = $lifecycle->createDepartment($actor, 'عملیات', 'operations');
        $lifecycle->setDepartmentMembership($actor, $subject, $department->id, true);
        app(\App\Services\AuthorizationService::class)->grantDirectPermission($actor, $subject, 'documents.view', 'allow', 'own');

        $response = $this->actingAs($actor)
            ->from('/admin/users')
            ->post(route('admin.users.role', $subject), ['role' => 'user']);

        $response->assertRedirect('/admin/users');
        $this->assertSame('user', $subject->fresh()->role);
        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $subject->id,
            'role_id' => DB::table('roles')->where('key', 'user')->value('id'),
            'is_primary' => true,
            'ended_at' => null,
        ]);
        $this->assertNotNull(DB::table('role_assignments')->where('user_id', $subject->id)->where('role_id', DB::table('roles')->where('key', 'team_supervisor')->value('id'))->value('ended_at'));
        $this->assertNotNull(DB::table('user_permission_grants')->where('user_id', $subject->id)->value('expires_at'));
        $this->assertNotNull(DB::table('department_user')->where('user_id', $subject->id)->value('left_at'));
        $this->assertDatabaseMissing('team_user', ['user_id' => $subject->id]);
        $this->assertNull(DB::table('teams')->where('id', $teamId)->value('supervisor_id'));
    }

    public function test_staff_lifecycle_html_form_returns_to_the_user_directory(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);

        $response = $this->actingAs($actor)
            ->from('/admin/users')
            ->post(route('admin.access-control.users.responsibility.primary', $subject), [
                'role_key' => 'employee',
                'title' => 'کارشناس اجرایی',
                'scope' => 'own',
            ]);

        $response->assertRedirect('/admin/users');
        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $subject->id,
            'is_primary' => true,
            'title' => 'کارشناس اجرایی',
        ]);
    }

    public function test_backfill_preserves_master_admin_as_protected_legacy_system_identity(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'access_control_managed' => false]);

        $this->artisan('farast:backfill-primary-responsibilities', ['--apply' => true])->assertExitCode(0);

        $this->assertDatabaseMissing('role_assignments', ['user_id' => $admin->id]);
        $authorization = app(\App\Services\AuthorizationService::class);
        $this->assertTrue($authorization->allows($admin->fresh(), 'access.manage'));
        $this->assertSame('global', $authorization->effectiveScope($admin->fresh()));
    }

    public function test_non_authorizing_responsibility_role_cannot_be_primary(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'employee']);
        try {
            app(StaffLifecycleService::class)->setPrimaryResponsibility($actor, $subject, 'responsibility', 'مسئولیت نمایشی');
            $this->fail('A non-authorizing secondary responsibility role cannot be used as a primary role.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('role_assignments', ['user_id' => $subject->id]);
        }
    }

    public function test_customer_cannot_receive_secondary_responsibility_without_a_staff_primary(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'user']);
        try {
            app(StaffLifecycleService::class)->addSecondaryResponsibility($actor, $subject, 'employee', 'مسئولیت فرعی');
            $this->fail('A customer must first be provisioned as staff with a primary responsibility.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('role_assignments', ['user_id' => $subject->id]);
        }
    }

    public function test_a_user_cannot_hold_two_active_senior_manager_posts(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'employee']);
        $service = app(StaffLifecycleService::class);
        $service->setPrimaryResponsibility($actor, $subject, 'employee', 'کارشناس');
        $service->addSecondaryResponsibility($actor, $subject, 'organization_manager', 'مدیر ارشد');

        $this->expectException(ValidationException::class);
        $service->setPrimaryResponsibility($actor, $subject, 'organization_manager', 'مدیر ارشد');
    }

    public function test_customer_with_a_valid_custom_primary_role_can_receive_secondary_responsibility(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create(['role' => User::ROLE_USER]);
        app(AuthorizationService::class)->createRole($actor, 'promoted_custom_staff', 'Promoted custom staff', []);

        $service = app(StaffLifecycleService::class);
        $service->setPrimaryResponsibility($actor, $customer, 'promoted_custom_staff', 'کارشناس ارتقایافته', 'own');
        $this->assertSame(User::ROLE_USER, $customer->fresh()->role);
        $this->assertFalse(app(AuthorizationService::class)->isOrdinaryCustomer($customer->fresh()));

        $secondary = $service->addSecondaryResponsibility(
            $actor,
            $customer->fresh(),
            'responsibility',
            'مدیر ارشد عملیات',
            'own'
        );

        $this->assertFalse((bool) $secondary->is_primary);
        $responsibilityRoleId = (int) DB::table('roles')->where('key', 'responsibility')->value('id');
        $this->assertDatabaseHas('role_assignments', [
            'id' => $secondary->id,
            'user_id' => $customer->id,
            'role_id' => $responsibilityRoleId,
        ]);
    }

    public function test_customer_cannot_receive_secondary_responsibility_even_after_customer_role_backfill(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create(['role' => User::ROLE_USER]);

        $this->artisan('farast:backfill-primary-responsibilities', ['--apply' => true])->assertExitCode(0);
        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $customer->id,
            'is_primary' => true,
        ]);

        $this->expectException(ValidationException::class);
        app(StaffLifecycleService::class)->addSecondaryResponsibility($actor, $customer, 'employee', 'مسئولیت فرعی');
    }

    public function test_backfill_does_not_promote_non_authorizing_responsibility_role_to_primary(): void
    {
        $subject = User::factory()->create(['role' => 'employee']);
        $responsibilityRoleId = (int) DB::table('roles')->where('key', 'responsibility')->value('id');
        $employeeRoleId = (int) DB::table('roles')->where('key', 'employee')->value('id');

        $secondaryId = DB::table('role_assignments')->insertGetId([
            'user_id' => $subject->id,
            'role_id' => $responsibilityRoleId,
            'scope' => 'own',
            'assigned_by' => null,
            'is_primary' => false,
            'active_primary_user_id' => null,
            'title' => 'مسئولیت نمایشی قدیمی',
            'starts_at' => now()->subMinute(),
            'expires_at' => null,
            'ended_at' => null,
            'created_at' => now()->subMinute(),
            'updated_at' => now(),
        ]);

        $this->artisan('farast:backfill-primary-responsibilities', ['--apply' => true])->assertExitCode(0);

        $primary = DB::table('role_assignments')->where('user_id', $subject->id)->where('is_primary', true)->first();
        $this->assertNotNull($primary);
        $this->assertSame($employeeRoleId, (int) $primary->role_id);
        $this->assertDatabaseHas('role_assignments', ['id' => $secondaryId, 'is_primary' => false, 'ended_at' => null]);
    }

    public function test_custom_primary_role_uses_managed_access_and_cannot_fall_back_to_legacy_permissions(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'employee']);
        app(AuthorizationService::class)->syncDefaults();

        $employeeRoleId = (int) DB::table('roles')->where('key', 'employee')->value('id');
        $documentsViewPermissionId = (int) DB::table('permissions')->where('key', 'documents.view')->value('id');
        $this->assertDatabaseHas('role_permissions', [
            'role' => 'employee',
            'permission_id' => $documentsViewPermissionId,
        ]);

        DB::table('roles')->insertGetId([
            'key' => 'custom_limited_primary',
            'name' => 'نقش سفارشی محدود',
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assignment = app(StaffLifecycleService::class)->setPrimaryResponsibility(
            $actor,
            $subject,
            'custom_limited_primary',
            'نقش سفارشی محدود'
        );

        $this->assertTrue((bool) $subject->fresh()->access_control_managed);
        $this->assertSame('employee', $subject->fresh()->role);

        DB::table('role_assignments')->where('id', $assignment->id)->update(['expires_at' => now()->subMinute()]);
        $authorization = app(AuthorizationService::class);
        $this->assertFalse($authorization->allows($subject->fresh(), 'documents.view'));
    }

    public function test_configured_senior_role_cannot_be_assigned_twice_without_a_title_prefix(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => 'employee']);
        $service = app(StaffLifecycleService::class);
        $service->setPrimaryResponsibility($actor, $subject, 'organization_manager', 'مدیر سازمان');

        $this->expectException(ValidationException::class);
        $service->addSecondaryResponsibility($actor, $subject, 'organization_manager', 'مسئول سازمان');
    }

    public function test_custom_senior_primary_responsibility_cannot_bypass_governance_proposals(): void
    {
        $root = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $senior = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $target = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();
        $authorization->createRole($root, 'custom_senior_manager', 'مدیر ارشد سفارشی', ['access.manage']);
        app(StaffLifecycleService::class)->setPrimaryResponsibility(
            $root,
            $senior,
            'custom_senior_manager',
            'مدیر ارشد عملیات',
            'global'
        );

        $senior = $senior->fresh();
        $governance = app(GovernanceService::class);
        $this->assertTrue($governance->isSenior($senior));

        $proposalId = $governance->propose($senior, 'assign_role', $target->id, [
            'role_key' => 'employee',
            'scope' => 'own',
        ]);
        $this->assertDatabaseHas('access_change_proposals', [
            'id' => $proposalId,
            'proposed_by' => $senior->id,
            'status' => 'pending',
        ]);

        try {
            app(StaffLifecycleService::class)->createDepartment($senior, 'واحد آزمایشی', 'test-unit', null);
            $this->fail('A senior manager must not apply personnel changes directly.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }



    public function test_ordinary_customer_cannot_receive_direct_access_management_permission(): void
    {
        $root = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create(['role' => User::ROLE_USER]);
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        try {
            $authorization->grantDirectPermission($root, $customer, 'access.manage', 'allow', 'global');
            $this->fail('An ordinary customer must receive a primary staff responsibility before access management.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('permission', $exception->errors());
        }

        $this->assertFalse($authorization->allows($customer->fresh(), 'access.manage'));
    }

    public function test_governance_secondary_senior_post_uses_the_designation_role_and_proposal_only_access(): void
    {
        $root = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $lifecycle = app(StaffLifecycleService::class);
        $lifecycle->setPrimaryResponsibility($root, $employee, User::ROLE_EMPLOYEE, 'کارشناس اجرایی', 'own');
        $governance = app(GovernanceService::class);
        $governance->addSecondary($root, $employee, 'مدیر ارشد عملیات', null, true);

        $employee = $employee->fresh();
        $this->assertTrue($authorization->isSeniorManager($employee));
        $this->assertTrue($governance->canAccessPanel($employee));
        $this->assertFalse($authorization->allows($employee, 'access.manage'));
        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $employee->id,
            'is_primary' => false,
            'title' => 'مدیر ارشد عملیات',
            'role_id' => DB::table('roles')->where('key', 'senior_manager')->value('id'),
        ]);

        $target = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $proposalId = $governance->propose($employee, 'assign_role', $target->id, [
            'role_key' => User::ROLE_EMPLOYEE,
            'scope' => 'own',
        ]);
        $this->assertDatabaseHas('access_change_proposals', [
            'id' => $proposalId,
            'proposed_by' => $employee->id,
            'status' => 'pending',
        ]);
    }

    public function test_custom_secondary_senior_responsibility_cannot_bypass_governance_proposals(): void
    {
        $root = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $senior = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $target = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();
        $authorization->createRole($root, 'secondary_senior_manager', 'مدیر ارشد فرعی', ['access.manage']);
        $lifecycle = app(StaffLifecycleService::class);
        $lifecycle->setPrimaryResponsibility($root, $senior, 'employee', 'کارشناس اجرایی', 'global');
        $lifecycle->addSecondaryResponsibility($root, $senior, 'secondary_senior_manager', 'مدیر ارشد عملیات', 'global');

        $senior = $senior->fresh();
        $governance = app(GovernanceService::class);
        $this->assertTrue($governance->isSenior($senior));
        $this->assertFalse($authorization->allows($senior, 'access.manage'), 'A secondary responsibility may use proposal-only governance but must not grant independent role permissions.');
        $this->assertFalse($authorization->allowsWithinEffectiveScope($senior, 'access.manage'));

        $proposalId = $governance->propose($senior, 'assign_role', $target->id, [
            'role_key' => 'employee',
            'scope' => 'own',
        ]);
        $this->assertDatabaseHas('access_change_proposals', [
            'id' => $proposalId,
            'proposed_by' => $senior->id,
            'status' => 'pending',
        ]);

        try {
            $lifecycle->createDepartment($senior, 'واحد آزمایشی دوم', 'test-unit-two', null);
            $this->fail('A secondary senior manager must not apply personnel changes directly.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_senior_manager_role_key_requires_governance_even_without_a_title_prefix(): void
    {
        $root = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $senior = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();
        app(StaffLifecycleService::class)->setPrimaryResponsibility(
            $root,
            $senior,
            'senior_manager',
            'مسئول سازمانی',
            'global'
        );

        $senior = $senior->fresh();
        $governance = app(GovernanceService::class);
        $this->assertTrue($governance->isSenior($senior));
        $this->assertTrue($governance->requiresApproval($senior));

        try {
            app(StaffLifecycleService::class)->createDepartment($senior, 'واحد چهارم', 'test-unit-four', null);
            $this->fail('A senior_manager role key must not apply personnel changes directly.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }


    public function test_legacy_secondary_senior_slot_is_upgraded_to_the_designation_role_without_deleting_history(): void
    {
        $root = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $responsibilityRoleId = (int) DB::table('roles')->where('key', 'responsibility')->value('id');
        $seniorRoleId = (int) DB::table('roles')->where('key', 'senior_manager')->value('id');
        $createdAt = now()->subDay();

        $legacyId = DB::table('user_responsibilities')->insertGetId([
            'user_id' => $employee->id,
            'department_id' => null,
            'title' => 'مدیر ارشد عملیات',
            'kind' => 'secondary',
            'primary_slot' => null,
            'senior_slot' => 1,
            'assigned_by' => $root->id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
            'archived_at' => now(),
        ]);

        $assignmentId = DB::table('role_assignments')->insertGetId([
            'user_id' => $employee->id,
            'role_id' => $responsibilityRoleId,
            'scope' => 'own',
            'organization_id' => null,
            'team_id' => null,
            'assigned_by' => $root->id,
            'starts_at' => $createdAt,
            'expires_at' => null,
            'is_primary' => false,
            'active_primary_user_id' => null,
            'title' => 'مدیر ارشد عملیات',
            'department_id' => null,
            'ended_at' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        $migration = require database_path('migrations/2026_12_12_000009_upgrade_legacy_senior_designation_roles.php');
        $migration->up();

        $this->assertSame($seniorRoleId, (int) DB::table('role_assignments')->where('id', $assignmentId)->value('role_id'));
        $this->assertTrue($authorization->isSeniorManager($employee->fresh()));
        $this->assertDatabaseHas('user_responsibilities', [
            'id' => $legacyId,
            'user_id' => $employee->id,
        ]);
        $this->assertNotNull(DB::table('user_responsibilities')->where('id', $legacyId)->value('archived_at'));
    }



    public function test_dismissal_archives_team_membership_before_removing_current_membership(): void
    {
        $actor = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $subject = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'سازمان تیمی',
            'slug' => 'team-membership-history-org',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $teamId = DB::table('teams')->insertGetId([
            'organization_id' => $organizationId,
            'name' => 'تیم عملیاتی',
            'slug' => 'team-membership-history-team',
            'supervisor_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(\App\Services\StaffLifecycleService::class)->setPrimaryResponsibility(
            $actor,
            $subject,
            'employee',
            'کارشناس تیم',
            'team',
            $organizationId,
            $teamId,
        );
        $membership = DB::table('team_user')->where('team_id', $teamId)->where('user_id', $subject->id)->first();
        $this->assertNotNull($membership);

        app(\App\Services\StaffLifecycleService::class)->dismissToCustomer($actor, $subject);

        $this->assertDatabaseMissing('team_user', ['team_id' => $teamId, 'user_id' => $subject->id]);
        $history = DB::table('team_membership_history')
            ->where('team_id', $teamId)
            ->where('user_id', $subject->id)
            ->first();
        $this->assertNotNull($history);
        $this->assertSame((int) $membership->id, (int) $history->source_membership_id);
        $this->assertSame('employee', $history->team_role);
        $this->assertSame((int) $actor->id, (int) $history->ended_by);
        $this->assertSame('staff_dismissed_to_customer', $history->reason);
        $this->assertSame($membership->created_at, $history->joined_at);
        $this->assertNotNull($history->left_at);
    }

}
