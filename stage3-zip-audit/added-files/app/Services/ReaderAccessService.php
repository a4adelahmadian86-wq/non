<?php

namespace App\Services;

use App\Models\FarastEntitlement;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * بسته‌های خوانشگر: پایه (همیشه و برای همه، حتی بدون ورود) ← استاندارد ← کامل.
 * با خرید اولین فایل، اشتراک استاندارد ۳۰ روزه فعال می‌شود. کدهای قابلیت: reader.standard و reader.full.
 */
class ReaderAccessService
{
    public const STANDARD_DAYS = 30;

    public function tierFor(?User $user): string
    {
        if (! $user || ! Schema::hasTable('farast_entitlements')) {
            return 'basic';
        }

        $codes = FarastEntitlement::query()->where('user_id', $user->id)->whereIn('capability_code', ['reader.standard', 'reader.full'])
            ->where('status', 'active')->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->pluck('capability_code')->all();

        return in_array('reader.full', $codes, true) ? 'full' : (in_array('reader.standard', $codes, true) ? 'standard' : 'basic');
    }

    public function tierLabel(string $tier): string
    {
        return ['basic' => 'پایه', 'standard' => 'استاندارد', 'full' => 'کامل'][$tier] ?? $tier;
    }

    /** پس از اولین پرداخت موفق فروشگاه، یک‌بار اشتراک استاندارد ۳۰ روزه. */
    public function onOrderPaid(Order $order): bool
    {
        if (! Schema::hasTable('farast_entitlements') || ($order->pricing_snapshot['kind'] ?? null) !== 'store') {
            return false;
        }

        $user = User::query()->find($order->user_id);
        if (! $user || $user->isAdmin()) {
            return false;
        }
        if (FarastEntitlement::query()->where('user_id', $user->id)->where('source_type', 'reader_welcome')->exists()) {
            return false;
        }

        FarastEntitlement::create([
            'user_id' => $user->id, 'organization_id' => $user->organization_id, 'capability_code' => 'reader.standard',
            'mode' => 'subscription', 'status' => 'active', 'quantity' => null, 'used_quantity' => 0, 'unit' => 'access',
            'priority' => 90, 'source_type' => 'reader_welcome', 'source_id' => (string) $user->id,
            'starts_at' => now(), 'ends_at' => now()->addDays(self::STANDARD_DAYS),
            'metadata' => ['order_id' => $order->id, 'days' => self::STANDARD_DAYS],
        ]);

        return true;
    }
}
