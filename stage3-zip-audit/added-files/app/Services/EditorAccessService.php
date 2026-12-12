<?php

namespace App\Services;

use App\Models\FarastEntitlement;
use App\Models\FarastProject;
use App\Models\FarastSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * قواعد دسترسی ویرایشگر:
 *  - اولین ورود به ویرایشگر: اشتراک آزمایشی ۷ روزه با حداکثر ۳ خروجی (برای حجم فایل فعلاً محدودیتی نیست).
 *  - بدون اشتراک: حداکثر یک پروژه باز و حداکثر ۳ صفحه؛ پروژه بعدی پس از تکمیل (پرداخت/خروجی) پروژه قبلی.
 *  - مدیر و کارکنان (نقش غیر از مشتری عادی) مشمول این محدودیت‌ها نیستند.
 */
class EditorAccessService
{
    public const TRIAL_DAYS = 7;
    public const TRIAL_EXPORTS = 3;
    public const FREE_MAX_PAGES = 3;

    private const TRIAL_CAPABILITIES = [
        ['capability' => 'document.editing', 'unit' => 'page', 'quantity' => null],
        ['capability' => 'ai.assistance', 'unit' => 'request', 'quantity' => null],
        ['capability' => 'ocr', 'unit' => 'page', 'quantity' => null],
        ['capability' => 'speech.transcription', 'unit' => 'minute', 'quantity' => null],
        ['capability' => 'export.final', 'unit' => 'export', 'quantity' => self::TRIAL_EXPORTS],
    ];

    private function ready(): bool
    {
        return Schema::hasTable('farast_entitlements') && Schema::hasTable('farast_projects');
    }

    /** این قواعد فقط روی مشتری عادی اعمال می‌شود. */
    public function isRestrictedCustomer(User $user): bool
    {
        return ! $user->isAdmin() && ($user->role === null || $user->role === 'user');
    }

    /** اشتراک فعال یا دوره آزمایشی فعال دارد؟ */
    public function hasActiveSubscription(User $user): bool
    {
        if (! $this->ready()) {
            return false;
        }

        $paid = Schema::hasTable('farast_subscriptions') && FarastSubscription::query()
            ->where('user_id', $user->id)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists();
        if ($paid) {
            return true;
        }

        return FarastEntitlement::query()->where('user_id', $user->id)
            ->whereIn('mode', ['subscription', 'trial'])->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->exists();
    }

    /** آزمایشی ۷ روزه، فقط یک‌بار در عمر حساب. true یعنی همین الان فعال شد. */
    public function grantTrialOnFirstEntry(User $user): bool
    {
        if (! $this->ready() || ! $this->isRestrictedCustomer($user)) {
            return false;
        }

        $already = FarastEntitlement::query()->where('user_id', $user->id)->where('source_type', 'editor_trial')->exists();
        if ($already) {
            return false;
        }

        $starts = now();
        $ends = $starts->copy()->addDays(self::TRIAL_DAYS);
        foreach (self::TRIAL_CAPABILITIES as $spec) {
            FarastEntitlement::create([
                'user_id' => $user->id, 'organization_id' => $user->organization_id, 'capability_code' => $spec['capability'],
                'mode' => 'trial', 'status' => 'active', 'quantity' => $spec['quantity'], 'used_quantity' => 0, 'unit' => $spec['unit'],
                'priority' => 90, 'source_type' => 'editor_trial', 'source_id' => (string) $user->id,
                'starts_at' => $starts, 'ends_at' => $ends,
                'metadata' => ['trial_days' => self::TRIAL_DAYS, 'max_exports' => self::TRIAL_EXPORTS],
            ]);
        }

        return true;
    }

    public function trialMessage(): string
    {
        return 'اشتراک آزمایشی '.self::TRIAL_DAYS.' روزه ویرایشگر برای شما فعال شد: همه امکانات ویرایشگر باز است و می‌توانید تا '
            .self::TRIAL_EXPORTS.' فایل خروجی بگیرید.';
    }

    /**
     * آیا کاربر می‌تواند پروژه جدید با این تعداد صفحه بسازد؟
     *
     * @return array{allowed:bool,message:?string}
     */
    public function projectGate(User $user, int $estimatedPages): array
    {
        if (! $this->ready() || ! $this->isRestrictedCustomer($user) || $this->hasActiveSubscription($user)) {
            return ['allowed' => true, 'message' => null];
        }

        // «تمام‌شده» یعنی تکمیل/بایگانی/لغو شده یا خروجی آن پرداخت و باز شده باشد (output_state.status = unlocked).
        $open = FarastProject::query()->where('user_id', $user->id)->whereNull('completed_at')
            ->whereNotIn('status', ['completed', 'archived', 'cancelled', 'canceled'])
            ->get(['id', 'output_state'])
            ->contains(fn ($project) => (($project->output_state['status'] ?? null) !== 'unlocked'));
        if ($open) {
            return ['allowed' => false, 'message' => 'شما یک پروژه باز دارید. بعد از تکمیل و دریافت خروجی همان پروژه می‌توانید پروژه تازه بسازید؛ '
                .'با اشتراک، بدون این محدودیت هر تعداد پروژه می‌سازید.'];
        }

        if ($estimatedPages > self::FREE_MAX_PAGES) {
            return ['allowed' => false, 'message' => 'بدون اشتراک می‌توانید پروژه‌ای تا '.self::FREE_MAX_PAGES.' صفحه بسازید. '
                .'برای پروژه‌های بزرگ‌تر از این، اشتراک را فعال کنید تا همه ابزارها و حجم بیشتر در دسترس باشد؛ پروژه شما همین حالا هم به‌خوبی انجام‌شدنی است.'];
        }

        return ['allowed' => true, 'message' => null];
    }
}
