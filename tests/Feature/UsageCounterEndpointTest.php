<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UsageCounterEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(AuthorizationService::class)->syncDefaults();
    }

    public function test_own_usage_counters_are_returned_to_users_with_reports_permission(): void
    {
        $observer = User::factory()->create(['role' => User::ROLE_OBSERVER]);
        $other = User::factory()->create(['role' => User::ROLE_OBSERVER]);

        DB::table('farast_usage_counters')->insert([
            'user_id' => $observer->id,
            'metric' => 'ai_requests',
            'used' => 7,
            'period_limit' => 100,
            'period_start' => now()->toDateString(),
            'period_end' => now()->addMonth()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('farast_usage_counters')->insert([
            'user_id' => $other->id,
            'metric' => 'ai_requests',
            'used' => 99,
            'period_limit' => 100,
            'period_start' => now()->toDateString(),
            'period_end' => now()->addMonth()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($observer)
            ->getJson(route('platform.usage'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.metric', 'ai_requests')
            ->assertJsonPath('0.used', 7);
    }

    public function test_usage_counters_require_reports_permission_and_authentication(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        $this->getJson(route('platform.usage'))->assertUnauthorized();
        $this->actingAs($employee)->getJson(route('platform.usage'))->assertForbidden();
    }
}
