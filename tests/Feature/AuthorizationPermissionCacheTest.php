<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AuthorizationPermissionCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_permission_decisions_are_queried_once_per_role_and_permission_per_service_instance(): void
    {
        app(AuthorizationService::class)->syncDefaults();
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization = app(AuthorizationService::class);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertTrue($authorization->allows($user, 'documents.view'));
        $firstQueryCount = count(DB::getQueryLog());

        $this->assertTrue($authorization->allows($user, 'documents.view'));
        $this->assertSame($firstQueryCount, count(DB::getQueryLog()));

        DB::disableQueryLog();
    }

    public function test_syncing_default_permissions_invalidates_cached_decisions(): void
    {
        app(AuthorizationService::class)->syncDefaults();
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization = app(AuthorizationService::class);

        $this->assertTrue($authorization->allows($user, 'documents.view'));
        $authorization->syncDefaults();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertTrue($authorization->allows($user, 'documents.view'));
        $this->assertNotEmpty(DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_direct_permission_grant_and_revocation_invalidate_cached_decisions(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->assertTrue($authorization->allows($user, 'documents.view'));

        $grant = $authorization->grantDirectPermission($admin, $user, 'documents.view', 'deny', 'own');
        $this->assertFalse($authorization->allows($user, 'documents.view'));

        $authorization->revokeDirectPermission($admin, (int) $grant->id);
        $this->assertTrue($authorization->allows($user, 'documents.view'));
    }

    public function test_customer_with_a_real_staff_primary_role_can_receive_secondary_roles(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create([
            'role' => User::ROLE_USER,
            'access_control_managed' => true,
        ]);
        $authorization->createRole($admin, 'promoted_customer_primary', 'Promoted customer primary', []);
        $authorization->createRole($admin, 'promoted_customer_secondary', 'Promoted customer secondary', ['documents.view']);

        $primaryRoleId = (int) DB::table('roles')->where('key', 'promoted_customer_primary')->value('id');
        $now = now();
        DB::table('role_assignments')->insert([
            'user_id' => $customer->id,
            'role_id' => $primaryRoleId,
            'scope' => 'own',
            'is_primary' => true,
            'active_primary_user_id' => $customer->id,
            'starts_at' => $now->copy()->subMinute(),
            'expires_at' => null,
            'ended_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $assignment = $authorization->assignRole($admin, $customer, 'promoted_customer_secondary', 'own');

        $this->assertFalse($authorization->isOrdinaryCustomer($customer));
        $this->assertFalse((bool) $assignment->is_primary);
        $this->assertTrue($authorization->allows($customer, 'documents.view'));
    }

    public function test_legacy_secondary_assignment_cannot_grant_staff_permissions_to_customer_primary_user(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create([
            'role' => User::ROLE_USER,
            'access_control_managed' => true,
        ]);
        $authorization->createRole($admin, 'legacy_customer_staff_role', 'Legacy customer staff role', ['access.manage']);

        $customerRoleId = (int) DB::table('roles')->where('key', User::ROLE_USER)->value('id');
        $staffRoleId = (int) DB::table('roles')->where('key', 'legacy_customer_staff_role')->value('id');
        $now = now();

        DB::table('role_assignments')->insert([
            [
                'user_id' => $customer->id,
                'role_id' => $customerRoleId,
                'scope' => 'own',
                'is_primary' => true,
                'active_primary_user_id' => $customer->id,
                'starts_at' => $now->copy()->subMinute(),
                'expires_at' => null,
                'ended_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'user_id' => $customer->id,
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

        $this->assertFalse($authorization->allows($customer, 'access.manage'));
        $this->assertSame('own', $authorization->effectiveScope($customer));
    }

    public function test_ordinary_customer_cannot_receive_a_secondary_role_assignment(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create(['role' => User::ROLE_USER]);
        $authorization->createRole($admin, 'customer_secondary_role', 'Customer secondary role', ['documents.view']);

        try {
            $authorization->assignRole($admin, $customer, 'customer_secondary_role', 'own');
            $this->fail('Ordinary customers must not receive secondary role assignments.');
        } catch (ValidationException $exception) {
            $this->assertSame('مشتری عادی باید ابتدا مسئولیت اصلی پرسنلی دریافت کند؛ انتساب نقش فرعی مجاز نیست.', $exception->errors()['role'][0]);
        }

        $this->assertSame(0, DB::table('role_assignments')->where('user_id', $customer->id)->count());
        $this->assertSame('user', $customer->fresh()->role);
    }

    public function test_role_assignment_and_revocation_invalidate_cached_decisions(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization->createRole($admin, 'cache_invalidation_base', 'Cache invalidation base role', []);
        $authorization->createRole($admin, 'cache_invalidation_role', 'Cache invalidation role', ['documents.view']);

        // Give the user a primary role without document access first. The tested
        // assignment is then a revocable secondary role, not an unrevokable primary.
        $authorization->assignRole($admin, $user, 'cache_invalidation_base', 'own');
        $this->assertFalse($authorization->allows($user, 'documents.view'));

        $assignment = $authorization->assignRole($admin, $user, 'cache_invalidation_role', 'own');
        $this->assertTrue($authorization->allows($user, 'documents.view'));

        $authorization->revokeRoleAssignment($admin, (int) $assignment->id);
        $this->assertFalse($authorization->allows($user, 'documents.view'));
    }


    public function test_product_publication_is_root_only_and_cannot_be_granted_or_delegated(): void
    {
        config()->set('farast_admin.master_admin_mobile', '09120000000');
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $root = User::factory()->create(['role' => User::ROLE_ADMIN, 'mobile' => '09120000000']);
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $permissionId = (int) DB::table('permissions')->where('key', AuthorizationService::ROOT_ONLY_PERMISSION)->value('id');
        $this->assertGreaterThan(0, $permissionId);

        DB::table('role_permissions')->insertOrIgnore(['role' => User::ROLE_EMPLOYEE, 'permission_id' => $permissionId]);
        DB::table('user_permission_grants')->insert([
            'user_id' => $employee->id, 'permission_id' => $permissionId, 'effect' => 'allow',
            'scope' => 'global', 'organization_id' => null, 'team_id' => null, 'granted_by' => $root->id,
            'starts_at' => now()->subMinute(), 'expires_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_permission_grants')->insert([
            'user_id' => $root->id, 'permission_id' => $permissionId, 'effect' => 'deny',
            'scope' => 'global', 'organization_id' => null, 'team_id' => null, 'granted_by' => $root->id,
            'starts_at' => now()->subMinute(), 'expires_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTrue($authorization->allows($root, AuthorizationService::ROOT_ONLY_PERMISSION));
        $this->assertTrue($authorization->allowsRecord($root, AuthorizationService::ROOT_ONLY_PERMISSION, $employee));
        $this->assertFalse($authorization->allows($employee, AuthorizationService::ROOT_ONLY_PERMISSION));
        $this->assertFalse($authorization->allowsRecord($employee, AuthorizationService::ROOT_ONLY_PERMISSION, $employee));

        $authorization->createRole($root, 'publication_guard_role', 'Publication guard role', []);
        $attempts = [
            fn () => $authorization->createRole($root, 'cannot_publish_role', 'Cannot publish role', [AuthorizationService::ROOT_ONLY_PERMISSION]),
            fn () => $authorization->updateRole($root, 'publication_guard_role', 'Publication guard role', [AuthorizationService::ROOT_ONLY_PERMISSION]),
            fn () => $authorization->updateRolePermissions($root, User::ROLE_EMPLOYEE, [AuthorizationService::ROOT_ONLY_PERMISSION]),
            fn () => $authorization->grantDirectPermission($root, $employee, AuthorizationService::ROOT_ONLY_PERMISSION, 'allow', 'global'),
        ];
        foreach ($attempts as $attempt) {
            try {
                $attempt();
                $this->fail('The root-only publication permission must never be assignable.');
            } catch (ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
        }

        $this->assertDatabaseMissing('roles', ['key' => 'cannot_publish_role']);
        $this->assertDatabaseMissing('role_permissions', ['role' => 'publication_guard_role', 'permission_id' => $permissionId]);
    }

}
