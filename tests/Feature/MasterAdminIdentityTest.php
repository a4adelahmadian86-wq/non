<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterAdminIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_configured_mobile_is_the_master_admin(): void
    {
        config(['farast_admin.master_admin_mobile' => '09120000001']);
        app(AuthorizationService::class)->syncDefaults();

        $root = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'mobile' => '09120000001',
        ]);
        $legacyAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'mobile' => '09120000002',
        ]);

        $this->assertTrue($root->isAdmin());
        $this->assertTrue($root->hasDashboardRole(User::ROLE_ADMIN));
        $this->assertFalse($legacyAdmin->isAdmin());
        $this->assertFalse($legacyAdmin->hasDashboardRole(User::ROLE_ADMIN));
        $this->assertTrue(app(AuthorizationService::class)->allows($root, 'access.manage'));
        $this->assertFalse(app(AuthorizationService::class)->allows($legacyAdmin, 'access.manage'));
        $this->assertFalse(app(AuthorizationService::class)->allowsRecord($legacyAdmin, 'users.view', $legacyAdmin));
        $this->assertSame('own', app(AuthorizationService::class)->effectiveScope($legacyAdmin));
    }

    public function test_empty_master_admin_configuration_fails_closed(): void
    {
        config(['farast_admin.master_admin_mobile' => '']);
        app(AuthorizationService::class)->syncDefaults();

        $legacyAdmin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'mobile' => '09120000003',
        ]);
        // Clear the test factory's temporary root identity to verify fail-closed behavior.
        config(['farast_admin.master_admin_mobile' => '']);

        $this->assertFalse($legacyAdmin->isAdmin());
        $this->assertFalse(app(AuthorizationService::class)->allows($legacyAdmin, 'access.manage'));
        $this->assertSame('own', app(AuthorizationService::class)->effectiveScope($legacyAdmin));
    }
}
