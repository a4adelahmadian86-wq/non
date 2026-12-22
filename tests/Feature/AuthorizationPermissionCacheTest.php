<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthorizationService;
use App\Services\CapabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_role_assignment_and_revocation_invalidate_cached_decisions(): void
    {
        $authorization = app(AuthorizationService::class);
        $authorization->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization->createRole($admin, 'cache_invalidation_role', 'Cache invalidation role', ['documents.view']);

        $this->assertTrue($authorization->allows($user, 'documents.view'));

        $assignment = $authorization->assignRole($admin, $user, 'cache_invalidation_role', 'own');
        $this->assertTrue($authorization->allows($user, 'documents.view'));

        $authorization->revokeRoleAssignment($admin, (int) $assignment->id);
        $this->assertFalse($authorization->allows($user, 'documents.view'));
    }

    public function test_repeated_decisions_do_not_requery_assignments_grants_or_permission_ids(): void
    {
        app(AuthorizationService::class)->syncDefaults();
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $authorization = app(AuthorizationService::class);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->assertTrue($authorization->allows($user, 'documents.view'));
        $this->assertTrue($authorization->allows($user, 'documents.create'));
        $this->assertTrue($authorization->allows($user, 'documents.edit'));
        $this->assertTrue($authorization->allowsWithinEffectiveScope($user, 'documents.view', 'own'));
        $this->assertTrue($authorization->allowsWithinEffectiveScope($user, 'documents.create', 'own'));

        $countContaining = fn (string $needle): int => count(array_filter($queries, fn ($sql) => str_contains($sql, $needle)));

        $this->assertLessThanOrEqual(1, $countContaining('"permissions"'));
        $this->assertLessThanOrEqual(1, $countContaining('"user_permission_grants"'));
        $this->assertLessThanOrEqual(2, $countContaining('"role_assignments"'));
    }

    public function test_capabilities_are_loaded_once_per_service_instance(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $capabilities = app(CapabilityService::class);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $capabilities->forUser($user);
        $afterFirst = $queries;
        $capabilities->forUser($user);
        $capabilities->allowed($user, 'can_type');

        $siteSettingQueries = fn (array $list): int => count(array_filter($list, fn ($sql) => str_contains($sql, 'site_settings')));

        $this->assertSame($siteSettingQueries($afterFirst), $siteSettingQueries($queries));
    }

}
