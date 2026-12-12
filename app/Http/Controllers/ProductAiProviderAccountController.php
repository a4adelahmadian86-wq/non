<?php

namespace App\Http\Controllers;

use App\Models\AiProviderAccount;
use App\Services\AuditLogService;
use App\Services\ProductAiAccountBroker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductAiProviderAccountController extends Controller
{
    public function index(ProductAiAccountBroker $broker)
    {
        $accounts = AiProviderAccount::query()->orderBy('provider')->orderBy('priority')->get();
        $usage = DB::table('ai_provider_usage_events')
            ->select('ai_provider_account_id')
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw('SUM(input_tokens + output_tokens) as tokens')
            ->where('created_at', '>=', now()->startOfDay())
            ->groupBy('ai_provider_account_id')
            ->get()->keyBy('ai_provider_account_id');

        return view('admin.product-ai-providers', [
            'accounts' => $accounts,
            'usage' => $usage,
            'brokerStatus' => $broker->publicStatus(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $key = trim($data['api_key']);
        $fingerprint = hash_hmac('sha256', $key, (string) config('app.key'));

        $duplicate = AiProviderAccount::query()
            ->where('provider', $data['provider'])
            ->where('metadata->key_fingerprint', $fingerprint)
            ->exists();
        if ($duplicate) {
            return back()->withErrors(['api_key' => 'این کلید قبلاً برای همین ارائه‌دهنده ثبت شده است.'])->withInput($request->except('api_key'));
        }

        $account = new AiProviderAccount();
        $account->fill($this->accountFields($data));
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
        $account->fill($this->accountFields($data));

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

    public function toggle(Request $request, AiProviderAccount $account)
    {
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
        $account->delete();
        app(AuditLogService::class)->record($request->user()->id, 'product_ai.account_deleted', $request->ip(), [
            'account_id' => $id,
            'provider' => $provider,
        ]);

        return back()->with('status', 'حساب و کلید رمزنگاری‌شده آن حذف شد؛ سوابق مصرف برای حساب حذف‌شده طبق رابطه پایگاه داده پاک می‌شوند.');
    }

    private function validated(Request $request, bool $updating = false): array
    {
        return $request->validate([
            'provider' => ['required', Rule::in(['cloudflare', 'groq', 'gemini'])],
            'account_label' => ['required', 'string', 'max:120'],
            'account_identifier' => ['required_if:provider,cloudflare', 'nullable', 'string', 'max:180'],
            'quota_group' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'api_key' => [$updating ? 'nullable' : 'required', 'string', 'max:5000'],
            'model' => ['required', 'string', 'max:180', 'regex:/^[A-Za-z0-9@._:\/-]+$/'],
            'capabilities' => ['required', 'array', 'min:1', 'max:3'],
            'capabilities.*' => ['required', Rule::in(['text', 'vision', 'audio'])],
            'free_tier_confirmed' => ['required', 'accepted'],
            'privacy_confirmed' => ['required', 'accepted'],
            'raw_media_privacy_confirmed' => ['nullable', 'boolean'],
            'provider_terms_confirmed' => ['required', 'accepted'],
            'zdr_confirmed' => ['required_if:provider,groq', 'nullable', 'accepted'],
            'requests_per_minute' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'requests_per_day' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'requests_per_month' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'tokens_per_day' => ['nullable', 'integer', 'min:1'],
            'tokens_per_month' => ['nullable', 'integer', 'min:1'],
            'max_concurrency' => ['required', 'integer', 'min:1', 'max:1000'],
            'priority' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);
    }

    private function accountFields(array $data): array
    {
        $capabilities = array_values(array_unique($data['capabilities']));
        $rawMedia = in_array('vision', $capabilities, true) || in_array('audio', $capabilities, true);

        return [
            'provider' => $data['provider'],
            'account_label' => trim($data['account_label']),
            'account_identifier' => trim((string) ($data['account_identifier'] ?? '')) ?: null,
            'quota_group' => trim($data['quota_group']),
            'model' => trim($data['model']),
            'capabilities' => $capabilities,
            'enabled' => false,
            'free_tier_confirmed' => true,
            'privacy_confirmed' => true,
            'raw_media_privacy_confirmed' => $rawMedia && (bool) ($data['raw_media_privacy_confirmed'] ?? false),
            'provider_terms_confirmed' => true,
            'zdr_confirmed' => (bool) ($data['zdr_confirmed'] ?? false),
            'requests_per_minute' => $data['requests_per_minute'] ?? null,
            'requests_per_day' => $data['requests_per_day'] ?? null,
            'requests_per_month' => $data['requests_per_month'] ?? null,
            'tokens_per_day' => $data['tokens_per_day'] ?? null,
            'tokens_per_month' => $data['tokens_per_month'] ?? null,
            'max_concurrency' => $data['max_concurrency'],
            'priority' => $data['priority'],
            'consecutive_failures' => 0,
            'cooldown_until' => null,
        ];
    }
}
