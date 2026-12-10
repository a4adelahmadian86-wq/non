<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * پیش از انتخاب یا استقرار روی یک میزبان اجرا کنید (بخش ۳۰ سند). هیچ داده‌ای تغییر نمی‌کند.
 * خروجی: PASS / WARN / FAIL. با وجود FAIL کد خروج ۱ برمی‌گردد.
 */
class HostingReadinessCheck extends Command
{
    protected $signature = 'farast:hosting:check';

    protected $description = 'بررسی آمادگی میزبان: PHP، افزونه‌ها، دسترسی نوشتن، دیتابیس، cron/queue، HTTPS و تنظیمات امنیتی.';

    private array $rows = [];

    public function handle(): int
    {
        $this->checkPhp();
        $this->checkExtensions();
        $this->checkLimits();
        $this->checkFunctions();
        $this->checkPaths();
        $this->checkDatabase();
        $this->checkApp();
        $this->checkWebServer();

        $this->table(['وضعیت', 'مورد', 'جزئیات'], $this->rows);
        $fail = count(array_filter($this->rows, fn ($r) => $r[0] === 'FAIL'));
        $warn = count(array_filter($this->rows, fn ($r) => $r[0] === 'WARN'));
        $this->line("FAIL: {$fail} | WARN: {$warn} | PASS: ".(count($this->rows) - $fail - $warn));

        return $fail > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function add(string $status, string $item, string $detail = ''): void
    {
        $this->rows[] = [$status, $item, $detail];
    }

    private function checkPhp(): void
    {
        version_compare(PHP_VERSION, '8.2.0', '>=')
            ? $this->add('PASS', 'نسخه PHP', PHP_VERSION)
            : $this->add('FAIL', 'نسخه PHP', PHP_VERSION.' (حداقل 8.2 لازم است)');
    }

    private function checkExtensions(): void
    {
        $required = ['mbstring', 'openssl', 'pdo', 'tokenizer', 'xml', 'ctype', 'json', 'fileinfo', 'zip', 'curl', 'dom', 'libxml'];
        $missing = array_values(array_filter($required, fn ($e) => ! extension_loaded($e)));
        $missing === []
            ? $this->add('PASS', 'افزونه‌های لازم', implode(', ', $required))
            : $this->add('FAIL', 'افزونه‌های لازم', 'نصب نشده: '.implode(', ', $missing));

        $driver = (string) config('database.default');
        $needed = ['mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite'][$driver] ?? null;
        if ($needed !== null) {
            extension_loaded($needed) ? $this->add('PASS', 'درایور دیتابیس', $needed) : $this->add('FAIL', 'درایور دیتابیس', "{$needed} نصب نیست");
        }

        foreach (['gd' => 'پردازش تصویر', 'intl' => 'متن فارسی/ICU', 'bcmath' => 'محاسبات دقیق'] as $ext => $why) {
            extension_loaded($ext) ? $this->add('PASS', "افزونه {$ext}", $why) : $this->add('WARN', "افزونه {$ext}", "نصب نیست ({$why})");
        }
    }

    private function checkLimits(): void
    {
        $mem = $this->bytes((string) ini_get('memory_limit'));
        if ($mem === -1 || $mem >= 256 * 1024 * 1024) {
            $this->add('PASS', 'memory_limit', (string) ini_get('memory_limit'));
        } elseif ($mem >= 128 * 1024 * 1024) {
            $this->add('WARN', 'memory_limit', ini_get('memory_limit').' — برای پردازش فایل حجیم کم است');
        } else {
            $this->add('FAIL', 'memory_limit', ini_get('memory_limit').' — کمتر از 128M');
        }

        $time = (int) ini_get('max_execution_time');
        ($time === 0 || $time >= 60)
            ? $this->add('PASS', 'max_execution_time', (string) $time)
            : $this->add('WARN', 'max_execution_time', "{$time}s — عملیات طولانی باید در صف اجرا شود");

        $upload = $this->bytes((string) ini_get('upload_max_filesize'));
        $post = $this->bytes((string) ini_get('post_max_size'));
        ($upload >= 20 * 1024 * 1024 && $post >= $upload)
            ? $this->add('PASS', 'سقف آپلود', ini_get('upload_max_filesize').' / post '.ini_get('post_max_size'))
            : $this->add('WARN', 'سقف آپلود', ini_get('upload_max_filesize').' / post '.ini_get('post_max_size').' — برای فایل‌های درسی/صوتی کم است');
    }

    private function checkFunctions(): void
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        foreach (['proc_open' => 'اجرای فرمان‌ها (queue/schedule)', 'exec' => 'ابزارهای کمکی', 'symlink' => 'storage:link و انتشار نسخه‌ای'] as $fn => $why) {
            (function_exists($fn) && ! in_array($fn, $disabled, true))
                ? $this->add('PASS', "تابع {$fn}", $why)
                : $this->add('WARN', "تابع {$fn}", "غیرفعال است ({$why})");
        }
    }

