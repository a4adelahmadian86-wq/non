<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Services\ProductAiAccountBroker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProductAiBrokerController extends Controller
{
    private function authorizeSupervisor(Request $request): void
    {
        $expected = trim((string) config('services.product_ai_broker_token', ''));
        $supplied = trim((string) $request->bearerToken());
        abort_unless($expected !== '' && $supplied !== '' && hash_equals($expected, $supplied), 401);
    }

    public function status(Request $request, ProductAiAccountBroker $broker): JsonResponse
    {
        $this->authorizeSupervisor($request);
        $accounts = $broker->publicStatus();
        $readyText = collect($accounts)->contains(fn ($item) => $item['ready_for_text'] ?? false);
        $readyVision = collect($accounts)->contains(fn ($item) => $item['ready_for_vision'] ?? false);
        $readyAudio = collect($accounts)->contains(fn ($item) => $item['ready_for_audio'] ?? false);

        return response()->json([
            'configured' => true,
            'ready_for_text' => $readyText,
            'ready_for_vision' => $readyVision,
            'ready_for_audio' => $readyAudio,
            'accounts' => $accounts,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function lease(Request $request, ProductAiAccountBroker $broker): JsonResponse
    {
        $this->authorizeSupervisor($request);
        $data = $request->validate([
            'capability' => ['required', 'in:text,vision,audio'],
            'estimated_tokens' => ['nullable', 'integer', 'min:0', 'max:2000000'],
        ]);

        try {
            $lease = $broker->lease($data['capability'], (int) ($data['estimated_tokens'] ?? 0));

            return response()->json($lease)->header('Cache-Control', 'no-store, private');
        } catch (Throwable $exception) {
            Log::notice('farast.product_ai.no_capacity', [
                'capability' => $data['capability'],
                'error_class' => get_class($exception),
            ]);

            return response()->json(['error' => 'no_eligible_ai_provider_capacity'], 503)
                ->header('Retry-After', '30')
                ->header('Cache-Control', 'no-store, private');
        }
    }

    public function report(Request $request, ProductAiAccountBroker $broker): JsonResponse
    {
        $this->authorizeSupervisor($request);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'success' => ['required', 'boolean'],
            'http_status' => ['nullable', 'integer', 'min:0', 'max:599'],
            'input_tokens' => ['nullable', 'integer', 'min:0'],
            'output_tokens' => ['nullable', 'integer', 'min:0'],
            'latency_ms' => ['nullable', 'integer', 'min:0'],
            'retry_after_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'error_code' => ['nullable', 'string', 'max:80'],
            'rate_limits' => ['nullable', 'array'],
            'rate_limits.requests_limit' => ['nullable', 'integer', 'min:0'],
            'rate_limits.requests_remaining' => ['nullable', 'integer', 'min:0'],
            'rate_limits.tokens_limit' => ['nullable', 'integer', 'min:0'],
            'rate_limits.tokens_remaining' => ['nullable', 'integer', 'min:0'],
            'rate_limits.reset_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
        ]);

        $broker->report($data['request_id'], $data);

        return response()->json(['recorded' => true])->header('Cache-Control', 'no-store, private');
    }
}
