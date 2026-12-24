<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Models\User;
use App\Services\AI\Providers\GeminiEditorProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenAiAstraIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function openAiConfig(): void
    {
        config([
            'services.voice.local_only' => false,
            'services.openai.key' => 'sk-test-astra',
            'services.openai.model' => 'gpt-6.3-astra',
            'services.openai.base_url' => 'https://api.openai.com/v1',
            'services.ai_gateway.url' => '',
            'services.ai_gateway.token' => '',
            'services.ai_gateway.fallback_url' => '',
            'services.ai_gateway.fallback_token' => '',
            'services.gemini.key' => '',
            'services.groq.key' => '',
        ]);
    }

    private function astraChatResponse(string $text = 'سلام! این پاسخ GPT-6.3 Astra است.'): array
    {
        return [
            'id' => 'resp_astra_1',
            'model' => 'gpt-6.3-astra',
            'output' => [[
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => $text]],
            ]],
            'usage' => ['input_tokens' => 120, 'output_tokens' => 24, 'total_tokens' => 144],
        ];
    }

    public function test_assistant_chat_uses_gpt_6_3_astra_through_the_responses_api(): void
    {
        $this->openAiConfig();
        $user = User::factory()->create();

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response($this->astraChatResponse(), 200),
        ]);

        $response = $this->actingAs($user)->postJson('/assistant/chat', ['message' => 'سلام']);

        $response->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('provider', 'openai')
            ->assertJsonPath('reply', 'سلام! این پاسخ GPT-6.3 Astra است.');

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request): bool {
            $body = $request->data();
            $last = collect($body['input'] ?? [])->last();

            return $request->url() === 'https://api.openai.com/v1/responses'
                && $request->header('Authorization') === ['Bearer sk-test-astra']
                && ($body['model'] ?? null) === 'gpt-6.3-astra'
                && is_string($body['instructions'] ?? null) && $body['instructions'] !== ''
                && ($body['reasoning']['effort'] ?? null) === 'low'
                && ($body['max_output_tokens'] ?? null) === 500
                && ($last['role'] ?? null) === 'user'
                && ($last['content'] ?? null) === 'سلام'
                && ! isset($body['messages']);
        });
    }

    public function test_model_name_set_in_the_site_model_field_is_routed_to_gpt_6_3_astra(): void
    {
        $this->openAiConfig();
        config(['services.openai.model' => 'gpt-5-mini']);
        SiteSetting::write('assistant_groq_model', 'gpt-6.3-astra');
        $user = User::factory()->create();

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response($this->astraChatResponse('پاسخ با مدل ثبت‌شده'), 200),
        ]);

        $this->actingAs($user)->postJson('/assistant/chat', ['message' => 'سلام'])
            ->assertOk()
            ->assertJsonPath('provider', 'openai')
            ->assertJsonPath('reply', 'پاسخ با مدل ثبت‌شده');

        Http::assertSent(fn (ClientRequest $request): bool =>
            $request->url() === 'https://api.openai.com/v1/responses'
            && ($request->data()['model'] ?? null) === 'gpt-6.3-astra'
        );
    }

    public function test_assistant_chat_falls_back_to_gateway_when_openai_fails(): void
    {
        $this->openAiConfig();
        config([
            'services.ai_gateway.url' => 'https://gateway.example',
            'services.ai_gateway.token' => 'gateway-test-token',
        ]);
        $user = User::factory()->create();

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(['error' => ['message' => 'boom']], 500),
            'https://gateway.example/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'پاسخ جایگزین درگاه']]],
            ], 200, ['X-Farast-AI-Provider' => 'gemini']),
        ]);

        $this->actingAs($user)->postJson('/assistant/chat', ['message' => 'سلام'])
            ->assertOk()
            ->assertJsonPath('provider', 'farast-ai-gateway')
            ->assertJsonPath('reply', 'پاسخ جایگزین درگاه');

        Http::assertSentCount(2);
    }

    public function test_assistant_stream_emits_openai_responses_text_deltas(): void
    {
        $this->openAiConfig();
        $user = User::factory()->create();

        $sse = "data: {\"type\":\"response.output_text.delta\",\"delta\":\"سلام \"}\n\n"
            ."data: {\"type\":\"response.output_text.delta\",\"delta\":\"دنیا\"}\n\n"
            ."data: [DONE]\n\n";

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream']),
        ]);

        $response = $this->actingAs($user)->post('/assistant/chat/stream', ['message' => 'سلام']);
        $response->assertOk();
        $content = $response->streamedContent();

        $this->assertStringContainsString('"delta":"سلام "', $content);
        $this->assertStringContainsString('"delta":"دنیا"', $content);
        $this->assertStringContainsString('"done":true', $content);

        Http::assertSent(fn (ClientRequest $request): bool =>
            $request->url() === 'https://api.openai.com/v1/responses'
            && ($request->data()['model'] ?? null) === 'gpt-6.3-astra'
            && ($request->data()['stream'] ?? false) === true
        );
    }

    public function test_editor_ai_uses_gpt_6_3_astra_responses_with_json_schema(): void
    {
        $this->openAiConfig();

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'id' => 'resp_astra_editor',
                'model' => 'gpt-6.3-astra',
                'output' => [[
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => '{"text":"نسخه کوتاه"}']],
                ]],
                'usage' => ['input_tokens' => 60, 'output_tokens' => 8, 'total_tokens' => 68],
            ], 200),
        ]);

        $result = app(GeminiEditorProvider::class)->execute(
            ['name' => 'selection.shorten', 'result' => 'text'],
            ['text' => 'این یک متن طولانی برای آزمایش است.', 'context' => []],
            'astra-editor-request',
        );

        $this->assertSame(['text' => 'نسخه کوتاه'], $result['result']);
        $this->assertSame('gpt-6.3-astra', $result['model']);
        $this->assertSame('resp_astra_editor', $result['provider_interaction_id']);
        $this->assertFalse($result['fallback_used']);
        $this->assertSame(['input_tokens' => 60, 'output_tokens' => 8, 'total_tokens' => 68], $result['usage']);

        Http::assertSent(function (ClientRequest $request): bool {
            $body = $request->data();

            return $request->url() === 'https://api.openai.com/v1/responses'
                && $request->header('Authorization') === ['Bearer sk-test-astra']
                && $request->header('X-Farast-Request-Id') === ['astra-editor-request']
                && ($body['model'] ?? null) === 'gpt-6.3-astra'
                && ($body['instructions'] ?? null) !== ''
                && ($body['reasoning']['effort'] ?? null) === 'low'
                && ($body['text']['format']['type'] ?? null) === 'json_schema'
                && ($body['text']['format']['name'] ?? null) === 'farast_result'
                && ($body['text']['format']['strict'] ?? false) === true
                && is_array($body['text']['format']['schema'] ?? null);
        });
    }

    public function test_local_only_mode_never_calls_openai_or_any_cloud_provider(): void
    {
        $this->openAiConfig();
        config(['services.voice.local_only' => true]);
        Http::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/assistant/chat', ['message' => 'سلام'])->assertStatus(503);

        Http::assertNothingSent();
    }
}
