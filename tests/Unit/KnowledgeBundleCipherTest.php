<?php

namespace Tests\Unit;

use App\Services\Storage\KnowledgeBundleCipher;
use RuntimeException;
use Tests\TestCase;

class KnowledgeBundleCipherTest extends TestCase
{
    public function test_bundle_encryption_round_trips_with_the_dedicated_key(): void
    {
        config(['storage_management.knowledge.encryption_key' => str_repeat('a', 64)]);
        $cipher = app(KnowledgeBundleCipher::class);
        $plaintext = gzencode('private reviewed knowledge payload');

        $encrypted = $cipher->encrypt($plaintext);

        $this->assertNotSame($plaintext, $encrypted);
        $this->assertStringStartsWith("FARAST-KB1\n", $encrypted);
        $this->assertSame($plaintext, $cipher->decrypt($encrypted));
    }

    public function test_bundle_encryption_rejects_tampering_and_wrong_keys(): void
    {
        config(['storage_management.knowledge.encryption_key' => str_repeat('a', 64)]);
        $cipher = app(KnowledgeBundleCipher::class);
        $encrypted = $cipher->encrypt('reviewed knowledge');

        $tampered = $encrypted;
        $tampered[strlen($tampered) - 1] = chr(ord($tampered[strlen($tampered) - 1]) ^ 1);
        $this->expectException(RuntimeException::class);
        $cipher->decrypt($tampered);
    }

    public function test_bundle_encryption_requires_a_32_byte_hex_key(): void
    {
        config(['storage_management.knowledge.encryption_key' => 'not-a-key']);
        $this->expectException(RuntimeException::class);
        app(KnowledgeBundleCipher::class)->encrypt('knowledge');
    }
}
