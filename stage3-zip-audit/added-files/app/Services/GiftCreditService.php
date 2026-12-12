<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * اعتبار هدیه: فقط قابل خرج در سایت؛ جدا از کیف پول (پول واقعی) و جدا از کد تخفیف.
 * دفتر فقط‌افزودنی است و موجودی = مجموع delta. اعتبار هنگام «اعمال روی سفارش» رزرو (کسر) می‌شود
 * و در حذف یا رهاشدن سفارش برمی‌گردد؛ بنابراین هیچ‌گاه پس از دریافت پول از درگاه کمبود اعتبار پیش نمی‌آید.
 */
class GiftCreditService
{
    public function ready(): bool
    {
        return Schema::hasTable('gift_credit_entries') && Schema::hasColumn('orders', 'gift_credit_rials');
    }

    public function balance(int $userId): int
    {
        return $this->ready() ? (int) DB::table('gift_credit_entries')->where('user_id', $userId)->sum('delta_rials') : 0;
    }

    /** true یعنی ثبت شد؛ false یعنی همین idempotency_key قبلاً ثبت شده یا مبلغ نامعتبر است. */
    public function grant(int $userId, int $rials, string $source, string $idempotencyKey, ?string $refType = null, ?int $refId = null, ?string $description = null, ?int $createdBy = null): bool
    {
        if ($rials <= 0 || ! $this->ready()) {
            return false;
        }

        return DB::table('gift_credit_entries')->insertOrIgnore([
            'user_id' => $userId, 'delta_rials' => $rials, 'source' => $source,
            'reference_type' => $refType, 'reference_id' => $refId, 'description' => $description,
            'idempotency_key' => $idempotencyKey, 'created_by' => $createdBy, 'created_at' => now(),
        ]) > 0;
    }

    /** اعمال بیشینه اعتبار ممکن روی سفارش فروشگاه در انتظار پرداخت؛ مبلغ اعمال‌شده (ریال) را برمی‌گرداند. */
    public function applyToOrder(User $user, Order $order): int
    {
        return (int) DB::transaction(function () use ($user, $order): int {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($user, $locked);

            // اعمال دوباره = آزادسازی قبلی و محاسبه مجدد.
            $this->releaseLocked($locked, 'بازمحاسبه اعتبار هدیه');

            $total = (int) $locked->total_rials;
            $minGateway = (int) config('club.min_gateway_rials', 10000);
            $use = min($this->balance($user->id), $total);

            // باقی‌مانده کمتر از حداقل درگاه نباشد (مگر صفر).
            $remainder = $total - $use;
            if ($remainder > 0 && $remainder < $minGateway) {
                $use = max(0, $total - $minGateway);
            }
            if ($use <= 0) {
                throw ValidationException::withMessages(['gift_credit' => 'اعتبار هدیه‌ای برای اعمال روی این سفارش موجود نیست.']);
            }

            DB::table('gift_credit_entries')->insert([
                'user_id' => $user->id, 'delta_rials' => -$use, 'source' => 'order_payment',
                'reference_type' => 'order', 'reference_id' => $locked->id, 'description' => 'رزرو برای سفارش #'.$locked->id,
                'idempotency_key' => 'order-'.$locked->id.'-apply-'.Str::uuid(), 'created_at' => now(),
            ]);
            DB::table('orders')->where('id', $locked->id)->update(['gift_credit_rials' => $use, 'updated_at' => now()]);

            return $use;
        });
    }

    public function removeFromOrder(User $user, Order $order): void
    {
        DB::transaction(function () use ($user, $order): void {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertEligible($user, $locked);
            $this->releaseLocked($locked, 'حذف اعتبار هدیه از سفارش');
        });
    }

    /** آزادسازی اعتبار رزروشده سفارش‌های رهاشده یا لغوشده. تعداد سفارش‌های آزادشده را برمی‌گرداند. */
    public function releaseStale(?int $hours = null): int
    {
        if (! $this->ready()) {
            return 0;
        }

        $cutoff = now()->subHours($hours ?? (int) config('club.release_stale_after_hours', 24));
        $ids = DB::table('orders')->where('gift_credit_rials', '>', 0)
            ->where(function ($q) use ($cutoff): void {
                $q->where(fn ($p) => $p->where('status', 'pending')->where('updated_at', '<', $cutoff))
                  ->orWhereNotIn('status', ['paid', 'pending', 'gateway_pending', 'deposit_pending', 'deposit_paid']);
            })->pluck('id');

        $count = 0;
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$count): void {
                $locked = Order::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked && (int) $locked->gift_credit_rials > 0 && $locked->status !== 'paid') {
                    User::query()->whereKey($locked->user_id)->lockForUpdate()->first();
                    $this->releaseLocked($locked, 'آزادسازی خودکار سفارش رهاشده');
                    $count++;
                }
            });
        }

        return $count;
    }

    private function releaseLocked(Order $locked, string $description): void
    {
        $applied = (int) $locked->gift_credit_rials;
        if ($applied <= 0) {
            return;
        }

        DB::table('gift_credit_entries')->insert([
            'user_id' => $locked->user_id, 'delta_rials' => $applied, 'source' => 'order_release',
            'reference_type' => 'order', 'reference_id' => $locked->id, 'description' => $description,
            'idempotency_key' => 'order-'.$locked->id.'-release-'.Str::uuid(), 'created_at' => now(),
        ]);
        DB::table('orders')->where('id', $locked->id)->update(['gift_credit_rials' => 0, 'updated_at' => now()]);
        $locked->gift_credit_rials = 0;
    }

    private function assertEligible(User $user, Order $order): void
    {
        abort_unless((int) $order->user_id === (int) $user->id, 404);
        if (($order->pricing_snapshot['kind'] ?? null) !== 'store') {
            throw ValidationException::withMessages(['gift_credit' => 'اعتبار هدیه فعلاً برای سفارش فروشگاه قابل استفاده است.']);
        }
        if ($order->status !== 'pending') {
            throw ValidationException::withMessages(['gift_credit' => 'وضعیت این سفارش اجازه تغییر اعتبار هدیه نمی‌دهد.']);
        }
    }
}
