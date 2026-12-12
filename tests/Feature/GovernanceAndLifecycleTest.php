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
        $this->assertSame(1, DB::table('user_responsibilities')->where('user_id', $person->id)->where('kind', 'primary')->count());
        $this->assertSame('کارشناس ارشد', DB::table('user_responsibilities')->where('user_id', $person->id)->where('kind', 'primary')->value('title'));

        $g->addSecondary($admin, $person, 'پشتیبانی', null, true);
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


    public function test_senior_responsibility_slot_grants_and_revokes_governance_status(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $person = User::factory()->create(['role' => 'user']);
        $governance = app(GovernanceService::class);

        $responsibilityId = $governance->addSecondary($admin, $person, 'مدیر ارشد عملیات', null, true);

        $this->assertTrue($governance->isSenior($person));
        $this->assertTrue($governance->requiresApproval($person));
        $this->assertTrue($governance->canAccessPanel($person));

        $governance->removeSecondary($admin, $responsibilityId);

        $this->assertFalse($governance->isSenior($person->fresh()));
        $this->assertFalse($governance->requiresApproval($person->fresh()));
        $this->assertFalse($governance->canAccessPanel($person->fresh()));
    }

    public function test_replacing_primary_responsibility_updates_senior_governance_status(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $person = User::factory()->create(['role' => User::ROLE_ORGANIZATION_MANAGER]);
        $governance = app(GovernanceService::class);

        $governance->setPrimary($admin, $person, 'مدیر ارشد واحد', null, true);
        $this->assertTrue($governance->isSenior($person));

        $governance->setPrimary($admin, $person, 'کارشناس واحد', null, false);
        $this->assertFalse($governance->isSenior($person->fresh()));
    }

    public function test_main_admin_never_becomes_a_senior_manager_from_responsibility_metadata(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $governance = app(GovernanceService::class);

        $governance->setPrimary($admin, $admin, 'مدیر ارشد', null, true);

        $this->assertFalse($governance->isSenior($admin->fresh()));
        $this->assertFalse($governance->requiresApproval($admin->fresh()));
    }


    public function test_legacy_senior_role_remains_supported_until_primary_responsibility_is_recorded(): void
    {
        $person = User::factory()->create(['role' => User::ROLE_ORGANIZATION_MANAGER]);
        $governance = app(GovernanceService::class);

        $this->assertTrue($governance->isSenior($person));
        $this->assertTrue($governance->requiresApproval($person));
    }

}
