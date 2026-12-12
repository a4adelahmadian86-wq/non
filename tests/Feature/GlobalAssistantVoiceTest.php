<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VoiceProviderAccount;
use App\Services\VoiceProviderRouter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GlobalAssistantVoiceTest extends TestCase
{
    use RefreshDatabase;

    private function wavSample(): string
    {
        return 'RIFF'.pack('V', 38).'WAVEfmt '.pack('V', 16).pack('v', 1).pack('v', 1)
            .pack('V', 8000).pack('V', 16000).pack('v', 2).pack('v', 16).'data'.pack('V', 2).pack('v', 0);
    }

    public function test_render_voice_health_is_proxied_through_the_authenticated_same_origin_route(): void
    {
        config(['services.ai_gateway.url' => 'https://voice.example.test']);
        Http::fake([
            'https://voice.example.test/health' => Http::response([
                'service' => 'farast-voice',
                'status' => 'ok',
                'asr_configured' => true,
                'tts_configured' => true,
                'chat_configured' => true,
                'voice_id' => 'farast-fa-male-v1',
            ], 200),
        ]);

        $response = $this->actingAs(User::factory()->create())->getJson('/editor/voice/health');

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('asr_configured', true)
            ->assertJsonPath('tts_configured', true)
            ->assertJsonPath('chat_configured', true);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('voice_id', $response->getContent());
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.example.test/health'
            && ! $request->hasHeader('Authorization')
        );
    }

    public function test_global_assistant_issues_a_short_lived_render_verifiable_voice_session_token(): void
    {
        config([
            'services.voice_stream.url' => 'wss://voice.example.test',
            'services.voice_stream.token_secret' => 'render-shared-voice-token',
            'services.voice_asr.token' => 'render-shared-voice-token',
            'services.voice_tts.token' => 'render-shared-voice-token',
            'services.ai_gateway.url' => 'https://voice.example.test',
            'services.ai_gateway.token' => 'render-shared-voice-token',
        ]);
        Http::fake([
            'https://voice.example.test/v1/status' => Http::response([
                'asr_ready' => true, 'tts_ready' => true, 'chat_ready' => true,
            ], 200),
        ]);
        $response = $this->actingAs(User::factory()->create())
            ->postJson('/assistant/voice/stream-token', ['locale' => 'fa-IR']);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('websocket_url', 'wss://voice.example.test');
        $token = (string) $response->json('token');
        $this->assertNotEmpty($token);
        [$encoded, $signature] = explode('.', $token, 2);
        $this->assertSame(hash_hmac('sha256', $encoded, 'render-shared-voice-token'), $signature);
        $payload = json_decode(base64_decode(strtr($encoded, '-_', '+/').str_repeat('=', (4 - strlen($encoded) % 4) % 4)), true);
        $this->assertSame('fa-IR', $payload['locale']);
        $this->assertSame(600, $payload['exp'] - $payload['iat']);
        $this->assertNotEmpty($payload['nonce']);
        $this->assertStringNotContainsString((string) config('app.key'), $response->getContent());
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.example.test/v1/status'
            && $request->hasHeader('Authorization', 'Bearer render-shared-voice-token')
        );
    }

    public function test_render_asr_token_is_used_for_live_stream_signing_when_primary_secret_is_blank(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.voice_stream.url' => 'wss://voice.example.test',
            'services.voice_stream.token_secret' => '',
            'services.voice_asr.url' => 'https://voice.example.test/v1/transcribe',
            'services.voice_asr.token' => 'shared-render-token',
            'services.voice_tts.url' => 'https://voice.example.test/v1/synthesize',
            'services.voice_tts.token' => 'shared-render-token',
            'services.ai_gateway.url' => 'https://voice.example.test',
            'services.ai_gateway.token' => 'shared-render-token',
        ]);
        Http::fake([
            'https://voice.example.test/v1/status' => Http::response([
                'asr_ready' => true, 'tts_ready' => true, 'chat_ready' => true,
            ], 200),
        ]);
        $user = User::factory()->create();
        $status = $this->actingAs($user)->getJson('/editor/voice/status');
        $status->assertOk()
            ->assertJsonPath('mode', 'gateway')
            ->assertJsonPath('provider', 'render')
            ->assertJsonPath('websocket_url', 'wss://voice.example.test');

        $tokenResponse = $this->actingAs($user)->postJson('/assistant/voice/stream-token', ['locale' => 'fa-IR']);
        $tokenResponse->assertOk()->assertJsonPath('ok', true);
        [$encoded, $signature] = explode('.', (string) $tokenResponse->json('token'), 2);
        $this->assertSame(hash_hmac('sha256', $encoded, 'shared-render-token'), $signature);
        $this->assertStringNotContainsString('shared-render-token', $tokenResponse->getContent());
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.example.test/v1/status'
            && $request->hasHeader('Authorization', 'Bearer shared-render-token')
        );
    }

    public function test_render_live_voice_status_rejects_divergent_laravel_client_credentials(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.voice_stream.url' => 'wss://voice.example.test',
            'services.voice_stream.token_secret' => 'shared-render-token',
            'services.voice_asr.url' => 'https://voice.example.test/v1/transcribe',
            'services.voice_asr.token' => 'asr-override-token',
            'services.voice_tts.url' => 'https://voice.example.test/v1/synthesize',
            'services.voice_tts.token' => 'shared-render-token',
            'services.ai_gateway.url' => 'https://voice.example.test',
            'services.ai_gateway.token' => 'shared-render-token',
        ]);

        $response = $this->actingAs(User::factory()->create())->getJson('/editor/voice/status');

        $response->assertOk()
            ->assertJsonPath('mode', 'none')
            ->assertJsonPath('gateway', false)
            ->assertJsonPath('reason', 'render_voice_credential_mismatch');
        $this->assertStringNotContainsString('asr-override-token', $response->getContent());
    }

    public function test_render_live_voice_status_does_not_depend_on_a_laravel_callback_or_provider_database(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.voice_stream.url' => 'wss://voice.example.test',
            'services.voice_stream.token_secret' => 'render-shared-voice-token',
            'services.voice_asr.url' => 'https://voice.example.test/v1/transcribe',
            'services.voice_asr.token' => 'render-shared-voice-token',
            'services.voice_tts.url' => 'https://voice.example.test/v1/synthesize',
            'services.voice_tts.token' => 'render-shared-voice-token',
            'services.ai_gateway.url' => 'https://voice.example.test',
            'services.ai_gateway.token' => 'render-shared-voice-token',
        ]);

        $response = $this->actingAs(User::factory()->create())->getJson('/editor/voice/status');

        $response->assertOk()
            ->assertJsonPath('mode', 'gateway')
            ->assertJsonPath('gateway', true)
            ->assertJsonPath('chunked', false)
            ->assertJsonPath('websocket_url', 'wss://voice.example.test')
            ->assertJsonPath('provider', 'render')
            ->assertJsonPath('endpointing', 'server-vad');
        $this->assertStringNotContainsString('render-shared-voice-token', $response->getContent());
        Http::assertNothingSent();
    }

    public function test_render_stream_token_fails_closed_when_render_rejects_the_shared_token(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.voice_stream.url' => 'wss://voice.example.test',
            'services.voice_stream.token_secret' => 'stale-local-token',
            'services.voice_asr.url' => 'https://voice.example.test/v1/transcribe',
            'services.voice_asr.token' => 'stale-local-token',
            'services.voice_tts.url' => 'https://voice.example.test/v1/synthesize',
            'services.voice_tts.token' => 'stale-local-token',
            'services.ai_gateway.url' => 'https://voice.example.test',
            'services.ai_gateway.token' => 'stale-local-token',
        ]);
        Http::fake([
            'https://voice.example.test/v1/status' => Http::response(['detail' => 'Unauthorized'], 401),
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->postJson('/assistant/voice/stream-token', ['locale' => 'fa-IR']);

        $response->assertStatus(503)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'render_voice_auth_failed')
            ->assertJsonPath('message', 'سرویس Render توکن اتصال Laravel را نپذیرفت (HTTP 401). مقدار فعلی FARAST_VOICE_TOKEN باید با توکن همین سرویس Voice-typing یکسان باشد. میکروفون هنوز فعال نشده است.');
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.example.test/v1/status'
            && $request->hasHeader('Authorization', 'Bearer stale-local-token')
        );
    }


    public function test_private_local_gateway_receives_only_confirmed_user_knowledge_in_local_only_mode(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.ai_gateway.url' => 'http://127.0.0.1:7008',
            'services.ai_gateway.token' => 'private-local-token',
            'services.ai_gateway.fallback_url' => '',
        ]);
        $user = User::factory()->create();
        app(\App\Services\UserKnowledgeService::class)->rememberConfirmed($user, 'writing_style', 'پاسخ محاوره‌ای کوتاه');
        $streamBody = 'data: '.json_encode(['choices' => [['delta' => ['content' => 'سلام از مدل محلی']]]], JSON_UNESCAPED_UNICODE)."\\n\\ndata: [DONE]\\n\\n";
        Http::fake([
            'http://127.0.0.1:7008/v1/chat/completions' => Http::response($streamBody, 200, ['Content-Type' => 'text/event-stream']),
        ]);

        $response = $this->actingAs($user)->post('/assistant/chat/stream', ['message' => 'سلام']);
        $response->assertOk();
        $this->assertStringContainsString('سلام از مدل محلی', $response->streamedContent());
        Http::assertSent(fn (ClientRequest $request): bool =>
            $request->url() === 'http://127.0.0.1:7008/v1/chat/completions'
            && str_contains((string) data_get($request->data(), 'messages.0.content', ''), 'پاسخ محاوره‌ای کوتاه')
        );
    }

    public function test_render_chat_stream_does_not_require_site_settings_or_optional_history_tables(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.ai_gateway.url' => 'https://voice.example.test',
            'services.ai_gateway.token' => 'shared-render-token',
            'services.ai_gateway.model' => 'farast-general',
        ]);

        $user = User::factory()->create();
        \Illuminate\Support\Facades\Schema::dropIfExists('site_settings');
        \Illuminate\Support\Facades\Schema::dropIfExists('farast_assistant_messages');
        \Illuminate\Support\Facades\Schema::dropIfExists('farast_assistant_memories');
        $streamBody = 'data: '.json_encode(['choices' => [['delta' => ['content' => 'سلام از درگاه Render']]]], JSON_UNESCAPED_UNICODE)."\n\ndata: [DONE]\n\n";
        Http::fake([
            'https://voice.example.test/v1/chat/completions' => Http::response($streamBody, 200, ['Content-Type' => 'text/event-stream']),
        ]);

        $response = $this->actingAs($user)->post('/assistant/chat/stream', ['message' => 'سلام']);
        $response->assertOk();
        $this->assertStringContainsString('سلام از درگاه Render', $response->streamedContent());
        $this->assertDatabaseHas('ai_interactions', ['user_id' => $user->id, 'operation' => 'assistant.chat', 'status' => 'completed']);
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.example.test/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer shared-render-token')
            && ($request->data()['stream'] ?? false) === true
            && ($request->data()['max_tokens'] ?? null) === 500
            && str_contains((string) data_get($request->data(), 'messages.0.content', ''), 'حداکثر حدود ۷۰ کلمه')
            && str_contains((string) data_get($request->data(), 'messages.0.content', ''), 'مردی ۳۷ ساله')
            && str_contains((string) data_get($request->data(), 'messages.0.content', ''), 'فن بیان حرفه‌ای')
        );
    }

    public function test_render_live_voice_fails_closed_when_shared_token_is_missing_or_mismatched(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.voice_stream.url' => 'wss://voice.example.test',
            'services.voice_stream.token_secret' => '',
            'services.voice_asr.url' => 'https://voice.example.test/v1/transcribe',
            'services.voice_asr.token' => 'asr-only-token',
            'services.voice_tts.url' => 'https://voice.example.test/v1/synthesize',
            'services.voice_tts.token' => 'tts-only-token',
            'services.ai_gateway.url' => 'https://voice.example.test',
            'services.ai_gateway.token' => 'chat-only-token',
        ]);

        $user = User::factory()->create();
        $status = $this->actingAs($user)->getJson('/editor/voice/status');
        $status->assertOk()
            ->assertJsonPath('mode', 'none')
            ->assertJsonPath('gateway', false)
            ->assertJsonPath('chunked', false)
            ->assertJsonPath('reason', 'render_voice_token_missing')
            ->assertJsonPath('missing.0', 'FARAST_VOICE_TOKEN (shared Render token)');

        $tokenResponse = $this->actingAs($user)->postJson('/assistant/voice/stream-token', ['locale' => 'fa-IR']);
        $tokenResponse->assertStatus(503)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'render_voice_token_missing');
        $this->assertStringNotContainsString('asr-only-token', $tokenResponse->getContent());
        $this->assertStringNotContainsString('chat-only-token', $tokenResponse->getContent());
    }

    public function test_render_stream_token_is_signed_only_after_remote_status_authentication(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.voice_stream.url' => 'wss://voice.example.test',
            'services.voice_stream.token_secret' => 'wrong-laravel-token',
            'services.voice_asr.token' => 'wrong-laravel-token',
            'services.voice_tts.token' => 'wrong-laravel-token',
            'services.ai_gateway.url' => 'https://voice.example.test',
            'services.ai_gateway.token' => 'wrong-laravel-token',
        ]);

        Http::fake([
            'https://voice.example.test/v1/status' => Http::response([
                'asr_ready' => true, 'tts_ready' => true, 'chat_ready' => true,
            ], 200),
        ]);
        $response = $this->actingAs(User::factory()->create())
            ->postJson('/assistant/voice/stream-token', ['locale' => 'fa-IR']);

        $response->assertOk()->assertJsonPath('ok', true);
        [$encoded, $signature] = explode('.', (string) $response->json('token'), 2);
        $this->assertSame(hash_hmac('sha256', $encoded, 'wrong-laravel-token'), $signature);
        $this->assertStringNotContainsString('wrong-laravel-token', $response->getContent());
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.example.test/v1/status'
            && $request->hasHeader('Authorization', 'Bearer wrong-laravel-token')
        );
    }

    public function test_render_stream_token_checks_remote_auth_after_the_browser_readiness_check(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.voice_stream.url' => 'wss://voice.example.test',
            'services.voice_stream.token_secret' => 'render-shared-token',
            'services.voice_asr.token' => 'render-shared-token',
            'services.voice_tts.token' => 'render-shared-token',
            'services.ai_gateway.url' => 'https://voice.example.test',
            'services.ai_gateway.token' => 'render-shared-token',
        ]);

        Http::fake([
            'https://voice.example.test/v1/status' => Http::response([
                'asr_ready' => true, 'tts_ready' => true, 'chat_ready' => true,
            ], 200),
        ]);
        $response = $this->actingAs(User::factory()->create())
            ->postJson('/assistant/voice/stream-token', ['locale' => 'fa-IR']);

        $response->assertOk()->assertJsonPath('ok', true);
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.example.test/v1/status'
            && $request->hasHeader('Authorization', 'Bearer render-shared-token')
        );
    }

    public function test_local_live_gateway_status_identifies_server_only_persian_mode(): void
    {
        $original = getenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED');
        putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED=true');
        $_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = 'true';
        $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = 'true';
        config(['services.voice.local_only' => true]);
        config([
            'services.voice_stream.url' => 'wss://voice.example.test',
            'services.voice_stream.gateway_secret' => 'gateway-secret',
            'services.voice_stream.health_url' => 'http://127.0.0.1:6002/health',
        ]);
        Http::fake(['http://127.0.0.1:6002/health' => Http::response(['ok' => true, 'asr_ready' => true, 'laravel_ready' => true], 200)]);

        $router = \Mockery::mock(VoiceProviderRouter::class);
        $account = new VoiceProviderAccount();
        $account->setAttribute('id', 321);
        $account->setAttribute('provider', 'sherpa-onnx');
        $router->shouldReceive('best')->once()->with('fa-IR')->andReturn($account);
        $this->app->instance(VoiceProviderRouter::class, $router);

        try {
            $response = $this->actingAs(User::factory()->create())->getJson('/editor/voice/status');

            $response->assertOk()
                ->assertJsonPath('mode', 'gateway')
                ->assertJsonPath('self_hosted', true)
                ->assertJsonPath('locale', 'fa-IR');
        } finally {
            if ($original === false) {
                putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED');
                unset($_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'], $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED']);
            } else {
                putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED='.$original);
                $_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = $original;
                $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = $original;
            }
        }
    }


    public function test_local_live_gateway_status_requires_a_real_healthy_asr_service(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.voice_stream.url' => 'ws://127.0.0.1:6002',
            'services.voice_stream.gateway_secret' => 'gateway-secret',
            'services.voice_stream.health_url' => 'http://127.0.0.1:6002/health',
        ]);
        Http::fake(['http://127.0.0.1:6002/health' => Http::response(['ok' => false, 'asr_ready' => false], 503)]);
        $router = \Mockery::mock(VoiceProviderRouter::class);
        $account = new VoiceProviderAccount();
        $account->setAttribute('id', 322);
        $account->setAttribute('provider', 'sherpa-onnx');
        $router->shouldReceive('best')->once()->with('fa-IR')->andReturn($account);
        $this->app->instance(VoiceProviderRouter::class, $router);

        $response = $this->actingAs(User::factory()->create())->getJson('/editor/voice/status');

        $response->assertOk()
            ->assertJsonPath('mode', 'none')
            ->assertJsonPath('reason', 'local_voice_gateway_unavailable')
            ->assertJsonFragment(['missing' => ['سرویس زنده یا موتور Sherpa اجرا نشده است؛ start.cmd را اجرا کن و سلامت /health را بررسی کن']]);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'http://127.0.0.1:6002/health');
    }

    public function test_local_only_chat_stream_uses_the_private_qwen_gateway_without_cloud_fallback(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.ai_gateway.url' => 'http://127.0.0.1:7008',
            'services.ai_gateway.token' => 'local-ai-token',
            'services.ai_gateway.model' => 'qwen3:1.7b',
        ]);
        $streamBody = 'data: '.json_encode(['choices' => [['delta' => ['content' => 'سلام از مدل محلی']]]], JSON_UNESCAPED_UNICODE)."\n\ndata: [DONE]\n\n";
        Http::fake([
            'http://127.0.0.1:7008/v1/chat/completions' => Http::response($streamBody, 200, ['Content-Type' => 'text/event-stream']),
            '*' => Http::response(['choices' => [['message' => ['content' => 'cloud fallback']]]], 200),
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->post('/assistant/chat/stream', ['message' => 'سلام']);

        $response->assertOk();
        $this->assertStringContainsString('سلام از مدل محلی', $response->streamedContent());
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'http://127.0.0.1:7008/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer local-ai-token')
            && ($request->data()['model'] ?? null) === 'qwen3:1.7b'
        );
    }

    public function test_local_only_assistant_never_falls_back_to_groq_or_non_streaming_ai(): void
    {
        $original = getenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED');
        $groqOriginal = getenv('GROQ_API_KEY');
        putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED=true');
        $_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = 'true';
        $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = 'true';
        config(['services.voice.local_only' => true, 'services.voice.remote_batch_enabled' => false]);
        putenv('GROQ_API_KEY=must-not-be-used');
        $_ENV['GROQ_API_KEY'] = 'must-not-be-used';
        $_SERVER['GROQ_API_KEY'] = 'must-not-be-used';
        config(['services.ai_gateway.url' => 'https://api.groq.com', 'services.ai_gateway.token' => 'must-not-be-used']);
        Http::fake();

        try {
            $user = User::factory()->create();
            $stream = $this->actingAs($user)->postJson('/assistant/chat/stream', ['message' => 'سلام']);
            $stream->assertStatus(503)->assertJsonPath('ok', false);

            $legacy = $this->actingAs($user)->postJson('/assistant/chat', ['message' => 'سلام']);
            $legacy->assertStatus(503)->assertJsonPath('ok', false);

            config(['services.voice_tts.url' => 'https://voice-typing-r5r7.onrender.com/v1/synthesize']);
            $speech = $this->actingAs($user)->postJson('/assistant/speak', ['text' => 'سلام']);
            $speech->assertStatus(503)->assertJsonPath('ok', false);

            Http::assertNothingSent();
        } finally {
            if ($original === false) {
                putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED');
                unset($_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'], $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED']);
            } else {
                putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED='.$original);
                $_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = $original;
                $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = $original;
            }
            if ($groqOriginal === false) {
                putenv('GROQ_API_KEY');
                unset($_ENV['GROQ_API_KEY'], $_SERVER['GROQ_API_KEY']);
            } else {
                putenv('GROQ_API_KEY='.$groqOriginal);
                $_ENV['GROQ_API_KEY'] = $groqOriginal;
                $_SERVER['GROQ_API_KEY'] = $groqOriginal;
            }
        }
    }

    public function test_local_only_assistant_does_not_fall_back_when_private_llm_gateway_fails(): void
    {
        $original = getenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED');
        $groqOriginal = getenv('GROQ_API_KEY');
        putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED=true');
        $_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = 'true';
        $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = 'true';
        config(['services.voice.local_only' => true]);
        putenv('GROQ_API_KEY=must-not-be-used');
        $_ENV['GROQ_API_KEY'] = 'must-not-be-used';
        $_SERVER['GROQ_API_KEY'] = 'must-not-be-used';
        config([
            'services.ai_gateway.url' => 'https://private-ai.test',
            'services.ai_gateway.token' => 'private-ai-token',
            'services.ai_gateway.model' => 'qwen3:4b',
        ]);
        Http::fake([
            'https://private-ai.test/*' => Http::response(['error' => 'offline'], 503),
            '*' => Http::response(['choices' => [['message' => ['content' => 'cloud fallback']]]], 200),
        ]);

        try {
            $response = $this->actingAs(User::factory()->create())
                ->postJson('/assistant/chat/stream', ['message' => 'سلام']);

            $response->assertStatus(503)->assertJsonPath('ok', false);
            Http::assertSentCount(1);
            Http::assertSent(fn (ClientRequest $request) =>
                $request->url() === 'https://private-ai.test/v1/chat/completions'
                && ($request->data()['model'] ?? null) === 'qwen3:4b'
            );
        } finally {
            if ($original === false) {
                putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED');
                unset($_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'], $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED']);
            } else {
                putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED='.$original);
                $_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = $original;
                $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = $original;
            }
            if ($groqOriginal === false) {
                putenv('GROQ_API_KEY');
                unset($_ENV['GROQ_API_KEY'], $_SERVER['GROQ_API_KEY']);
            } else {
                putenv('GROQ_API_KEY='.$groqOriginal);
                $_ENV['GROQ_API_KEY'] = $groqOriginal;
                $_SERVER['GROQ_API_KEY'] = $groqOriginal;
            }
        }
    }

    public function test_assistant_transcription_proxies_bearer_auth_to_the_configured_free_voice_service(): void
    {
        config([
            'services.voice_asr.url' => 'https://voice.test/v1/transcribe',
            'services.voice_asr.token' => 'asr-test-token',
        ]);
        Http::fake([
            'https://voice.test/v1/transcribe' => Http::response(['text' => 'سلام فراست'], 200),
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->post('/assistant/transcribe', [
                'audio' => UploadedFile::fake()->createWithContent('voice.wav', $this->wavSample()),
                'locale' => 'fa-IR',
            ]);
        $this->assertSame(200, $response->status(), 'ASR proxy response: '.json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        $response->assertJsonPath('text', 'سلام فراست');

        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.test/v1/transcribe'
            && $request->hasHeader('Authorization', 'Bearer asr-test-token')
        );
    }

    public function test_local_only_voice_mode_disables_batch_assistant_transcription(): void
    {
        $original = getenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED');
        putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED=true');
        $_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = 'true';
        $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = 'true';
        config(['services.voice.local_only' => true, 'services.voice.remote_batch_enabled' => false]);
        Http::fake();

        try {
            $response = $this->actingAs(User::factory()->create())
                ->postJson('/assistant/transcribe', []);

            $response->assertStatus(503)
                ->assertJsonPath('ok', false);
            Http::assertNothingSent();
        } finally {
            if ($original === false) {
                putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED');
                unset($_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'], $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED']);
            } else {
                putenv('FARAST_VOICE_LOCAL_SPEECH_ENABLED='.$original);
                $_ENV['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = $original;
                $_SERVER['FARAST_VOICE_LOCAL_SPEECH_ENABLED'] = $original;
            }
        }
    }

    public function test_assistant_synthesis_returns_the_upstream_audio_binary_with_its_content_type(): void
    {
        config([
            'services.voice_tts.url' => 'https://voice.test/v1/synthesize',
            'services.voice_tts.token' => 'tts-test-token',
            'services.voice_tts.voice_id' => 'farast-fa-male-v1',
        ]);
        Http::fake([
            'https://voice.test/v1/synthesize' => Http::response('fake-mp3-bytes', 200, [
                'Content-Type' => 'audio/mpeg',
                'X-Farast-Voice-Id' => 'farast-fa-male-v1',
                'X-Farast-TTS-Provider' => 'microsoft-edge-tts',
            ]),
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->postJson('/assistant/speak', ['text' => 'سلام، به فراست خوش آمدید.']);

        $response->assertOk()
            ->assertHeader('Content-Type', 'audio/mpeg')
            ->assertHeader('X-Farast-Voice-Id', 'farast-fa-male-v1')
            ->assertHeader('X-Farast-TTS-Provider', 'microsoft-edge-tts');
        $this->assertSame('fake-mp3-bytes', $response->getContent());

        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.test/v1/synthesize'
            && $request->hasHeader('Authorization', 'Bearer tts-test-token')
            && ($request->data()['voice_id'] ?? null) === 'farast-fa-male-v1'
        );
    }

    public function test_assistant_synthesis_rejects_empty_audio_payloads(): void
    {
        config([
            'services.voice_tts.url' => 'https://voice.test/v1/synthesize',
            'services.voice_tts.token' => 'tts-test-token',
            'services.voice_tts.voice_id' => 'farast-fa-male-v1',
        ]);
        Http::fake([
            'https://voice.test/v1/synthesize' => Http::response('', 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->postJson('/assistant/speak', ['text' => 'سلام']);

        $response->assertStatus(502)
            ->assertJsonPath('ok', false);
    }

    public function test_local_only_tts_status_requires_a_private_url_and_bearer_token(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.voice.remote_batch_enabled' => false,
            'services.voice_tts.url' => 'http://127.0.0.1:7007/v1/synthesize',
            'services.voice_tts.token' => '',
        ]);

        $response = $this->actingAs(User::factory()->create())->getJson('/assistant/voice/status');

        $response->assertOk()
            ->assertJsonPath('server_tts', false)
            ->assertJsonPath('server_tts_token_configured', false);
        $this->assertStringContainsString('FARAST_VOICE_TTS_TOKEN', (string) $response->json('server_tts_message'));
    }

    public function test_local_only_tts_fails_closed_when_the_piper_token_is_missing(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.voice.remote_batch_enabled' => false,
            'services.voice_tts.url' => 'http://127.0.0.1:7007/v1/synthesize',
            'services.voice_tts.token' => '',
        ]);
        Http::fake();

        $response = $this->actingAs(User::factory()->create())
            ->postJson('/assistant/speak', ['text' => 'سلام']);

        $response->assertStatus(503)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'tts_token_missing');
        Http::assertNothingSent();
    }

    public function test_remote_tts_readiness_and_synthesis_fail_closed_without_a_bearer_token(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.voice.remote_batch_enabled' => true,
            'services.voice_tts.url' => 'https://voice.test/v1/synthesize',
            'services.voice_tts.token' => '',
        ]);
        Http::fake();

        $status = $this->actingAs(User::factory()->create())->getJson('/assistant/voice/status');
        $status->assertOk()
            ->assertJsonPath('server_tts', false)
            ->assertJsonPath('server_tts_token_configured', false);
        $this->assertStringContainsString('FARAST_VOICE_TTS_TOKEN', (string) $status->json('server_tts_message'));

        $response = $this->postJson('/assistant/speak', ['text' => 'سلام']);
        $response->assertStatus(503)->assertJsonPath('code', 'tts_token_missing');
        Http::assertNothingSent();
    }

    public function test_local_only_tts_sends_the_configured_bearer_token_to_private_piper(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.voice.remote_batch_enabled' => false,
            'services.voice_tts.url' => 'http://127.0.0.1:7007/v1/synthesize',
            'services.voice_tts.token' => 'private-piper-token',
            'services.voice_tts.voice_id' => 'farast-fa-male-v1',
        ]);
        Http::fake([
            'http://127.0.0.1:7007/v1/synthesize' => Http::response('fake-wav-bytes', 200, [
                'Content-Type' => 'audio/wav',
                'X-Farast-Voice-Id' => 'farast-fa-male-v1',
            ]),
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->postJson('/assistant/speak', ['text' => 'سلام']);

        $response->assertOk()->assertHeader('Content-Type', 'audio/wav');
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'http://127.0.0.1:7007/v1/synthesize'
            && $request->hasHeader('Authorization', 'Bearer private-piper-token')
        );
    }

    public function test_voice_status_exposes_readiness_booleans_but_never_provider_tokens(): void
    {
        config([
            'services.voice.remote_batch_enabled' => true,
            'services.voice_asr.url' => 'https://voice.test/v1/transcribe',
            'services.voice_asr.token' => 'asr-secret-never-return',
            'services.voice_tts.url' => 'https://voice.test/v1/synthesize',
            'services.voice_tts.token' => 'tts-secret-never-return',
        ]);

        $response = $this->actingAs(User::factory()->create())->getJson('/assistant/voice/status');

        $response->assertOk()
            ->assertJsonPath('server_stt', true)
            ->assertJsonPath('server_tts', true)
            ->assertJsonPath('server_stt_token_configured', true)
            ->assertJsonPath('server_tts_token_configured', true)
            ->assertJsonPath('remote_batch_enabled', true);
        $this->assertStringNotContainsString('asr-secret-never-return', $response->getContent());
        $this->assertStringNotContainsString('tts-secret-never-return', $response->getContent());
    }


    public function test_local_chat_status_checks_the_real_qwen_gateway_health(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.ai_gateway.url' => 'http://127.0.0.1:7008',
            'services.ai_gateway.token' => 'local-ai-token',
            'services.ai_gateway.health_url' => 'http://127.0.0.1:7008/ready',
        ]);
        Http::fake(['http://127.0.0.1:7008/ready' => Http::response(['ok' => false, 'model' => 'qwen3:1.7b'], 503)]);

        $response = $this->actingAs(User::factory()->create())->getJson('/assistant/voice/status');

        $response->assertOk()
            ->assertJsonPath('chat_gateway_ready', false)
            ->assertJsonFragment(['chat_gateway_message' => 'برای پاسخ‌گویی در حالت خودمیزبان، این تنظیمات لازم است: مدل زبانی محلی آماده نیست؛ start.cmd را اجرا کن و سلامت /ready را بررسی کن. هیچ سرویس ابری فراخوانی نمی‌شود.']);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'http://127.0.0.1:7008/ready');
    }

    public function test_local_only_chat_returns_actionable_missing_gateway_configuration(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.ai_gateway.url' => '',
            'services.ai_gateway.token' => '',
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->postJson('/assistant/chat/stream', ['message' => 'سلام']);

        $response->assertStatus(503)
            ->assertJsonPath('code', 'private_ai_gateway_not_configured')
            ->assertJsonFragment(['message' => 'برای پاسخ‌گویی در حالت خودمیزبان، این تنظیمات لازم است: FARAST_AI_GATEWAY_URL، FARAST_AI_GATEWAY_TOKEN. هیچ سرویس ابری فراخوانی نمی‌شود.']);
    }

    public function test_local_only_voice_status_lists_missing_stream_dependencies_without_secrets(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.voice_stream.url' => '',
            'services.voice_stream.gateway_secret' => '',
        ]);
        $router = \Mockery::mock(VoiceProviderRouter::class);
        $router->shouldReceive('best')->once()->with('fa-IR')->andReturn(null);
        $this->app->instance(VoiceProviderRouter::class, $router);

        $response = $this->actingAs(User::factory()->create())->getJson('/editor/voice/status');

        $response->assertOk()
            ->assertJsonPath('mode', 'none')
            ->assertJsonPath('missing.0', 'VOICE_STREAM_URL')
            ->assertJsonPath('missing.1', 'VOICE_GATEWAY_SECRET')
            ->assertJsonPath('missing.2', 'حساب موتور Sherpa-ONNX فارسی در پایگاه داده')
            ->assertJsonPath('missing.3', 'سرویس زنده یا موتور Sherpa اجرا نشده است؛ start.cmd را اجرا کن و سلامت /health را بررسی کن');
    }

    public function test_local_only_assistant_status_does_not_claim_chat_is_ready_without_a_private_llm_gateway(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.ai_gateway.url' => '',
            'services.ai_gateway.token' => '',
        ]);

        $response = $this->actingAs(User::factory()->create())->getJson('/assistant/voice/status');

        $response->assertOk()
            ->assertJsonPath('local_only', true)
            ->assertJsonPath('chat_gateway_ready', false)
            ->assertJsonFragment(['chat_gateway_message' => 'برای پاسخ‌گویی در حالت خودمیزبان، این تنظیمات لازم است: FARAST_AI_GATEWAY_URL، FARAST_AI_GATEWAY_TOKEN یا FARAST_VOICE_TOKEN. هیچ سرویس ابری فراخوانی نمی‌شود.']);
    }


    public function test_explicit_remote_batch_voice_opt_in_allows_render_voice_without_enabling_cloud_chat(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.voice.remote_batch_enabled' => true,
            'services.ai_gateway.url' => '',
            'services.ai_gateway.token' => '',
            'services.voice_asr.url' => 'https://voice.test/v1/transcribe',
            'services.voice_asr.token' => 'asr-test-token',
            'services.voice_tts.url' => 'https://voice.test/v1/synthesize',
            'services.voice_tts.token' => 'tts-test-token',
            'services.voice_tts.voice_id' => 'farast-fa-male-v1',
        ]);
        Http::fake([
            'https://voice.test/v1/transcribe' => Http::response(['text' => 'سلام فراست'], 200),
            'https://voice.test/v1/synthesize' => Http::response('fake-mp3-bytes', 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        $user = User::factory()->create();
        $transcription = $this->actingAs($user)->post('/assistant/transcribe', [
            'audio' => UploadedFile::fake()->createWithContent('voice.wav', $this->wavSample()),
            'locale' => 'fa-IR',
        ]);
        $transcription->assertOk()->assertJsonPath('text', 'سلام فراست');

        $speech = $this->actingAs($user)->postJson('/assistant/speak', ['text' => 'سلام']);
        $speech->assertOk()->assertHeader('Content-Type', 'audio/mpeg');

        $chat = $this->actingAs($user)->postJson('/assistant/chat/stream', ['message' => 'سلام']);
        $chat->assertStatus(503)->assertJsonPath('code', 'private_ai_gateway_not_configured');

        Http::assertSentCount(2);
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.test/v1/transcribe'
            && $request->hasHeader('Authorization', 'Bearer asr-test-token')
        );
        Http::assertSent(fn (ClientRequest $request) =>
            $request->url() === 'https://voice.test/v1/synthesize'
            && $request->hasHeader('Authorization', 'Bearer tts-test-token')
        );
    }

    public function test_online_non_streaming_chat_uses_render_gateway_without_a_direct_groq_key(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.ai_gateway.url' => 'https://voice-typing-r5r7.onrender.com',
            'services.ai_gateway.token' => 'render-gateway-token',
        ]);
        $original = getenv('GROQ_API_KEY');
        putenv('GROQ_API_KEY=');
        $_ENV['GROQ_API_KEY'] = '';
        $_SERVER['GROQ_API_KEY'] = '';
        Http::fake([
            'https://voice-typing-r5r7.onrender.com/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'پاسخ از درگاه Render']]],
            ], 200),
        ]);

        try {
            $response = $this->actingAs(User::factory()->create())
                ->postJson('/assistant/chat', ['message' => 'سلام']);

            $response->assertOk()
                ->assertJsonPath('provider', 'farast-ai-gateway')
                ->assertJsonPath('reply', 'پاسخ از درگاه Render');
            Http::assertSentCount(1);
            Http::assertSent(fn (ClientRequest $request) =>
                $request->url() === 'https://voice-typing-r5r7.onrender.com/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer render-gateway-token')
            );
        } finally {
            if ($original === false) {
                putenv('GROQ_API_KEY');
                unset($_ENV['GROQ_API_KEY'], $_SERVER['GROQ_API_KEY']);
            } else {
                putenv('GROQ_API_KEY='.$original);
                $_ENV['GROQ_API_KEY'] = $original;
                $_SERVER['GROQ_API_KEY'] = $original;
            }
        }
    }

    public function test_online_streaming_chat_does_not_bypass_render_when_direct_groq_is_also_configured(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.ai_gateway.url' => 'https://voice-typing-r5r7.onrender.com',
            'services.ai_gateway.token' => 'render-gateway-token',
        ]);
        $original = getenv('GROQ_API_KEY');
        putenv('GROQ_API_KEY=direct-groq-must-not-be-used');
        $_ENV['GROQ_API_KEY'] = 'direct-groq-must-not-be-used';
        $_SERVER['GROQ_API_KEY'] = 'direct-groq-must-not-be-used';
        $streamBody = 'data: '.json_encode(['choices' => [['delta' => ['content' => 'پاسخ جریانی Render']]]], JSON_UNESCAPED_UNICODE)."\n\ndata: [DONE]\n\n";
        Http::fake([
            'https://voice-typing-r5r7.onrender.com/v1/chat/completions' => Http::response($streamBody, 200, ['Content-Type' => 'text/event-stream']),
            'https://api.groq.com/*' => Http::response(['choices' => [['delta' => ['content' => 'نباید استفاده شود']]]], 200),
        ]);

        try {
            $response = $this->actingAs(User::factory()->create())
                ->post('/assistant/chat/stream', ['message' => 'سلام']);

            $response->assertOk();
            $this->assertStringContainsString('پاسخ جریانی Render', $response->streamedContent());
            $this->assertStringNotContainsString('نباید استفاده شود', $response->streamedContent());
            Http::assertSentCount(1);
            Http::assertSent(fn (ClientRequest $request) =>
                $request->url() === 'https://voice-typing-r5r7.onrender.com/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer render-gateway-token')
            );
        } finally {
            if ($original === false) {
                putenv('GROQ_API_KEY');
                unset($_ENV['GROQ_API_KEY'], $_SERVER['GROQ_API_KEY']);
            } else {
                putenv('GROQ_API_KEY='.$original);
                $_ENV['GROQ_API_KEY'] = $original;
                $_SERVER['GROQ_API_KEY'] = $original;
            }
        }
    }

    public function test_cloud_voice_status_does_not_claim_render_chat_ready_without_a_gateway_token(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.ai_gateway.url' => 'https://voice-typing-r5r7.onrender.com',
            'services.ai_gateway.token' => '',
        ]);

        $response = $this->actingAs(User::factory()->create())->getJson('/assistant/voice/status');

        $response->assertOk()
            ->assertJsonPath('local_only', false)
            ->assertJsonPath('chat_gateway_ready', false);
        $this->assertStringContainsString('FARAST_VOICE_TOKEN', (string) $response->json('chat_gateway_message'));
    }

}
