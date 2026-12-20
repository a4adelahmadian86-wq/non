<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StoreCategoryDeactivationIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function category(string $slug): StoreCategory
    {
        return StoreCategory::create(['name' => 'دسته '.$slug, 'slug' => $slug, 'is_active' => true]);
    }

    private function product(StoreCategory $category, string $status, string $slug): StoreProduct
    {
        return StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول '.$slug,
            'slug' => $slug,
            'sku' => strtoupper($slug),
            'type' => 'digital_file',
            'short_description' => 'معرفی',
            'price_rials' => 100000,
            'status' => $status,
            'published_at' => $status === 'published' ? now()->subDay() : null,
        ]);
    }

    public function test_category_with_published_products_cannot_be_deactivated(): void
    {
        $category = $this->category('has-published');
        $product = $this->product($category, 'published', 'deact-published');

        try {
            $category->update(['is_active' => false]);
            $this->fail('Deactivating a category with published products must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('is_active', $exception->errors());
        }

        $this->assertTrue($category->fresh()->is_active);
        $this->get(route('store.product', $product->slug))->assertOk();
    }

    public function test_category_with_only_unpublished_products_can_be_deactivated(): void
    {
        $category = $this->category('drafts-only');
        $this->product($category, 'draft', 'deact-draft');

        $category->update(['is_active' => false]);

        $this->assertFalse($category->fresh()->is_active);
    }

    public function test_category_can_be_deactivated_after_its_products_move_to_an_active_category(): void
    {
        $old = $this->category('old-home');
        $new = $this->category('new-home');
        $product = $this->product($old, 'published', 'deact-moved');

        $product->update(['category_id' => $new->id]);
        $old->update(['is_active' => false]);

        $this->assertFalse($old->fresh()->is_active);
        $this->get(route('store', ['category' => 'new-home']))->assertOk()->assertSee($product->title);
    }
}
