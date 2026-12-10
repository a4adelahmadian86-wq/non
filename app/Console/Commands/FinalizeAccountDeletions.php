<?php

namespace App\Console\Commands;

use App\Services\AccountLifecycleService;
use Illuminate\Console\Command;

class FinalizeAccountDeletions extends Command
{
    protected $signature = 'farast:accounts:finalize-deletions';

    protected $description = 'حساب‌های دارای درخواست حذف را پس از پایان مهلت بازیابی از محیط آنلاین خارج می‌کند (بدون امحای داده).';

    public function handle(AccountLifecycleService $lifecycle): int
    {
        $count = $lifecycle->finalizeDue();
        $this->info("حساب‌های خارج‌شده از محیط آنلاین: {$count}");

        return self::SUCCESS;
    }
}
