<?php

namespace App\\Services\\Storage;

use RuntimeException;

class KnowledgeBundleCipher
{
    private const MAGIC = "FARAST-KB1\\n";

    public function configured(): bool
    {
        return $this->key() !== null;
    }

    public function encrypt(string $plaintext): string
    {
        $key = $this->key();
        if ($key === null) {
            throw new RuntimeException('کلید مستقل رمزنگاری پایگاه دانش تنظیم نشده است.');
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $key);

        return self::MAGIC.$nonce.$ciphertext;
    }

    public function decrypt(string $payload): string
    {
        $key = $this->key();
        if ($key === null) {
            throw new RuntimeException('کلید مستقل رمزنگاری پایگاه دانش تنظیم نشده است.');
        }

        $prefixLength = strlen(self::MAGIC);
        if (! str_starts_with($payload, self::MAGIC)
            || strlen($payload) <= $prefixLength + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('قالب بسته رمزنگاری‌شده پایگاه دانش معتبر نیست.');
        }

        $nonce = substr($payload, $prefixLength, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($payload, $prefixLength + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);

        if (! is_string($plaintext)) {
            throw new RuntimeException('احراز صحت یا رمزگشایی بسته پایگاه دانش ناموفق بود.');
        }

        return $plaintext;
    }

    private function key(): ?string
    {
        if (! function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('افزونه Sodium برای رمزنگاری پایگاه دانش در PHP فعال نیست.');
        }

        $configured = (string) config('storage_management.knowledge.encryption_key', '');
        if ($configured === '') {
            return null;
        }

        if (! preg_match('/^[a-f0-9]{64}$/i', $configured)) {
            throw new RuntimeException('FARAST_KNOWLEDGE_ENCRYPTION_KEY باید دقیقاً ۶۴ رقم هگزادسیمال باشد.');
        }

        $key = hex2bin($configured);
        if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('کلید رمزنگاری پایگاه دانش معتبر نیست.');
        }

        return $key;
    }
}
