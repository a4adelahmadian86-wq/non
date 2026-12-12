<?php

namespace Tests\\Unit;

use App\\Models\\StoreCategory;
use App\\Models\\StoreProduct;
use App\\Models\\StoreProductPreview;
use App\\Services\\ProductKnowledgeBundleReader;
use App\\Services\\Storage\\KnowledgeBundleCipher;
use App\\Services\\Storage\\KnowledgeBundleLocalCache;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\Storage;
use Tests\\TestCase;

class ProductKnowledgeBundleReaderDependencyTest extends TestCase
{
    use RefreshDatabase;

    private function preventOptionalKnowledgeBundleResolution(): void
    {
        $this->app->bind(KnowledgeBundleCipher::class, function (): never {
            throw new \\RuntimeException('Optional cipher must not be resolved eagerly.');
        });
        $this->app->bind(KnowledgeBundleLocalCache::class, function (): never {
            throw new \\RuntimeException('Optional cache must not be resolved eagerly.');
        });
    }

    public function test_reader_can_be_resolved_without_optional_knowledge_bundle_services(): void
    {
        $this->preventOptionalKnowledgeBundleResolution();

        $reader = $this->app->make(ProductKnowledgeBundleReader::class);

        $this->assertInstanceOf(ProductKnowledgeBundleReader::class, $reader);
    }

    public function test_public_reader_route_does_not_fail_when_optional_bundle_services_cannot_be_resolved(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('store/previews/dependency-smoke/preview.pdf', '%PDF-1.4 sample');

        $category = StoreCategory::create([
            'name' => 'نمونه',
            'slug' => 'reader-dependency-smoke',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'آزمون وابستگی خوانشگر',
            'slug' => 'reader-dependency-smoke',
            'sku' => 'READER-DEPENDENCY-SMOKE',
            'type' => 'digital_file',
            'price_rials' => 0,
            'status' => 'published',
            'published_at' => now()->subMinute(),
            'version' => '1.0',
        ]);
        $preview = StoreProductPreview::create([
            'product_id' => $product->id,
            'disk' => 'private',
            'path' => 'store/previews/dependency-smoke/preview.pdf',
            'mime' => 'application/pdf',
            'page_number' => 1,
            'kind' => 'pdf',
            'watermarked' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->preventOptionalKnowledgeBundleResolution();

        $this->get(route('store.reader', $product->slug))
            ->assertOk()
            ->assertSee(route('store.preview', $preview));
    }
}
