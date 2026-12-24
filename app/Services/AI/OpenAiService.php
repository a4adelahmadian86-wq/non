<?php

namespace App\Services\AI;

use App\Models\SiteSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Server-side client for OpenAI's Responses API (default model: GPT-6.3 Astra).
 *
 * GPT-6.3 Astra is documented for POST /v1/responses only (no Chat Completions),
 * so every call here goes through the Responses API and parses output_text items.
 * The credential comes from the deployment environment (OPENAI_API_KEY) and is
 * never sent to the browser.
 */
final class OpenAiService
{
    public const DEFAULT_MODEL = 'gpt-6.3-astra';

    private const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    /**
     * Resolve the configured credential and model. An admin-entered model name
     * in the existing assistant setting is honoured when it names an OpenAI
     * model, otherwise the configured OpenAI model is used.
     *
     * @return array{key:string,model:string}
     */
    public function resolve(): array
    {
        $key = trim((string) config('services.openai.key', ''));
        $model = trim((string) config('services.openai.model', self::DEFAULT_MODEL)) ?: self::DEFAULT_MODEL;

        try {
            $candidates = [
                (string) SiteSetting::read('assistant_openai_model', ''),
                (string) SiteSetting::read('assistant_groq_model', ''),
                (string) SiteSetting::read('gemini_model', ''),
            ];
            foreach ($candidates as $candidate) {
                $candidate = trim($candidate);
                // A model name entered in the site's existing model fields that is an
                // OpenAI reasoning model (e.g. gpt-6.3-astra) is routed here.
                if ($candidate !== '' && preg_match('/^(gpt-6|gpt-5|o\d)/i', $candidate) === 1) {
                    $model = $candidate;
                    break;
                }
            }
        } catch (\Throwable) {
            // Database not ready; keep the env/config values.
        }

        return ['key' => $key, 'model' => $model];
    }

    public function configured(): bool
    {
        return $this->resolve()['key'] !== '';
    }

    public function baseUrl(): string
    {
        return rtrim(trim((string) config('services.openai.base_url', self::DEFAULT_BASE_URL)) ?: self::DEFAULT_BASE_URL, '/');
    }

