<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

class ConfigureKnowledgeEncryptionKey extends Command
{
    protected $signature = 'farast:configure-knowledge-encryption-key';
    protected $description = 'Generate and store a private 32-byte key for encrypted product knowledge bundles without displaying it.';

    public function handle(): int
    {
        if (! function_exists('sodium_crypto_secretbox') || ! defined('SODIUM_CRYPTO_SECRETBOX_KEYBYTES')) {
            $iniPath = php_ini_loaded_file() ?: 'هیچ فایل php.ini برای PHP CLI بارگذاری نشده است';
            $this->error('افزونه Sodium در PHP خط فرمان فعال نیست؛ هیچ کلیدی ساخته نشد. PHP CLI از این تنظیمات استفاده می‌کند: '.$iniPath.'. در همین فایل، افزونه sodium را فعال و سپس همین فرمان را دوباره اجرا کنید.');
            return self::FAILURE;
        }

        $envPath = base_path('.env');
        if (! is_file($envPath) || ! is_writable($envPath)) {
            $this->error('فایل .env موجود نیست یا قابل نوشتن نیست؛ هیچ کلیدی ساخته نشد.');
            return self::FAILURE;
        }

        $contents = file_get_contents($envPath);
        if (! is_string($contents)) {
            $this->error('خواندن فایل .env ناموفق بود؛ هیچ تغییری اعمال نشد.');
            return self::FAILURE;
        }

        if (preg_match('/^FARAST_KNOWLEDGE_ENCRYPTION_KEY=(.*)$/m', $contents, $matches) === 1) {
            $existing = trim(trim((string) $matches[1]), "\"'");
            if ($existing !== '') {
                if (preg_match('/^[a-f0-9]{64}$/i', $existing) === 1) {
                    Artisan::call('config:clear');
                    $this->info('کلید مستقل پایگاه دانش از قبل تنظیم شده است؛ config cache نیز پاک شد.');
                    return self::SUCCESS;
                }

                $this->error('مقدار موجود FARAST_KNOWLEDGE_ENCRYPTION_KEY معتبر نیست؛ برای جلوگیری از جایگزینی ناخواسته تغییر نکرد.');
                return self::FAILURE;
            }
        }

        $key = bin2hex(random_bytes(32));
        $line = 'FARAST_KNOWLEDGE_ENCRYPTION_KEY='.$key;
        if (preg_match('/^FARAST_KNOWLEDGE_ENCRYPTION_KEY=.*$/m', $contents) === 1) {
            $updated = preg_replace('/^FARAST_KNOWLEDGE_ENCRYPTION_KEY=.*$/m', $line, $contents, 1);
        } else {
            $updated = rtrim($contents, "\r\n").PHP_EOL.$line.PHP_EOL;
        }

        if (! is_string($updated) || file_put_contents($envPath, $updated, LOCK_EX) === false) {
            $this->error('ذخیره کلید در .env ناموفق بود؛ مقدار کلید نمایش داده نشد.');
            return self::FAILURE;
        }

        try {
            Artisan::call('config:clear');
        } catch (Throwable $exception) {
            report($exception);
            $this->error('کلید ذخیره شد اما پاک‌سازی config cache ناموفق بود؛ php artisan config:clear را اجرا کنید.');
            return self::FAILURE;
        }

        $this->info('کلید مستقل پایگاه دانش ساخته و در .env ذخیره شد؛ مقدار آن نمایش داده نمی‌شود.');
        return self::SUCCESS;
    }
}
