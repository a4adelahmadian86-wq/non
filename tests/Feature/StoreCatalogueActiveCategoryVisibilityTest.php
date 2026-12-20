<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StoreCatalogueActiveCategoryVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function product(StoreCategory $category, string $slug, string $title): StoreProduct
    {
        return StoreProduct::create([
            'category_id' => $category->id,
            'title' => $title,
            'slug' => $slug,
            'sku' => strtoupper($slug),
            'type' => 'digital_file',
            'short_description' => 'معرفی',
            'price_rials' => 100000,
            'status' => 'published',
            'published_at' => now()->subDay(),
        ]);
    }

    public function test_products_in_inactive_categories_are_hidden_from_customer_pages(): void
    {
        $active = StoreCategory::create(['name' => 'فعال', 'slug' => 'cat-active', 'is_active' => true]);
        $hiddenCat = StoreCategory::create(['name' => 'غیرفعال', 'slug' => 'cat-hidden', 'is_active' => true]);

        $visible = $this->product($active, 'visible-prod', 'VisibleCatalogueItem');
        $sibling = $this->product($active, 'sibling-prod', 'SiblingCatalogueItem');
        $hidden = $this->product($hiddenCat, 'hidden-prod', 'HiddenCatalogueItem');

        // Bypass the model guard that blocks deactivation with published products.
        DB::table('store_categories')->where('id', $hiddenCat->id)->update(['is_active' => false]);

        $this->assertFalse(StoreProduct::published()->whereKey($hidden->id)->exists());
        $this->assertTrue(StoreProduct::published()->whereKey($visible->id)->exists());

        $this->get(route('store'))->assertOk()
            ->assertSee('VisibleCatalogueItem')->assertDontSee('HiddenCatalogueItem');

        $this->get('/')->assertOk()->assertDontSee('HiddenCatalogueItem');

        $this->get(route('store.product', $visible->slug))->assertOk()
            ->assertDontSee('HiddenCatalogueItem');

        $this->get(route('store.product', $hidden->slug))->assertNotFound();
        $this->get(route('store.product', $sibling->slug))->assertOk();
    }
}
