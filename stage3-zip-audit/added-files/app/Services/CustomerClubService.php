<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * باشگاه مشتریان: سطح‌بندی، بازگشت اعتبار خرید، دعوت دوستان و ماموریت‌ها؛
 * همه پاداش‌ها به‌صورت اعتبار هدیه (فراکوین) و idempotent ثبت می‌شوند.
 */
class CustomerClubService
{
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private readonly GiftCreditService $credit)
    {
    }

    public function ready(): bool
    {
        return $this->credit->ready() && Schema::hasTable('club_profiles') && Schema::hasTable('club_referrals') && Schema::hasTable('club_mission_claims');
    }

    public function faracoin(int $rials): string
    {
        $value = $rials / max(1, (int) config('club.rials_per_faracoin', 10000));

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') ?: '0';
    }

    public function rialsFor(int $faracoin): int
    {
        return $faracoin * (int) config('club.rials_per_faracoin', 10000);
    }

    // ───────────── پروفایل و دعوت ─────────────

    public function profile(User $user): object
    {
        $row = DB::table('club_profiles')->where('user_id', $user->id)->first();
        if ($row) {
            return $row;
        }

        for ($i = 0; $i < 8; $i++) {
            $code = $this->randomCode();
            $inserted = DB::table('club_profiles')->insertOrIgnore([
                'user_id' => $user->id, 'referral_code' => $code, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted > 0 || DB::table('club_profiles')->where('user_id', $user->id)->exists()) {
                break;
            }
        }

        return DB::table('club_profiles')->where('user_id', $user->id)->first();
    }

    /** ثبت دعوت‌کننده برای کاربر جدید؛ هر کاربر فقط یک‌بار و نه برای خودش. */
    public function attachReferral(User $user, string $code): bool
    {
        if (! $this->ready()) {
            return false;
        }

        $referrerId = (int) DB::table('club_profiles')->where('referral_code', strtoupper(trim($code)))->value('user_id');
        if ($referrerId <= 0 || $referrerId === (int) $user->id) {
            return false;
        }

        $inserted = DB::table('club_referrals')->insertOrIgnore([
            'referrer_id' => $referrerId, 'referred_user_id' => $user->id, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]) > 0;

        if ($inserted) {
            $this->profile($user);
            DB::table('club_profiles')->where('user_id', $user->id)->update(['referred_by' => $referrerId]);
        }

        return $inserted;
    }

    // ───────────── سطح و خرید ─────────────

    /** @return array<int,object> سفارش‌های پرداخت‌شده فروشگاه کاربر */
    private function paidStoreOrders(int $userId): array
    {
        return DB::table('orders')->where('user_id', $userId)->where('status', 'paid')
            ->get(['id', 'total_rials', 'gift_credit_rials', 'paid_at', 'pricing_snapshot'])
            ->filter(fn ($o) => (json_decode((string) $o->pricing_snapshot, true)['kind'] ?? null) === 'store')
            ->values()->all();
    }

    public function cashSpendRials(int $userId): int
    {
        return array_sum(array_map(fn ($o) => max(0, (int) $o->total_rials - (int) ($o->gift_credit_rials ?? 0)), $this->paidStoreOrders($userId)));
    }

    public function tier(int $userId): array
    {
        $spend = $this->cashSpendRials($userId);
        $tiers = collect(config('club.tiers', []))->sortBy('min_spend_rials')->values();
        $current = $tiers->filter(fn ($t) => $spend >= (int) $t['min_spend_rials'])->last() ?? $tiers->first();
        $next = $tiers->first(fn ($t) => (int) $t['min_spend_rials'] > $spend);

        return ['current' => $current, 'next' => $next, 'spend_rials' => $spend];
    }

    /** بعد از هر پرداخت موفق فروشگاه: بازگشت اعتبار و پاداش دعوت. تکرارشدن امن است. */
    public function handleOrderPaid(Order $order): void
    {
        if (! $this->ready() || ($order->pricing_snapshot['kind'] ?? null) !== 'store') {
            return;
        }

        $userId = (int) $order->user_id;
        $cash = $order->payableRials();

        $percent = (int) ($this->tier($userId)['current']['cashback_percent'] ?? 0);
        $cashback = intdiv($cash * $percent, 100);
        $this->credit->grant($userId, $cashback, 'own_purchase', 'cashback-order-'.$order->id, 'order', (int) $order->id, 'بازگشت اعتبار خرید', null);

        $this->rewardReferralIfFirstPurchase($userId, $cash);
    }

    private function rewardReferralIfFirstPurchase(int $userId, int $cashRials): void
    {
        $referral = DB::table('club_referrals')->where('referred_user_id', $userId)->where('status', 'pending')->first();
        if (! $referral || $cashRials < (int) config('club.referral.min_cash_rials', 0)) {
            return;
        }
        if (count($this->paidStoreOrders($userId)) > 1) {
            return; // فقط اولین خرید
        }

        $won = DB::table('club_referrals')->where('id', $referral->id)->where('status', 'pending')
            ->update(['status' => 'rewarded', 'rewarded_at' => now(), 'updated_at' => now()]);
        if ($won === 1) {
            $this->credit->grant((int) $referral->referrer_id, $this->rialsFor((int) config('club.referral.referrer_faracoin', 0)), 'referral', 'referral-referrer-'.$referral->id, 'referral', (int) $referral->id, 'پاداش دعوت دوست');
            $this->credit->grant($userId, $this->rialsFor((int) config('club.referral.referred_faracoin', 0)), 'referral', 'referral-referred-'.$referral->id, 'referral', (int) $referral->id, 'هدیه خوش‌آمد دعوت');
        }
    }

    // ───────────── ماموریت‌ها ─────────────

    public function missionsFor(User $user): array
    {
        $out = [];
        foreach ((array) config('club.missions', []) as $mission) {
            $period = $this->periodKey((string) $mission['period']);
            $claimed = DB::table('club_mission_claims')->where('user_id', $user->id)->where('mission_key', $mission['key'])->where('period_key', $period)->exists();
            $met = ! $claimed && $this->conditionMet($user, (string) $mission['check']);
            $out[] = $mission + ['status' => $claimed ? 'claimed' : ($met ? 'claimable' : 'locked'), 'reward_rials' => $this->rialsFor((int) $mission['faracoin'])];
        }

        return $out;
    }

    public function claim(User $user, string $missionKey): int
    {
        $mission = collect(config('club.missions', []))->firstWhere('key', $missionKey);
        if (! $mission) {
            throw ValidationException::withMessages(['mission' => 'ماموریت نامعتبر است.']);
        }
        if (! $this->conditionMet($user, (string) $mission['check'])) {
            throw ValidationException::withMessages(['mission' => 'شرط این ماموریت هنوز محقق نشده است.']);
        }

        $period = $this->periodKey((string) $mission['period']);
        $reward = $this->rialsFor((int) $mission['faracoin']);

        return (int) DB::transaction(function () use ($user, $mission, $period, $reward): int {
            $inserted = DB::table('club_mission_claims')->insertOrIgnore([
                'user_id' => $user->id, 'mission_key' => $mission['key'], 'period_key' => $period,
                'reward_rials' => $reward, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($inserted === 0) {
                throw ValidationException::withMessages(['mission' => 'پاداش این ماموریت قبلاً دریافت شده است.']);
            }
            $this->credit->grant($user->id, $reward, 'club_mission', 'mission-'.$mission['key'].'-'.$user->id.'-'.$period, 'mission', null, (string) $mission['title']);

            return $reward;
        });
    }

    private function conditionMet(User $user, string $check): bool
    {
        [$name, $arg] = array_pad(explode(':', $check, 2), 2, null);

        return match ($name) {
            'profile_complete' => filled($user->name) && filled($user->email),
            'mobile_verified' => (bool) $user->is_verified,
            'purchases' => count($this->paidStoreOrders($user->id)) >= (int) $arg,
            'purchases_month' => count(array_filter(
                $this->paidStoreOrders($user->id),
                fn ($o) => $o->paid_at && substr((string) $o->paid_at, 0, 7) === now()->format('Y-m')
            )) >= (int) $arg,
            'referrals' => DB::table('club_referrals')->where('referrer_id', $user->id)->where('status', 'rewarded')->count() >= (int) $arg,
            default => false,
        };
    }

    private function periodKey(string $period): string
    {
        return $period === 'monthly' ? now()->format('Y-m') : 'once';
    }

    private function randomCode(): string
    {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        return $code;
    }
}
