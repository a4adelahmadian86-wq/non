<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\SiteSetting;
use App\Models\StoreProduct;
use App\Models\StoreCoupon;
use App\Models\StoreCouponAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreCartFeedbackExperienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_cart_explains_next_step_and_product_controls_are_accessible(): void
    {
        $this->get(route('cart'))
            ->assertOk()
            ->assertSee('سبد خرید خالی است')
            ->assertSee('مشاهده فروشگاه')
            ->assertSee('ادامه خرید');
    }

    public function test_product_detail_has_quick_navigation_gallery_dialog_and_share_action(): void
    {
        $category = StoreCategory::create([
            'name' => 'دسته آزمایشی',
            'slug' => 'store-detail-test',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول صفحه جزئیات',
            'slug' => 'store-detail-test-product',
            'sku' => 'STORE-DETAIL-TEST-001',
            'type' => 'digital_file',
            'price_rials' => 125000,
            'status' => 'published',
            'published_at' => now(),
        ]);

        $this->get(route('store.product', $product->slug))
            ->assertOk()
            ->assertSee('store-product-jump', false)
            ->assertSee('id="store-product-preview"', false)
            ->assertSee('id="store-product-description"', false)
            ->assertSee('id="store-buy-card"', false)
            ->assertSee('data-share-product', false)
            ->assertSee('store-gallery-dialog', false)
            ->assertSee('application/ld+json', false)
            ->assertSee('store-product-rating', false)
            ->assertSee('هنوز امتیازی ثبت نشده');
    }

    public function test_coupon_minimum_is_checked_before_it_is_saved_to_the_cart_session(): void
    {
        $product = $this->createCartTestProduct(10000);
        StoreCoupon::create([
            'code' => 'MINIMUM20',
            'type' => 'percent',
            'value' => 20,
            'min_subtotal_rials' => 20000,
            'is_active' => true,
        ]);

        $this->postJson(route('cart.add', $product))->assertOk();
        $this->postJson(route('cart.coupon'), ['code' => 'MINIMUM20'])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'حداقل مبلغ سبد برای استفاده از این کد تخفیف رعایت نشده است.');

        $this->getJson(route('cart.summary'))
            ->assertOk()
            ->assertJsonPath('coupon_code', null)
            ->assertJsonPath('discount_rials', 0);
    }

    public function test_coupon_is_removed_from_cart_when_it_expires_or_reaches_its_usage_limit(): void
    {
        $product = $this->createCartTestProduct(50000);
        $coupon = StoreCoupon::create([
            'code' => 'LIMITED10',
            'type' => 'percent',
            'value' => 10,
            'max_uses' => 1,
            'used_count' => 0,
            'is_active' => true,
        ]);

        $this->postJson(route('cart.add', $product))->assertOk();
        $this->postJson(route('cart.coupon'), ['code' => 'LIMITED10'])
            ->assertOk()
            ->assertJsonPath('discount_rials', 5000);

        $coupon->update(['used_count' => 1]);
        $this->getJson(route('cart.summary'))
            ->assertOk()
            ->assertJsonPath('coupon_code', null)
            ->assertJsonPath('discount_rials', 0);
    }

    public function test_expired_coupon_cannot_be_applied_to_the_cart(): void
    {
        $product = $this->createCartTestProduct(50000);
        StoreCoupon::create([
            'code' => 'EXPIRED10',
            'type' => 'percent',
            'value' => 10,
            'ends_at' => now()->subMinute(),
            'is_active' => true,
        ]);

        $this->postJson(route('cart.add', $product))->assertOk();
        $this->postJson(route('cart.coupon'), ['code' => 'EXPIRED10'])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false);

        $this->getJson(route('cart.summary'))
            ->assertOk()
            ->assertJsonPath('coupon_code', null)
            ->assertJsonPath('discount_rials', 0);
    }

    private function createCartTestProduct(int $priceRials): StoreProduct
    {
        $category = StoreCategory::create([
            'name' => 'دسته سبد آزمایشی',
            'slug' => 'cart-coupon-test',
            'is_active' => true,
        ]);

        return StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول آزمایشی سبد',
            'slug' => 'cart-coupon-product-'.$priceRials,
            'sku' => 'CART-COUPON-'.$priceRials,
            'type' => 'digital_file',
            'price_rials' => $priceRials,
            'status' => 'published',
            'published_at' => now(),
        ]);
    }

    public function test_cart_excludes_products_that_are_no_longer_published(): void
    {
        $product = $this->createCartTestProduct(25000);
        $this->postJson(route('cart.add', $product))->assertOk();

        $product->update(['published_at' => now()->addDay()]);

        $this->getJson(route('cart.summary'))
            ->assertOk()
            ->assertJsonPath('items', [])
            ->assertJsonPath('count', 0)
            ->assertJsonPath('subtotal_rials', 0);
    }

    public function test_cart_quantity_updates_return_consistent_totals_for_live_refresh(): void
    {
        $product = $this->createCartTestProduct(125000);
        $this->postJson(route('cart.add', $product))->assertOk();

        $this->postJson(route('cart.update', $product), ['quantity' => 3])
            ->assertOk()
            ->assertJsonPath('count', 3)
            ->assertJsonPath('items.0.quantity', 3)
            ->assertJsonPath('items.0.line_total_rials', 375000)
            ->assertJsonPath('subtotal_rials', 375000)
            ->assertJsonPath('subtotal_toman', 37500)
            ->assertJsonPath('tax_toman', 3750)
            ->assertJsonPath('total_toman', 41250);

        $this->get(route('cart'))
            ->assertOk()
            ->assertSee('data-cart-subtotal', false)
            ->assertSee('data-cart-discount', false)
            ->assertSee('data-cart-tax', false)
            ->assertSee('name="checkout_fingerprint"', false)
            ->assertSee('name="idempotency_key"', false)
            ->assertSee('data-cart-total', false)
            ->assertSee('data-cart-count', false);
    }

    public function test_storefront_product_discovery_page_loads(): void
    {
        $this->get(route('store'))
            ->assertOk()
            ->assertSee('store-product-grid', false);
    }
    public function test_coupon_code_is_case_insensitive_and_normalized(): void
    {
        $product = $this->createCartTestProduct(50000);
        StoreCoupon::create([
            'code' => '  mixedCase20 ', 'type' => 'percent', 'value' => 20, 'is_active' => true,
        ]);

        $this->postJson(route('cart.add', $product))->assertOk();
        $this->postJson(route('cart.coupon'), ['code' => ' mixedcase20 '])
            ->assertOk()
            ->assertJsonPath('coupon_code', 'MIXEDCASE20')
            ->assertJsonPath('discount_rials', 10000);
    }

    public function test_coupon_with_invalid_percentage_is_rejected_instead_of_silently_capped(): void
    {
        $product = $this->createCartTestProduct(50000);
        StoreCoupon::create([
            'code' => 'INVALID150', 'type' => 'percent', 'value' => 150, 'is_active' => true,
        ]);

        $this->postJson(route('cart.add', $product))->assertOk();
        $this->postJson(route('cart.coupon'), ['code' => 'INVALID150'])
            ->assertUnprocessable()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('message', 'تنظیمات این کد تخفیف معتبر نیست.');

        $this->getJson(route('cart.summary'))
            ->assertOk()
            ->assertJsonPath('coupon_code', null)
            ->assertJsonPath('discount_rials', 0);
    }


    public function test_fixed_smart_campaign_discount_uses_central_trusted_adjustment_math(): void
    {
        $user = User::factory()->create();
        $category = StoreCategory::create([
            'name' => 'دسته کمپین ثابت',
            'slug' => 'fixed-campaign-discount-test',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول کمپین ثابت',
            'slug' => 'fixed-campaign-discount-product',
            'sku' => 'FIXED-CAMPAIGN-001',
            'type' => 'digital_file',
            'price_rials' => 50000,
            'cost_price_rials' => 20000,
            'status' => 'published',
            'published_at' => now(),
        ]);
        $coupon = StoreCoupon::create([
            'code' => 'FIXEDCAMPAIGN10',
            'type' => 'fixed',
            'value' => 10000,
            'max_uses' => 1,
            'used_count' => 0,
            'is_active' => true,
        ]);
        StoreCouponAssignment::create([
            'coupon_id' => $coupon->id,
            'user_id' => $user->id,
            'product_id' => $product->id,
            'status' => 'offered',
            'score' => 6,
            'reason_codes' => ['cart_intent'],
            'offered_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($user)
            ->postJson(route('cart.add', $product))
            ->assertOk();

        $this->postJson(route('cart.coupon'), ['code' => $coupon->code])
            ->assertOk()
            ->assertJsonPath('coupon_code', 'FIXEDCAMPAIGN10')
            ->assertJsonPath('coupon_product_id', $product->id)
            ->assertJsonPath('discount_rials', 10000)
            ->assertJsonPath('taxable_rials', 40000)
            ->assertJsonPath('tax_rials', 4000)
            ->assertJsonPath('total_rials', 44000);
    }

    public function test_fractional_toman_totals_and_disabled_tax_are_consistent(): void
    {
        SiteSetting::write('tax_enabled', '0');
        $product = $this->createCartTestProduct(20007);
        $this->postJson(route('cart.add', $product))->assertOk()
            ->assertJsonPath('items.0.unit_price_toman', 2000.7)
            ->assertJsonPath('tax_rials', 0)
            ->assertJsonPath('total_toman', 2000.7);
        $this->get(route('cart'))->assertOk()->assertSee('2,000.7 تومان');
    }

    public function test_an_unavailable_item_can_be_removed_without_silently_ordering_the_rest(): void
    {
        $this->actingAs(User::factory()->create());
        $product = $this->createCartTestProduct(50000);
        $this->postJson(route('cart.add', $product))->assertOk();
        StoreCategory::query()->whereKey($product->category_id)->update(['is_active' => false]);
        $this->getJson(route('cart.summary'))->assertOk()->assertJsonPath('items', [])
            ->assertJsonPath('unavailable.0.product_id', $product->id);
        $this->get(route('cart'))->assertOk()->assertSee('محصول ناموجود')->assertDontSee($product->title);
        $this->postJson(route('cart.checkout'), ['accept_terms' => '1'])->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('store_cart_items', 1);
        $this->postJson(route('cart.remove', $product))->assertOk()->assertJsonPath('unavailable', []);
        $this->assertDatabaseCount('store_cart_items', 0);
        $this->postJson(route('cart.add', $product))->assertNotFound();
    }

}
