<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardShellStabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_navigation_shell_remains_present_on_admin_routes(): void
    {
        $admin = new User();
        $admin->name = 'Shell QA Admin';
        $admin->email = 'shell-admin@example.test';
        $admin->mobile = '09123456780';
        $admin->password = 'secret';
        $admin->role = User::ROLE_ADMIN;
        $admin->save();

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('مرکز عملیات');
    }

    public function test_customer_navigation_shell_remains_present_on_dashboard_route(): void
    {
        $customer = new User();
        $customer->name = 'Shell QA Customer';
        $customer->email = 'shell-customer@example.test';
        $customer->mobile = '09123456781';
        $customer->password = 'secret';
        $customer->role = 'user';
        $customer->save();

        $this->actingAs($customer)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('فضای کاری');
    }
}
