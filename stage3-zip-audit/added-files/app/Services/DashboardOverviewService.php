<?php

namespace App\Services;

use App\Models\FarastEntitlement;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** کارت‌های وضعیت بالای داشبورد؛ هر کارت مستقل و ایمن است (خطای یک کارت بقیه را مختل نمی‌کند). */
class DashboardOverviewService
{
    /** @return array<int,array{label:string,value:string,hint:string,icon:string,href:?string,tone:string}> */
    public function cardsFor(User $user): array
    {
        $cards = [];
        foreach (['gift', 'wallet', 'editor', 'reader', 'tier', 'proposals', 'tickets', 'draftProducts'] as $name) {
            try {
                $card = $this->{$name.'Card'}($user);
                if ($card !== null) {
                    $cards[] = $card;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $cards;
    }

    private function card(string $label, string $value, string $hint, string $icon, ?string $href, string $tone = 'neutral'): array
    {
        return compact('label', 'value', 'hint', 'icon', 'href', 'tone');
    }

    private function giftCard(User $user): ?array
    {
        $credit = app(GiftCreditService::class);
        if (! $credit->ready()) {
            return null;
        }
        $club = app(CustomerClubService::class);
        $balance = $credit->balance($user->id);

        return $this->card('اعتبار هدیه', $club->faracoin($balance).' فراکوین', number_format(intdiv($balance, 10)).' تومان · قابل خرج در سایت', 'fa-gem', route('club.show'), $balance > 0 ? 'good' : 'neutral');
    }

    private function walletCard(User $user): ?array
    {
        if (! Schema::hasTable('wallets')) {
            return null;
        }
        $rials = (int) DB::table('wallets')->where('user_id', $user->id)->value('balance_rials');

        return $this->card('کیف پول', number_format(intdiv($rials, 10)).' تومان', 'پول واقعی شما؛ قابل برداشت', 'fa-wallet', route('wallet'));
    }

    private function editorCard(User $user): ?array
    {
        if (! Schema::hasTable('farast_entitlements') || $user->isAdmin()) {
            return null;
        }

        $row = FarastEntitlement::query()->where('user_id', $user->id)->where('capability_code', 'export.final')
            ->whereIn('mode', ['trial', 'subscription'])->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderByDesc('ends_at')->first();

        if (! $row) {
            return $this->card('ویرایشگر', 'بدون اشتراک', 'پروژه تا ۳ صفحه · با اشتراک همه امکانات و بدون محدودیت', 'fa-pen-ruler', route('platform.billing'), 'warn');
        }

        $days = $row->ends_at ? max(0, (int) ceil(now()->diffInHours($row->ends_at, false) / 24)) : null;
        $left = $row->quantity === null ? null : max(0, (int) $row->quantity - (int) $row->used_quantity);
        $title = $row->mode === 'trial' ? 'دوره آزمایشی' : 'اشتراک فعال';
        $hint = ($days !== null ? $days.' روز مانده' : 'بدون انقضا').($left !== null ? ' · '.$left.' خروجی باقی‌مانده' : '');

        return $this->card('ویرایشگر', $title, $hint, 'fa-pen-ruler', route('editor'), 'good');
    }

    private function readerCard(User $user): ?array
    {
        $svc = app(ReaderAccessService::class);
        $tier = $svc->tierFor($user);

        return $this->card('خوانشگر', 'بسته '.$svc->tierLabel($tier), $tier === 'basic' ? 'با خرید اولین فایل ۳۰ روز بسته استاندارد فعال می‌شود' : 'فعال', 'fa-book-open-reader', route('library'));
    }

    private function tierCard(User $user): ?array
    {
        $club = app(CustomerClubService::class);
        if (! $club->ready()) {
            return null;
        }
        $tier = $club->tier($user->id);

        return $this->card('سطح باشگاه', (string) $tier['current']['label'], $tier['current']['cashback_percent'].'٪ بازگشت اعتبار روی هر خرید نقدی', 'fa-medal', route('club.show'));
    }

    private function proposalsCard(User $user): ?array
    {
        $gov = app(GovernanceService::class);
        if (! $user->isAdmin() || ! Schema::hasTable('access_change_proposals')) {
            return null;
        }
        $count = (int) DB::table('access_change_proposals')->where('status', 'pending')->count();

        return $this->card('پیشنهادهای در انتظار', (string) $count, 'تغییر دسترسی پیشنهادی مدیران ارشد', 'fa-sitemap', route('governance.show'), $count > 0 ? 'warn' : 'neutral');
    }

    private function ticketsCard(User $user): ?array
    {
        if (! $user->isAdmin() || ! Schema::hasTable('tickets')) {
            return null;
        }
        $count = (int) Ticket::needsReply()->count();

        return $this->card('تیکت‌های بی‌پاسخ', (string) $count, 'نیازمند پاسخ پشتیبانی', 'fa-headset', route('admin.support.management'), $count > 0 ? 'warn' : 'neutral');
    }

    private function draftProductsCard(User $user): ?array
    {
        if (! $user->isAdmin() || ! Schema::hasTable('store_products')) {
            return null;
        }
        $count = (int) DB::table('store_products')->where('status', 'draft')->count();

        return $this->card('محصولات پیش‌نویس', (string) $count, 'آماده تکمیل و انتشار', 'fa-boxes-stacked', route('admin.store.index', ['status' => 'draft']));
    }
}
