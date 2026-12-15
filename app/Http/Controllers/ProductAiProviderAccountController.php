<?php

namespace App\Http\Controllers;

use App\Models\AiProviderAccount;
use App\Models\VoiceProviderAccount;
use App\Models\SiteSetting;
use App\Services\AdminConsoleService;
use App\Services\ProviderRegistry;
use App\Services\ProductAiAccountBroker;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductAiProviderAccountController extends Controller
{
    public function index(AdminConsoleService $console, ProviderRegistry $providerRegistry, ProductAiAccountBroker $productAiBroker)
    {
        $selectedProvider = request()->query('provider');
        if (! in_array($selectedProvider, ['cloudflare', 'groq', 'gemini'], true)) {
            $selectedProvider = null;
        }

        $accountsQuery = AiProviderAccount::query();
        if ($selectedProvider !== null) {
            $accountsQuery->where('provider', $selectedProvider);
        }
        $accounts = $accountsQuery
            ->select([
                'id', 'provider', 'account_label', 'account_identifier', 'quota_group', 'models', 'capabilities',
                'enabled', 'free_tier_confirmed', 'privacy_confirmed', 'content_training_confirmed',
                'vision_privacy_confirmed', 'audio_privacy_confirmed', 'provider_terms_confirmed', 'zdr_confirmed',
                'requests_per_minute', 'requests_per_day', 'requests_per_month', 'tokens_per_minute', 'tokens_per_day', 'tokens_per_month',
                'daily_provider_units_limit', 'max_concurrency', 'priority', 'consecutive_failures',
                'cooldown_until', 'last_used_at', 'last_success_at', 'last_failure_at', 'last_failure_code',
                'last_latency_ms', 'metadata', 'created_at', 'updated_at',
            ])
            ->orderBy('provider')->orderBy('priority')->paginate(50);
        $quotaGroups = $accounts->getCollection()
            ->map(fn (AiProviderAccount $account) => [
                'provider' => $account->provider,
                'quota_group' => $account->quota_group,
            ])->unique(fn (array $group) => $group['provider'].'|'.$group['quota_group'])->values();
        $providerCounts = AiProviderAccount::query()
            ->selectRaw('provider, COUNT(*) as total')
            ->groupBy('provider')
            ->pluck('total', 'provider');
        $usageQuery = DB::table('ai_provider_usage_events as usage_events')
            ->join('ai_provider_accounts as usage_accounts', 'usage_accounts.id', '=', 'usage_events.ai_provider_account_id')
            ->select('usage_accounts.provider', 'usage_events.quota_group')
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw('SUM(usage_events.input_tokens + usage_events.output_tokens + usage_events.reserved_tokens) as tokens')
            ->selectRaw('SUM(usage_events.provider_units + usage_events.reserved_provider_units) as provider_units')
            ->where('usage_events.quota_day', now()->copy()->setTimezone('UTC')->toDateString());
        if ($quotaGroups->isNotEmpty()) {
            $usageQuery->where(function ($query) use ($quotaGroups) {
                foreach ($quotaGroups as $group) {
                    $query->orWhere(function ($subquery) use ($group) {
                        $subquery->where('usage_accounts.provider', $group['provider'])
                            ->where('usage_events.quota_group', $group['quota_group']);
                    });
                }
            });
        } else {
            $usageQuery->whereRaw('1 = 0');
        }
        $usage = $usageQuery->groupBy('usage_accounts.provider', 'usage_events.quota_group')
            ->get()->keyBy(fn ($item) => $item->provider.'|'.$item->quota_group);

        $canManageVoice = $console->sectionAllowed(request()->user(), 'voice');
        $providerCatalog = collect($providerRegistry->catalog())
            ->filter(fn (array $provider) => $canManageVoice || ($provider['type'] ?? null) !== 'voice')
            ->values()
            ->all();
        $legacyCredentialStatus = [
            'gemini' => SiteSetting::query()->where('key', 'gemini_api_key')->where('is_secret', true)->exists() || filled(config('services.gemini.key')),
            'files' => SiteSetting::query()->where('key', 'files_api_key')->where('is_secret', true)->exists() || filled(config('services.files.key')),
            'groq' => SiteSetting::query()->where('key', 'voice_groq_key')->where('is_secret', true)->exists() || filled(config('services.groq.key')),
        ];
        $voiceAccounts = VoiceProviderAccount::query()
            ->whereIn('provider', ['gladia', 'azure', 'google'])
            ->get()->keyBy('provider');

        return view('admin.product-ai-providers', [
            'accounts' => $accounts,
            'usage' => $usage,
            'providerCounts' => $providerCounts,
            'selectedProvider' => $selectedProvider,
            'geminiFreeAllowed' => AiProviderAccount::geminiFreeAllowedInCurrentEnvironment(),
            'legacyCredentialStatus' => $legacyCredentialStatus,
            'legacyModels' => [
                'gemini' => SiteSetting::read('gemini_model', config('services.gemini.model', 'gemini-3.8-flash')),
                'groq' => SiteSetting::read('assistant_groq_model', 'openai/gpt-oss-120b'),
            ],
            'gladia' => $voiceAccounts->get('gladia') ?? new VoiceProviderAccount(),
            'azure' => $voiceAccounts->get('azure') ?? new VoiceProviderAccount(),
            'google' => $voiceAccounts->get('google') ?? new VoiceProviderAccount(),
            'canManageVoice' => $canManageVoice,
            'canManageSettings' => $console->sectionAllowed(request()->user(), 'settings'),
            'providers' => $providerCatalog,
            'productAiReadiness' => $productAiBroker->readinessSummary(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        if ($data['provider'] === 'gemini' && ! AiProviderAccount::geminiFreeAllowedInCurrentEnvironment()) {
            return back()->withErrors([
                'provider' => 'Gemini Free فقط برای توسعه و آزمون محلی مجاز است؛ برای محیط عمومی/تولیدیِ قابل‌دسترسی از EEA، سوئیس یا بریتانیا، Google استفاده از Paid Services با حساب صورتحساب فعال را الزامی کرده است. این مسیر رایگان آن را فعال نمی‌کند.',
            ])->withInput($request->except('api_key'));
        }
        $key = trim($data['api_key']);
        $fingerprint = hash_hmac('sha256', $key, (string) config('app.key'));

        $duplicate = AiProviderAccount::query()
            ->where('provider', $data['provider'])
            ->where('metadata->key_fingerprint', $fingerprint)
            ->exists();
        if ($duplicate) {
            return back()->withErrors(['api_key' => 'این کلید قبلاً برای همین ارائه‌دهنده ثبت شده است.'])->withInput($request->except('api_key'));
        }

        $accountFields = $this->accountFields($data);
        // Include soft-deleted accounts: deleting every key must not reset a provider's
        // historical billing group and create a fresh local quota bucket.
        $otherQuotaGroupExists = AiProviderAccount::withTrashed()
            ->where('provider', $data['provider'])
            ->where('quota_group', '!=', $accountFields['quota_group'])
            ->exists();
        if ($otherQuotaGroupExists) {
            return back()->withErrors([
                'quota_group' => 'برای جلوگیری از تجمیع سهمیهٔ چند حساب رایگان، هر ارائه‌دهنده فقط یک گروه حساب/سهمیه در فراست دارد. کلیدهای بیشتر را از همان حساب/سازمان و با همان گروه اضافه کن.',
            ])->withInput($request->except('api_key'));
        }

        $account = new AiProviderAccount();
        $account->fill($accountFields);
        $account->api_key = $key;
        $account->metadata = ['key_fingerprint' => $fingerprint, 'created_by' => $request->user()->id];
        $account->save();

        app(AuditLogService::class)->record($request->user()->id, 'product_ai.account_created', $request->ip(), [
            'account_id' => $account->id,
            'provider' => $account->provider,
            'quota_group' => $account->quota_group,
        ]);

        return back()->with('status', 'حساب موتور هوش مصنوعی ذخیره شد؛ تا زمان تست و فعال‌سازی، در مسیریابی استفاده نمی‌شود.');
    }

    public function update(Request $request, AiProviderAccount $account)
    {
        $data = $this->validated($request, true);
        if ($data['provider'] !== $account->provider) {
            return back()->withErrors(['provider' => 'ارائه‌دهندهٔ یک حساب پس از ثبت قابل تغییر نیست؛ برای ارائه‌دهنده جدید حساب جداگانه بسازید.']);
        }
        $accountFields = $this->accountFields($data);
        $otherQuotaGroupExists = AiProviderAccount::withTrashed()
            ->where('provider', $account->provider)
            ->where('id', '!=', $account->id)
            ->where('quota_group', '!=', $accountFields['quota_group'])
            ->exists();
        if ($otherQuotaGroupExists) {
            return back()->withErrors([
                'quota_group' => 'گروه سهمیهٔ یک ارائه‌دهنده قابل تفکیک به چند حساب رایگان نیست؛ همه کلیدها باید در همان گروه مشترک بمانند.',
            ]);
        }

        if ($accountFields['quota_group'] !== $account->quota_group) {
            $groupHasUsageHistory = DB::table('ai_provider_usage_events as usage_events')
                ->join('ai_provider_accounts as usage_accounts', 'usage_accounts.id', '=', 'usage_events.ai_provider_account_id')
                ->where('usage_accounts.provider', $account->provider)
                ->where('usage_events.quota_group', $account->quota_group)
                ->exists();
            if ($groupHasUsageHistory) {
                return back()->withErrors([
                    'quota_group' => 'پس از ثبت مصرف، شناسه گروه سهمیه قابل تغییر نیست؛ برای حفظ شمارش سهمیه و سوابق، همان گروه حساب/سازمان را نگه دار.',
                ]);
            }
        }
        $account->fill($accountFields);
        $account->last_success_at = null;
        $account->last_failure_at = null;
        $account->last_latency_ms = null;
        $account->last_failure_code = null;

        if (filled($data['api_key'] ?? null)) {
            $key = trim($data['api_key']);
            $fingerprint = hash_hmac('sha256', $key, (string) config('app.key'));
            $duplicate = AiProviderAccount::query()
                ->where('provider', $data['provider'])
                ->where('id', '!=', $account->id)
                ->where('metadata->key_fingerprint', $fingerprint)
                ->exists();
            if ($duplicate) {
                return back()->withErrors(['api_key' => 'این کلید قبلاً برای همین ارائه‌دهنده ثبت شده است.']);
            }
            $account->api_key = $key;
            $account->metadata = array_merge((array) $account->metadata, ['key_fingerprint' => $fingerprint]);
        }

        $account->save();
        app(AuditLogService::class)->record($request->user()->id, 'product_ai.account_updated', $request->ip(), [
            'account_id' => $account->id,
            'provider' => $account->provider,
            'enabled' => $account->enabled,
        ]);

        return back()->with('status', 'تنظیمات حساب به‌روزرسانی شد.');
    }

    public function test(Request $request, AiProviderAccount $account)
    {
        if ($account->provider === 'gemini' && ! AiProviderAccount::geminiFreeAllowedInCurrentEnvironment()) {
            return back()->withErrors([
                'provider_test' => 'Gemini Free در محیط عمومی/تولیدی قابل‌آزمایش یا استفاده نیست؛ برای دسترسی کاربران EEA/سوئیس/بریتانیا به Paid Services و حساب صورتحساب فعال نیاز است.',
            ]);
        }
        if (! $account->free_tier_confirmed || ! $account->provider_terms_confirmed || ! $account->privacy_confirmed) {
            return back()->withErrors(['provider_test' => 'تا زمانی که تأیید سهمیه رایگان، شرایط ارائه‌دهنده و حریم خصوصی برقرار نباشد، هیچ درخواستی به ارائه‌دهنده ارسال نمی‌شود.']);
        }
        if ($account->provider === 'gemini' && ! $account->content_training_confirmed) {
            return back()->withErrors(['provider_test' => 'رضایت پردازش داده برای Gemini لغو شده است؛ برای جلوگیری از ارسال داده، تست متوقف شد.']);
        }
        if ($account->provider === 'groq' && ! $account->zdr_confirmed) {
            return back()->withErrors(['provider_test' => 'تأیید Zero Data Retention برای Groq برقرار نیست؛ تست بدون ارسال درخواست متوقف شد.']);
        }
        $key = $account->getApiKey();
        if ($key === '') {
            return back()->withErrors(['api_key' => 'کلید قابل رمزگشایی نیست؛ آن را جایگزین کنید.']);
        }

        $started = microtime(true);
        try {
            $http = match ($account->provider) {
                'gemini' => \Illuminate\Support\Facades\Http::withHeaders(['x-goog-api-key' => $key, 'Accept' => 'application/json'])
                    ->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(5)->timeout(12)
                    ->get('https://generativelanguage.googleapis.com/v1beta/models'),
                'groq' => \Illuminate\Support\Facades\Http::withToken($key)->acceptJson()
                    ->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(5)->timeout(12)
                    ->get('https://api.groq.com/openai/v1/models'),
                'cloudflare' => \Illuminate\Support\Facades\Http::withToken($key)->acceptJson()
                    ->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(5)->timeout(12)
                    ->get('https://api.cloudflare.com/client/v4/accounts/'.rawurlencode((string) $account->account_identifier).'/ai/models/search'),
                default => throw new \RuntimeException('unsupported_provider'),
            };

            $modelAvailable = false;
            if ($http->successful()) {
                $body = $http->json();
                $availableModels = $account->provider === 'gemini'
                    ? (array) ($body['models'] ?? [])
                    : ($account->provider === 'groq' ? (array) ($body['data'] ?? []) : (array) ($body['result'] ?? []));
                $availableNames = collect($availableModels)->map(function ($model) {
                    return (string) ($model['name'] ?? $model['id'] ?? '');
                })->filter()->values();
                $requiredModels = (array) $account->models;
                $modelAvailable = $requiredModels !== [] && collect($requiredModels)->every(function ($expected) use ($availableNames) {
                    return $availableNames->contains(fn ($name) => $name === $expected
                        || str_ends_with($name, '/'.$expected)
                        || str_ends_with($name, $expected));
                });
            }

            $failureResponse = $http;
            $failureCode = 'http_'.$http->status().'_model_missing';
            $probeSucceeded = $http->successful() && $modelAvailable;
            $hasTextCapability = in_array('text', (array) $account->capabilities, true);

            // A catalog lookup alone does not prove that an account can perform inference.
            // Run one tiny, content-free text probe before marking a text account verified.
            if ($probeSucceeded && $hasTextCapability) {
                $model = (string) data_get($account->models, 'text', '');
                $probe = match ($account->provider) {
                    'gemini' => \Illuminate\Support\Facades\Http::withHeaders([
                        'x-goog-api-key' => $key,
                        'Accept' => 'application/json',
                    ])->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(5)->timeout(20)
                        ->post('https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent', [
                            'contents' => [[
                                'role' => 'user',
                                'parts' => [['text' => 'Reply with exactly: FARAST_PROVIDER_OK']],
                            ]],
                            'generationConfig' => ['maxOutputTokens' => 8, 'temperature' => 0],
                        ]),
                    'groq' => \Illuminate\Support\Facades\Http::withToken($key)->acceptJson()
                        ->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(5)->timeout(20)
                        ->post('https://api.groq.com/openai/v1/chat/completions', [
                            'model' => $model,
                            'messages' => [['role' => 'user', 'content' => 'Reply with exactly: FARAST_PROVIDER_OK']],
                            'max_tokens' => 8,
                            'temperature' => 0,
                        ]),
                    'cloudflare' => \Illuminate\Support\Facades\Http::withToken($key)->acceptJson()
                        ->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(5)->timeout(20)
                        ->post('https://api.cloudflare.com/client/v4/accounts/'.rawurlencode((string) $account->account_identifier).'/ai/v1/chat/completions', [
                            'model' => $model,
                            'messages' => [['role' => 'user', 'content' => 'Reply with exactly: FARAST_PROVIDER_OK']],
                            'max_tokens' => 8,
                            'temperature' => 0,
                        ]),
                    default => throw new \RuntimeException('unsupported_provider'),
                };

                $probeOutput = $account->provider === 'gemini'
                    ? $probe->json('candidates.0.content.parts.0.text')
                    : $probe->json('choices.0.message.content');
                $probeSucceeded = $probe->successful() && is_string($probeOutput) && trim($probeOutput) !== '';
                if (! $probeSucceeded) {
                    $failureResponse = $probe;
                    $failureCode = 'http_'.$probe->status().'_inference_probe_failed';
                }
            }

            $capabilities = (array) $account->capabilities;

            if ($probeSucceeded && in_array('vision', $capabilities, true)) {
                if ($account->provider !== 'cloudflare') {
                    throw new \RuntimeException('vision_provider_not_supported');
                }

                // A tiny synthetic image verifies the selected vision model without
                // sending any product, user, or private content during account setup.
                $visionProbe = \Illuminate\Support\Facades\Http::withToken($key)->acceptJson()
                    ->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(5)->timeout(20)
                    ->post('https://api.cloudflare.com/client/v4/accounts/'.rawurlencode((string) $account->account_identifier).'/ai/run/'.(string) data_get($account->models, 'vision'), [
                        'task' => 'query',
                        'image' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAF0lEQVR4nGNgIAP8JxqNahjVMNAaSAIAy7HDPardu7cAAAAASUVORK5CYII=',
                        'question' => 'Describe this simple test image in a few words.',
                        'reasoning' => false,
                        'temperature' => 0,
                        'max_tokens' => 16,
                        'stream' => false,
                    ]);
                $visionAnswer = $visionProbe->json('result.answer');
                $probeSucceeded = $visionProbe->successful()
                    && is_string($visionAnswer)
                    && trim($visionAnswer) !== '';
                if (! $probeSucceeded) {
                    $failureResponse = $visionProbe;
                    $failureCode = 'http_'.$visionProbe->status().'_vision_probe_failed';
                }
            }

            if ($probeSucceeded && in_array('audio', $capabilities, true)) {
                $sampleRate = 16000;
                $pcm = str_repeat("\0", 32000);
                $wav = 'RIFF'.pack('V', 36 + strlen($pcm))
                    .'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, $sampleRate, $sampleRate * 2, 2, 16)
                    .'data'.pack('V', strlen($pcm)).$pcm;
                $audioModel = (string) data_get($account->models, 'audio', '');

                if ($account->provider === 'cloudflare') {
                    $audioProbe = \Illuminate\Support\Facades\Http::withToken($key)->acceptJson()
                        ->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(5)->timeout(30)
                        ->post('https://api.cloudflare.com/client/v4/accounts/'.rawurlencode((string) $account->account_identifier).'/ai/run/'.$audioModel, [
                            'audio' => base64_encode($wav),
                            'language' => 'fa',
                            'task' => 'transcribe',
                        ]);
                    $audioText = $audioProbe->json('result.text');
                } elseif ($account->provider === 'groq') {
                    $audioProbe = \Illuminate\Support\Facades\Http::withToken($key)->acceptJson()
                        ->withOptions(['allow_redirects' => false, 'proxy' => ''])->connectTimeout(5)->timeout(30)
                        ->attach('file', $wav, 'farast-audio-probe.wav', ['Content-Type' => 'audio/wav'])
                        ->post('https://api.groq.com/openai/v1/audio/transcriptions', [
                            'model' => $audioModel,
                            'response_format' => 'json',
                            'language' => 'fa',
                        ]);
                    $audioText = $audioProbe->json('text');
                } else {
                    throw new \RuntimeException('audio_provider_not_supported');
                }

                $probeSucceeded = $audioProbe->successful() && is_string($audioText);
                if (! $probeSucceeded) {
                    $failureResponse = $audioProbe;
                    $failureCode = 'http_'.$audioProbe->status().'_audio_probe_failed';
                }
            }

            $latency = (int) round((microtime(true) - $started) * 1000);
            if ($probeSucceeded) {
                $account->forceFill([
                    'last_success_at' => now(),
                    'last_failure_at' => null,
                    'last_latency_ms' => $latency,
                    'last_failure_code' => null,
                    'consecutive_failures' => 0,
                    'cooldown_until' => null,
                ])->save();

                return back()->with('status', 'آزمون واقعی تمام قابلیت‌های انتخاب‌شده موفق بود؛ کلید و مدل‌ها قابل استفاده‌اند و حساب آماده فعال‌سازی است.');
            }

            $status = $failureResponse->status();
            $retry = min(3600, max(30, (int) $failureResponse->header('Retry-After', 60)));
            $invalidCredentialOrModel = in_array($status, [400, 401, 402, 403, 404], true)
                || ($failureResponse->successful() && ($status === 200));
            $account->forceFill([
                'enabled' => $invalidCredentialOrModel ? false : $account->enabled,
                'last_success_at' => $invalidCredentialOrModel ? null : $account->last_success_at,
                'last_failure_at' => now(),
                'last_failure_code' => $failureCode,
                'cooldown_until' => $status === 429 ? now()->addSeconds($retry) : $account->cooldown_until,
                'consecutive_failures' => $account->consecutive_failures + 1,
            ])->save();

            if ($status === 429) {
                AiProviderAccount::query()->where('provider', $account->provider)
                    ->where('quota_group', $account->quota_group)
                    ->update(['cooldown_until' => now()->addSeconds($retry), 'updated_at' => now()]);
            }

            return back()->withErrors([
                'provider_test' => $status === 429
                    ? 'ارائه‌دهنده محدودیت سهمیه یا نرخ اعلام کرد؛ تمام کلیدهای همین گروه سهمیه موقتاً متوقف شدند.'
                    : ($failureResponse->successful()
                        ? 'کلید پاسخ داد اما آزمون واقعی مدل موفق نشد؛ حساب فعال نشد.'
                        : 'اتصال یا اعتبار کلید تأیید نشد.'),
            ]);
        } catch (\Throwable $exception) {
            $account->forceFill([
                'last_failure_at' => now(),
                'last_failure_code' => 'network_or_probe_error',
                'consecutive_failures' => $account->consecutive_failures + 1,
                'cooldown_until' => now()->addSeconds(60),
            ])->save();

            return back()->withErrors(['provider_test' => 'تست اتصال انجام نشد؛ جزئیات فنی و کلید از پاسخ حذف شده‌اند.']);
        }
    }

    public function toggle(Request $request, AiProviderAccount $account)
    {
        if (! $account->enabled
            && $account->provider === 'gemini'
            && ! AiProviderAccount::geminiFreeAllowedInCurrentEnvironment()) {
            return back()->withErrors([
                'provider_account' => 'Gemini Free در محیط عمومی/تولیدی فعال نمی‌شود؛ برای سرویس قابل‌دسترسی در EEA/سوئیس/بریتانیا، Paid Services لازم است.',
            ]);
        }
        if (! $account->enabled && (
            ! $account->last_success_at
            || $account->getApiKey() === ''
            || ! $account->free_tier_confirmed
            || ! $account->privacy_confirmed
            || ! $account->provider_terms_confirmed
            || ($account->provider === 'gemini' && ! $account->content_training_confirmed)
            || ($account->provider === 'groq' && ! $account->zdr_confirmed)
        )) {
            return back()->withErrors([
                'provider_account' => 'فعال‌سازی نیازمند تست موفق و تأییدهای معتبر پلن رایگان، شرایط ارائه‌دهنده و حریم خصوصی است؛ برای Gemini تأیید استفاده از داده و برای Groq تأیید ZDR نیز الزامی است.',
            ]);
        }

        $account->enabled = ! $account->enabled;
        $account->save();
        app(AuditLogService::class)->record($request->user()->id, 'product_ai.account_toggled', $request->ip(), [
            'account_id' => $account->id,
            'enabled' => $account->enabled,
        ]);

        return back()->with('status', $account->enabled ? 'حساب فعال شد؛ واجدشرایط‌بودن آن هنگام هر درخواست دوباره بررسی می‌شود.' : 'حساب غیرفعال شد.');
    }

    public function destroy(Request $request, AiProviderAccount $account)
    {
        $id = $account->id;
        $provider = $account->provider;
        $account->api_key = '';
        $account->enabled = false;
        $account->save();
        $account->delete();
        app(AuditLogService::class)->record($request->user()->id, 'product_ai.account_deleted', $request->ip(), [
            'account_id' => $id,
            'provider' => $provider,
        ]);

        return back()->with('status', 'حساب و کلید رمزنگاری‌شده آن حذف شد؛ سوابق مصرف حفظ می‌شوند و فقط کلید رمزنگاری‌شده حذف می‌شود.');
    }

    private function validated(Request $request, bool $updating = false): array
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(['cloudflare', 'groq', 'gemini'])],
            'account_label' => ['required', 'string', 'max:120'],
            'account_identifier' => ['required_if:provider,cloudflare', 'nullable', 'string', 'regex:/^[a-f0-9]{32}$/i', 'max:32'],
            'quota_group' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'api_key' => [$updating ? 'nullable' : 'required', 'string', 'max:5000'],
            'text_model' => ['nullable', 'string', 'max:180'],
            'vision_model' => ['nullable', 'string', 'max:180'],
            'audio_model' => ['nullable', 'string', 'max:180'],
            'capabilities' => ['required', 'array', 'min:1', 'max:3'],
            'capabilities.*' => ['required', Rule::in(['text', 'vision', 'audio'])],
            'free_tier_confirmed' => $updating ? ['sometimes', 'boolean'] : ['required', 'boolean'],
            'privacy_confirmed' => $updating ? ['sometimes', 'boolean'] : ['required', 'boolean'],
            'content_training_confirmed' => $updating
                ? ['nullable', 'boolean']
                : ['required_if:provider,gemini', 'nullable', 'boolean'],
            'vision_privacy_confirmed' => ['nullable', 'boolean'],
            'audio_privacy_confirmed' => ['nullable', 'boolean'],
            'provider_terms_confirmed' => $updating ? ['sometimes', 'boolean'] : ['required', 'boolean'],
            'zdr_confirmed' => $updating
                ? ['nullable', 'boolean']
                : ['required_if:provider,groq', 'nullable', 'boolean'],
            'requests_per_minute' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'requests_per_day' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'requests_per_month' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'tokens_per_minute' => ['nullable', 'integer', 'min:1'],
            'tokens_per_day' => ['nullable', 'integer', 'min:1'],
            'tokens_per_month' => ['nullable', 'integer', 'min:1'],
            'max_concurrency' => ['required', 'integer', 'min:1', 'max:1000'],
            'priority' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);

        if (! $updating) {
            foreach ([
                'free_tier_confirmed' => 'تأیید استفاده از سهمیه رایگان الزامی است.',
                'privacy_confirmed' => 'تأیید شرایط حریم خصوصی ارائه‌دهنده الزامی است.',
                'provider_terms_confirmed' => 'تأیید شرایط استفاده ارائه‌دهنده الزامی است.',
            ] as $field => $message) {
                if (! (bool) ($data[$field] ?? false)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([$field => $message]);
                }
            }
        }

        if ($data['provider'] !== 'cloudflare' && blank($data['quota_group'] ?? null)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'quota_group' => 'برای Groq و Gemini گروه سهمیه سازمان/پروژه الزامی است؛ همه کلیدهای همان سازمان باید دقیقاً همین گروه را داشته باشند.',
            ]);
        }
        if (! $updating && $data['provider'] === 'gemini' && ! (bool) ($data['content_training_confirmed'] ?? false)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'content_training_confirmed' => 'برای Gemini Free باید صریحاً پذیرفته شود که داده‌های ارسالی ممکن است برای بهبود محصولات Google استفاده شوند.',
            ]);
        }
        if (! $updating && $data['provider'] === 'groq' && ! (bool) ($data['zdr_confirmed'] ?? false)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'zdr_confirmed' => 'برای استفاده از Groq در بررسی فایل، ابتدا Zero Data Retention را در حساب ارائه‌دهنده فعال و تأیید کن.',
            ]);
        }

        $capabilities = array_values(array_unique($data['capabilities']));
        if (! $updating && in_array('vision', $capabilities, true) && ! (bool) ($data['vision_privacy_confirmed'] ?? false)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'vision_privacy_confirmed' => 'برای فعال‌کردن تحلیل تصویر، رضایت مستقل ارسال تصویر لازم است.',
            ]);
        }
        if (! $updating && in_array('audio', $capabilities, true) && ! (bool) ($data['audio_privacy_confirmed'] ?? false)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'audio_privacy_confirmed' => 'برای فعال‌کردن پردازش صوت، رضایت مستقل ارسال صوت لازم است.',
            ]);
        }

        return $data;
    }

    private function modelsFor(array $data, array $capabilities): array
    {
        $providerCapabilities = [
            'cloudflare' => ['text', 'vision', 'audio'],
            'groq' => ['text', 'audio'],
            'gemini' => ['text'],
        ];
        foreach ($capabilities as $capability) {
            if (! in_array($capability, $providerCapabilities[$data['provider']] ?? [], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'capabilities' => 'این ارائه‌دهنده از قابلیت انتخاب‌شده پشتیبانی نمی‌کند.',
                ]);
            }
        }

        $defaults = [
            'cloudflare' => [
                'text' => '@cf/openai/gpt-oss-20b',
                'vision' => '@cf/moondream/moondream3.1-9B-A2B',
                'audio' => '@cf/openai/whisper-large-v3-turbo',
            ],
            'groq' => [
                'text' => 'openai/gpt-oss-20b',
                'audio' => 'whisper-large-v3-turbo',
            ],
            'gemini' => [
                'text' => 'gemini-3.8-flash',
            ],
        ];
        $patterns = [
            'cloudflare' => '/^@[A-Za-z0-9._\\/-]+$/',
            'groq' => '/^[A-Za-z0-9._:-]+(?:\\/[A-Za-z0-9._:-]+)?$/',
            'gemini' => '/^[A-Za-z0-9._-]+$/',
        ];

        $models = [];
        foreach ($capabilities as $capability) {
            $model = trim((string) ($data[$capability.'_model'] ?? ''));
            if ($model === '') {
                $model = (string) ($defaults[$data['provider']][$capability] ?? '');
            }
            if ($model === '' || ! preg_match($patterns[$data['provider']], $model) || str_contains($model, '..')) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $capability.'_model' => 'مدل پیش‌فرض برای این قابلیت موجود نیست؛ شناسه مدل معتبر وارد کنید.',
                ]);
            }
            $freeModels = match ($data['provider']) {
                'cloudflare' => [
                    'text' => ['@cf/openai/gpt-oss-20b', '@cf/openai/gpt-oss-120b'],
                    'vision' => ['@cf/moondream/moondream3.1-9B-A2B'],
                    'audio' => ['@cf/openai/whisper-large-v3-turbo'],
                ],
                'groq' => [
                    'text' => ['openai/gpt-oss-20b'],
                    'audio' => ['whisper-large-v3-turbo'],
                ],
                'gemini' => [
                    'text' => ['gemini-3.8-flash'],
                ],
            };
            if (! in_array($model, $freeModels[$capability] ?? [], true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    $capability.'_model' => 'برای این پلن فقط مدل‌های بررسی‌شدهٔ رایگان مجازند.',
                ]);
            }
            $models[$capability] = $model;
        }

        return $models;
    }

    private function accountFields(array $data): array
    {
        $capabilities = array_values(array_unique($data['capabilities']));
        $quotaGroup = trim((string) ($data['quota_group'] ?? ''));
        $isGroq = $data['provider'] === 'groq';
        if ($data['provider'] === 'cloudflare') {
            // Cloudflare quota is account-wide; never allow separate keys to split the same account budget.
            $quotaGroup = 'cloudflare-'.strtolower($data['account_identifier']);
        } elseif ($quotaGroup === '') {
            throw new \RuntimeException('provider_quota_group_required');
        }

        // Enforce conservative Free-plan ceilings server-side. Admin-entered
        // values may lower these limits, never raise them above the provider's
        // published free allocation. Groq Whisper has a lower RPM ceiling.
        $groqRequestsPerMinuteCeiling = in_array('audio', $capabilities, true) ? 20 : 25;
        $groqRequestsPerMinute = min(
            (int) ($data['requests_per_minute'] ?? $groqRequestsPerMinuteCeiling),
            $groqRequestsPerMinuteCeiling
        );
        $groqRequestsPerDay = min((int) ($data['requests_per_day'] ?? 900), 900);
        $groqTokensPerMinute = min((int) ($data['tokens_per_minute'] ?? 8000), 8000);
        $groqTokensPerDay = min((int) ($data['tokens_per_day'] ?? 180000), 180000);

        return [
            'provider' => $data['provider'],
            'account_label' => trim($data['account_label']),
            'account_identifier' => trim((string) ($data['account_identifier'] ?? '')) ?: null,
            'quota_group' => $quotaGroup,
            'models' => $this->modelsFor($data, $capabilities),
            'capabilities' => $capabilities,
            'enabled' => false,
            'free_tier_confirmed' => (bool) ($data['free_tier_confirmed'] ?? false),
            'privacy_confirmed' => (bool) ($data['privacy_confirmed'] ?? false),
            'content_training_confirmed' => (bool) ($data['content_training_confirmed'] ?? false),
            'vision_privacy_confirmed' => in_array('vision', $capabilities, true) && (bool) ($data['vision_privacy_confirmed'] ?? false),
            'audio_privacy_confirmed' => in_array('audio', $capabilities, true) && (bool) ($data['audio_privacy_confirmed'] ?? false),
            'provider_terms_confirmed' => (bool) ($data['provider_terms_confirmed'] ?? false),
            'zdr_confirmed' => (bool) ($data['zdr_confirmed'] ?? false),
            // Conservative defaults below the published Groq Free base limits.
            // Values are group-wide and shared by every key in the same organization.
            'requests_per_minute' => $isGroq ? $groqRequestsPerMinute : ($data['requests_per_minute'] ?? null),
            'requests_per_day' => $isGroq ? $groqRequestsPerDay : ($data['requests_per_day'] ?? null),
            'requests_per_month' => $data['requests_per_month'] ?? null,
            'tokens_per_minute' => $isGroq ? $groqTokensPerMinute : ($data['tokens_per_minute'] ?? null),
            'tokens_per_day' => $isGroq ? $groqTokensPerDay : ($data['tokens_per_day'] ?? null),
            'tokens_per_month' => $data['tokens_per_month'] ?? null,
            'daily_provider_units_limit' => $data['provider'] === 'cloudflare' ? 10000 : null,
            'max_concurrency' => $data['max_concurrency'],
            'priority' => $data['priority'],
            'consecutive_failures' => 0,
            'cooldown_until' => null,
        ];
    }

}
