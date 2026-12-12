<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProviderConnectionConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['farast_admin.master_admin_mobile' => '09123456788']);
    }

    public function test_groq_connection_test_uses_config_cached_credentials(): void
    {
        config(['services.groq.key' => 'config-only-groq-secret']);

        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response([
                'data' => [
                    ['id' => 'openai/gpt-oss-120b'],
                    ['id' => 'whisper-large-v3'],
                ],
            ], 200),
        ]);

        $admin = User::create([
            'name' => 'Provider Admin',
            'email' => 'provider-admin@example.test',
            'mobile' => '09123456788',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get('/admin/providers/groq/test')
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'api_reachable' => true,
                'connection_verified' => true,
                'ready' => true,
                'chat_model_available' => true,
                'speech_model_available' => true,
            ]);

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            return $request->url() === 'https://api.groq.com/openai/v1/models'
                && $request->hasHeader('Authorization', 'Bearer config-only-groq-secret');
        });
    }
    public function test_groq_probe_persists_verified_status_and_key_rotation_invalidates_it(): void
    {
        config(['services.groq.key' => 'config-only-groq-secret']);

        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response([
                'data' => [
                    ['id' => 'openai/gpt-oss-120b'],
                    ['id' => 'whisper-large-v3'],
                ],
            ], 200),
        ]);

        $admin = User::create([
            'name' => 'Provider Health Admin',
            'email' => 'provider-health-admin@example.test',
            'mobile' => '09123456789',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get('/admin/providers/groq/test')
            ->assertOk()
            ->assertJsonPath('ready', true);

        $this->get('/admin/integrations')
            ->assertOk()
            ->assertViewHas('providers', function ($providers): bool {
                $groq = collect($providers)->firstWhere('provider', 'groq');

                return $groq !== null
                    && $groq['status'] === 'healthy'
                    && $groq['connection_verified'] === true
                    && $groq['ready'] === true;
            });

        config(['services.groq.key' => 'rotated-groq-secret']);

        $this->get('/admin/integrations')
            ->assertOk()
            ->assertViewHas('providers', function ($providers): bool {
                $groq = collect($providers)->firstWhere('provider', 'groq');

                return $groq !== null
                    && $groq['status'] === 'configured'
                    && $groq['connection_verified'] === false
                    && $groq['ready'] === false
                    && $groq['capability_readiness'] === ['chat' => false, 'speech' => false];
            });
    }

    public function test_groq_api_reachability_is_separate_from_model_readiness(): void
    {
        config(['services.groq.key' => 'config-only-groq-secret']);

        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response([
                'data' => [
                    ['id' => 'whisper-large-v3'],
                ],
            ], 200),
        ]);

        $admin = User::create([
            'name' => 'Provider Partial Admin',
            'email' => 'provider-partial-admin@example.test',
            'mobile' => '09123456780',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get('/admin/providers/groq/test')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('api_reachable', true)
            ->assertJsonPath('connection_verified', true)
            ->assertJsonPath('ready', false)
            ->assertJsonPath('chat_model_available', false)
            ->assertJsonPath('speech_model_available', true);

        $this->get('/admin/integrations')
            ->assertOk()
            ->assertViewHas('providers', function ($providers): bool {
                $groq = collect($providers)->firstWhere('provider', 'groq');

                return $groq !== null
                    && $groq['status'] === 'degraded'
                    && $groq['connection_verified'] === true
                    && $groq['ready'] === false;
            });
    }


    public function test_groq_chat_readiness_is_independent_from_speech_model_availability(): void
    {
        config(['services.groq.key' => 'config-only-groq-secret']);

        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response([
                'data' => [['id' => 'openai/gpt-oss-120b']],
            ], 200),
        ]);

        $admin = User::create([
            'name' => 'Provider Chat Ready Admin',
            'email' => 'provider-chat-ready@example.test',
            'mobile' => '09123456781',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get('/admin/providers/groq/test')
            ->assertOk()
            ->assertJsonPath('ready', true)
            ->assertJsonPath('chat_model_available', true)
            ->assertJsonPath('speech_model_available', false);

        $this->get('/admin/integrations')
            ->assertOk()
            ->assertViewHas('providers', function ($providers): bool {
                $groq = collect($providers)->firstWhere('provider', 'groq');

                return $groq !== null
                    && $groq['status'] === 'healthy'
                    && $groq['api_reachable'] === true
                    && $groq['ready'] === true
                    && $groq['capability_readiness'] === ['chat' => true, 'speech' => false];
            });
    }

    public function test_api_reachability_remains_visible_when_provider_rejects_credentials(): void
    {
        config(['services.groq.key' => 'invalid-groq-secret']);

        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response([
                'error' => ['message' => 'invalid credential'],
            ], 401),
        ]);

        $admin = User::create([
            'name' => 'Provider Auth Failure Admin',
            'email' => 'provider-auth-failure@example.test',
            'mobile' => '09123456782',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get('/admin/providers/groq/test')
            ->assertStatus(502)
            ->assertJsonPath('api_reachable', true)
            ->assertJsonPath('connection_verified', false);

        $this->get('/admin/integrations')
            ->assertOk()
            ->assertViewHas('providers', function ($providers): bool {
                $groq = collect($providers)->firstWhere('provider', 'groq');

                return $groq !== null
                    && $groq['status'] === 'degraded'
                    && $groq['api_reachable'] === true
                    && $groq['connection_verified'] === false
                    && $groq['ready'] === false;
            });
    }

    public function test_old_successful_probe_expires_and_cannot_claim_provider_readiness(): void
    {
        config([
            'services.groq.key' => 'config-only-groq-secret',
            'services.provider_health_freshness_seconds' => 3600,
        ]);

        \Illuminate\Support\Carbon::setTestNow(now()->subHours(2));
        app(\App\Services\ProviderConnectionHealth::class)->recordSuccess(
            'groq',
            'config-only-groq-secret',
            'openai/gpt-oss-120b',
            ['chat' => true, 'speech' => true]
        );
        \Illuminate\Support\Carbon::setTestNow();

        $catalog = collect(app(\App\Services\ProviderRegistry::class)->catalog())->keyBy('id');
        $groq = $catalog->get('ai:groq');

        $this->assertSame('stale', $groq['status']);
        $this->assertFalse($groq['connection_verified']);
        $this->assertFalse($groq['api_reachable']);
        $this->assertFalse($groq['ready']);
        $this->assertSame(['chat' => false, 'speech' => false], $groq['capability_readiness']);
        $this->assertNotNull($groq['last_success_at']);
    }

}
