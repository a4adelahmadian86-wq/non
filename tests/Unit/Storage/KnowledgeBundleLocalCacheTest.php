<?php

namespace Tests\Unit\Storage;

use App\Services\Storage\KnowledgeBundleLocalCache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class KnowledgeBundleLocalCacheTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path('framework/testing/knowledge-cache-'.Str::uuid());
        config([
            'cache.default' => 'array',
            'storage_management.knowledge.local_cache.directory' => $this->directory,
            'storage_management.knowledge.local_cache.max_bytes' => 1024 * 1024,
            'storage_management.knowledge.local_cache.ttl_seconds' => 86400,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_it_reuses_only_the_checksum_verified_encrypted_payload(): void
    {
        $payload = "FARAST-KB1\n".random_bytes(32).'encrypted-bundle-payload';
        $checksum = hash('sha256', $payload);
        $loads = 0;
        $cache = app(KnowledgeBundleLocalCache::class);

        $first = $cache->get('managed:17:knowledge/document-1-v1.bin', $checksum, function () use (&$loads, $payload): string {
            $loads++;
            return $payload;
        });
        $second = $cache->get('managed:17:knowledge/document-1-v1.bin', $checksum, function () use (&$loads): string {
            $loads++;
            return 'unexpected replacement';
        });

        $this->assertSame($payload, $first);
        $this->assertSame($payload, $second);
        $this->assertSame(1, $loads);

        $files = glob($this->directory.'/*.bin') ?: [];
        $this->assertCount(1, $files);
        $this->assertSame($payload, file_get_contents($files[0]));
    }

    public function test_corrupt_or_expired_cache_entries_are_refetched_from_the_authoritative_store(): void
    {
        $payload = "FARAST-KB1\n".random_bytes(32).'encrypted-bundle-payload';
        $checksum = hash('sha256', $payload);
        $loads = 0;
        $cache = app(KnowledgeBundleLocalCache::class);
        $loader = function () use (&$loads, $payload): string {
            $loads++;
            return $payload;
        };

        $cache->get('managed:18:knowledge/document-2-v1.bin', $checksum, $loader);
        $files = glob($this->directory.'/*.bin') ?: [];
        $this->assertCount(1, $files);
        file_put_contents($files[0], 'corrupt');
        $this->assertSame($payload, $cache->get('managed:18:knowledge/document-2-v1.bin', $checksum, $loader));
        $this->assertSame(2, $loads);

        $files = glob($this->directory.'/*.bin') ?: [];
        touch($files[0], time() - 90000);
        $this->assertSame($payload, $cache->get('managed:18:knowledge/document-2-v1.bin', $checksum, $loader));
        $this->assertSame(3, $loads);
    }

    public function test_payload_larger_than_the_local_cache_budget_is_returned_but_not_cached(): void
    {
        config(['storage_management.knowledge.local_cache.max_bytes' => 4]);
        $payload = '12345';
        $checksum = hash('sha256', $payload);
        $loads = 0;
        $loader = function () use (&$loads, $payload): string {
            $loads++;
            return $payload;
        };
        $cache = app(KnowledgeBundleLocalCache::class);

        $this->assertSame($payload, $cache->get('managed:19:key', $checksum, $loader));
        $this->assertSame($payload, $cache->get('managed:19:key', $checksum, $loader));
        $this->assertSame(2, $loads);
        $this->assertSame([], glob($this->directory.'/*.bin') ?: []);
    }

    public function test_total_cache_budget_evicts_the_least_recently_used_bundle(): void
    {
        $payloadA = 'first-encrypted-payload';
        $payloadB = 'second-encrypted-payload';
        $budget = max(strlen($payloadA), strlen($payloadB));
        config(['storage_management.knowledge.local_cache.max_bytes' => $budget]);
        $cache = app(KnowledgeBundleLocalCache::class);

        $cache->get('managed:21:key-a', hash('sha256', $payloadA), fn (): string => $payloadA);
        $files = glob($this->directory.'/*.bin') ?: [];
        $this->assertCount(1, $files);
        $firstPath = $files[0];
        touch($firstPath, time() - 60);

        $cache->get('managed:22:key-b', hash('sha256', $payloadB), fn (): string => $payloadB);

        $this->assertFileDoesNotExist($firstPath);
        $files = glob($this->directory.'/*.bin') ?: [];
        $this->assertCount(1, $files);
        $this->assertSame($payloadB, file_get_contents($files[0]));
    }

    public function test_checksum_mismatch_is_never_cached_or_returned_as_valid(): void
    {
        $expected = hash('sha256', 'expected');
        $cache = app(KnowledgeBundleLocalCache::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('checksum بسته دانش دریافتی');
        $cache->get('managed:20:key', $expected, fn (): string => 'tampered');
    }
}
