<?php

namespace App\Services;

use RuntimeException;

class ProductKnowledgeBundleCipher
{
    private const PREFIX = 'FKB1';

    public function encrypt(string $plaintext): string
    {
        $this->assertAvailable();
        $key = $this->key();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $key);
        sodium_memzero($key);

        return self::PREFIX.$nonce.$ciphertext;
    }

    public function decrypt(string $payload): string
    {
        $this->assertAvailable();
        $minimum = strlen(self::PREFIX) + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        if (strlen($payload) < $minimum || ! str_starts_with($payload, self::PREFIX)) {
            throw new RuntimeException('ساختار رمزنگاری بسته دانش محصول نامعتبر است.');
        }

        $nonce = substr($payload, strlen(self::PREFIX), SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($payload, strlen(self::PREFIX) + SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = $this->key();
        try {
            $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
        } finally {
            sodium_memzero($key);
        }

        if (! is_string($plaintext)) {
            throw new RuntimeException('اعتبارسنجی رمزنگاری بسته دانش محصول ناموفق بود.');
        }

        return $plaintext;
    }

    private function assertAvailable(): void
    {
        if (! function_exists('sodium_crypto_secretbox') || ! function_exists('sodium_crypto_secretbox_open')) {
            throw new RuntimeException('افزونه Sodium برای رمزنگاری بسته دانش محصول در دسترس نیست.');
        }
    }

    private function key(): string
    {
        $configured = trim((string) config('storage_management.knowledge.encryption_key', ''));
        if ($configured === '') {
            $configured = trim((string) config('app.key', ''));
        }
        if (str_starts_with($configured, 'base64:')) {
            $decoded = base64_decode(substr($configured, 7), true);
            if (is_string($decoded) && $decoded !== '') {
                $configured = $decoded;
            }
        }
        if ($configured === '') {
            throw new RuntimeException('کلید رمزنگاری بسته دانش محصول تنظیم نشده است.');
        }

        return hash_hmac('sha256', 'farast-product-knowledge-bundle-v1', $configured, true);
    }
}
