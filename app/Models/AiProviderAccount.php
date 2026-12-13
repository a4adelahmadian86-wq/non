<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

class AiProviderAccount extends Model
{
    use SoftDeletes;
    protected $table = 'ai_provider_accounts';

    protected $fillable = [
        'provider', 'account_label', 'account_identifier', 'quota_group', 'credentials', 'models', 'capabilities',
        'enabled', 'free_tier_confirmed', 'privacy_confirmed', 'content_training_confirmed', 'vision_privacy_confirmed', 'audio_privacy_confirmed',
        'provider_terms_confirmed', 'zdr_confirmed', 'requests_per_minute', 'requests_per_day',
        'requests_per_month', 'tokens_per_minute', 'tokens_per_day', 'tokens_per_month', 'daily_provider_units_limit', 'max_concurrency',
        'priority', 'consecutive_failures', 'cooldown_until', 'last_used_at', 'last_success_at',
        'last_failure_at', 'last_latency_ms', 'last_failure_code', 'metadata',
    ];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'models' => 'array',
            'capabilities' => 'array',
            'metadata' => 'array',
            'enabled' => 'boolean',
            'free_tier_confirmed' => 'boolean',
            'privacy_confirmed' => 'boolean',
            'content_training_confirmed' => 'boolean',
            'vision_privacy_confirmed' => 'boolean',
            'audio_privacy_confirmed' => 'boolean',
            'provider_terms_confirmed' => 'boolean',
            'zdr_confirmed' => 'boolean',
            'cooldown_until' => 'datetime',
            'last_used_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
        ];
    }

    public function setApiKeyAttribute(string $value): void
    {
        $this->attributes['credentials'] = Crypt::encryptString($value);
    }

    public function getApiKey(): string
    {
        try {
            return Crypt::decryptString((string) $this->credentials);
        } catch (\Throwable) {
            return '';
        }
    }

    public function getKeyFingerprintAttribute(): string
    {
        $key = $this->getApiKey();
        return $key === '' ? '' : substr(hash_hmac('sha256', $key, (string) config('app.key')), 0, 12);
    }

    public static function geminiFreeAllowedInCurrentEnvironment(): bool
    {
        // Gemini API terms require Paid Services for API clients available to users
        // in the EEA, Switzerland or the UK. This free-only broker permits Gemini
        // Free solely for private local development and automated tests.
        return (bool) config('services.product_ai.gemini_free_local_testing', false)
            && in_array((string) config('app.env'), ['local', 'testing'], true);
    }

    public function isEligibleFor(string $capability, string $purpose = 'file_analysis'): bool
    {
        if (! $this->enabled || ! $this->provider_terms_confirmed || ! $this->free_tier_confirmed || ! $this->privacy_confirmed) {
            return false;
        }
        if ($this->provider === 'gemini' && (
            ! self::geminiFreeAllowedInCurrentEnvironment()
            || $purpose !== 'product_metadata'
            || ! $this->content_training_confirmed
        )) {
            return false;
        }
        if ($this->provider === 'groq' && ! $this->zdr_confirmed) {
            return false;
        }
        if ($this->provider === 'cloudflare' && ! filled($this->account_identifier)) {
            return false;
        }
        // A successful explicit admin probe is required before first activation.
        // Transient failures are handled by cooldowns; authentication failures disable the account.
        if (! $this->last_success_at) {
            return false;
        }
        if ($this->cooldown_until?->isFuture()) {
            return false;
        }
        if (! in_array($capability, (array) $this->capabilities, true)
            || ! filled(data_get($this->models, $capability))) {
            return false;
        }
        if ($capability === 'vision' && ! in_array($this->provider, ['cloudflare', 'groq'], true)) {
            return false;
        }
        if ($capability === 'audio' && ! in_array($this->provider, ['cloudflare', 'groq'], true)) {
            return false;
        }
        if ($capability === 'vision' && ! $this->vision_privacy_confirmed) {
            return false;
        }
        if ($capability === 'audio' && ! $this->audio_privacy_confirmed) {
            return false;
        }

        return true;
    }
}
