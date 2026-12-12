<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreProduct;
use App\Models\StoreProductAudience;
use App\Models\StoreProductFaq;
use App\Services\StoreProductMarketingDetailsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class StoreProductMarketingDetailsTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $title, string $slug, string $sku, string $type = 'digital_file'): StoreProduct
    {
        $category = StoreCategory::firstOrCreate(
            ['slug' => 'marketing-details-test'],
            ['name' => 'دسته آزمایشی', 'is_active' => true]
        );

        return StoreProduct::create([
            'category_id' => $category->id,
            'title' => $title,
            'slug' => $slug,
            'sku' => $sku,
            'type' => $type,
            'price_rials' => 100000,
            'status' => 'draft',
        ]);
    }

    public function test_product_faqs_and_target_audiences_are_saved_as_structured_records(): void
    {
        $product = $this->product('محصول اول', 'marketing-product-one', 'MARKETING-001');

        app(StoreProductMarketingDetailsService::class)->save($product, [
            ['question' => 'این محصول برای چه کاری است؟', 'answer' => 'برای یادگیری و استفاده عملی.'],
        ], [
            ['name' => 'دانشجویان', 'description' => 'افرادی که در حال یادگیری هستند.'],
            ['name' => 'متخصصان', 'description' => 'افرادی که به دنبال ارتقای مهارت هستند.'],
        ]);

        $this->assertDatabaseHas('store_product_faqs', [
            'product_id' => $product->id,
            'question' => 'این محصول برای چه کاری است؟',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('store_product_audiences', [
            'product_id' => $product->id,
            'name' => 'دانشجویان',
            'is_active' => true,
        ]);
        $this->assertSame(2, StoreProductAudience::query()->where('product_id', $product->id)->count());
        $this->assertSame(1, $product->faqs()->count());
        $this->assertSame(2, $product->audiences()->count());
    }

    public function test_active_detail_relations_are_ordered_and_hide_inactive_history(): void
    {
        $product = $this->product('محصول مرتب‌سازی', 'marketing-product-ordering', 'MARKETING-013');

        $lateFaq = StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'پرسش دوم چیست؟',
            'answer' => 'پاسخ دوم.',
            'sort_order' => 20,
            'is_active' => true,
        ]);
        $earlyFaq = StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'پرسش اول چیست؟',
            'answer' => 'پاسخ اول.',
            'sort_order' => 10,
            'is_active' => true,
        ]);
        StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'پرسش غیرفعال چیست؟',
            'answer' => 'پاسخ پنهان.',
            'sort_order' => 0,
            'is_active' => false,
        ]);

        $lateAudience = StoreProductAudience::create([
            'product_id' => $product->id,
            'name' => 'مخاطب دوم',
            'sort_order' => 20,
            'is_active' => true,
        ]);
        $earlyAudience = StoreProductAudience::create([
            'product_id' => $product->id,
            'name' => 'مخاطب اول',
            'sort_order' => 10,
            'is_active' => true,
        ]);
        StoreProductAudience::create([
            'product_id' => $product->id,
            'name' => 'مخاطب غیرفعال',
            'sort_order' => 0,
            'is_active' => false,
        ]);

        $this->assertSame([$earlyFaq->id, $lateFaq->id], $product->faqs()->pluck('id')->all());
        $this->assertSame([$earlyAudience->id, $lateAudience->id], $product->audiences()->pluck('id')->all());
    }

    public function test_omitted_details_are_deactivated_but_never_deleted(): void
    {
        $product = $this->product('محصول دوم', 'marketing-product-two', 'MARKETING-002');
        $faq = StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'پرسش قبلی چیست؟',
            'answer' => 'پاسخ قبلی.',
            'is_active' => true,
        ]);
        $audience = StoreProductAudience::create([
            'product_id' => $product->id,
            'name' => 'مخاطب قبلی',
            'description' => 'توضیح قبلی.',
            'is_active' => true,
        ]);

        app(StoreProductMarketingDetailsService::class)->save($product, [
            ['question' => 'پرسش جدید چیست؟', 'answer' => 'پاسخ جدید.'],
        ], []);

        $this->assertDatabaseHas('store_product_faqs', ['id' => $faq->id, 'is_active' => false]);
        $this->assertDatabaseHas('store_product_audiences', ['id' => $audience->id, 'is_active' => false]);
        $this->assertNotNull($audience->fresh()->updated_at);
        $this->assertSame(1, $product->faqs()->count());
        $this->assertSame(0, $product->audiences()->count());
        $this->assertDatabaseHas('store_product_faqs', ['id' => $faq->id, 'answer' => 'پاسخ قبلی.']);
        $this->assertDatabaseHas('store_product_audiences', ['id' => $audience->id, 'description' => 'توضیح قبلی.']);
    }

    public function test_detail_record_from_another_product_cannot_be_reassigned(): void
    {
        $first = $this->product('محصول سوم', 'marketing-product-three', 'MARKETING-003');
        $second = $this->product('محصول چهارم', 'marketing-product-four', 'MARKETING-004');
        $foreignFaq = StoreProductFaq::create([
            'product_id' => $first->id,
            'question' => 'پرسش متعلق به محصول دیگر چیست؟',
            'answer' => 'پاسخ خصوصی.',
        ]);

        try {
            app(StoreProductMarketingDetailsService::class)->save($second, [
                ['id' => $foreignFaq->id, 'question' => 'تغییر غیرمجاز', 'answer' => 'نباید ذخیره شود.'],
            ], []);
            $this->fail('A detail record owned by another product must be rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('store_product_faqs', [
                'id' => $foreignFaq->id,
                'product_id' => $first->id,
                'question' => 'پرسش متعلق به محصول دیگر چیست؟',
            ]);
        }
    }

    public function test_course_faqs_and_target_audiences_use_the_same_structured_product_details(): void
    {
        $course = $this->product('دوره آزمایشی', 'marketing-course-one', 'MARKETING-005', 'course');

        app(StoreProductMarketingDetailsService::class)->save($course, [
            ['question' => 'پیش‌نیاز این دوره چیست؟', 'answer' => 'آشنایی مقدماتی با موضوع دوره.'],
        ], [
            ['name' => 'دانشجویان', 'description' => 'افراد در حال یادگیری.'],
        ]);

        $this->assertDatabaseHas('store_product_faqs', [
            'product_id' => $course->id,
            'question' => 'پیش‌نیاز این دوره چیست؟',
            'is_active' => true,
        ]);
        $this->assertDatabaseHas('store_product_audiences', [
            'product_id' => $course->id,
            'name' => 'دانشجویان',
            'is_active' => true,
        ]);
        $this->assertSame(1, $course->faqs()->count());
        $this->assertSame(1, $course->audiences()->count());
    }

    public function test_invalid_or_excessive_marketing_details_are_rejected(): void
    {
        $product = $this->product('محصول پنجم', 'marketing-product-five', 'MARKETING-006');

        $this->expectException(ValidationException::class);
        app(StoreProductMarketingDetailsService::class)->save($product, [
            ['question' => 'x', 'answer' => ''],
        ], []);
    }

    public function test_whitespace_only_detail_text_is_rejected_after_normalization(): void
    {
        $product = $this->product('محصول اعتبارسنجی متن', 'marketing-product-whitespace', 'MARKETING-012');

        $this->expectException(ValidationException::class);
        app(StoreProductMarketingDetailsService::class)->save($product, [
            ['question' => '   ', 'answer' => 'پاسخ معتبر'],
        ], [
            ['name' => '   ', 'description' => 'توضیح'],
        ]);
    }

    public function test_explicit_false_is_respected_and_duplicate_ids_are_rejected(): void
    {
        $product = $this->product('محصول ششم', 'marketing-product-six', 'MARKETING-007');
        $faq = StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'آیا این مورد فعال است؟',
            'answer' => 'خیر.',
            'is_active' => true,
        ]);

        app(StoreProductMarketingDetailsService::class)->save($product, [
            [
                'id' => $faq->id,
                'question' => 'آیا این مورد فعال است؟',
                'answer' => 'خیر.',
                'is_active' => 'false',
            ],
        ], []);

        $this->assertDatabaseHas('store_product_faqs', [
            'id' => $faq->id,
            'is_active' => false,
        ]);

        $this->expectException(ValidationException::class);
        app(StoreProductMarketingDetailsService::class)->save($product, [
            ['id' => $faq->id, 'question' => 'پرسش اول؟', 'answer' => 'پاسخ اول.'],
            ['id' => $faq->id, 'question' => 'پرسش دوم؟', 'answer' => 'پاسخ دوم.'],
        ], []);
    }

    public function test_failed_audience_ownership_check_rolls_back_prior_faq_changes(): void
    {
        $product = $this->product('محصول هفتم', 'marketing-product-seven', 'MARKETING-008');
        $otherProduct = $this->product('محصول هشتم', 'marketing-product-eight', 'MARKETING-009');
        $faq = StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'پرسش اولیه؟',
            'answer' => 'پاسخ اولیه.',
        ]);
        $foreignAudience = StoreProductAudience::create([
            'product_id' => $otherProduct->id,
            'name' => 'مخاطب متعلق به محصول دیگر',
        ]);

        try {
            app(StoreProductMarketingDetailsService::class)->save($product, [
                ['id' => $faq->id, 'question' => 'پرسش تغییر یافته؟', 'answer' => 'پاسخ تغییر یافته.'],
            ], [
                ['id' => $foreignAudience->id, 'name' => 'تغییر غیرمجاز'],
            ]);
            $this->fail('A foreign audience record must abort the complete transaction.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('store_product_faqs', [
                'id' => $faq->id,
                'question' => 'پرسش اولیه؟',
                'answer' => 'پاسخ اولیه.',
            ]);
            $this->assertDatabaseHas('store_product_audiences', [
                'id' => $foreignAudience->id,
                'product_id' => $otherProduct->id,
                'name' => 'مخاطب متعلق به محصول دیگر',
            ]);
        }
    }


    public function test_migration_rollback_refuses_to_drop_seller_authored_details(): void
    {
        $product = $this->product('محصول نهم', 'marketing-product-nine', 'MARKETING-010');
        $faq = StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'پرسش ماندگار چیست؟',
            'answer' => 'این داده نباید با rollback حذف شود.',
        ]);
        $audience = StoreProductAudience::create([
            'product_id' => $product->id,
            'name' => 'مخاطب ماندگار',
        ]);

        $migration = require database_path('migrations/2026_12_12_000008_create_store_product_marketing_details.php');

        try {
            $migration->down();
            $this->fail('A populated marketing-details migration must refuse destructive rollback.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Cannot roll back populated', $exception->getMessage());
        }

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('store_product_faqs'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('store_product_audiences'));
        $this->assertDatabaseHas('store_product_faqs', ['id' => $faq->id, 'answer' => 'این داده نباید با rollback حذف شود.']);
        $this->assertDatabaseHas('store_product_audiences', ['id' => $audience->id, 'name' => 'مخاطب ماندگار']);
    }

    public function test_product_deletion_is_restricted_while_marketing_details_exist(): void
    {
        $product = $this->product('محصول دهم', 'marketing-product-ten', 'MARKETING-011');
        StoreProductFaq::create([
            'product_id' => $product->id,
            'question' => 'آیا این داده حفظ می‌شود؟',
            'answer' => 'بله.',
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        $product->delete();
    }

}
