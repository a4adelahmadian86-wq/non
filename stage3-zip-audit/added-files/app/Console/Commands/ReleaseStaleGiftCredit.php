<?php

namespace App\Console\Commands;

use App\Services\GiftCreditService;
use Illuminate\Console\Command;

class ReleaseStaleGiftCredit extends Command
{
    protected $signature = 'farast:gift-credit:release-stale';

    protected $description = 'اعتبار هدیه رزروشده برای سفارش‌های رهاشده یا لغوشده را به حساب کاربر برمی‌گرداند.';

    public function handle(GiftCreditService $credit): int
    {
        $this->info('سفارش‌های آزادشده: '.$credit->releaseStale());

        return self::SUCCESS;
    }
}