    private function checkPaths(): void
    {
        foreach ([storage_path(), storage_path('logs'), storage_path('framework'), base_path('bootstrap/cache')] as $path) {
            is_writable($path)
                ? $this->add('PASS', 'قابل نوشتن', str_replace(base_path().DIRECTORY_SEPARATOR, '', $path))
                : $this->add('FAIL', 'قابل نوشتن', str_replace(base_path().DIRECTORY_SEPARATOR, '', $path).' — دسترسی نوشتن ندارد');
        }

        $free = @disk_free_space(base_path());
        if ($free !== false) {
            $gb = round($free / 1024 / 1024 / 1024, 2);
            $gb >= 5 ? $this->add('PASS', 'فضای آزاد دیسک', "{$gb} GB") : $this->add('WARN', 'فضای آزاد دیسک', "{$gb} GB — برای فایل‌ها و بکاپ کم است");
        }

        file_exists(public_path('.htaccess')) || str_contains(strtolower((string) ($_SERVER['SERVER_SOFTWARE'] ?? '')), 'nginx')
            ? $this->add('PASS', 'قوانین بازنویسی آدرس', 'public/.htaccess یا Nginx')
            : $this->add('FAIL', 'قوانین بازنویسی آدرس', 'public/.htaccess وجود ندارد؛ بدون آن غیر از صفحه اصلی همه مسیرها 404 می‌شوند');
    }

    private function checkDatabase(): void
    {
        try {
            DB::connection()->getPdo();
            $this->add('PASS', 'اتصال دیتابیس', (string) config('database.default'));
        } catch (\Throwable $e) {
            $this->add('FAIL', 'اتصال دیتابیس', mb_substr($e->getMessage(), 0, 120));
        }
    }

    private function checkApp(): void
    {
        config('app.key') ? $this->add('PASS', 'APP_KEY', 'تنظیم شده') : $this->add('FAIL', 'APP_KEY', 'خالی است');

        if (app()->environment('production')) {
            config('app.debug') ? $this->add('FAIL', 'APP_DEBUG', 'در production باید false باشد') : $this->add('PASS', 'APP_DEBUG', 'false');
            str_starts_with((string) config('app.url'), 'https://') ? $this->add('PASS', 'APP_URL', 'HTTPS') : $this->add('FAIL', 'APP_URL', 'باید با https:// شروع شود');
        } else {
            $this->add('WARN', 'APP_ENV', app()->environment().' — بررسی production اعمال نشد');
        }

        $queue = (string) config('queue.default');
        $queue === 'sync'
            ? $this->add('WARN', 'QUEUE_CONNECTION', 'sync — کارهای سنگین در همان درخواست اجرا می‌شوند')
            : $this->add('PASS', 'QUEUE_CONNECTION', $queue);

        $this->add('WARN', 'cron', 'نمی‌توان از داخل برنامه تأیید کرد؛ باید هر دقیقه «php artisan schedule:run» در cron هاست ثبت شود');
        $this->add('WARN', 'بکاپ خارجی', 'مقصد مستقل و restore آزمایشی باید با storage:backup-weekly و storage:verify-backup و storage:restore-backup اثبات شود');
    }

    private function checkWebServer(): void
    {
        $pub = realpath(public_path());
        $docroot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : false;
        if ($docroot && $pub && $docroot !== $pub) {
            $this->add('WARN', 'Document Root', 'روی public/ نیست؛ از .htaccess ریشه استفاده می‌شود. بهتر است Document Root به public/ تغییر کند');
        }
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '-1') {
            return -1;
        }
        $n = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1024 * 1024 * 1024,
            'm' => $n * 1024 * 1024,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
