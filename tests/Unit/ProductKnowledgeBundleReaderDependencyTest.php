<?php

namespace Tests\Unit;

use App\Services\ProductKnowledgeBundleReader;
use App\Services\Storage\KnowledgeBundleCipher;
use App\Services\Storage\KnowledgeBundleLocalCache;
use Tests\TestCase;

class ProductKnowledgeBundleReaderDependencyTest extends TestCase
{
    public function test_reader_can_be_resolved_without_optional_knowledge_bundle_services(): void
    {
        $this->app->bind(KnowledgeBundleCipher::class, function (): never {
            throw new \RuntimeException('Optional cipher must not be resolved eagerly.');
        });
        $this->app->bind(KnowledgeBundleLocalCache::class, function (): never {
            throw new \RuntimeException('Optional cache must not be resolved eagerly.');
        });

        $reader = $this->app->make(ProductKnowledgeBundleReader::class);

        $this->assertInstanceOf(ProductKnowledgeBundleReader::class, $reader);
    }
}
