<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountLifecycleService;
use App\Services\AuthorizationService;
use App\Services\GovernanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GovernanceAndLifecycleTest extends TestCase
{
    use RefreshDatabase;


    public function test_partial_role_update_preserves_existing_permissions(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();
        $authorization->createRole($admin, 'test_role', 'Test role', ['dashboard.view', 'users.view']);

        $this->actingAs($admin)
            ->patchJson(route('admin.access-control.roles.update', ['roleKey' => 'test_role']), [
                'name' => 'Updated test role',
                'is_active' => false,
            ])
            ->assertOk();

        $permissions = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role', 'test_role')
            ->orderBy('permissions.key')
            ->pluck('permissions.key')
            ->all();

        $this->assertSame(['dashboard.view', 'users.view'], $permissions);
        $this->assertDatabaseHas('roles', ['key' => 'test_role', 'name' => 'Updated test role', 'is_active' => 0]);
    }

    public function test_senior_manager_requires_approval_but_main_admin_and_others_do_not(): void
    {
        $g = app(GovernanceService::class);
        $this->assertTrue($g->requiresApproval(User::factory()->create(['role' => 'organization_manager'])));
        $this->assertFalse($g->requiresApproval(User::factory()->create(['role' => User::ROLE_ADMIN])));
        $this->assertFalse($g->requiresApproval(User::factory()->create(['role' => 'employee'])));
    }

    public function test_proposal_can_be_rejected_but_only_by_main_admin(): void
    {
        $g = app(GovernanceService::class);
        $senior = User::factory()->create(['role' => 'organization_manager']);
        $subject = User::factory()->create(['role' => 'employee']);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $id = $g->propose($senior, 'revoke_role', $subject->id, ['assignment_id' => 1]);
        $this->assertSame(1, $g->pendingProposals()->count());

        $g->rejectProposal($admin, $id, 'نیاز نیست');
        $this->assertSame(0, $g->pendingProposals()->count());
        $this->assertSame('rejected', DB::table('access_change_proposals')->where('id', $id)->value('status'));
    }

    public function test_senior_cannot_decide_proposals_or_open_admin_actions(): void
    {
        $senior = User::factory()->create(['role' => 'organization_manager']);
        $this->actingAs($senior)->get(route('governance.show'))->assertOk();
        $this->actingAs($senior)->post(route('governance.proposals.decide', ['id' => 1]), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($senior)->post(route('governance.accounts.act'), ['mobile' => '09120000000', 'action' => 'suspend', 'reason' => 'x'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'user']))->get(route('governance.show'))->assertForbidden();
    }

    public function test_department_proposed_by_senior_is_pending_until_main_admin_approves(): void
    {
        $g = app(GovernanceService::class);
        $senior = User::factory()->create(['role' => 'organization_manager']);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $id = $g->createDepartment($senior, 'فروش', null);
        $this->assertSame('pending', DB::table('departments')->where('id', $id)->value('status'));

        $g->decideDepartment($admin, $id, true);
        $this->assertSame('approved', DB::table('departments')->where('id', $id)->value('status'));

        $child = $g->createDepartment($admin, 'فروش آنلاین', $id);
        $this->assertSame('approved', DB::table('departments')->where('id', $child)->value('status'));
    }

    public function test_each_person_has_exactly_one_primary_and_cannot_hold_two_senior_posts(): void
    {
        $g = app(GovernanceService::class);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $person = User::factory()->create(['role' => 'employee']);

        $g->setPrimary($admin, $person, 'کارشناس', null, false);
        $g->setPrimary($admin, $person, 'کارشناس ارشد', null, false);
        $this->assertSame(1, DB::table('role_assignments')->where('user_id', $person->id)->where('is_primary', true)->whereNull('ended_at')->count());
        $this->assertSame('کارشناس ارشد', DB::table('role_assignments')->where('user_id', $person->id)->where('is_primary', true)->whereNull('ended_at')->value('title'));

        $secondaryId = $g->addSecondary($admin, $person, 'پشتیبانی', null, true);
        $this->assertSame('responsibility', DB::table('role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')->where('a.id', $secondaryId)->value('r.key'));
        $this->assertSame(0, DB::table('role_permissions')->where('role', 'responsibility')->count());
        $this->expectException(ValidationException::class);
        $g->addSecondary($admin, $person, 'مالی', null, true);
    }

    public function test_primary_responsibility_cannot_be_removed(): void
    {
        $g = app(GovernanceService::class);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $person = User::factory()->create(['role' => 'employee']);
        $id = $g->setPrimary($admin, $person, 'کارشناس', null, false);

        $this->expectException(ValidationException::class);
        $g->removeSecondary($admin, $id);
    }

    public function test_dismissal_returns_person_to_regular_customer_and_keeps_account(): void
    {
        $g = app(GovernanceService::class);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $person = User::factory()->create(['role' => 'employee']);
        $g->setPrimary($admin, $person, 'کارشناس', null, false);

        $g->dismiss($admin, $person, 'پایان همکاری');

        $this->assertSame('user', DB::table('users')->where('id', $person->id)->value('role'));
        $this->assertTrue(DB::table('role_assignments')->where('user_id', $person->id)->where('is_primary', false)->whereNotNull('ended_at')->exists());
        $this->assertSame('user', DB::table('role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')->where('a.user_id', $person->id)->where('a.is_primary', true)->whereNull('a.ended_at')->value('r.key'));
        $this->assertSame(0, DB::table('user_responsibilities')->where('user_id', $person->id)->count());
        $this->assertDatabaseHas('users', ['id' => $person->id]);
    }

    public function test_suspend_blocks_and_reinstate_restores(): void
    {
        $l = app(AccountLifecycleService::class);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $person = User::factory()->create(['role' => 'user']);

        $l->suspend($admin, $person, 'تخلف');
        $this->assertSame('suspended', DB::table('users')->where('id', $person->id)->value('account_status'));
        $this->assertTrue((bool) DB::table('users')->where('id', $person->id)->value('is_blocked'));

        $l->reinstate($admin, $person);
        $this->assertSame('active', DB::table('users')->where('id', $person->id)->value('account_status'));
        $this->assertFalse((bool) DB::table('users')->where('id', $person->id)->value('is_blocked'));
    }

    public function test_deletion_is_recoverable_held_by_debt_and_finalized_offline_without_destroying_data(): void
    {
        $l = app(AccountLifecycleService::class);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $person = User::factory()->create(['role' => 'user']);

        $l->requestDeletion($admin, $person, 'درخواست کاربر');
        $l->placeDeletionHold($admin, $person, 'بدهی باز');
        DB::table('users')->where('id', $person->id)->update(['deletion_effective_at' => now()->subDay()]);

        $this->assertSame(0, $l->finalizeDue(), 'با بدهی باز نباید حذف نهایی شود');

        $l->releaseDeletionHold($admin, $person);
        $this->assertSame(1, $l->finalizeDue());
        $this->assertSame('deleted_offline', DB::table('users')->where('id', $person->id)->value('account_status'));
        $this->assertDatabaseHas('users', ['id' => $person->id]); // داده امحا نشده

        try {
            $l->placeDeletionHold($admin, $person, 'توقف دیرهنگام');
            $this->fail('A deletion hold must not be accepted after offline finalization.');
        } catch (ValidationException) {
            $this->assertSame('deleted_offline', DB::table('users')->where('id', $person->id)->value('account_status'));
        }

        $l->reinstate($admin, $person);
        $this->assertSame('active', DB::table('users')->where('id', $person->id)->value('account_status'));
    }

    public function test_main_admin_account_cannot_be_suspended_or_dismissed_as_last_admin(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $other = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->expectException(ValidationException::class);
        app(AccountLifecycleService::class)->suspend($admin, $other, 'x');
    }
    public function test_lifecycle_does_not_clear_a_preexisting_security_block(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $blocked = User::factory()->create(['role' => 'user', 'is_blocked' => true]);

        try {
            app(AccountLifecycleService::class)->suspend($admin, $blocked, 'بررسی امنیتی');
            $this->fail('A pre-existing security block must not be overwritten by account suspension.');
        } catch (ValidationException) {
            $this->assertTrue((bool) DB::table('users')->where('id', $blocked->id)->value('is_blocked'));
            $this->assertSame('active', DB::table('users')->where('id', $blocked->id)->value('account_status'));
        }
    }

    public function test_cancelling_admin_deletion_restores_the_original_block_state(): void
    {
        $lifecycle = app(AccountLifecycleService::class);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $person = User::factory()->create(['role' => 'user', 'is_blocked' => false]);

        $lifecycle->requestDeletion($admin, $person, 'درخواست مدیر');
        $this->assertTrue((bool) DB::table('users')->where('id', $person->id)->value('is_blocked'));

        $lifecycle->cancelDeletion($admin, $person);

        $this->assertFalse((bool) DB::table('users')->where('id', $person->id)->value('is_blocked'));
        $this->assertNull(DB::table('users')->where('id', $person->id)->value('blocked_before_lifecycle'));
    }

    public function test_senior_approval_requirement_fails_closed_when_proposal_table_is_missing(): void
    {
        $senior = User::factory()->create(['role' => 'organization_manager']);
        \Illuminate\Support\Facades\Schema::dropIfExists('access_change_proposals');

        $governance = app(GovernanceService::class);
        $this->assertTrue($governance->requiresApproval($senior));

        try {
            $governance->propose($senior, 'assign_role', 10, ['role_key' => 'employee']);
            $this->fail('A missing proposal table must block the operation rather than permit direct access changes.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }
    }


    public function test_legacy_responsibilities_are_migrated_to_the_canonical_assignment_ledger(): void
    {
        $person = User::factory()->create(['role' => 'employee']);
        $departmentId = (int) DB::table('departments')->insertGetId([
            'name' => 'آرشیو آزمون',
            'key' => 'archive-test-'.bin2hex(random_bytes(3)),
            'organization_id' => null,
            'status' => 'approved',
            'proposed_by' => null,
            'approved_by' => null,
            'approved_at' => now(),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $legacyId = (int) DB::table('user_responsibilities')->insertGetId([
            'user_id' => $person->id,
            'department_id' => $departmentId,
            'title' => 'مدیر ارشد عملیات',
            'kind' => 'primary',
            'primary_slot' => 1,
            'senior_slot' => 1,
            'assigned_by' => null,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $migration = require database_path('migrations/2026_12_12_000008_reconcile_governance_responsibility_records.php');
        $migration->up();

        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $person->id,
            'department_id' => $departmentId,
            'title' => 'مدیر ارشد عملیات',
            'is_primary' => true,
            'active_primary_user_id' => $person->id,
        ]);
        $this->assertNotNull(DB::table('user_responsibilities')->where('id', $legacyId)->value('archived_at'));
        $this->assertSame(1, DB::table('role_assignments')->where('user_id', $person->id)->where('is_primary', true)->whereNull('ended_at')->count());
    }

    public function test_department_table_contains_both_governance_and_staff_lifecycle_fields(): void
    {
        foreach (['parent_id', 'name', 'key', 'organization_id', 'status', 'proposed_by', 'approved_by', 'approved_at', 'is_active'] as $column) {
            $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('departments', $column), 'Missing departments.'.$column);
        }
    }

    public function test_senior_manager_cannot_bypass_governance_for_direct_staff_responsibility_changes(): void
    {
        $senior = User::factory()->create(['role' => 'organization_manager']);
        $person = User::factory()->create(['role' => 'employee']);

        try {
            app(\App\Services\StaffLifecycleService::class)->setPrimaryResponsibility($senior, $person, 'employee', 'کارشناس');
            $this->fail('Senior managers must submit personnel/access changes for main-admin approval.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            $this->assertDatabaseMissing('role_assignments', ['user_id' => $person->id]);
        }
    }


    public function test_primary_senior_responsibility_grants_governance_but_secondary_or_expired_post_does_not(): void
    {
        $subject = User::factory()->create(['role' => 'employee']);
        app(AuthorizationService::class)->syncDefaults();
        $employeeRoleId = (int) DB::table('roles')->where('key', 'employee')->value('id');
        $governance = app(GovernanceService::class);

        $assignmentId = DB::table('role_assignments')->insertGetId([
            'user_id' => $subject->id,
            'role_id' => $employeeRoleId,
            'scope' => 'own',
            'assigned_by' => null,
            'is_primary' => false,
            'active_primary_user_id' => null,
            'title' => 'مدیر ارشد واحد',
            'starts_at' => now()->subMinute(),
            'expires_at' => null,
            'ended_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($governance->isSenior($subject));
        $this->assertFalse($governance->requiresApproval($subject));

        DB::table('role_assignments')->where('id', $assignmentId)->update([
            'is_primary' => true,
            'active_primary_user_id' => $subject->id,
        ]);
        $this->assertTrue($governance->isSenior($subject));
        $this->assertTrue($governance->requiresApproval($subject));
        $this->assertTrue($governance->canAccessPanel($subject));

        DB::table('role_assignments')->where('id', $assignmentId)->update(['expires_at' => now()->subMinute()]);
        $this->assertFalse($governance->isSenior($subject));
        $this->assertFalse($governance->requiresApproval($subject));
    }


    public function test_senior_can_submit_role_change_proposal_and_main_admin_can_approve_it(): void
    {
        app(AuthorizationService::class)->syncDefaults();
        $senior = User::factory()->create(['role' => User::ROLE_ORGANIZATION_MANAGER]);
        $subject = User::factory()->create(['role' => 'employee']);
        $roleId = (int) DB::table('roles')->where('key', 'employee')->value('id');

        $this->actingAs($senior)
            ->from(route('governance.show'))
            ->post(route('governance.access.propose'), [
                'action' => 'assign_role',
                'mobile' => $subject->mobile,
                'role_key' => 'employee',
                'scope' => 'own',
                'note' => 'درخواست نقش برای پوشش مسئولیت مشخص',
            ])
            ->assertRedirect(route('governance.show'))
            ->assertSessionHas('status');

        $proposal = DB::table('access_change_proposals')->where('proposed_by', $senior->id)->where('action', 'assign_role')->first();
        $this->assertNotNull($proposal);
        $this->assertSame('pending', $proposal->status);
        $this->assertSame($subject->id, (int) $proposal->subject_user_id);
        $this->assertDatabaseMissing('role_assignments', [
            'user_id' => $subject->id,
            'role_id' => $roleId,
        ]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        app(GovernanceService::class)->approveProposal($admin, (int) $proposal->id, 'تأیید شد');

        $this->assertDatabaseHas('role_assignments', [
            'user_id' => $subject->id,
            'role_id' => $roleId,
            'scope' => 'own',
        ]);
        $this->assertDatabaseHas('access_change_proposals', ['id' => $proposal->id, 'status' => 'approved']);
    }

    public function test_non_senior_cannot_submit_access_change_proposal(): void
    {
        app(AuthorizationService::class)->syncDefaults();
        $employee = User::factory()->create(['role' => 'employee']);
        $subject = User::factory()->create(['role' => 'employee']);

        $this->actingAs($employee)->post(route('governance.access.propose'), [
            'action' => 'assign_role',
            'mobile' => $subject->mobile,
            'role_key' => 'employee',
            'scope' => 'own',
        ])->assertForbidden();

        $this->assertDatabaseMissing('access_change_proposals', ['proposed_by' => $employee->id]);
    }

    public function test_senior_role_definition_changes_require_main_admin_approval(): void
    {
        app(AuthorizationService::class)->syncDefaults();
        $accessPermissionId = (int) DB::table('permissions')->where('key', 'access.manage')->value('id');
        DB::table('role_permissions')->insertOrIgnore([
            'role' => 'organization_manager',
            'permission_id' => $accessPermissionId,
        ]);

        $senior = User::factory()->create(['role' => 'organization_manager']);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $create = $this->actingAs($senior)->postJson(route('admin.access-control.roles.store'), [
            'key' => 'governed_role',
            'name' => 'نقش پیشنهادی',
            'permissions' => ['documents.view'],
        ])->assertAccepted();

        $createProposalId = (int) $create->json('proposal_id');
        $this->assertDatabaseMissing('roles', ['key' => 'governed_role']);
        $this->assertDatabaseHas('access_change_proposals', [
            'id' => $createProposalId,
            'action' => 'create_role',
            'status' => 'pending',
        ]);

        $this->actingAs($admin)
            ->post(route('governance.proposals.decide', ['id' => $createProposalId]), ['decision' => 'approve'])
            ->assertRedirect();
        $this->assertDatabaseHas('roles', ['key' => 'governed_role', 'name' => 'نقش پیشنهادی']);

        $update = $this->actingAs($senior)->patchJson(route('admin.access-control.roles.update', ['roleKey' => 'governed_role']), [
            'name' => 'نقش ویرایش‌شده',
            'permissions' => ['documents.view', 'reports.view'],
            'is_active' => true,
        ])->assertAccepted();

        $updateProposalId = (int) $update->json('proposal_id');
        $this->assertDatabaseHas('access_change_proposals', [
            'id' => $updateProposalId,
            'action' => 'update_role',
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('roles', ['key' => 'governed_role', 'name' => 'نقش پیشنهادی']);

        $this->actingAs($admin)
            ->post(route('governance.proposals.decide', ['id' => $updateProposalId]), ['decision' => 'approve'])
            ->assertRedirect();
        $this->assertDatabaseHas('roles', ['key' => 'governed_role', 'name' => 'نقش ویرایش‌شده']);
    }

}
