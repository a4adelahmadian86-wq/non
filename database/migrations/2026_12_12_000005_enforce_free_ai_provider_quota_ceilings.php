<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const GROQ_TEXT_RPM = 25;
    private const GROQ_AUDIO_RPM = 20;
    private const GROQ_RPD = 900;
    private const GROQ_TPM = 8000;
    private const GROQ_TPD = 180000;
    private const CLOUDFLARE_DAILY_NEURONS = 10000;

    public function up(): void
    {
        if (! Schema::hasTable('ai_provider_accounts')) {
            return;
        }

        foreach ([
            'provider',
            'capabilities',
            'requests_per_minute',
            'requests_per_day',
            'tokens_per_minute',
            'tokens_per_day',
            'daily_provider_units_limit',
            'updated_at',
        ] as $column) {
            if (! Schema::hasColumn('ai_provider_accounts', $column)) {
                return;
            }
        }

        DB::table('ai_provider_accounts')
            ->where('provider', 'groq')
            ->orderBy('id')
            ->get([
                'id',
                'capabilities',
                'requests_per_minute',
                'requests_per_day',
                'tokens_per_minute',
                'tokens_per_day',
            ])
            ->each(function ($account): void {
                $capabilities = json_decode((string) ($account->capabilities ?? '[]'), true);
                $hasAudio = is_array($capabilities) && in_array('audio', $capabilities, true);
                $rpmCeiling = $hasAudio ? self::GROQ_AUDIO_RPM : self::GROQ_TEXT_RPM;

                $safe = [
                    'requests_per_minute' => $this->clamp($account->requests_per_minute, $rpmCeiling),
                    'requests_per_day' => $this->clamp($account->requests_per_day, self::GROQ_RPD),
                    'tokens_per_minute' => $this->clamp($account->tokens_per_minute, self::GROQ_TPM),
                    'tokens_per_day' => $this->clamp($account->tokens_per_day, self::GROQ_TPD),
                ];

                $changed = [];
                foreach ($safe as $column => $value) {
                    if ((int) ($account->{$column} ?? 0) !== $value) {
                        $changed[$column] = $value;
                    }
                }

                if ($changed !== []) {
                    DB::table('ai_provider_accounts')->where('id', $account->id)->update([
                        ...$changed,
                        'updated_at' => now(),
                    ]);
                }
            });

        DB::table('ai_provider_accounts')
            ->where('provider', 'cloudflare')
            ->where(function ($query): void {
                $query->whereNull('daily_provider_units_limit')
                    ->orWhere('daily_provider_units_limit', '>', self::CLOUDFLARE_DAILY_NEURONS);
            })
            ->update([
                'daily_provider_units_limit' => self::CLOUDFLARE_DAILY_NEURONS,
                'updated_at' => now(),
            ]);
    }

    private function clamp(mixed $value, int $ceiling): int
    {
        return $value === null ? $ceiling : min(max(0, (int) $value), $ceiling);
    }

    public function down(): void
    {
        // Keep the conservative provider ceilings on rollback. Raising an
        // existing account's limits automatically could cause unexpected cost.
    }
};
