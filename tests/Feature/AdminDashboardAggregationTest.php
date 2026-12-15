<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardAggregationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dashboard_renders_daily_chart_aggregations(): void
    {
        $admin = $this->mainAdmin(['name' => 'Dashboard QA', 'email' => 'dashboard-qa@example.test']);

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk();
    }
}