    /**
     * Build a Responses API request body.
     *
     * @param array<int,array{role:string,content:string}> $conversation user/assistant turns only
     * @param array<string,mixed>|null $textFormat Responses `text.format` (e.g. json_schema)
     * @return array<string,mixed>
     */
    public function buildPayload(string $model, ?string $system, array $conversation, int $maxTokens = 500, ?array $textFormat = null, string $effort = 'low'): array
    {
        $payload = [
            'model' => $model,
            'input' => array_values(array_map(static function (array $message): array {
                $role = ($message['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';

                return ['role' => $role, 'content' => (string) ($message['content'] ?? '')];
            }, $conversation)),
            'max_output_tokens' => $maxTokens,
        ];

        if ($system !== null && trim($system) !== '') {
            $payload['instructions'] = $system;
        }

        if ($textFormat !== null) {
            $payload['text'] = ['format' => $textFormat];
        }

        // Reasoning effort applies to the GPT-6/5 and o-series reasoning models.
        // Plain chat models reject the parameter, so only send it when supported.
        if (preg_match('/^(gpt-6|gpt-5|o\d)/i', $model) === 1) {
            $payload['reasoning'] = ['effort' => $effort];
        }

        return $payload;
    }

    /**
     * Non-streaming Responses API call.
     *
     * @param array<int,array{role:string,content:string}> $conversation
     * @param array{model?:string,max_tokens?:int,text_format?:array<string,mixed>|null,effort?:string,timeout?:int,connect_timeout?:int} $options
     * @return array{text:string,model:string,interaction_id:?string,http_status:int,usage:array{input_tokens:int,output_tokens:int,total_tokens:int}}
     */
    public function chat(array $conversation, string $system, array $options = []): array
    {
        $resolved = $this->resolve();
        if ($resolved['key'] === '') {
            throw new RuntimeException('openai_not_configured');
        }

        $model = trim((string) ($options['model'] ?? $resolved['model'])) ?: self::DEFAULT_MODEL;
        $payload = $this->buildPayload(
            $model,
            $system,
            $conversation,
            (int) ($options['max_tokens'] ?? 500),
            $options['text_format'] ?? null,
            (string) ($options['effort'] ?? 'low'),
        );

        $response = Http::withToken($resolved['key'])
            ->acceptJson()
            ->connectTimeout((int) ($options['connect_timeout'] ?? 8))
            ->timeout((int) ($options['timeout'] ?? 90))
            ->post($this->baseUrl().'/responses', $payload);

        if (! $response->successful()) {
            throw new RuntimeException($this->errorCode($response->status()));
        }

        $text = self::extractText((array) $response->json());
        if ($text === '') {
            throw new RuntimeException('openai_invalid_shape');
        }

        $usage = (array) $response->json('usage', []);

        return [
            'text' => $text,
            'model' => (string) ($response->json('model') ?: $model),
            'interaction_id' => is_string($response->json('id')) ? $response->json('id') : null,
            'http_status' => $response->status(),
            'usage' => [
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
                'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
            ],
        ];
    }

    /**
     * Start a streaming Responses API call and return the raw HTTP response.
     *
     * @param array<int,array{role:string,content:string}> $conversation
     * @param array{model?:string,max_tokens?:int,effort?:string,timeout?:int,connect_timeout?:int} $options
     */
    public function stream(array $conversation, string $system, array $options = []): Response
    {
        $resolved = $this->resolve();
        if ($resolved['key'] === '') {
            throw new RuntimeException('openai_not_configured');
        }

        $model = trim((string) ($options['model'] ?? $resolved['model'])) ?: self::DEFAULT_MODEL;
        $payload = $this->buildPayload(
            $model,
            $system,
            $conversation,
            (int) ($options['max_tokens'] ?? 500),
            null,
            (string) ($options['effort'] ?? 'low'),
        );
        $payload['stream'] = true;

        return Http::withToken($resolved['key'])
            ->accept('text/event-stream')
            ->withOptions(['stream' => true])
            ->connectTimeout((int) ($options['connect_timeout'] ?? 8))
            ->timeout((int) ($options['timeout'] ?? 120))
            ->post($this->baseUrl().'/responses', $payload);
    }

    /**
     * Read the concatenated assistant text from a Responses API payload.
     *
     * @param array<string,mixed> $body
     */
    public static function extractText(array $body): string
    {
        $text = '';
        foreach ((array) ($body['output'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            foreach ((array) ($item['content'] ?? []) as $content) {
                if (is_array($content) && ($content['type'] ?? null) === 'output_text' && isset($content['text'])) {
                    $text .= (string) $content['text'];
                }
            }
        }
        if ($text === '' && is_string($body['output_text'] ?? null)) {
            $text = (string) $body['output_text'];
        }

        return trim($text);
    }

    /**
     * Text delta carried by one streaming event, if any. Handles both the
     * Responses API (`response.output_text.delta`) and the OpenAI-compatible
     * chat-completions chunk shape used by the existing gateways.
     *
     * @param array<string,mixed> $event decoded SSE JSON payload
     */
    public static function extractStreamDelta(array $event): ?string
    {
        $type = (string) ($event['type'] ?? '');
        if ($type === 'response.output_text.delta' && is_string($event['delta'] ?? null)) {
            return $event['delta'];
        }
        $delta = data_get($event, 'choices.0.delta.content');

        return is_string($delta) && $delta !== '' ? $delta : null;
    }

    /**
     * Lightweight credential/model probe (used by tests and diagnostics).
     *
     * @return array{reachable:bool,successful:bool,status:int,model_available:bool,models_count:int}
     */
    public function probe(string $key, string $model): array
    {
        $response = Http::withToken($key)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(10)
            ->get($this->baseUrl().'/models');

        if (! $response->successful()) {
            return [
                'reachable' => true,
                'successful' => false,
                'status' => $response->status(),
                'model_available' => false,
                'models_count' => 0,
            ];
        }

        $ids = collect($response->json('data', []))
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->values();

        return [
            'reachable' => true,
            'successful' => true,
            'status' => $response->status(),
            'model_available' => $ids->contains($model),
            'models_count' => $ids->count(),
        ];
    }

    private function errorCode(int $status): string
    {
        return match (true) {
            $status === 401, $status === 403 => 'openai_auth_failed',
            $status === 429 => 'openai_rate_limited',
            $status === 503 => 'openai_service_unavailable',
            default => 'openai_http_'.$status,
        };
    }
}
