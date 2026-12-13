<?php

namespace App\Services;

use App\Models\AiProviderAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class ProductAiAccountBroker
{
    private const PROVIDERS = ['cloudflare', 'groq', 'gemini'];
    private const CLOUDFLARE_FREE_DAILY_NEURONS = 10000;

    /**
     * Reserve capacity atomically across every key in the same provider account group.
     * Keys sharing one billing account therefore never multiply that account's quota.
     */
    private function estimateProviderUnits(
        AiProviderAccount $account,
        string $capability,
        int $inputTokens = 0,
        int $outputTokens = 0,
        int $minimumUnits = 0,
    ): int {
        if ($account->provider !== 'cloudflare') {
            return 0;
        }

        $model = (string) data_get($account->models, $capability, '');
        [$inputRate, $outputRate] = match (true) {
            str_contains($model, 'gpt-oss-120b') => [31818, 68182],
            str_contains($model, 'gpt-oss-20b') => [18182, 27273],
            str_contains($model, 'moondream3.1-9B-A2B') => [27273, 90909],
            default => [0, 0],
        };

        $calculated = (int) ceil(($inputTokens * $inputRate + $outputTokens * $outputRate) / 1000000);

        return max($minimumUnits, $calculated);
    }

    public function lease(string $capability, int $estimatedTokens = 0, int $estimatedProviderUnits = 0, string $purpose = 'file_analysis'): array
    {
        if (! in_array($capability, ['text', 'vision', 'audio'], true)) {
            throw new RuntimeException('unsupported_ai_capability');
        }

        $candidateQuery = AiProviderAccount::query()
            ->whereIn('provider', self::PROVIDERS)
            // Defense in depth: only the first active billing group for a provider
            // may be routed, even if legacy/manual rows contain extra groups.
            ->whereRaw("quota_group = (SELECT provider_group.quota_group FROM ai_provider_accounts AS provider_group WHERE provider_group.provider = ai_provider_accounts.provider AND provider_group.deleted_at IS NULL ORDER BY provider_group.id ASC LIMIT 1)")
            ->where('enabled', true)
            ->where('provider_terms_confirmed', true)
            ->where('free_tier_confirmed', true)
            ->where('privacy_confirmed', true)
            ->whereNotNull('credentials')
            ->where('credentials', '!=', '')
            ->whereNotNull('last_success_at')
            ->whereJsonContains('capabilities', $capability)
            ->where(fn ($query) => $query->whereNull('cooldown_until')->orWhere('cooldown_until', '<=', now()));
        if ($capability === 'vision') {
            $candidateQuery->whereIn('provider', ['cloudflare', 'groq'])->where('vision_privacy_confirmed', true);
        } elseif ($capability === 'audio') {
            $candidateQuery->whereIn('provider', ['cloudflare', 'groq'])->where('audio_privacy_confirmed', true);
            if ($estimatedProviderUnits <= 0) {
                // Cloudflare Whisper needs a safe duration-based Neuron reservation.
                // Unknown containers may use Groq only; never send an unmetered request.
                $candidateQuery->where('provider', 'groq');
            }
        }
        if ($purpose !== 'product_metadata') {
            $candidateQuery->where('provider', '!=', 'gemini');
        }
        $candidateQuery->where(function ($query) {
            $query->where('provider', '!=', 'groq')->orWhere('zdr_confirmed', true);
        })->where(function ($query) {
            $query->where('provider', '!=', 'cloudflare')->orWhereNotNull('account_identifier');
        });

        $candidates = $candidateQuery
            ->select([
                'id', 'provider', 'account_identifier', 'quota_group', 'models', 'capabilities',
                'enabled', 'free_tier_confirmed', 'privacy_confirmed', 'content_training_confirmed',
                'provider_terms_confirmed', 'vision_privacy_confirmed', 'audio_privacy_confirmed',
                'zdr_confirmed', 'cooldown_until', 'last_success_at', 'priority', 'last_used_at',
                'last_latency_ms', 'max_concurrency', 'requests_per_minute', 'requests_per_day',
                'requests_per_month', 'tokens_per_minute', 'tokens_per_day', 'tokens_per_month', 'daily_provider_units_limit',
            ])
            ->orderBy('priority')
            ->orderBy('last_used_at')
            ->orderBy('last_latency_ms')
            ->orderBy('id')
            ->get()
            ->filter(fn (AiProviderAccount $account) => $account->isEligibleFor($capability, $purpose));

        $blockedGroups = [];
        foreach ($candidates as $candidate) {
            $groupKey = $candidate->provider.'|'.$candidate->quota_group;
            if (isset($blockedGroups[$groupKey])) {
                continue;
            }
            $lease = DB::transaction(function () use ($candidate, $capability, $estimatedTokens, $estimatedProviderUnits, $purpose) {
                // Lock every key in the shared quota group in stable ID order to
                // serialize reservations without cross-key deadlock cycles.
                $groupAccounts = AiProviderAccount::query()
                    ->where('provider', $candidate->provider)
                    ->where('quota_group', $candidate->quota_group)
                    ->orderBy('id')
                    ->select([
                        'id', 'requests_per_minute', 'requests_per_day', 'requests_per_month',
                        'tokens_per_minute', 'tokens_per_day', 'tokens_per_month', 'daily_provider_units_limit', 'max_concurrency',
                    ])
                    ->lockForUpdate()
                    ->get();
                if ($groupAccounts->isEmpty()) {
                    return null;
                }

                $account = AiProviderAccount::query()->lockForUpdate()->find($candidate->id);
                if (! $account || ! $account->isEligibleFor($capability, $purpose)) {
                    return null;
                }
                $apiKey = $account->getApiKey();
                if ($apiKey === '') {
                    $account->forceFill(['enabled' => false, 'last_success_at' => null, 'last_failure_code' => 'credential_decryption_failed'])->save();
                    return null;
                }

                $now = now();
                $groupIds = $groupAccounts->pluck('id')->all();
                DB::table('ai_provider_usage_events')
                    ->whereIn('ai_provider_account_id', $groupIds)
                    ->where('status', 'reserved')
                    ->where('lease_expires_at', '<=', $now)
                    ->update(['status' => 'failed', 'error_code' => 'lease_expired', 'completed_at' => $now, 'updated_at' => $now]);
                $minuteStart = $now->copy()->subMinute();
                $monthStart = $now->copy()->startOfMonth();
                $quotaDay = $now->copy()->setTimezone('UTC')->toDateString();

                $base = DB::table('ai_provider_usage_events')
                    ->join('ai_provider_accounts', 'ai_provider_accounts.id', '=', 'ai_provider_usage_events.ai_provider_account_id')
                    ->where('ai_provider_accounts.provider', $account->provider)
                    ->where('ai_provider_usage_events.quota_group', $account->quota_group);

                $minuteRequests = (clone $base)->where('ai_provider_usage_events.created_at', '>=', $minuteStart)
                    ->whereIn('ai_provider_usage_events.status', ['reserved', 'succeeded', 'failed'])->count();
                $dayQuery = (clone $base)->where('ai_provider_usage_events.quota_day', $quotaDay)
                    ->whereIn('ai_provider_usage_events.status', ['reserved', 'succeeded', 'failed']);
                $dayRequests = (clone $dayQuery)->count();
                $monthQuery = (clone $base)->where('ai_provider_usage_events.created_at', '>=', $monthStart)
                    ->whereIn('ai_provider_usage_events.status', ['reserved', 'succeeded', 'failed']);
                $monthRequests = (clone $monthQuery)->count();

                $minuteTokens = (int) (clone $base)->where('ai_provider_usage_events.created_at', '>=', $minuteStart)
                    ->whereIn('ai_provider_usage_events.status', ['reserved', 'succeeded', 'failed'])
                    ->sum(DB::raw('input_tokens + output_tokens + reserved_tokens'));
                $dayTokens = (int) (clone $dayQuery)->sum(DB::raw('input_tokens + output_tokens + reserved_tokens'));
                $monthTokens = (int) (clone $monthQuery)->sum(DB::raw('input_tokens + output_tokens + reserved_tokens'));
                $dayProviderUnits = (int) (clone $base)
                    ->where('ai_provider_usage_events.quota_day', $quotaDay)
                    ->whereIn('ai_provider_usage_events.status', ['reserved', 'succeeded', 'failed'])
                    ->sum(DB::raw('provider_units + reserved_provider_units'));
                $active = (clone $base)->where('ai_provider_usage_events.status', 'reserved')
                    ->where('ai_provider_usage_events.lease_expires_at', '>', $now)->count();

                $limits = [
                    'requests_per_minute' => $groupAccounts->pluck('requests_per_minute')->filter(fn ($v) => $v !== null)->min(),
                    'requests_per_day' => $groupAccounts->pluck('requests_per_day')->filter(fn ($v) => $v !== null)->min(),
                    'requests_per_month' => $groupAccounts->pluck('requests_per_month')->filter(fn ($v) => $v !== null)->min(),
                    'tokens_per_minute' => $groupAccounts->pluck('tokens_per_minute')->filter(fn ($v) => $v !== null)->min(),
                    'tokens_per_day' => $groupAccounts->pluck('tokens_per_day')->filter(fn ($v) => $v !== null)->min(),
                    'tokens_per_month' => $groupAccounts->pluck('tokens_per_month')->filter(fn ($v) => $v !== null)->min(),
                    'daily_provider_units_limit' => $groupAccounts->pluck('daily_provider_units_limit')->filter(fn ($v) => $v !== null)->min(),
                ];
                if ($account->provider === 'cloudflare') {
                    $limits['daily_provider_units_limit'] = min(
                        self::CLOUDFLARE_FREE_DAILY_NEURONS,
                        $limits['daily_provider_units_limit'] ?? self::CLOUDFLARE_FREE_DAILY_NEURONS,
                    );
                }
                $estimatedUnits = $account->provider === 'cloudflare'
                    ? max($estimatedProviderUnits, $this->estimateProviderUnits($account, $capability, 0, $estimatedTokens))
                    : 0;

                if (($limits['requests_per_minute'] !== null && $minuteRequests >= $limits['requests_per_minute'])
                    || ($limits['requests_per_day'] !== null && $dayRequests >= $limits['requests_per_day'])
                    || ($limits['requests_per_month'] !== null && $monthRequests >= $limits['requests_per_month'])
                    || ($limits['tokens_per_minute'] !== null && $minuteTokens + $estimatedTokens > $limits['tokens_per_minute'])
                    || ($limits['tokens_per_day'] !== null && $dayTokens + $estimatedTokens > $limits['tokens_per_day'])
                    || ($limits['tokens_per_month'] !== null && $monthTokens + $estimatedTokens > $limits['tokens_per_month'])
                    || ($limits['daily_provider_units_limit'] !== null && $dayProviderUnits + $estimatedUnits > $limits['daily_provider_units_limit'])
                    || $active >= max(1, (int) $groupAccounts->min('max_concurrency'))) {
                    return null;
                }

                $requestId = (string) Str::uuid();
                $account->forceFill(['last_used_at' => $now])->save();
                DB::table('ai_provider_usage_events')->insert([
                    'ai_provider_account_id' => $account->id,
                    'request_id' => $requestId,
                    'quota_group' => $account->quota_group,
                    'capability' => $capability,
                    'purpose' => $purpose,
                    'quota_day' => $quotaDay,
                    'status' => 'reserved',
                    'reserved_tokens' => max(0, $estimatedTokens),
                    'reserved_provider_units' => max(0, $estimatedUnits),
                    'lease_expires_at' => $now->copy()->addMinutes(15),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return [
                    'request_id' => $requestId,
                    'account_id' => $account->id,
                    'provider' => $account->provider,
                    'account_identifier' => $account->account_identifier,
                    'api_key' => $apiKey,
                    'model' => (string) data_get($account->models, $capability, ''),
                    'purpose' => $purpose,
                    'estimated_provider_units' => max(0, $estimatedUnits),
                    'provider_unit_type' => $account->provider === 'cloudflare' ? 'neurons' : 'tokens',
                    'capability' => $capability,
                ];
            }, 3);

            if ($lease !== null) {
                return $lease;
            }

            // If one key is invalid or changed concurrently, try another key in
            // the same quota group. Block the group only when its shared budget
            // or concurrency limit is actually exhausted.
            if (! $this->groupHasCapacity($candidate, $capability, $estimatedTokens, $estimatedProviderUnits)) {
                $blockedGroups[$groupKey] = true;
            }
        }

        throw new RuntimeException('no_eligible_ai_provider_capacity');
    }

    public function report(string $requestId, array $result): void
    {
        DB::transaction(function () use ($requestId, $result) {
            $event = DB::table('ai_provider_usage_events')->where('request_id', $requestId)->lockForUpdate()->first();
            if (! $event || $event->status !== 'reserved') {
                return;
            }

            $status = (int) ($result['http_status'] ?? 0);
            $success = ($result['success'] ?? false) === true;
            $inputTokens = max(0, (int) ($result['input_tokens'] ?? 0));
            $outputTokens = max(0, (int) ($result['output_tokens'] ?? 0));
            $latency = max(0, (int) ($result['latency_ms'] ?? 0));
            $now = now();
            $account = AiProviderAccount::withTrashed()
                ->select([
                    'id', 'provider', 'models', 'metadata', 'quota_group', 'consecutive_failures',
                    'last_success_at', 'last_latency_ms', 'last_failure_code', 'cooldown_until',
                    'enabled', 'last_failure_at',
                ])
                ->lockForUpdate()
                ->find($event->ai_provider_account_id);
            $providerUnits = $account
                ? $this->estimateProviderUnits($account, $event->capability, $inputTokens, $outputTokens)
                : 0;
            $rejectedWithoutInference = in_array($status, [400, 401, 402, 403, 404, 429], true);
            $reservedProviderUnits = ($providerUnits > 0 || $rejectedWithoutInference)
                ? 0
                : (int) $event->reserved_provider_units;

            DB::table('ai_provider_usage_events')->where('id', $event->id)->update([
                'status' => $success ? 'succeeded' : 'failed',
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                // Keep conservative reservations when a provider omits usage telemetry.
                'reserved_tokens' => ($inputTokens + $outputTokens) > 0 || $rejectedWithoutInference ? 0 : (int) $event->reserved_tokens,
                'provider_units' => $providerUnits,
                'reserved_provider_units' => $reservedProviderUnits,
                'http_status' => $status ?: null,
                'latency_ms' => $latency ?: null,
                'error_code' => preg_replace('/[^a-z0-9_:-]/i', '', (string) ($result['error_code'] ?? '')) ?: null,
                'completed_at' => $now,
                'updated_at' => $now,
            ]);

            if (! $account || $account->trashed()) {
                return;
            }

            $rawLimits = is_array($result['rate_limits'] ?? null) ? $result['rate_limits'] : [];
            $rateLimits = array_intersect_key($rawLimits, array_flip([
                'requests_limit', 'requests_remaining', 'tokens_limit', 'tokens_remaining', 'reset_seconds',
            ]));
            $metadata = array_merge((array) $account->metadata, [
                'last_rate_limits' => $rateLimits,
                'last_rate_limits_at' => $now->toIso8601String(),
            ]);
            $rateLimitExhausted = (isset($rateLimits['requests_remaining']) && (int) $rateLimits['requests_remaining'] <= 0)
                || (isset($rateLimits['tokens_remaining']) && (int) $rateLimits['tokens_remaining'] <= 0);
            $quotaExhausted = ($result['error_code'] ?? '') === 'provider_quota_exhausted';
            $retryAfter = $quotaExhausted
                ? 86400
                : min(86400, max(30, (int) ($rateLimits['reset_seconds'] ?? ($result['retry_after_seconds'] ?? 60))));

            if ($success) {
                $account->forceFill([
                    'consecutive_failures' => 0,
                    'cooldown_until' => $rateLimitExhausted ? $now->copy()->addSeconds($retryAfter) : null,
                    'last_success_at' => $now,
                    'last_latency_ms' => $latency ?: $account->last_latency_ms,
                    'last_failure_code' => null,
                    'metadata' => $metadata,
                ])->save();

                if ($rateLimitExhausted) {
                    AiProviderAccount::query()
                        ->where('provider', $account->provider)
                        ->where('quota_group', $account->quota_group)
                        ->update(['cooldown_until' => $now->copy()->addSeconds($retryAfter), 'updated_at' => $now]);
                }

                return;
            }

            $cooldown = $quotaExhausted || $status === 429 || $status >= 500 || $status === 0;
            $disableAccount = ! $quotaExhausted && in_array($status, [400, 401, 402, 403, 404], true);
            $account->forceFill([
                'enabled' => $disableAccount ? false : $account->enabled,
                'last_success_at' => $disableAccount ? null : $account->last_success_at,
                'consecutive_failures' => $account->consecutive_failures + 1,
                'cooldown_until' => $cooldown ? $now->copy()->addSeconds($retryAfter) : $account->cooldown_until,
                'last_failure_at' => $now,
                'last_failure_code' => preg_replace('/[^a-z0-9_:-]/i', '', (string) ($result['error_code'] ?? ('http_'.$status))) ?: 'provider_error',
                'metadata' => $metadata,
            ])->save();

            // Rate limits apply to the billing account, not to an individual key.
            // Cool down every key in this group; never rotate keys to evade a 429.
            if ($status === 429 || $quotaExhausted) {
                AiProviderAccount::query()
                    ->where('provider', $account->provider)
                    ->where('quota_group', $account->quota_group)
                    ->update(['cooldown_until' => $now->copy()->addSeconds($retryAfter), 'updated_at' => $now]);
            }
        });
    }

    private function groupHasCapacity(
        AiProviderAccount $account,
        string $capability = 'text',
        int $estimatedTokens = 0,
        int $estimatedProviderUnits = 0,
    ): bool
    {
        $groupAccounts = AiProviderAccount::query()
            ->where('provider', $account->provider)
            ->where('quota_group', $account->quota_group)
            ->select([
                'id', 'requests_per_minute', 'requests_per_day', 'requests_per_month',
                'tokens_per_minute', 'tokens_per_day', 'tokens_per_month', 'daily_provider_units_limit', 'max_concurrency',
            ])
            ->get();
        if ($groupAccounts->isEmpty()) {
            return false;
        }

        $now = now();
        DB::table('ai_provider_usage_events')
            ->whereIn('ai_provider_account_id', $groupAccounts->pluck('id')->all())
            ->where('status', 'reserved')
            ->where('lease_expires_at', '<=', $now)
            ->update(['status' => 'failed', 'error_code' => 'lease_expired', 'completed_at' => $now, 'updated_at' => $now]);
        $base = DB::table('ai_provider_usage_events')
            ->join('ai_provider_accounts', 'ai_provider_accounts.id', '=', 'ai_provider_usage_events.ai_provider_account_id')
            ->where('ai_provider_accounts.provider', $account->provider)
            ->where('ai_provider_usage_events.quota_group', $account->quota_group);
        $minute = (clone $base)->where('ai_provider_usage_events.created_at', '>=', $now->copy()->subMinute())
            ->whereIn('ai_provider_usage_events.status', ['reserved', 'succeeded', 'failed']);
        $day = (clone $base)->where('ai_provider_usage_events.quota_day', $now->copy()->setTimezone('UTC')->toDateString())
            ->whereIn('ai_provider_usage_events.status', ['reserved', 'succeeded', 'failed']);
        $month = (clone $base)->where('ai_provider_usage_events.created_at', '>=', $now->copy()->startOfMonth())
            ->whereIn('ai_provider_usage_events.status', ['reserved', 'succeeded', 'failed']);
        $quotaDay = $now->copy()->setTimezone('UTC')->toDateString();
        $dayProviderUnits = (clone $base)->where('ai_provider_usage_events.quota_day', $quotaDay)
            ->whereIn('ai_provider_usage_events.status', ['reserved', 'succeeded', 'failed'])
            ->sum(DB::raw('provider_units + reserved_provider_units'));

        $limits = [
            'requests_per_minute' => $groupAccounts->pluck('requests_per_minute')->filter(fn ($v) => $v !== null)->min(),
            'requests_per_day' => $groupAccounts->pluck('requests_per_day')->filter(fn ($v) => $v !== null)->min(),
            'requests_per_month' => $groupAccounts->pluck('requests_per_month')->filter(fn ($v) => $v !== null)->min(),
            'tokens_per_minute' => $groupAccounts->pluck('tokens_per_minute')->filter(fn ($v) => $v !== null)->min(),
            'tokens_per_day' => $groupAccounts->pluck('tokens_per_day')->filter(fn ($v) => $v !== null)->min(),
            'tokens_per_month' => $groupAccounts->pluck('tokens_per_month')->filter(fn ($v) => $v !== null)->min(),
            'daily_provider_units_limit' => $groupAccounts->pluck('daily_provider_units_limit')->filter(fn ($v) => $v !== null)->min(),
        ];
        if ($account->provider === 'cloudflare') {
            $limits['daily_provider_units_limit'] = min(
                self::CLOUDFLARE_FREE_DAILY_NEURONS,
                $limits['daily_provider_units_limit'] ?? self::CLOUDFLARE_FREE_DAILY_NEURONS,
            );
        }
        $estimatedUnits = $account->provider === 'cloudflare'
            ? max($estimatedProviderUnits, $this->estimateProviderUnits($account, $capability, 0, $estimatedTokens))
            : 0;
        $minuteTokens = (int) (clone $minute)->sum(DB::raw('input_tokens + output_tokens + reserved_tokens'));
        $dayTokens = (int) (clone $day)->sum(DB::raw('input_tokens + output_tokens + reserved_tokens'));
        $monthTokens = (int) (clone $month)->sum(DB::raw('input_tokens + output_tokens + reserved_tokens'));
        $tokensWouldExceedMinute = $limits['tokens_per_minute'] !== null && (
            $estimatedTokens > 0
                ? $minuteTokens + $estimatedTokens > $limits['tokens_per_minute']
                : $minuteTokens >= $limits['tokens_per_minute']
        );
        $tokensWouldExceedDay = $limits['tokens_per_day'] !== null && (
            $estimatedTokens > 0
                ? $dayTokens + $estimatedTokens > $limits['tokens_per_day']
                : $dayTokens >= $limits['tokens_per_day']
        );
        $tokensWouldExceedMonth = $limits['tokens_per_month'] !== null && (
            $estimatedTokens > 0
                ? $monthTokens + $estimatedTokens > $limits['tokens_per_month']
                : $monthTokens >= $limits['tokens_per_month']
        );
        $unitsWouldExceedDay = $limits['daily_provider_units_limit'] !== null && (
            $estimatedUnits > 0
                ? (int) $dayProviderUnits + $estimatedUnits > $limits['daily_provider_units_limit']
                : (int) $dayProviderUnits >= $limits['daily_provider_units_limit']
        );

        return ! (
            ($limits['requests_per_minute'] !== null && (clone $minute)->count() >= $limits['requests_per_minute'])
            || ($limits['requests_per_day'] !== null && (clone $day)->count() >= $limits['requests_per_day'])
            || ($limits['requests_per_month'] !== null && (clone $month)->count() >= $limits['requests_per_month'])
            || $tokensWouldExceedMinute
            || $tokensWouldExceedDay
            || $tokensWouldExceedMonth
            || $unitsWouldExceedDay
            || (clone $base)->where('ai_provider_usage_events.status', 'reserved')
                ->where('ai_provider_usage_events.lease_expires_at', '>', $now)->count() >= max(1, (int) $groupAccounts->min('max_concurrency'))
        );
    }

    public function readinessSummary(): array
    {
        $accounts = AiProviderAccount::query()
            ->whereRaw("quota_group = (SELECT provider_group.quota_group FROM ai_provider_accounts AS provider_group WHERE provider_group.provider = ai_provider_accounts.provider AND provider_group.deleted_at IS NULL ORDER BY provider_group.id ASC LIMIT 1)")
            ->whereNotNull('credentials')
            ->where('credentials', '!=', '')
            ->select([
            'id', 'provider', 'quota_group', 'models', 'capabilities', 'enabled',
            'free_tier_confirmed', 'privacy_confirmed', 'content_training_confirmed',
            'provider_terms_confirmed', 'vision_privacy_confirmed', 'audio_privacy_confirmed',
            'zdr_confirmed', 'account_identifier', 'cooldown_until', 'last_success_at',
            'requests_per_minute', 'requests_per_day', 'requests_per_month',
            'tokens_per_day', 'tokens_per_month', 'daily_provider_units_limit', 'max_concurrency',
        ])->get();
        $capacity = [];
        $ready = ['file_text' => false, 'product_metadata' => false, 'vision' => false, 'audio' => false];

        foreach ($accounts as $account) {
            $eligibleCapabilities = array_values(array_filter(
                ['file_text', 'product_metadata', 'vision', 'audio'],
                fn (string $capability) => $account->isEligibleFor(
                    $capability === 'file_text' || $capability === 'product_metadata' ? 'text' : $capability,
                    $capability === 'product_metadata' ? 'product_metadata' : 'file_analysis',
                ),
            ));
            if ($eligibleCapabilities === []) {
                continue;
            }

            $groupKey = $account->provider.'|'.$account->quota_group;
            $capacity[$groupKey] ??= $this->groupHasCapacity($account);
            if ($capacity[$groupKey]) {
                foreach ($eligibleCapabilities as $capability) {
                    $ready[$capability] = true;
                }
            }
        }

        return [
            'configured' => true,
            'account_count' => $accounts->count(),
            'enabled_account_count' => $accounts->where('enabled', true)->count(),
            'ready_for_text' => $ready['file_text'],
            'ready_for_file_text' => $ready['file_text'],
            'ready_for_product_metadata' => $ready['product_metadata'],
            'ready_for_vision' => $ready['vision'],
            'ready_for_audio' => $ready['audio'],
        ];
    }
}
