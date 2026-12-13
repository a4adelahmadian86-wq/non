<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SingleMainAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_configured_main_admin_keeps_an_authenticated_web_session(): void
    {
        config([
            'farast_access.single_admin_mode' => true,
            'farast_access.main_admin_mobile' => '09120000001',
        ]);

        $admin = User::factory()->create([
            'mobile' => '09120000001',
            'role' => User::ROLE_ADMIN,
            'is_blocked' => false,
        ]);

        $other = User::factory()->create([
            'mobile' => '09120000002',
            'role' => User::ROLE_EMPLOYEE,
            'is_blocked' => false,
        ]);

        $this->actingAs($admin)->get('/login')->assertOk();

        $this->actingAs($other)->get('/login')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_non_admin_is_rejected_during_the_login_response_before_session_tracking(): void
    {
        config([
            'farast_access.single_admin_mode' => true,
            'farast_access.main_admin_mobile' => '09120000001',
        ]);

        User::factory()->create([
            'mobile' => '09120000002',
            'password' => 'secret-password',
            'role' => User::ROLE_EMPLOYEE,
            'is_blocked' => false,
        ]);

        $this->postJson('/login/phone', ['mobile' => '09120000002'])->assertOk();

        $this->post('/login/password', ['password' => 'secret-password'])
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_missing_bootstrap_mobile_fails_closed_when_multiple_active_admins_exist(): void
    {
        config([
            'farast_access.single_admin_mode' => true,
            'farast_access.main_admin_mobile' => '',
        ]);

        $firstAdmin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_blocked' => false]);
        User::factory()->create(['role' => User::ROLE_ADMIN, 'is_blocked' => false]);

        $this->actingAs($firstAdmin)->get('/login')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_sole_active_admin_is_preserved_when_bootstrap_mobile_is_stale(): void
    {
        config([
            'farast_access.single_admin_mode' => true,
            'farast_access.main_admin_mobile' => '09159999999',
        ]);

        $admin = User::factory()->create([
            'mobile' => '09120000001',
            'role' => User::ROLE_ADMIN,
            'is_blocked' => false,
        ]);

        $this->actingAs($admin)->get('/login')->assertOk();
    }

    public function test_single_admin_guard_can_be_disabled_for_an_explicitly_authorized_opening(): void
    {
        config([
            'farast_access.single_admin_mode' => false,
            'farast_access.main_admin_mobile' => '09120000001',
        ]);

        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->actingAs($user)->get('/login')->assertOk();
    }
}
