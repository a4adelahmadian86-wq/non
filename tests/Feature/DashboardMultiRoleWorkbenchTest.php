<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DashboardWorkbenchService;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardMultiRoleWorkbenchTest extends TestCase
{
    use RefreshDatabase;

    private function createRole(string $key, string $name): int
    {
        return (int) DB::table('roles')->insertGetId([
            'key' => $key,
            'name' => $name,
            'is_system' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function assignRole(User $user, int $roleId, ?\DateTimeInterface $expiresAt = null, bool $primary = false): void
    {
        DB::table('role_assignments')->insert([
            'user_id' => $user->id,
            'role_id' => $roleId,
            'scope' => 'own',
            'organization_id' => null,
            'team_id' => null,
            'assigned_by' => null,
            'is_primary' => $primary,
            'active_primary_user_id' => $primary ? $user->id : null,
            'starts_at' => now()->subMinute(),
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('users')->where('id', $user->id)->update([
            'access_control_managed' => true,
            'updated_at' => now(),
        ]);
        $user->refresh();
    }

    public function test_multiple_active_roles_combine_defaults_and_mandatory_items_before_user_preferences(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $user = User::factory()->create(['role' => 'user']);
        $instructorId = $this->createRole('custom_instructor', 'مدرس دوره');
        $supportId = $this->createRole('custom_support', 'کارشناس پشتیبانی');
        $this->assignRole($user, $instructorId, null, true);
        $this->assignRole($user, $supportId);

        $workbench = app(DashboardWorkbenchService::class);
        $this->assertContains('custom_instructor', $workbench->configurableRoles());
        $this->assertContains('custom_support', $workbench->configurableRoles());
        $this->assertSame('مدرس دوره', $workbench->roleLabel('custom_instructor'));
        $this->assertSame(['custom_instructor', 'custom_support'], $workbench->roleKeysFor($user));
        $this->assertTrue($workbench->canPersonalize($user));

        $workbench->saveRoleDefaults(
            $admin,
            'custom_instructor',
            ['workspace.overview', 'editor.start'],
            ['workspace.overview'],
        );
        $workbench->saveRoleDefaults(
            $admin,
            'custom_support',
            ['notifications.inbox', 'support.my'],
            ['support.my'],
        );

        $authorized = [
            'workspace.overview',
            'editor.start',
            'notifications.inbox',
            'support.my',
            'documents.mine',
        ];

        $this->assertSame(
            ['workspace.overview', 'editor.start', 'notifications.inbox', 'support.my'],
            $workbench->visibleKeys($user, $authorized),
        );

        $workbench->saveUserPreferences($user, $authorized, [
            'workspace.overview',
            'notifications.inbox',
            'documents.mine',
        ]);

        $this->assertSame(
            ['workspace.overview', 'notifications.inbox', 'support.my', 'documents.mine'],
            $workbench->visibleKeys($user->fresh(), $authorized),
        );
    }

    public function test_managed_user_with_only_expired_role_assignments_does_not_fall_back_to_legacy_role(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $expiredRoleId = $this->createRole('expired_dashboard_role', 'Expired dashboard role');
        $this->assignRole($user, $expiredRoleId, now()->subMinute());

        $workbench = app(DashboardWorkbenchService::class);

        $this->assertSame([], $workbench->roleKeysFor($user));
        $this->assertFalse($workbench->canPersonalize($user));
        $this->assertSame([], $workbench->visibleKeys($user, ['workspace.overview', 'notifications.inbox']));
    }

    public function test_managed_user_with_only_ended_role_assignments_does_not_restore_stale_dashboard_roles(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $endedRoleId = $this->createRole('ended_dashboard_role', 'Ended dashboard role');
        $this->assignRole($user, $endedRoleId);
        DB::table('role_assignments')
            ->where('user_id', $user->id)
            ->where('role_id', $endedRoleId)
            ->update(['ended_at' => now(), 'is_primary' => false, 'active_primary_user_id' => null]);

        $workbench = app(DashboardWorkbenchService::class);

        $this->assertSame([], $workbench->roleKeysFor($user->fresh()));
        $this->assertFalse($workbench->canPersonalize($user->fresh()));
        $this->assertSame([], $workbench->visibleKeys($user->fresh(), ['workspace.overview', 'notifications.inbox']));
    }

    public function test_legacy_secondary_staff_role_does_not_personalize_customer_workbench(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'access_control_managed' => true,
        ]);
        $customerRoleId = (int) DB::table('roles')->where('key', User::ROLE_USER)->value('id');
        $staffRoleId = $this->createRole('legacy_customer_dashboard_role', 'Legacy customer dashboard role');
        $now = now();

        DB::table('role_assignments')->insert([
            [
                'user_id' => $user->id,
                'role_id' => $customerRoleId,
                'scope' => 'own',
                'is_primary' => true,
                'active_primary_user_id' => $user->id,
                'starts_at' => $now->copy()->subMinute(),
                'expires_at' => null,
                'ended_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'user_id' => $user->id,
                'role_id' => $staffRoleId,
                'scope' => 'global',
                'is_primary' => false,
                'active_primary_user_id' => null,
                'starts_at' => $now->copy()->subMinute(),
                'expires_at' => null,
                'ended_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        $workbench = app(DashboardWorkbenchService::class);

        $this->assertSame([User::ROLE_USER], $workbench->roleKeysFor($user));
        $this->assertFalse($workbench->canPersonalize($user));
    }

    public function test_reserved_responsibility_roles_do_not_enable_personalization_or_role_defaults(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $unassignedId = (int) DB::table('roles')->where('key', 'unassigned')->value('id');
        $responsibilityId = (int) DB::table('roles')->where('key', 'responsibility')->value('id');
        $this->assertGreaterThan(0, $unassignedId);
        $this->assertGreaterThan(0, $responsibilityId);
        $this->assignRole($user, $unassignedId);
        $this->assignRole($user, $responsibilityId);

        $workbench = app(DashboardWorkbenchService::class);

        $this->assertSame([], $workbench->roleKeysFor($user));
        $this->assertFalse($workbench->canPersonalize($user));
        $this->assertNotContains('unassigned', $workbench->configurableRoles());
        $this->assertNotContains('responsibility', $workbench->configurableRoles());
    }

    public function test_legacy_single_role_keeps_existing_default_behavior(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $workbench = app(DashboardWorkbenchService::class);

        $this->assertSame([User::ROLE_EMPLOYEE], $workbench->roleKeysFor($user));
        $this->assertTrue($workbench->canPersonalize($user));
        $this->assertSame(
            ['workspace.overview', 'notifications.inbox'],
            $workbench->visibleKeys($user, ['workspace.overview', 'notifications.inbox']),
        );
    }

    public function test_long_custom_role_keys_can_have_workbench_defaults_without_schema_changes(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $roleKey = 'custom_'.str_repeat('long_role_', 8);
        $this->createRole($roleKey, 'Long custom role');

        $workbench = app(DashboardWorkbenchService::class);
        $this->assertContains($roleKey, $workbench->configurableRoles());

        $workbench->saveRoleDefaults($admin, $roleKey, ['workspace.overview'], ['workspace.overview']);

        $this->assertSame(['workspace.overview'], $workbench->roleProfile($roleKey)['enabled']);
        $this->assertSame(['workspace.overview'], $workbench->roleProfile($roleKey)['mandatory']);
    }


    public function test_unconfigured_secondary_role_does_not_widen_a_configured_multi_role_dashboard(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $user = User::factory()->create(['role' => 'user']);
        $configuredRoleId = $this->createRole('custom_configured_role', 'Configured role');
        $unconfiguredRoleId = $this->createRole('custom_unconfigured_role', 'Unconfigured role');
        $this->assignRole($user, $configuredRoleId, null, true);
        $this->assignRole($user, $unconfiguredRoleId);

        $workbench = app(DashboardWorkbenchService::class);
        $workbench->saveRoleDefaults($admin, 'custom_configured_role', ['workspace.overview'], []);

        $this->assertSame(
            ['workspace.overview'],
            $workbench->visibleKeys($user, ['workspace.overview', 'editor.start', 'notifications.inbox']),
        );
    }


    public function test_document_widgets_are_removed_from_workbench_when_documents_view_is_denied(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();
        $authorization->grantDirectPermission($admin, $user, 'documents.view', 'deny', 'own');

        $workbench = app(DashboardWorkbenchService::class);
        $widgetKeys = $workbench->widgetKeysFor($user);

        $this->assertNotContains('widget.documents', $widgetKeys);
        $this->assertNotContains('widget.library', $widgetKeys);
        $this->assertContains('widget.metrics', $widgetKeys);
        $this->assertFalse($workbench->state($user)->widgetVisible('widget.documents'));
        $this->assertFalse($workbench->state($user)->widgetVisible('widget.library'));
    }

}
