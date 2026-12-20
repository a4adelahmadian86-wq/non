<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreProductPublishedCategoryIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Category Integrity Admin',
            'mobile' => '09120000431',
            'password' => 'secret',
            'role' => User::ROLE_ADMIN,
        ]);
    }

    private function category(string $slug, bool $active): StoreCategory
    {
        return StoreCategory::create([
            'name' => 'دسته '.$slug,
            'slug' => $slug,
            'is_active' => $active,
        ]);
    }

    private function product(StoreCategory $category, string $status): StoreProduct
    {
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول یکپارچگی دسته',
            'slug' => 'category-integrity-product',
            'sku' => 'CAT-INTEGRITY-001',
            'type' => 'digital_file',
            'short_description' => 'معرفی محصول',
            'price_rials' => 100000,
            'status' => $status,
            'published_at' => $status === 'published' ? now()->subDay() : null,
        ]);

        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'products/category-integrity.pdf',
            'original_name' => 'category-integrity.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 100,
            'sha256' => hash('sha256', 'category-integrity-file'),
            'is_primary' => true,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);

        return $product;
    }

    private function payload(StoreProduct $product, StoreCategory $category): array
    {
        return [
            'category_id' => $category->id,
            'title' => $product->title,
            'sku' => $product->sku,
            'type' => $product->type,
            'short_description' => $product->short_description,
            'price_rials' => $product->price_rials,
            'status' => 'published',
        ];
    }

    public function test_published_product_cannot_be_moved_into_an_inactive_category(): void
    {
        $active = $this->category('active-integrity', true);
        $inactive = $this->category('inactive-integrity', false);
        $product = $this->product($active, 'published');

        $this->actingAs($this->admin())
            ->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $this->payload($product, $inactive))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasErrors('category_id');

        $this->assertSame($active->id, (int) $product->fresh()->category_id);
        $this->assertSame('published', $product->fresh()->status);
    }

    public function test_draft_cannot_be_published_while_switching_to_an_inactive_category(): void
    {
        $active = $this->category('active-integrity', true);
        $inactive = $this->category('inactive-integrity', false);
        $product = $this->product($active, 'draft');

        $this->actingAs($this->admin())
            ->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $this->payload($product, $inactive))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasErrors('category_id');

        $this->assertSame($active->id, (int) $product->fresh()->category_id);
        $this->assertSame('draft', $product->fresh()->status);
        $this->assertNull($product->fresh()->published_at);
    }

    public function test_published_product_can_move_between_active_categories(): void
    {
        $active = $this->category('active-integrity', true);
        $otherActive = $this->category('other-active-integrity', true);
        $product = $this->product($active, 'published');

        $this->actingAs($this->admin())
            ->from(route('admin.store.edit', $product))
            ->put(route('admin.store.update', $product), $this->payload($product, $otherActive))
            ->assertRedirect(route('admin.store.edit', $product))
            ->assertSessionHasNoErrors();

        $this->assertSame($otherActive->id, (int) $product->fresh()->category_id);
        $this->assertSame('published', $product->fresh()->status);
    }
}
