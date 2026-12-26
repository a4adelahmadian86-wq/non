<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\StoreCategory;
use App\Models\StoreCourse;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLessonProgress;
use App\Models\StoreCourseLabActivity;
use App\Models\StoreCourseLabActivityVersion;
use App\Models\StoreCourseLabSubmission;
use App\Models\StoreCourseSection;
use App\Models\StoreLibraryItem;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Models\Wallet;
use App\Models\StoreOrderItem;
use App\Models\User;
use App\Services\CourseLabFileSet;
use App\Services\CourseContentProtectionService;
use App\Services\StoreCourseEnrollmentService;
use App\Services\WorkflowEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class StoreCourseLearningTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Course QA',
            'mobile' => '09123456789',
            'password' => 'secret',
        ]);
    }

    private function makeCourse(string $slug = 'course-test', int $price = 0): array
    {
        $category = StoreCategory::create([
            'name' => 'دوره آزمایشی',
            'slug' => $slug.'-category',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'دوره آزمایشی',
            'slug' => $slug,
            'sku' => strtoupper(str_replace('-', '', $slug)),
            'type' => 'course',
            'price_rials' => $price,
            'status' => 'published',
            'published_at' => now()->subMinute(),
        ]);
        $course = StoreCourse::create([
            'product_id' => $product->id,
            'level' => 'beginner',
            'language' => 'fa',
            'drip_enabled' => false,
        ]);
        $section = StoreCourseSection::create([
            'course_id' => $course->id,
            'title' => 'فصل اول',
            'sort_order' => 1,
        ]);
        $lesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'جلسه اول',
            'slug' => $slug.'-lesson',
            'lesson_type' => 'article',
            'content' => 'محتوای آموزشی آزمایشی',
            'is_published' => true,
            'is_preview' => true,
            'sort_order' => 1,
        ]);

        return [$product, $course, $section, $lesson];
    }

    private function attachPaidStoreOrderRecords(Order $order, StoreProduct $product): StoreOrderItem
    {
        $orderItem = StoreOrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'title_snapshot' => $product->title,
            'sku_snapshot' => $product->sku,
            'quantity' => 1,
            'unit_price_rials' => (int) $order->total_rials,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => (int) $order->total_rials,
            'product_snapshot' => ['title' => $product->title, 'sku' => $product->sku],
        ]);

        Payment::create([
            'order_id' => $order->id,
            'gateway' => 'test',
            'amount_rials' => (int) $order->total_rials,
            'status' => 'paid',
            'transaction_id' => 'TEST-COURSE-ORDER-'.$order->id,
            'idempotency_key' => 'test-course-order-'.$order->id,
            'paid_at' => now(),
        ]);

        return $orderItem;
    }

    private function grantCourse(User $user, StoreProduct $product, $grantedAt = null): StoreLibraryItem
    {
        $order = Order::create([
            'user_id' => $user->id,
            'document_id' => null,
            'subtotal_rials' => (int) $product->price_rials,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => (int) $product->price_rials,
            'status' => 'paid',
            'pricing_snapshot' => ['kind' => 'store'],
            'paid_at' => now(),
        ]);
        $this->attachPaidStoreOrderRecords($order, $product);
        $item = StoreLibraryItem::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'order_id' => $order->id,
            'product_file_id' => null,
            'granted_at' => $grantedAt ?? now(),
        ]);
        app(StoreCourseEnrollmentService::class)->grant($item, $product);

        return $item;
    }

    public function test_enrolled_course_curriculum_is_immutable_until_course_versioning_exists(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $learner = $this->makeUser();
        [$product, $course, $section, $lesson] = $this->makeCourse('enrolled-course-curriculum-freeze');
        $this->grantCourse($learner, $product);

        $this->actingAs($admin)
            ->put(route('admin.store.course.lessons.update', [$product, $lesson]), [
                'title' => 'عنوان دستکاری‌شده',
                'lesson_type' => 'article',
                'summary' => 'خلاصه جدید',
                'content' => 'محتوای جایگزین نباید ثبت شود.',
                'video_url' => null,
                'duration_seconds' => 600,
                'drip_after_days' => null,
                'sort_order' => 2,
                'is_preview' => false,
                'is_published' => true,
            ])
            ->assertStatus(409);

        $this->actingAs($admin)
            ->post(route('admin.store.course.sections.store', $product), [
                'title' => 'فصل جدید',
                'description' => 'نباید به نسخه تحویل‌شده اضافه شود.',
                'sort_order' => 2,
            ])
            ->assertStatus(409);

        $this->actingAs($admin)
            ->put(route('admin.store.course.sections.update', [$product, $section]), [
                'title' => 'فصل تغییر یافته',
                'description' => 'تغییر ساختار قدیمی',
                'sort_order' => 2,
            ])
            ->assertStatus(409);

        $this->actingAs($admin)
            ->post(route('admin.store.course.lessons.store', [$product, $section]), [
                'title' => 'درس جدید',
                'lesson_type' => 'article',
                'summary' => 'درس تازه',
                'content' => 'محتوای جدید',
                'duration_seconds' => 300,
                'sort_order' => 2,
                'is_preview' => false,
                'is_published' => true,
            ])
            ->assertStatus(409);

        $this->actingAs($admin)
            ->delete(route('admin.store.course.sections.delete', [$product, $section]))
            ->assertStatus(409);

        $this->actingAs($admin)
            ->delete(route('admin.store.course.lessons.delete', [$product, $lesson]))
            ->assertStatus(409);

        $this->assertSame('جلسه اول', $lesson->fresh()->title);
        $this->assertSame('محتوای آموزشی آزمایشی', $lesson->fresh()->content);
        $this->assertSame('فصل اول', $section->fresh()->title);
        $this->assertTrue((bool) $lesson->fresh()->is_published);
        $this->assertSame(1, StoreCourseSection::query()->where('course_id', $course->id)->count());
        $this->assertSame(1, StoreCourseLesson::query()->where('section_id', $section->id)->count());
        $this->assertSame('published', $product->fresh()->status);
        $this->assertNotNull($product->fresh()->published_at);
    }

    public function test_enrolled_course_resource_cannot_be_deleted_or_have_its_delivery_policy_changed(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $learner = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('enrolled-course-resource-freeze');
        $this->grantCourse($learner, $product);

        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'delivery_policy' => 'stream_only',
            'version' => 1,
            'disk' => 'private',
            'path' => 'course-resources/enrolled-resource.mp4',
            'original_name' => 'lesson.mp4',
            'mime' => 'video/mp4',
            'size_bytes' => 128,
            'sha256' => str_repeat('a', 64),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'clean',
            'scan_engine' => 'test',
            'scanned_at' => now(),
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.store.course.resources.delete', [$product, $lesson, $file]))
            ->assertStatus(409);

        $this->actingAs($admin)
            ->put(route('admin.store.course.resources.delivery-policy', [$product, $lesson, $file]), [
                'delivery_policy' => 'downloadable',
            ])
            ->assertStatus(409);

        $this->assertDatabaseHas('store_product_files', [
            'id' => $file->id,
            'is_active' => true,
            'delivery_policy' => 'stream_only',
        ]);
    }

    public function test_enrolled_course_certificate_and_access_policies_cannot_be_changed_retroactively(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $learner = $this->makeUser();
        [$product, $course] = $this->makeCourse('enrolled-course-policy-freeze');
        $this->grantCourse($learner, $product);

        $this->actingAs($admin)
            ->put(route('admin.store.course.update', $product), [
                'subtitle' => 'توضیح',
                'instructor_name' => 'مدرس',
                'level' => 'beginner',
                'language' => 'fa',
                'duration_minutes' => 60,
                'access_duration_days' => null,
                'certificate_enabled' => true,
                'certificate_min_completion_percent' => 80,
                'drip_enabled' => true,
                'default_media_delivery_policy' => 'stream_only',
            ])
            ->assertStatus(409);

        $this->assertFalse((bool) $course->fresh()->certificate_enabled);
        $this->assertSame(100, (int) $course->fresh()->certificate_min_completion_percent);
        $this->assertFalse((bool) $course->fresh()->drip_enabled);

        $this->actingAs($admin)
            ->put(route('admin.store.course.update', $product), [
                'subtitle' => 'تغییر صرفاً نمایشی',
                'instructor_name' => null,
                'level' => 'beginner',
                'language' => 'fa',
                'duration_minutes' => 60,
                'access_duration_days' => null,
                'certificate_enabled' => false,
                'certificate_min_completion_percent' => 100,
                'drip_enabled' => false,
                'default_media_delivery_policy' => 'stream_only',
            ])
            ->assertStatus(409);

        $this->assertNull($course->fresh()->subtitle);
    }

    public function test_editing_published_course_before_first_enrollment_invalidates_publication_for_review(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        [$product, , , $lesson] = $this->makeCourse('published-course-edit-invalidates-review');

        $this->actingAs($admin)
            ->put(route('admin.store.course.lessons.update', [$product, $lesson]), [
                'title' => 'عنوان ویرایش‌شده',
                'lesson_type' => 'article',
                'summary' => 'خلاصه به‌روز',
                'content' => 'محتوای به‌روز شده که باید دوباره بررسی شود.',
                'video_url' => null,
                'duration_seconds' => 420,
                'drip_after_days' => null,
                'sort_order' => 2,
                'is_preview' => false,
                'is_published' => true,
            ])
            ->assertRedirect();

        $fresh = $product->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->published_at);
        $this->assertSame('stale', data_get($fresh->metadata, 'publication_workflow.status'));
        $this->assertFalse((bool) data_get($fresh->metadata, 'publication_workflow.publication_authorized'));
        $this->assertSame('عنوان ویرایش‌شده', $lesson->fresh()->title);
        $this->assertSame('محتوای به‌روز شده که باید دوباره بررسی شود.', $lesson->fresh()->content);
    }

    public function test_free_course_checkout_creates_library_entitlement_and_enrollment(): void
    {
        $user = $this->makeUser();
        [$product] = $this->makeCourse();

        $this->actingAs($user)
            ->postJson('/cart/products/'.$product->id, ['quantity' => 1])
            ->assertOk();

        $this->post('/cart/checkout', ['accept_terms' => '1'])
            ->assertRedirect(route('library'));

        $freeOrder = Order::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->assertDatabaseHas('farast_workflow_events', [
            'idempotency_key' => 'order:'.$freeOrder->id.':order.paid',
            'event_type' => 'order.paid',
            'status' => 'pending',
        ]);

        $libraryItem = StoreLibraryItem::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->firstOrFail();

        $this->assertNull($libraryItem->product_file_id);
        $this->assertDatabaseHas('store_course_enrollments', [
            'library_item_id' => $libraryItem->id,
            'user_id' => $user->id,
            'product_id' => $product->id,
        ]);
    }

    public function test_paid_course_wallet_checkout_grants_one_verified_entitlement(): void
    {
        $user = $this->makeUser();
        [$product] = $this->makeCourse('wallet-paid-course', 12000);
        Wallet::create(['user_id' => $user->id, 'balance_rials' => 100000]);

        $this->actingAs($user)
            ->postJson('/cart/products/'.$product->id, ['quantity' => 1])
            ->assertOk();

        $this->post('/cart/checkout', ['accept_terms' => '1'])->assertRedirect();
        $order = Order::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
        $this->assertSame('pending', $order->status);

        $this->post(route('checkout.wallet', $order), ['accept_terms' => '1'])
            ->assertRedirect(route('store'));

        $order->refresh();
        $this->assertTrue($order->isPaid());
        $this->assertDatabaseHas('farast_workflow_events', [
            'idempotency_key' => 'order:'.$order->id.':order.paid',
            'event_type' => 'order.paid',
            'status' => 'pending',
        ]);
        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame('paid', $payment->status);
        $this->assertSame((int) $order->total_rials, (int) $payment->amount_rials);

        $libraryItem = StoreLibraryItem::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->where('order_id', $order->id)
            ->firstOrFail();
        $this->assertNotNull($libraryItem->order_item_id);

        $enrollment = StoreCourseEnrollment::query()
            ->where('library_item_id', $libraryItem->id)
            ->firstOrFail();
        $this->assertSame($user->id, (int) $enrollment->user_id);
        $this->assertSame($product->id, (int) $enrollment->product_id);

        $this->post(route('checkout.wallet', $order), ['accept_terms' => '1'])
            ->assertRedirect(route('store'));

        $this->assertSame(1, Payment::query()->where('order_id', $order->id)->count());
        $this->assertSame(1, StoreLibraryItem::query()->where('order_id', $order->id)->count());
        $this->assertSame(1, StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->count());
        $this->assertSame(1, DB::table('farast_workflow_events')->where('idempotency_key', 'order:'.$order->id.':order.paid')->count());
    }

    public function test_wallet_checkout_rolls_back_when_paid_order_outbox_cannot_be_persisted(): void
    {
        $user = $this->makeUser();
        [$product] = $this->makeCourse('wallet-outbox-failure', 12000);
        $wallet = Wallet::create(['user_id' => $user->id, 'balance_rials' => 100000]);

        $this->actingAs($user)
            ->postJson('/cart/products/'.$product->id, ['quantity' => 1])
            ->assertOk();
        $this->post('/cart/checkout', ['accept_terms' => '1'])->assertRedirect();
        $order = Order::query()->where('user_id', $user->id)->latest('id')->firstOrFail();

        $engine = Mockery::mock(WorkflowEngine::class);
        $engine->shouldReceive('enqueuePaidOrder')
            ->once()
            ->andThrow(new \RuntimeException('workflow outbox unavailable'));
        $this->app->instance(WorkflowEngine::class, $engine);

        $this->post(route('checkout.wallet', $order), ['accept_terms' => '1'])
            ->assertRedirect()
            ->assertSessionHasErrors('payment');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(100000, (int) $wallet->fresh()->balance_rials);
        $this->assertDatabaseMissing('payments', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('wallet_transactions', [
            'reference_type' => 'store_order',
            'reference_id' => $order->id,
        ]);
        $this->assertDatabaseMissing('store_library_items', ['order_id' => $order->id]);
        $this->assertDatabaseMissing('farast_workflow_events', [
            'idempotency_key' => 'order:'.$order->id.':order.paid',
        ]);
    }

    public function test_course_enrollment_rejects_paid_order_without_matching_payment_ledger(): void
    {
        $user = $this->makeUser();
        [$product] = $this->makeCourse('missing-payment-course', 15000);
        $order = Order::create([
            'user_id' => $user->id,
            'document_id' => null,
            'subtotal_rials' => 15000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 15000,
            'status' => 'paid',
            'pricing_snapshot' => ['kind' => 'store'],
            'paid_at' => now(),
        ]);
        $orderItem = StoreOrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'title_snapshot' => $product->title,
            'sku_snapshot' => $product->sku,
            'quantity' => 1,
            'unit_price_rials' => 15000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 15000,
            'product_snapshot' => ['title' => $product->title],
        ]);
        $libraryItem = StoreLibraryItem::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'granted_at' => now(),
        ]);

        $this->expectException(\RuntimeException::class);
        app(StoreCourseEnrollmentService::class)->grant($libraryItem, $product);
    }

    public function test_course_enrollment_rejects_revoked_library_entitlement(): void
    {
        $user = $this->makeUser();
        [$product] = $this->makeCourse('revoked-course-regrant', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $libraryItem->update(['revoked_at' => now()]);

        $this->expectException(\RuntimeException::class);
        app(StoreCourseEnrollmentService::class)->grant($libraryItem, $product);
    }

    public function test_purchased_library_entitlement_identity_is_immutable_but_revocation_is_allowed(): void
    {
        $user = $this->makeUser();
        $otherUser = User::create([
            'name' => 'Other Student',
            'mobile' => '09123456780',
            'password' => 'secret',
        ]);
        [$product] = $this->makeCourse('immutable-entitlement', 10000);
        $libraryItem = $this->grantCourse($user, $product);

        try {
            $libraryItem->update(['user_id' => $otherUser->id]);
            $this->fail('A purchased entitlement must not be reassigned to another customer.');
        } catch (\LogicException $exception) {
            $this->assertSame('store_library_entitlement_identity_is_immutable', $exception->getMessage());
        }

        $libraryItem->refresh();
        $libraryItem->update(['revoked_at' => now()]);
        $this->assertNotNull($libraryItem->fresh()->revoked_at);

        try {
            $libraryItem->delete();
            $this->fail('A purchased entitlement must be revoked, not deleted.');
        } catch (\LogicException $exception) {
            $this->assertSame('purchased_library_entitlements_must_be_revoked_not_deleted', $exception->getMessage());
        }
    }

    public function test_course_enrollment_and_progress_identity_are_immutable_while_progress_remains_mutable(): void
    {
        $user = $this->makeUser();
        $otherUser = User::create([
            'name' => 'Other Student',
            'mobile' => '09123456781',
            'password' => 'secret',
        ]);
        [$product, , , $lesson] = $this->makeCourse('immutable-course-progress', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $enrollment = StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->firstOrFail();

        try {
            $enrollment->update(['user_id' => $otherUser->id]);
            $this->fail('A course enrollment must not be reassigned to another customer.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_enrollment_identity_is_immutable', $exception->getMessage());
        }

        try {
            $enrollment->delete();
            $this->fail('Course enrollment history must not be deleted.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_enrollment_history_cannot_be_deleted', $exception->getMessage());
        }

        $this->actingAs($user)
            ->postJson(route('store.course.progress', [$product, $lesson]), ['completed' => true])
            ->assertOk();

        $progress = StoreCourseLessonProgress::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('lesson_id', $lesson->id)
            ->firstOrFail();

        try {
            $progress->update(['enrollment_id' => $enrollment->id + 100]);
            $this->fail('Progress must remain bound to its original enrollment.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_progress_identity_is_immutable', $exception->getMessage());
        }

        $progress->refresh();
        $progress->update(['completed_at' => now()]);
        $this->assertNotNull($progress->fresh()->completed_at);

        try {
            $progress->delete();
            $this->fail('Course progress history must not be deleted.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_progress_history_cannot_be_deleted', $exception->getMessage());
        }
    }

    public function test_enrolled_student_can_open_lesson_and_save_completion(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('student-course', 10000);
        $this->grantCourse($user, $product);

        $this->actingAs($user)
            ->get(route('store.course.learn', $product))
            ->assertOk()
            ->assertSee('فصل اول')
            ->assertSee('جلسه اول');

        $this->actingAs($user)
            ->get(route('store.course.lesson', [$product, $lesson]))
            ->assertOk()
            ->assertSee('محتوای آموزشی آزمایشی');

        $this->postJson(route('store.course.progress', [$product, $lesson]), ['completed' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'completed' => true]);

        $this->assertNotNull(DB::table('store_course_lesson_progress')
            ->where('lesson_id', $lesson->id)
            ->value('completed_at'));
    }

    public function test_older_active_entitlement_survives_a_newer_expired_purchase(): void
    {
        $user = $this->makeUser();
        [$product, $course] = $this->makeCourse('multiple-entitlements', 10000);

        $originalEntitlement = $this->grantCourse($user, $product, now()->subDays(10)); // Original enrollment has no expiry.
        $course->update(['access_duration_days' => 1]);

        $order = Order::create([
            'user_id' => $user->id,
            'document_id' => null,
            'subtotal_rials' => 10000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 10000,
            'status' => 'paid',
            'pricing_snapshot' => ['kind' => 'store'],
            'paid_at' => now()->subDays(3),
        ]);
        $this->attachPaidStoreOrderRecords($order, $product);
        $newerPurchase = StoreLibraryItem::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'order_id' => $order->id,
            'product_file_id' => null,
            'granted_at' => now()->subDays(3),
        ]);
        app(StoreCourseEnrollmentService::class)->grant($newerPurchase, $product);

        $this->actingAs($user)
            ->get(route('store.course.learn', $product))
            ->assertOk()
            ->assertSee('فصل اول');
    }

    public function test_invalid_newer_entitlement_does_not_hide_an_older_valid_paid_entitlement(): void
    {
        $user = $this->makeUser();
        [$product] = $this->makeCourse('invalid-newer-entitlement', 10000);

        $olderValidItem = $this->grantCourse($user, $product, now()->subDays(10));

        $invalidOrder = Order::create([
            'user_id' => $user->id,
            'subtotal_rials' => 10000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 10000,
            'status' => 'paid',
            'pricing_snapshot' => ['kind' => 'store'],
            'paid_at' => now(),
        ]);
        $invalidNewerItem = StoreLibraryItem::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'order_id' => $invalidOrder->id,
            'product_file_id' => null,
            'granted_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('store.course.learn', $product))
            ->assertOk()
            ->assertSee('فصل اول');

        $this->assertDatabaseHas('store_course_enrollments', [
            'library_item_id' => $olderValidItem->id,
        ]);
        $this->assertDatabaseMissing('store_course_enrollments', [
            'library_item_id' => $invalidNewerItem->id,
        ]);
    }

    public function test_course_completion_counts_only_lessons_released_by_the_drip_schedule(): void
    {
        $user = $this->makeUser();
        [$product, $course, $section, $firstLesson] = $this->makeCourse('drip-completion-course', 10000);
        $course->update(['drip_enabled' => true]);
        StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'جلسه آینده',
            'slug' => 'drip-completion-future-lesson',
            'lesson_type' => 'article',
            'content' => 'این جلسه هنوز آزاد نشده است.',
            'is_published' => true,
            'drip_after_days' => 3,
            'sort_order' => 2,
        ]);
        $this->grantCourse($user, $product);

        $this->actingAs($user)
            ->postJson(route('store.course.progress', [$product, $firstLesson]), ['completed' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'completed' => true]);

        $enrollment = StoreCourseEnrollment::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->firstOrFail();

        $this->assertNotNull($enrollment->fresh()->completed_at);
        $this->actingAs($user)
            ->get(route('store.course.learn', $product))
            ->assertOk()
            ->assertSee('100٪');
    }

    public function test_drip_released_lesson_cannot_be_opened_before_its_release_day(): void
    {
        $user = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('drip-course', 10000);
        $course->update(['drip_enabled' => true]);
        $lesson->update(['drip_after_days' => 3]);
        $this->grantCourse($user, $product);

        $this->actingAs($user)
            ->get(route('store.course.lesson', [$product, $lesson]))
            ->assertForbidden();
    }
    public function test_progress_updates_preserve_position_when_completion_changes(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('progress-preservation', 10000);
        $this->grantCourse($user, $product);

        $this->actingAs($user)
            ->postJson(route('store.course.progress', [$product, $lesson]), ['last_position_seconds' => 125])
            ->assertOk()
            ->assertJson(['ok' => true, 'completed' => false]);

        $this->postJson(route('store.course.progress', [$product, $lesson]), ['completed' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'completed' => true]);

        $progress = DB::table('store_course_lesson_progress')
            ->where('lesson_id', $lesson->id)
            ->first();

        $this->assertSame(125, (int) $progress->last_position_seconds);
        $this->assertNotNull($progress->completed_at);

        $this->postJson(route('store.course.progress', [$product, $lesson]), ['completed' => false])
            ->assertOk()
            ->assertJson(['ok' => true, 'completed' => false]);

        $progress = DB::table('store_course_lesson_progress')
            ->where('lesson_id', $lesson->id)
            ->first();

        $this->assertSame(125, (int) $progress->last_position_seconds);
        $this->assertNull($progress->completed_at);
    }

    public function test_revoked_course_entitlement_cannot_open_course_or_lessons(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('revoked-course-entitlement', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $libraryItem->update(['revoked_at' => now()]);

        $this->actingAs($user)
            ->get(route('store.course.learn', $product))
            ->assertNotFound();

        $this->get(route('store.course.lesson', [$product, $lesson]))
            ->assertNotFound();
    }



    public function test_learner_cannot_write_lesson_progress_after_library_entitlement_is_revoked(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('progress-revoked-entitlement', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $libraryItem->update(['revoked_at' => now()]);

        $this->actingAs($user)
            ->postJson(route('store.course.progress', [$product, $lesson]), [
                'last_position_seconds' => 120,
                'completed' => true,
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('store_course_lesson_progress', [
            'enrollment_id' => StoreCourseEnrollment::query()
                ->where('library_item_id', $libraryItem->id)
                ->value('id'),
            'lesson_id' => $lesson->id,
        ]);
    }

    public function test_assessment_attempt_cannot_start_or_submit_after_library_entitlement_is_revoked(): void
    {
        $user = $this->makeUser();
        [$product, $course] = $this->makeCourse('assessment-revoked-entitlement', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $enrollment = StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->firstOrFail();

        $assessment = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id,
            'title' => 'آزمون دسترسی لغوشده',
            'is_published' => true,
        ]);
        $question = \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id,
            'prompt' => 'سؤال',
            'question_type' => 'single_choice',
            'options' => [['id' => 'yes', 'text' => 'بله']],
            'correct_answers' => ['yes'],
            'points' => 1,
        ]);

        $service = app(\App\Services\StoreCourseAssessmentService::class);
        $attempt = $service->start($assessment, $enrollment);
        $libraryItem->update(['revoked_at' => now()]);

        try {
            $service->submit($attempt, $enrollment, [$question->id => 'yes']);
            $this->fail('A revoked entitlement must not submit an assessment attempt.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('assessment_enrollment_not_active', $exception->getMessage());
        }

        $this->assertNull($attempt->fresh()->submitted_at);

        try {
            $service->start($assessment, $enrollment);
            $this->fail('A revoked entitlement must not start another assessment attempt.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('assessment_enrollment_not_active', $exception->getMessage());
        }

        $this->assertSame(1, \App\Models\StoreCourseAssessmentAttempt::query()
            ->where('enrollment_id', $enrollment->id)
            ->count());
    }

    public function test_assessment_creation_publication_and_certificate_policy_are_frozen_after_enrollment(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $learner = $this->makeUser();
        [$product, $course] = $this->makeCourse('assessment-freeze-after-enrollment', 10000);

        $assessment = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id,
            'title' => 'آزمون نسخه تحویل‌شده',
            'pass_percentage' => 70,
            'max_attempts' => 2,
            'is_required_for_certificate' => false,
            'is_published' => false,
        ]);
        \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id,
            'prompt' => 'سؤال نسخه تحویل‌شده',
            'question_type' => 'single_choice',
            'options' => [['id' => '1', 'text' => 'درست'], ['id' => '2', 'text' => 'نادرست']],
            'correct_answers' => ['1'],
            'points' => 1,
        ]);

        $this->grantCourse($learner, $product);

        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.store', $product), [
                'title' => 'آزمون جدید پس از ثبت‌نام',
                'pass_percentage' => 70,
                'is_required_for_certificate' => true,
            ])
            ->assertStatus(409);

        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.publish', [$product, $assessment]))
            ->assertStatus(409);

        $this->actingAs($admin)
            ->patch(route('admin.store.course.assessments.certificate-policy', [$product, $assessment]), [
                'is_required_for_certificate' => true,
            ])
            ->assertStatus(409);

        $this->assertSame(1, $course->assessments()->count());
        $this->assertFalse((bool) $assessment->fresh()->is_published);
        $this->assertFalse((bool) $assessment->fresh()->is_required_for_certificate);
    }

    public function test_published_course_assessment_is_auto_graded_and_attempt_limit_is_enforced(): void
    {
        $user = $this->makeUser();
        [$product, $course] = $this->makeCourse('assessment-auto-grade', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $enrollment = StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->firstOrFail();

        $assessment = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id, 'title' => 'آزمون مبانی', 'pass_percentage' => 70,
            'max_attempts' => 1, 'is_published' => true,
        ]);
        $question = \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id, 'prompt' => 'پاسخ درست کدام است؟',
            'question_type' => 'single_choice',
            'options' => [['id' => '1', 'text' => 'گزینه درست'], ['id' => '2', 'text' => 'گزینه نادرست']],
            'correct_answers' => ['1'], 'points' => 10,
        ]);

        $service = app(\App\Services\StoreCourseAssessmentService::class);
        $attempt = $service->start($assessment, $enrollment);
        $result = $service->submit($attempt, $enrollment, [$question->id => '1']);
        $this->assertSame(100, $result->score_percentage);
        $this->assertTrue($result->passed);
        $this->assertNotNull($result->submitted_at);

        try {
            $service->start($assessment, $enrollment);
            $this->fail('The configured maximum number of attempts must be enforced.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('assessment_attempt_limit_reached', $exception->getMessage());
        }
    }

    public function test_learner_can_only_open_published_assessments_for_an_active_course_enrollment(): void
    {
        $user = $this->makeUser();
        [$product, $course] = $this->makeCourse('assessment-route', 10000);
        $this->grantCourse($user, $product);
        $published = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id, 'title' => 'آزمون منتشرشده', 'is_published' => true,
        ]);
        $draft = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id, 'title' => 'آزمون پیش‌نویس', 'is_published' => false,
        ]);

        $this->actingAs($user)->get(route('store.course.assessment.show', [$product, $published]))
            ->assertOk()->assertSee('آزمون منتشرشده');
        $this->actingAs($user)->get(route('store.course.assessment.show', [$product, $draft]))
            ->assertNotFound();
    }

    public function test_assessment_questions_remain_frozen_after_an_attempt_even_if_the_assessment_is_unpublished(): void
    {
        $learner = $this->makeUser();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        [$product, $course] = $this->makeCourse('assessment-question-history-freeze', 10000);
        $libraryItem = $this->grantCourse($learner, $product);
        $enrollment = StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->firstOrFail();

        $assessment = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id,
            'title' => 'آزمون دارای سابقه',
            'is_published' => true,
        ]);
        $question = \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id,
            'prompt' => 'سؤال اولیه',
            'question_type' => 'single_choice',
            'options' => [['id' => '1', 'text' => 'درست'], ['id' => '2', 'text' => 'نادرست']],
            'correct_answers' => ['1'],
            'points' => 1,
        ]);

        app(\App\Services\StoreCourseAssessmentService::class)->start($assessment, $enrollment);
        $assessment->update(['is_published' => false]);

        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.questions.store', [$product, $assessment]), [
                'prompt' => 'سؤال جدید',
                'question_type' => 'single_choice',
                'options' => ['گزینه اول', 'گزینه دوم'],
                'correct_options' => [0],
                'points' => 1,
            ])
            ->assertStatus(409);

        try {
            \App\Models\StoreCourseAssessmentQuestion::create([
                'assessment_id' => $assessment->id,
                'prompt' => 'تغییر مستقیم خارج از کنترلر',
                'question_type' => 'single_choice',
                'options' => [['id' => '1', 'text' => 'الف'], ['id' => '2', 'text' => 'ب']],
                'correct_answers' => ['1'],
                'points' => 1,
            ]);
            $this->fail('Assessment questions must remain frozen after any learner attempt.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_assessment_questions_locked_after_attempts', $exception->getMessage());
        }

        foreach ([
            fn () => $question->update(['prompt' => 'متن تغییر یافته']),
            fn () => $question->delete(),
        ] as $mutation) {
            try {
                $mutation();
                $this->fail('Existing assessment questions must not be changed or deleted after attempts.');
            } catch (\LogicException $exception) {
                $this->assertSame('course_assessment_questions_locked_after_attempts', $exception->getMessage());
            }
        }

        $this->assertSame(1, $assessment->questions()->count());
        $this->assertSame('سؤال اولیه', $question->fresh()->prompt);
    }

    public function test_submitted_course_assessment_attempt_history_cannot_be_rewritten(): void
    {
        $user = $this->makeUser();
        [$product, $course] = $this->makeCourse('assessment-immutable', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $enrollment = StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->firstOrFail();
        $assessment = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id, 'title' => 'آزمون تاریخچه', 'pass_percentage' => 50, 'is_published' => true,
        ]);
        $question = \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id, 'prompt' => 'سؤال', 'question_type' => 'single_choice',
            'options' => [['id' => '1', 'text' => 'الف'], ['id' => '2', 'text' => 'ب']],
            'correct_answers' => ['1'], 'points' => 1,
        ]);
        $service = app(\App\Services\StoreCourseAssessmentService::class);
        $attempt = $service->start($assessment, $enrollment);
        $result = $service->submit($attempt, $enrollment, [$question->id => '1']);

        try {
            $result->update(['answers' => []]);
            $this->fail('Submitted assessment history must be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame('submitted_course_assessment_attempt_is_immutable', $exception->getMessage());
        }
    }



    public function test_written_assessment_answers_wait_for_manual_grading_before_pass_result_is_final(): void
    {
        $user = $this->makeUser();
        [$product, $course] = $this->makeCourse('assessment-manual-grade', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $enrollment = StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->firstOrFail();

        $assessment = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id, 'title' => 'آزمون تشریحی', 'pass_percentage' => 70, 'is_published' => true,
        ]);
        $written = \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id, 'prompt' => 'پاسخ خود را توضیح دهید.',
            'question_type' => 'short_answer', 'options' => [], 'correct_answers' => [], 'points' => 5,
        ]);
        $objective = \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id, 'prompt' => 'گزینه صحیح را انتخاب کنید.',
            'question_type' => 'single_choice',
            'options' => [['id' => '1', 'text' => 'درست'], ['id' => '2', 'text' => 'نادرست']],
            'correct_answers' => ['1'], 'points' => 5,
        ]);

        $service = app(\App\Services\StoreCourseAssessmentService::class);
        $attempt = $service->start($assessment, $enrollment);
        $submitted = $service->submit($attempt, $enrollment, [
            $written->id => 'توضیح فراگیر',
            $objective->id => '1',
        ]);

        $this->assertSame('pending_review', $submitted->review_status);
        $this->assertNull($submitted->score_percentage);
        $this->assertNull($submitted->passed);

        $graded = $service->grade($submitted, [$written->id => 4], $user->id, 'توضیح مناسب است.');
        $this->assertSame('graded', $graded->review_status);
        $this->assertSame(90, $graded->score_percentage);
        $this->assertTrue($graded->passed);
        $this->assertSame($user->id, $graded->reviewed_by);
        $this->assertSame('توضیح مناسب است.', $graded->review_feedback);

        try {
            $service->grade($graded, [$written->id => 5], $user->id);
            $this->fail('A graded attempt must not be graded a second time.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('assessment_attempt_not_pending_review', $exception->getMessage());
        }
    }



    public function test_learner_notes_and_bookmarks_are_private_to_their_course_enrollment(): void
    {
        $user = $this->makeUser();
        $otherUser = User::create([
            'name' => 'Other Course Learner',
            'mobile' => '09123456782',
            'password' => 'secret',
        ]);
        [$product, , , $lesson] = $this->makeCourse('lesson-private-annotation', 10000);
        $this->grantCourse($user, $product);

        $this->actingAs($user)
            ->post(route('store.course.annotation.update', [$product, $lesson]), [
                'note' => 'نکته اختصاصی من',
                'is_bookmarked' => '1',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('store_course_lesson_annotations', [
            'lesson_id' => $lesson->id,
            'is_bookmarked' => true,
            'note' => 'نکته اختصاصی من',
        ]);

        $this->get(route('store.course.lesson', [$product, $lesson]))
            ->assertOk()
            ->assertSee('نکته اختصاصی من');

        $this->get(route('store.course.learn', $product))
            ->assertOk()
            ->assertSee('جلسه‌های نشان‌گذاری‌شده');

        $this->actingAs($otherUser)
            ->post(route('store.course.annotation.update', [$product, $lesson]), [
                'note' => 'یادداشت غیرمجاز',
                'is_bookmarked' => '1',
            ])
            ->assertNotFound();

        $this->actingAs($user)
            ->post(route('store.course.annotation.update', [$product, $lesson]), [
                'note' => '',
                'is_bookmarked' => '0',
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('store_course_lesson_annotations', [
            'enrollment_id' => \App\Models\StoreCourseEnrollment::query()->where('user_id', $user->id)->where('product_id', $product->id)->value('id'),
            'lesson_id' => $lesson->id,
        ]);
    }



    public function test_lesson_prerequisite_is_enforced_until_the_required_lesson_is_completed(): void
    {
        $user = $this->makeUser();
        [$product, , $section, $firstLesson] = $this->makeCourse('lesson-prerequisite-flow', 10000);
        $secondLesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'prerequisite_lesson_id' => $firstLesson->id,
            'title' => 'جلسه دوم وابسته',
            'slug' => 'lesson-prerequisite-flow-second',
            'lesson_type' => 'article',
            'content' => 'محتوای جلسه دوم',
            'is_published' => true,
            'sort_order' => 2,
        ]);
        $this->grantCourse($user, $product);

        $this->actingAs($user)
            ->get(route('store.course.lesson', [$product, $secondLesson]))
            ->assertForbidden();

        $this->get(route('store.course.learn', $product))
            ->assertOk()
            ->assertSee($firstLesson->title)
            ->assertDontSee($secondLesson->title);

        $this->postJson(route('store.course.progress', [$product, $firstLesson]), ['completed' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'completed' => true]);

        $this->get(route('store.course.lesson', [$product, $secondLesson]))
            ->assertOk()
            ->assertSee($secondLesson->title);
    }



    public function test_course_lesson_prerequisite_manager_rejects_dependency_cycles(): void
    {
        $admin = $this->makeUser();
        [$product, , $section, $firstLesson] = $this->makeCourse('lesson-prerequisite-cycle', 10000);
        $secondLesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'prerequisite_lesson_id' => $firstLesson->id,
            'title' => 'جلسه دوم',
            'slug' => 'lesson-prerequisite-cycle-second',
            'lesson_type' => 'article',
            'content' => 'محتوا',
            'is_published' => true,
            'sort_order' => 2,
        ]);
        $this->actingAs($admin);
        $request = \Illuminate\Http\Request::create('/', 'POST', [
            'prerequisite_lesson_id' => $secondLesson->id,
        ]);

        try {
            app(\App\Http\Controllers\AdminCoursePrerequisiteController::class)
                ->update($request, $product, $firstLesson);
            $this->fail('A prerequisite cycle must be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertNull($firstLesson->fresh()->prerequisite_lesson_id);
    }



    public function test_lesson_with_learner_notes_cannot_be_withdrawn_from_an_enrolled_course(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('lesson-preservation', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $enrollment = StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->firstOrFail();
        \App\Models\StoreCourseLessonAnnotation::create([
            'enrollment_id' => $enrollment->id,
            'lesson_id' => $lesson->id,
            'note' => 'یادداشت باید حفظ شود',
            'is_bookmarked' => true,
        ]);

        $this->actingAs($user);
        try {
            app(\App\Http\Controllers\AdminCourseController::class)->deleteLesson($product, $lesson);
            $this->fail('A lesson with an enrolled learner must remain available until course-version snapshots exist.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('store_course_lessons', [
            'id' => $lesson->id,
            'is_published' => true,
        ]);
        $this->assertDatabaseHas('store_course_lesson_annotations', [
            'enrollment_id' => $enrollment->id,
            'lesson_id' => $lesson->id,
            'note' => 'یادداشت باید حفظ شود',
            'is_bookmarked' => true,
        ]);
    }



    public function test_browser_lab_submission_is_rejected_after_library_entitlement_is_revoked(): void
    {
        $user = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-revoked-entitlement');
        $libraryItem = $this->grantCourse($user, $product);
        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین دسترسی لغوشده',
            'instructions' => 'یک صفحه ساده بسازید.',
            'starter_html' => '<h1>شروع</h1>',
            'created_by' => $user->id,
        ]);
        $libraryItem->update(['revoked_at' => now()]);

        $this->actingAs($user)
            ->post(route('store.course.lab.submit', [$product, $lesson]), [
                'source_html' => '<h1>نباید ثبت شود</h1>',
                'activity_version' => 1,
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('store_course_lab_submissions', [
            'activity_id' => $activity->id,
            'user_id' => $user->id,
            'source_html' => '<h1>نباید ثبت شود</h1>',
        ]);
    }

    public function test_browser_lab_submission_is_versioned_immutable_and_scoped_to_active_enrollment(): void
    {
        $user = $this->makeUser();
        [$product, $course, $section, $lesson] = $this->makeCourse('browser-lab-course');
        $this->grantCourse($user, $product);

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین اول',
            'instructions' => 'یک صفحه ساده بسازید.',
            'starter_html' => '<h1>شروع</h1>',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->post(route('store.course.lab.submit', [$product, $lesson]), ['source_html' => '<h1>پاسخ من</h1>', 'activity_version' => 1])
            ->assertRedirect()
            ->assertSessionHas('status')
            ->assertSessionHas('course_lab_submission_succeeded', true);

        $submission = StoreCourseLabSubmission::query()->where('activity_id', $activity->id)->firstOrFail();
        $this->assertSame(1, $submission->revision);
        $this->assertSame(1, $submission->activity_version);
        $this->assertSame($user->id, (int) $submission->user_id);
        $this->assertSame('submitted', $submission->status);

        try {
            $submission->update(['source_html' => '<script>alert(1)</script>']);
            $this->fail('Learner submissions must be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_lab_submission_is_immutable', $exception->getMessage());
        }

        try {
            $submission->delete();
            $this->fail('Learner submission history must not be deleted.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_lab_submission_history_cannot_be_deleted', $exception->getMessage());
        }
        $this->assertDatabaseHas('store_course_lab_submissions', ['id' => $submission->id]);

        $activity->update(['current_version' => 2]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 2,
            'title' => 'تمرین اول - نسخه دوم',
            'instructions' => 'نسخه به‌روزشده',
            'starter_html' => '<h1>شروع دوم</h1>',
            'created_by' => $user->id,
        ]);

        $this->post(route('store.course.lab.submit', [$product, $lesson]), ['source_html' => '<h1>پاسخ دوم</h1>', 'activity_version' => 2])
            ->assertRedirect();

        $this->assertDatabaseHas('store_course_lab_submissions', [
            'activity_id' => $activity->id,
            'enrollment_id' => StoreCourseEnrollment::query()->where('user_id', $user->id)->where('product_id', $product->id)->value('id'),
            'revision' => 2,
            'activity_version' => 2,
            'source_html' => '<h1>پاسخ دوم</h1>',
        ]);

        $this->get(route('store.course.lesson', [$product, $lesson]))
            ->assertOk()
            ->assertSee('&lt;h1&gt;پاسخ دوم&lt;/h1&gt;', false)
            ->assertSee('data-submission-succeeded="1"', false)
            ->assertSee('localStorage.removeItem(storageKey)', false)
            ->assertSee('localStorage.setItem(storageKey', false)
            ->assertSee('data-draft-source="submission"', false)
            ->assertSee('پس از ثبت موفق ارسال پاک خواهد شد')
            ->assertSee('حلقه بی‌نهایت ممکن است زبانه را متوقف کند');
    }


    public function test_browser_lab_rejects_submission_from_a_stale_activity_version(): void
    {
        $user = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-stale-version');
        $this->grantCourse($user, $product);

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'نسخه اول',
            'starter_html' => '<p>نسخه اول</p>',
            'created_by' => $user->id,
        ]);

        $activity->update(['current_version' => 2]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 2,
            'title' => 'نسخه دوم',
            'starter_html' => '<p>نسخه دوم</p>',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->post(route('store.course.lab.submit', [$product, $lesson]), [
                'source_html' => '<p>پاسخ بر اساس نسخه قدیمی</p>',
                'activity_version' => 1,
            ])
            ->assertSessionHasErrors('activity_version');

        $this->assertDatabaseCount('store_course_lab_submissions', 0);
    }

    public function test_browser_lab_submission_requires_active_enrollment_and_active_activity(): void
    {
        $user = $this->makeUser();
        [$product, $course, $section, $lesson] = $this->makeCourse('browser-lab-no-access');
        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین',
            'starter_html' => '<p>شروع</p>',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->post(route('store.course.lab.submit', [$product, $lesson]), ['source_html' => '<p>بدون دسترسی</p>', 'activity_version' => 1])
            ->assertNotFound();

        $this->grantCourse($user, $product);
        $activity->update(['is_active' => false]);

        $this->post(route('store.course.lab.submit', [$product, $lesson]), ['source_html' => '<p>تمرین غیرفعال</p>', 'activity_version' => 1])
            ->assertNotFound();

        $this->assertDatabaseCount('store_course_lab_submissions', 0);
    }


    public function test_lesson_with_browser_lab_activity_is_archived_instead_of_deleted(): void
    {
        $user = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-preservation');

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین قابل حفظ',
            'starter_html' => '<p>نسخه اصلی</p>',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user);
        app(\App\Http\Controllers\AdminCourseController::class)->deleteLesson($product, $lesson);

        $this->assertDatabaseHas('store_course_lessons', [
            'id' => $lesson->id,
            'is_published' => false,
        ]);
        $this->assertDatabaseHas('store_course_lab_activities', [
            'id' => $activity->id,
            'lesson_id' => $lesson->id,
        ]);
        $this->assertDatabaseHas('store_course_lab_activity_versions', [
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین قابل حفظ',
        ]);
    }


    public function test_browser_lab_activity_versions_are_immutable(): void
    {
        $user = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-version-history');
        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        $version = StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'نسخه غیرقابل تغییر',
            'starter_html' => '<p>نسخه اصلی</p>',
            'created_by' => $user->id,
        ]);

        try {
            $version->update(['starter_html' => '<p>تغییر غیرمجاز</p>']);
            $this->fail('Activity versions must be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_lab_activity_version_is_immutable', $exception->getMessage());
        }

        $this->assertDatabaseHas('store_course_lab_activity_versions', [
            'id' => $version->id,
            'starter_html' => '<p>نسخه اصلی</p>',
        ]);
    }


    public function test_admin_course_lab_authoring_creates_new_immutable_versions(): void
    {
        $admin = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-authoring');
        $request = \Illuminate\Http\Request::create('/', 'PUT', [
            'title' => 'تمرین HTML',
            'device_requirement' => 'desktop_recommended',
            'instructions' => 'یک صفحه بسازید.',
            'starter_html' => '<h1>نسخه اول</h1>',
            'is_active' => '1',
        ]);
        $request->setUserResolver(fn () => $admin);

        $response = app(\App\Http\Controllers\AdminCourseLabController::class)->update($request, $product, $lesson);
        $this->assertSame(302, $response->getStatusCode());

        $activity = StoreCourseLabActivity::query()->where('lesson_id', $lesson->id)->firstOrFail();
        $this->assertSame(1, (int) $activity->current_version);
        $this->assertDatabaseHas('store_course_lab_activity_versions', [
            'activity_id' => $activity->id,
            'version' => 1,
            'device_requirement' => 'desktop_recommended',
            'starter_html' => '<h1>نسخه اول</h1>',
        ]);

        $request = \Illuminate\Http\Request::create('/', 'PUT', [
            'title' => 'تمرین HTML',
            'device_requirement' => 'tablet_or_larger',
            'instructions' => 'یک صفحه بسازید.',
            'starter_html' => '<h1>نسخه دوم</h1>',
            'is_active' => '1',
        ]);
        $request->setUserResolver(fn () => $admin);
        app(\App\Http\Controllers\AdminCourseLabController::class)->update($request, $product, $lesson);

        $this->assertSame(2, (int) $activity->fresh()->current_version);
        $this->assertDatabaseHas('store_course_lab_activity_versions', [
            'activity_id' => $activity->id,
            'version' => 1,
            'starter_html' => '<h1>نسخه اول</h1>',
        ]);
        $this->assertDatabaseHas('store_course_lab_activity_versions', [
            'activity_id' => $activity->id,
            'version' => 2,
            'device_requirement' => 'tablet_or_larger',
            'starter_html' => '<h1>نسخه دوم</h1>',
        ]);
    }


    public function test_browser_lab_content_cannot_be_revised_after_first_course_enrollment(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $learner = $this->makeUser();
        [$product, $course, $section, $lesson] = $this->makeCourse('browser-lab-freeze-after-enrollment');
        $this->grantCourse($learner, $product);

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین اولیه',
            'runtime' => 'web',
            'starter_html' => '<h1>نسخه اولیه</h1>',
            'starter_files' => ['index.html' => '<h1>نسخه اولیه</h1>'],
            'created_by' => $admin->id,
        ]);

        $request = \Illuminate\Http\Request::create('/', 'PUT', [
            'title' => 'تمرین اصلاح‌شده',
            'device_requirement' => 'any',
            'runtime' => 'web',
            'instructions' => 'نسخه جدید',
            'starter_html' => '<h1>نسخه جدید</h1>',
            'is_active' => '1',
        ]);
        $request->setUserResolver(fn () => $admin);

        try {
            app(\App\Http\Controllers\AdminCourseLabController::class)->update($request, $product, $lesson);
            $this->fail('Learner-facing lab content must remain stable after the first enrollment.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame(1, (int) $activity->fresh()->current_version);
        $this->assertDatabaseCount('store_course_lab_activity_versions', 1);
        $this->assertDatabaseHas('store_course_lab_activity_versions', [
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین اولیه',
            'starter_html' => '<h1>نسخه اولیه</h1>',
        ]);

        $newLesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'جلسه با تمرین جدید',
            'slug' => 'browser-lab-created-after-enrollment',
            'lesson_type' => 'article',
            'content' => 'محتوای آموزشی',
            'is_published' => true,
            'sort_order' => 2,
        ]);
        $newActivityRequest = \Illuminate\Http\Request::create('/', 'PUT', [
            'title' => 'تمرین تازه',
            'device_requirement' => 'any',
            'runtime' => 'web',
            'instructions' => 'تمرین جدید',
            'starter_html' => '<h1>تمرین</h1>',
            'is_active' => '1',
        ]);
        $newActivityRequest->setUserResolver(fn () => $admin);

        try {
            app(\App\Http\Controllers\AdminCourseLabController::class)->update($newActivityRequest, $product, $newLesson);
            $this->fail('A new browser lab must not be added after the first course enrollment.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertFalse(
            StoreCourseLabActivity::query()->where('lesson_id', $newLesson->id)->exists()
        );
    }

    public function test_legacy_course_lab_authoring_request_preserves_existing_runtime(): void
    {
        $admin = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-legacy-runtime');
        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین Python',
            'runtime' => 'python',
            'starter_html' => 'print("old")',
            'starter_files' => ['main.py' => 'print("old")'],
            'created_by' => $admin->id,
        ]);

        $request = \Illuminate\Http\Request::create('/', 'PUT', [
            'title' => 'تمرین Python به‌روزشده',
            'device_requirement' => 'any',
            'instructions' => 'فایل اصلی را اصلاح کنید.',
            'starter_html' => 'print("new")',
            'is_active' => '1',
        ]);
        $request->setUserResolver(fn () => $admin);

        $response = app(\App\Http\Controllers\AdminCourseLabController::class)
            ->update($request, $product, $lesson);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(2, (int) $activity->fresh()->current_version);
        $this->assertDatabaseHas('store_course_lab_activity_versions', [
            'activity_id' => $activity->id,
            'version' => 2,
            'runtime' => 'python',
            'starter_html' => 'print("new")',
        ]);
        $this->assertSame(
            ['main.py' => 'print("new")'],
            $activity->fresh()->currentVersionRecord()->starter_files
        );
    }

    public function test_browser_lab_submission_rechecks_revoked_library_entitlement(): void
    {
        $user = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-revoked-entitlement');
        $libraryItem = $this->grantCourse($user, $product);

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین پس از لغو دسترسی',
            'starter_html' => '<p>شروع</p>',
            'created_by' => $user->id,
        ]);

        $libraryItem->forceFill(['revoked_at' => now()])->save();

        $this->actingAs($user)
            ->post(route('store.course.lab.submit', [$product, $lesson]), ['source_html' => '<p>نباید ثبت شود</p>', 'activity_version' => 1])
            ->assertNotFound();

        $this->assertDatabaseCount('store_course_lab_submissions', 0);
    }

    public function test_browser_lab_submission_cannot_reuse_another_users_or_another_courses_enrollment(): void
    {
        $learner = $this->makeUser();
        $otherLearner = User::create([
            'name' => 'Other Course QA',
            'mobile' => '09123456788',
            'password' => 'secret',
        ]);
        [$targetProduct, $targetCourse, , $targetLesson] = $this->makeCourse('browser-lab-owned-target');
        [$otherProduct] = $this->makeCourse('browser-lab-owned-other');

        // Another learner owns the target-course enrollment; the current learner
        // owns only a different course enrollment.
        $this->grantCourse($otherLearner, $targetProduct);
        $this->grantCourse($learner, $otherProduct);

        $activity = StoreCourseLabActivity::create([
            'course_id' => $targetCourse->id,
            'lesson_id' => $targetLesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین مالکیت',
            'starter_html' => '<p>شروع</p>',
            'created_by' => $otherLearner->id,
        ]);

        $this->actingAs($learner)
            ->post(route('store.course.lab.submit', [$targetProduct, $targetLesson]), [
                'source_html' => '<p>نباید ثبت شود</p>',
                'activity_version' => 1,
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('store_course_lab_submissions', 0);
        $this->assertDatabaseHas('store_course_enrollments', [
            'user_id' => $otherLearner->id,
            'product_id' => $targetProduct->id,
        ]);
        $this->assertDatabaseHas('store_course_enrollments', [
            'user_id' => $learner->id,
            'product_id' => $otherProduct->id,
        ]);
    }

    public function test_browser_lab_migration_refuses_to_drop_existing_learning_history(): void
    {
        $user = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-rollback-guard');
        $this->grantCourse($user, $product);
        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تاریخچه محفوظ',
            'starter_html' => '<p>نسخه اصلی</p>',
            'created_by' => $user->id,
        ]);

        $migration = require database_path('migrations/2026_12_12_000008_create_store_course_browser_lab.php');
        try {
            $migration->down();
            $this->fail('A migration rollback must not drop browser-lab history.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('course_browser_lab_history_exists_rollback_refused', $exception->getMessage());
        }

        $this->assertDatabaseHas('store_course_lab_activity_versions', [
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تاریخچه محفوظ',
        ]);
    }

    public function test_browser_lab_device_requirement_is_enforced_by_the_lesson_interface(): void
    {
        $user = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-device-profile');
        $this->grantCourse($user, $product);

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین نیازمند رایانه',
            'device_requirement' => 'desktop_required',
            'starter_html' => '<p>تمرین</p>',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->get(route('store.course.lesson', [$product, $lesson]))
            ->assertOk()
            ->assertSee('courseLabDeviceStatus')
            ->assertSee('desktop_required')
            ->assertSee('matchMedia')
            ->assertSee('ثبت ارسال غیرفعال است')
            ->assertSee('sandbox="allow-scripts"', false)
            ->assertDontSee('allow-same-origin', false)
            ->assertSee("connect-src 'none'", false)
            ->assertSee("form-action 'none'", false);
    }


    public function test_lesson_renders_inline_players_for_clean_video_and_audio_resources(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('inline-media-playback');
        $this->grantCourse($user, $product);

        $video = StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'delivery_policy' => 'stream_only',
            'version' => $product->version,
            'disk' => 'private',
            'path' => 'course-resources/lesson-video.mp4',
            'original_name' => 'lesson-video.mp4',
            'mime' => 'video/mp4',
            'size_bytes' => 1024,
            'sha256' => str_repeat('a', 64),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);
        $audio = StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'version' => $product->version,
            'disk' => 'private',
            'path' => 'course-resources/lesson-audio.mp3',
            'original_name' => 'lesson-audio.mp3',
            'mime' => 'audio/mpeg',
            'size_bytes' => 512,
            'sha256' => str_repeat('b', 64),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);

        $response = $this->actingAs($user)->get(route('store.course.lesson', [$product, $lesson]));

        $response->assertOk()
            ->assertSee('<video', false)
            ->assertSee('<audio', false)
            ->assertSee('preload="none"', false)
            ->assertSee('controlsList="nodownload nofullscreen noremoteplayback"', false)
            ->assertSee(route('store.course.resource', [$product, $lesson, $video]), false)
            ->assertSee(route('store.course.resource', [$product, $lesson, $audio]), false)
            ->assertSee('lesson-video.mp4')
            ->assertSee('lesson-audio.mp3');
    }

    public function test_inline_course_video_has_stable_enrollment_specific_watermark(): void
    {
        $user = $this->makeUser();
        $user->update(['name' => 'فراگیر واترمارک']);
        [$product, , , $lesson] = $this->makeCourse('course-video-watermark');
        $libraryItem = $this->grantCourse($user, $product);
        $enrollment = StoreCourseEnrollment::query()
            ->where('library_item_id', $libraryItem->id)
            ->firstOrFail();

        $protection = app(CourseContentProtectionService::class);
        $watermark = $protection->watermarkFor($user, $enrollment);
        $this->assertSame($watermark, $protection->watermarkFor($user, $enrollment));
        $this->assertMatchesRegularExpression('/^[A-F0-9]{12}$/', $watermark['reference']);

        $video = StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'version' => $product->version,
            'disk' => 'private',
            'path' => 'course-resources/watermarked-video.mp4',
            'original_name' => 'watermarked-video.mp4',
            'mime' => 'video/mp4',
            'size_bytes' => 1024,
            'sha256' => str_repeat('c', 64),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);

        $response = $this->actingAs($user)->get(route('store.course.lesson', [$product, $lesson]));

        $response->assertOk()
            ->assertSee('course-resource-watermark')
            ->assertSee('data-course-video-fullscreen', false)
            ->assertSee('controlsList="nodownload nofullscreen noremoteplayback"', false)
            ->assertSee($watermark['label'])
            ->assertSee(route('store.course.resource', [$product, $lesson, $video]), false);
        $this->assertStringNotContainsString($user->mobile, $watermark['label']);

        $otherUser = User::create([
            'name' => 'فراگیر دوم',
            'mobile' => '09123456780',
            'password' => 'secret',
        ]);
        $otherLibraryItem = $this->grantCourse($otherUser, $product);
        $otherEnrollment = StoreCourseEnrollment::query()
            ->where('library_item_id', $otherLibraryItem->id)
            ->firstOrFail();
        $otherWatermark = $protection->watermarkFor($otherUser, $otherEnrollment);
        $this->assertNotSame($watermark['reference'], $otherWatermark['reference']);

        try {
            $protection->watermarkFor($otherUser, $enrollment);
            $this->fail('A learner must not receive another enrollment watermark.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_watermark_enrollment_owner_mismatch', $exception->getMessage());
        }
    }

    public function test_downloadable_course_video_policy_changes_the_stream_and_learner_action(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('downloadable-course-video');
        $libraryItem = $this->grantCourse($user, $product);

        $contents = "FARAST-COURSE-VIDEO-DOWNLOAD\0\x01";
        $path = 'course-resources/downloadable-video.mp4';
        Storage::fake('private');
        Storage::disk('private')->put($path, $contents);

        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'delivery_policy' => 'downloadable',
            'version' => $product->version,
            'disk' => 'private',
            'path' => $path,
            'original_name' => 'ویدئوی آموزشی.mp4',
            'mime' => 'video/mp4',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);

        $lessonPage = $this->actingAs($user)->get(route('store.course.lesson', [$product, $lesson]));
        $lessonPage->assertOk()
            ->assertSee('دریافت فایل آموزشی')
            ->assertSee(route('store.course.resource', [$product, $lesson, $file]), false)
            ->assertDontSee('<video', false);

        $download = $this->actingAs($user)->get(route('store.course.resource', [$product, $lesson, $file]));
        $download->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Content-Type', 'video/mp4');
        $disposition = $download->headers->get('Content-Disposition');
        $this->assertStringContainsString("filename*=utf-8''", $disposition);
        $this->assertMatchesRegularExpression('/filename="?[A-Za-z0-9._-]+/', $disposition);
        $this->assertSame($contents, $download->streamedContent());
        $this->assertDatabaseHas('store_course_content_access_events', [
            'enrollment_id' => DB::table('store_course_enrollments')->where('library_item_id', $libraryItem->id)->value('id'),
            'product_id' => $product->id,
            'lesson_id' => $lesson->id,
            'resource_id' => $file->id,
            'access_type' => 'download',
            'delivery_policy' => 'downloadable',
            'content_bytes' => strlen($contents),
        ]);
    }

    public function test_course_content_access_report_surfaces_non_punitive_multi_device_signals(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $learner = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('course-content-access-audit');
        $libraryItem = $this->grantCourse($learner, $product);
        $enrollmentId = (int) DB::table('store_course_enrollments')
            ->where('library_item_id', $libraryItem->id)
            ->value('id');

        foreach ([
            ['device' => 'a', 'minutes' => 6, 'label' => 'Windows · Firefox'],
            ['device' => 'b', 'minutes' => 3, 'label' => 'Android · Chrome'],
        ] as $access) {
            DB::table('store_course_content_access_events')->insert([
                'enrollment_id' => $enrollmentId,
                'product_id' => $product->id,
                'lesson_id' => $lesson->id,
                'resource_id' => null,
                'session_key' => hash('sha256', 'session-'.$access['device']),
                'device_key_hash' => hash('sha256', 'device-'.$access['device']),
                'device_label' => $access['label'],
                'access_type' => 'stream',
                'delivery_policy' => 'stream_only',
                'content_bytes' => 1024,
                'accessed_at' => now()->subMinutes($access['minutes']),
                'created_at' => now()->subMinutes($access['minutes']),
                'updated_at' => now()->subMinutes($access['minutes']),
            ]);
        }

        $this->actingAs($admin)
            ->get(route('admin.store.course.content-access', $product))
            ->assertOk()
            ->assertSee('تاریخچه دسترسی به منابع دوره')
            ->assertSee('نشانه‌های دسترسی از چند مرورگر/محیط')
            ->assertSee('ثبت‌نام #'.$enrollmentId)
            ->assertSee('Windows · Firefox')
            ->assertSee('Android · Chrome')
            ->assertSee('هیچ محدودیت، اخطار یا مسدودسازی خودکاری');

        $this->assertNull(DB::table('store_library_items')->where('id', $libraryItem->id)->value('revoked_at'));
        $this->assertSame(2, DB::table('store_course_content_access_events')->where('enrollment_id', $enrollmentId)->count());
    }

    public function test_protected_course_video_resource_streams_inline_after_integrity_verification(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('protected-inline-video');
        $this->grantCourse($user, $product);

        $contents = "FARAST-COURSE-VIDEO-STREAM\0\x01\x02";
        $path = 'course-resources/protected-video.mp4';
        Storage::fake('private');
        Storage::disk('private')->put($path, $contents);

        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'version' => $product->version,
            'disk' => 'private',
            'path' => $path,
            'original_name' => 'protected-video.mp4',
            'mime' => 'video/mp4',
            'size_bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);

        $response = $this->actingAs($user)->get(route('store.course.resource', [$product, $lesson, $file]));

        $response->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Content-Disposition', 'inline')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->assertSame($contents, $response->streamedContent());
    }

    public function test_learner_cannot_update_lesson_annotations_after_library_entitlement_is_revoked(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('lesson-revoked-annotation', 10000);
        $libraryItem = $this->grantCourse($user, $product);
        $libraryItem->update(['revoked_at' => now()]);

        $this->actingAs($user)
            ->post(route('store.course.annotation.update', [$product, $lesson]), [
                'note' => 'یادداشت پس از لغو دسترسی',
                'is_bookmarked' => '1',
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('store_course_lesson_annotations', [
            'lesson_id' => $lesson->id,
            'note' => 'یادداشت پس از لغو دسترسی',
        ]);
    }

    public function test_lesson_hides_structurally_scanned_resources_until_antivirus_clean(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('structural-resource-course');
        $this->grantCourse($user, $product);
        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'version' => $product->version,
            'disk' => 'private',
            'path' => 'course-resources/structural.pdf',
            'original_name' => 'structural.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 128,
            'sha256' => str_repeat('a', 64),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'structural',
            'scan_engine' => 'farast_static_v1',
            'scanned_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('store.course.lesson', [$product, $lesson]))
            ->assertOk()
            ->assertViewHas('lesson', fn ($loadedLesson): bool => ! $loadedLesson->resources->contains('id', $file->id));

        $this->actingAs($user)
            ->get(route('store.course.resource', [$product, $lesson, $file]))
            ->assertNotFound();
    }

    public function test_lesson_shows_structurally_scanned_resources_after_audited_manual_override(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('structural-override-course');
        $this->grantCourse($user, $product);

        $product->update(['metadata' => [
            'publication_workflow' => [
                'manual_structural_scan_override' => true,
                'manual_structural_scan_override_by' => $user->id,
                'manual_structural_scan_override_at' => now()->toISOString(),
                'manual_structural_scan_override_reason' => 'بررسی دستی مدیر و تأیید منابع دوره',
            ],
        ]]);

        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'version' => $product->version,
            'disk' => 'private',
            'path' => 'course-resources/structural-override.pdf',
            'original_name' => 'structural-override.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 128,
            'sha256' => str_repeat('a', 64),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'structural',
            'scan_engine' => 'farast_static_v1',
            'scanned_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('store.course.lesson', [$product, $lesson]))
            ->assertOk()
            ->assertViewHas('lesson', fn ($loadedLesson): bool => $loadedLesson->resources->contains('id', $file->id));
    }


    public function test_lesson_with_course_discussion_is_archived_to_preserve_lesson_context(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('course-discussion-preservation');

        $discussion = \App\Models\ContentDiscussion::create([
            'target_type' => 'product',
            'target_key' => (string) $product->id,
            'course_lesson_id' => $lesson->id,
            'kind' => 'question',
            'user_id' => $user->id,
            'body' => 'برای انجام تمرین این درس چه پیش‌نیازی لازم است؟',
            'status' => 'pending',
        ]);

        $this->actingAs($user);
        app(\App\Http\Controllers\AdminCourseController::class)->deleteLesson($product, $lesson);

        $this->assertDatabaseHas('store_course_lessons', [
            'id' => $lesson->id,
            'is_published' => false,
        ]);
        $this->assertDatabaseHas('content_discussions', [
            'id' => $discussion->id,
            'course_lesson_id' => $lesson->id,
        ]);
    }

    public function test_library_course_card_shows_canonical_progress_and_resumes_the_last_opened_lesson(): void
    {
        $user = $this->makeUser();
        [$product, , , $lesson] = $this->makeCourse('library-course-learning-resume', 10000);
        $this->grantCourse($user, $product);

        $this->actingAs($user)
            ->postJson(route('store.course.progress', [$product, $lesson]), ['last_position_seconds' => 125])
            ->assertOk()
            ->assertJson(['ok' => true, 'completed' => false]);

        $this->get(route('library'))
            ->assertOk()
            ->assertSee('پیشرفت جلسات آزادشده')
            ->assertSee('0٪')
            ->assertSee('ادامه یادگیری')
            ->assertSee(route('store.course.lesson', [$product, $lesson]), false);

        $this->postJson(route('store.course.progress', [$product, $lesson]), ['completed' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'completed' => true]);

        $this->get(route('library'))
            ->assertOk()
            ->assertSee('100٪')
            ->assertSee('1 از 1 جلسه آزادشده تکمیل شده')
            ->assertSee(route('store.course.lesson', [$product, $lesson]), false);
    }

    public function test_library_resume_prefers_next_incomplete_lesson_when_last_opened_lesson_is_complete(): void
    {
        $user = $this->makeUser();
        [$product, , $section, $firstLesson] = $this->makeCourse('library-course-next-incomplete', 10000);
        $secondLesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'جلسه دوم',
            'slug' => 'library-course-next-incomplete-lesson-two',
            'lesson_type' => 'article',
            'content' => 'محتوای جلسه دوم',
            'is_published' => true,
            'sort_order' => 2,
        ]);
        $this->grantCourse($user, $product);

        $this->actingAs($user)
            ->postJson(route('store.course.progress', [$product, $firstLesson]), ['completed' => true])
            ->assertOk()
            ->assertJson(['ok' => true, 'completed' => true]);

        $this->get(route('library'))
            ->assertOk()
            ->assertSee('50٪')
            ->assertSee(route('store.course.lesson', [$product, $secondLesson]), false)
            ->assertDontSee(route('store.course.lesson', [$product, $firstLesson]), false);
    }


    public function test_browser_lab_submission_review_is_scoped_persisted_and_visible_to_learner(): void
    {
        $instructor = $this->makeUser();
        $learner = User::create([
            'name' => 'Lab Learner',
            'mobile' => '09123456782',
            'password' => 'secret',
        ]);
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-review');
        $libraryItem = $this->grantCourse($learner, $product);
        $enrollment = StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->firstOrFail();

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین ارزیابی',
            'starter_html' => '<h1>شروع</h1>',
            'created_by' => $instructor->id,
        ]);
        $submission = StoreCourseLabSubmission::create([
            'activity_id' => $activity->id,
            'enrollment_id' => $enrollment->id,
            'user_id' => $learner->id,
            'activity_version' => 1,
            'revision' => 1,
            'source_html' => '<h1>پاسخ</h1>',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        $request = \Illuminate\Http\Request::create('/', 'POST', [
            'decision' => 'changes_requested',
            'feedback' => 'لطفاً ساختار عنوان را اصلاح کنید.',
        ]);
        $request->setUserResolver(fn () => $instructor);

        app(\App\Http\Controllers\InstructorCourseLabReviewController::class)
            ->review($request, $product, $submission);

        $this->assertDatabaseHas('store_course_lab_submission_reviews', [
            'submission_id' => $submission->id,
            'reviewer_id' => $instructor->id,
            'decision' => 'changes_requested',
            'feedback' => 'لطفاً ساختار عنوان را اصلاح کنید.',
        ]);

        $review = \App\Models\StoreCourseLabSubmissionReview::query()
            ->where('submission_id', $submission->id)
            ->firstOrFail();
        try {
            $review->update(['decision' => 'accepted']);
            $this->fail('Review history must remain immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_lab_submission_review_is_immutable', $exception->getMessage());
        }

        $this->actingAs($learner)
            ->get(route('store.course.lesson', [$product, $lesson]))
            ->assertOk()
            ->assertSee('نیازمند اصلاح')
            ->assertSee('لطفاً ساختار عنوان را اصلاح کنید.');
    }


    public function test_browser_lab_submission_accepts_json_escaped_files_within_file_size_limits(): void
    {
        $user = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-json-expansion');
        $this->grantCourse($user, $product);

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین با محتوای دارای escape',
            'starter_html' => '<h1>شروع</h1>',
            'created_by' => $user->id,
        ]);

        // JSON.stringify expands each quote into two characters. The raw files
        // remain within the 200 KB policy while the encoded JSON exceeds 250 KB.
        $quotedContent = str_repeat('"', 50000);
        $files = [
            'index.html' => $quotedContent,
            'one.js' => $quotedContent,
            'two.css' => $quotedContent,
        ];
        $encodedFiles = json_encode($files, JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(250000, strlen($encodedFiles));
        $this->assertLessThanOrEqual(CourseLabFileSet::MAX_JSON_BYTES, strlen($encodedFiles));

        $this->actingAs($user)
            ->post(route('store.course.lab.submit', [$product, $lesson]), [
                'source_html' => $files['index.html'],
                'source_files_json' => $encodedFiles,
                'activity_version' => 1,
            ])
            ->assertRedirect();

        $submission = StoreCourseLabSubmission::query()
            ->where('activity_id', $activity->id)
            ->firstOrFail();

        $this->assertSame($files, $submission->source_files);
        $this->assertSame($files['index.html'], $submission->source_html);
    }

    public function test_browser_lab_authoring_and_submission_preserve_multiple_files(): void
    {
        $admin = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('browser-lab-multifile');
        $starterFiles = [
            'index.html' => '<link rel="stylesheet" href="styles.css"><script src="app.js"></script><h1>شروع</h1>',
            'styles.css' => 'h1 { color: navy; }',
            'app.js' => 'document.title = "تمرین";',
        ];

        $request = \Illuminate\Http\Request::create('/', 'PUT', [
            'title' => 'تمرین چندفایلی',
            'device_requirement' => 'any',
            'instructions' => 'فایل‌های پروژه را تکمیل کنید.',
            'starter_html' => $starterFiles['index.html'],
            'starter_files_json' => json_encode($starterFiles, JSON_THROW_ON_ERROR),
            'is_active' => '1',
        ]);
        $request->setUserResolver(fn () => $admin);
        app(\App\Http\Controllers\AdminCourseLabController::class)->update($request, $product, $lesson);

        $activity = StoreCourseLabActivity::query()->where('lesson_id', $lesson->id)->firstOrFail();
        $version = StoreCourseLabActivityVersion::query()
            ->where('activity_id', $activity->id)
            ->where('version', 1)
            ->firstOrFail();
        $this->assertSame($starterFiles, $version->starter_files);
        $this->assertSame($starterFiles['index.html'], $version->starter_html);

        $learner = User::create([
            'name' => 'Multi File Learner',
            'mobile' => '09123456780',
            'password' => 'secret',
        ]);
        $this->grantCourse($learner, $product);
        $submittedFiles = [
            'index.html' => '<link rel="stylesheet" href="styles.css"><script src="app.js"></script><h1>پاسخ</h1>',
            'styles.css' => 'h1 { color: green; }',
            'app.js' => 'document.body.dataset.submitted = "yes";',
        ];

        $this->actingAs($learner)
            ->post(route('store.course.lab.submit', [$product, $lesson]), [
                'source_html' => $submittedFiles['index.html'],
                'source_files_json' => json_encode($submittedFiles, JSON_THROW_ON_ERROR),
                'activity_version' => 1,
            ])
            ->assertRedirect();

        $submission = StoreCourseLabSubmission::query()
            ->where('activity_id', $activity->id)
            ->firstOrFail();
        $this->assertSame($submittedFiles, $submission->source_files);
        $this->assertSame($submittedFiles['index.html'], $submission->source_html);
    }



    public function test_sql_and_python_runtimes_are_versioned_and_learner_submissions_use_their_entrypoints(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        [$product, $course, $section, $lesson] = $this->makeCourse('browser-lab-sql-runtime');
        $pythonLesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'تمرین Python',
            'slug' => 'browser-lab-python-runtime',
            'lesson_type' => 'article',
            'content' => 'محتوای تمرین Python',
            'is_published' => true,
            'sort_order' => 2,
        ]);

        $starterFiles = [
            'main.sql' => "CREATE TABLE learners (name TEXT NOT NULL);\nINSERT INTO learners VALUES ('Ada');",
            'seed.csv' => "name\nAda\n",
        ];
        $request = \Illuminate\Http\Request::create('/', 'PUT', [
            'title' => 'تمرین SQL',
            'runtime' => 'sql',
            'device_requirement' => 'any',
            'instructions' => 'جدول را ایجاد و پرس‌وجو کنید.',
            'starter_html' => $starterFiles['main.sql'],
            'starter_files_json' => json_encode($starterFiles, JSON_THROW_ON_ERROR),
            'is_active' => '1',
        ]);
        $request->setUserResolver(fn () => $admin);
        app(\App\Http\Controllers\AdminCourseLabController::class)->update($request, $product, $lesson);

        $activity = StoreCourseLabActivity::query()->where('lesson_id', $lesson->id)->firstOrFail();
        $sqlVersion = StoreCourseLabActivityVersion::query()
            ->where('activity_id', $activity->id)
            ->where('version', 1)
            ->firstOrFail();
        $this->assertSame('sql', $sqlVersion->runtime);
        $this->assertSame($starterFiles, $sqlVersion->starter_files);
        $this->assertSame($starterFiles['main.sql'], $sqlVersion->starter_html);

        $pythonFiles = [
            'main.py' => "print('hello from Python')",
            'notes.txt' => 'Python 3.14',
        ];
        $pythonRequest = \Illuminate\Http\Request::create('/', 'PUT', [
            'title' => 'تمرین Python',
            'runtime' => 'python',
            'device_requirement' => 'any',
            'instructions' => 'تابع را تکمیل کنید.',
            'starter_html' => $pythonFiles['main.py'],
            'starter_files_json' => json_encode($pythonFiles, JSON_THROW_ON_ERROR),
            'is_active' => '1',
        ]);
        $pythonRequest->setUserResolver(fn () => $admin);
        app(\App\Http\Controllers\AdminCourseLabController::class)->update($pythonRequest, $product, $pythonLesson);

        $pythonActivity = StoreCourseLabActivity::query()->where('lesson_id', $pythonLesson->id)->firstOrFail();
        $pythonVersion = StoreCourseLabActivityVersion::query()
            ->where('activity_id', $pythonActivity->id)
            ->where('version', 1)
            ->firstOrFail();
        $this->assertSame('python', $pythonVersion->runtime);
        $this->assertSame($pythonFiles, $pythonVersion->starter_files);

        $learner = User::create([
            'name' => 'SQL Learner',
            'mobile' => '09123456781',
            'password' => 'secret',
        ]);
        $this->grantCourse($learner, $product);

        $submittedFiles = [
            'main.sql' => "CREATE TABLE scores (score INTEGER);\nINSERT INTO scores VALUES (100);\nSELECT * FROM scores;",
            'notes.txt' => 'SQLite',
        ];
        $this->actingAs($learner)
            ->post(route('store.course.lab.submit', [$product, $lesson]), [
                'source_html' => $submittedFiles['main.sql'],
                'source_files_json' => json_encode($submittedFiles, JSON_THROW_ON_ERROR),
                'activity_version' => 1,
            ])
            ->assertRedirect();

        $submission = StoreCourseLabSubmission::query()
            ->where('activity_id', $activity->id)
            ->firstOrFail();
        $this->assertSame($submittedFiles, $submission->source_files);
        $this->assertSame($submittedFiles['main.sql'], $submission->source_html);

        $pythonSubmissionFiles = [
            'main.py' => "print('hello from Python')",
            'notes.txt' => 'standard library only',
        ];
        $this->actingAs($learner)
            ->post(route('store.course.lab.submit', [$product, $pythonLesson]), [
                'source_html' => $pythonSubmissionFiles['main.py'],
                'source_files_json' => json_encode($pythonSubmissionFiles, JSON_THROW_ON_ERROR),
                'activity_version' => 1,
            ])
            ->assertRedirect();

        $pythonSubmission = StoreCourseLabSubmission::query()
            ->where('activity_id', $pythonActivity->id)
            ->where('activity_version', 1)
            ->firstOrFail();
        $this->assertSame($pythonSubmissionFiles, $pythonSubmission->source_files);
        $this->assertSame($pythonSubmissionFiles['main.py'], $pythonSubmission->source_html);

        $this->actingAs($learner)
            ->get(route('store.course.lesson', [$product, $pythonLesson]))
            ->assertOk()
            ->assertSee('data-runtime="python"', false)
            ->assertSee('data-entrypoint="main.py"', false)
            ->assertSee('/js/course-lab-python-worker.js', false);

        $runtimeMigration = require database_path('migrations/2026_12_24_000001_add_runtime_to_store_course_lab_activity_versions.php');
        try {
            $runtimeMigration->down();
            $this->fail('Runtime rollback must be blocked while Python activity history exists.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Cannot remove course lab runtime support', $exception->getMessage());
        }
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('store_course_lab_activity_versions', 'runtime'));
    }
    public function test_practical_lab_submission_is_graded_through_the_existing_course_assessment_workflow(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $learner = $this->makeUser();
        [$product, $course, , $lesson] = $this->makeCourse('practical-assessment-bridge', 10000);

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'پروژه عملی',
            'runtime' => 'web',
            'starter_html' => '<h1>شروع پروژه</h1>',
            'starter_files' => ['index.html' => '<h1>شروع پروژه</h1>'],
            'created_by' => $admin->id,
        ]);

        $assessment = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'title' => 'ارزیابی پروژه عملی',
            'pass_percentage' => 70,
            'max_attempts' => 2,
            'is_published' => true,
            'is_required_for_certificate' => true,
        ]);
        $question = \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id,
            'lab_activity_id' => $activity->id,
            'prompt' => 'پروژه خود را تحویل دهید.',
            'question_type' => 'practical_submission',
            'options' => [],
            'correct_answers' => [],
            'points' => 10,
        ]);
        $objectiveQuestion = \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id,
            'prompt' => 'کدام پاسخ درست است؟',
            'question_type' => 'single_choice',
            'options' => [['id' => '1', 'text' => 'درست'], ['id' => '2', 'text' => 'نادرست']],
            'correct_answers' => ['1'],
            'points' => 5,
        ]);

        $libraryItem = $this->grantCourse($learner, $product);
        $enrollment = StoreCourseEnrollment::query()->where('library_item_id', $libraryItem->id)->firstOrFail();
        $files = [
            'index.html' => '<main><h1>پروژه نهایی</h1></main>',
            'styles.css' => 'main { direction: rtl; }',
        ];
        $submission = StoreCourseLabSubmission::create([
            'activity_id' => $activity->id,
            'enrollment_id' => $enrollment->id,
            'user_id' => $learner->id,
            'activity_version' => 1,
            'revision' => 1,
            'source_html' => $files['index.html'],
            'source_files' => $files,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        $this->actingAs($learner)
            ->post(route('store.course.assessment.start', [$product, $assessment]))
            ->assertRedirect(route('store.course.assessment.show', [$product, $assessment]));

        $this->actingAs($learner)
            ->get(route('store.course.assessment.show', [$product, $assessment]))
            ->assertOk()
            ->assertSee('answers['.$question->id.']', false)
            ->assertSee('value="'.$submission->id.'"', false)
            ->assertSee(route('store.course.lesson', [$product, $lesson]), false);

        $this->actingAs($learner)
            ->post(route('store.course.assessment.submit', [$product, $assessment]), [
                'answers' => [
                    $question->id => (string) $submission->id,
                    $objectiveQuestion->id => '1',
                ],
            ])
            ->assertRedirect(route('store.course.assessment.show', [$product, $assessment]));

        $attempt = \App\Models\StoreCourseAssessmentAttempt::query()
            ->where('assessment_id', $assessment->id)
            ->where('enrollment_id', $enrollment->id)
            ->firstOrFail();
        $this->assertSame('pending_review', $attempt->review_status);
        $this->assertNull($attempt->score_percentage);
        $this->assertSame($submission->id, $attempt->answers[(string) $question->id]['submission_id']);

        $this->actingAs($admin)
            ->get(route('admin.store.course.assessments.review', $product))
            ->assertOk()
            ->assertSee('پروژه نهایی')
            ->assertSee('styles.css')
            ->assertSee('name="grades['.$question->id.']"', false);

        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.grade', [$product, $attempt]), [
                'grades' => [$question->id => 8],
                'feedback' => 'ساختار و اجرای پروژه مناسب است.',
            ])
            ->assertRedirect(route('admin.store.course.assessments.review', $product));

        $graded = $attempt->fresh();
        $this->assertSame('graded', $graded->review_status);
        $this->assertSame(86, $graded->score_percentage);
        $this->assertSame(13, $graded->earned_points);
        $this->assertSame(15, $graded->total_points);
        $this->assertTrue($graded->passed);
        $this->assertSame(8, $graded->answers[(string) $question->id]['awarded_points']);
        $this->assertSame($admin->id, $graded->reviewed_by);
        $this->assertSame('ساختار و اجرای پروژه مناسب است.', $graded->review_feedback);
    }

    public function test_practical_assessment_rejects_a_lab_submission_from_another_enrollment(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $learner = $this->makeUser();
        $otherLearner = User::create([
            'name' => 'Other Practical Learner',
            'mobile' => '09123456783',
            'password' => 'secret',
        ]);
        [$product, $course, , $lesson] = $this->makeCourse('practical-assessment-owner-check', 10000);
        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'پروژه مالکیت',
            'runtime' => 'web',
            'starter_html' => '<h1>شروع</h1>',
            'starter_files' => ['index.html' => '<h1>شروع</h1>'],
            'created_by' => $admin->id,
        ]);
        $assessment = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'title' => 'آزمون مالکیت پروژه',
            'pass_percentage' => 70,
            'is_published' => true,
        ]);
        $question = \App\Models\StoreCourseAssessmentQuestion::create([
            'assessment_id' => $assessment->id,
            'lab_activity_id' => $activity->id,
            'prompt' => 'ارسال خود را تحویل دهید.',
            'question_type' => 'practical_submission',
            'options' => [],
            'correct_answers' => [],
            'points' => 10,
        ]);

        $learnerEnrollment = StoreCourseEnrollment::query()
            ->where('library_item_id', $this->grantCourse($learner, $product)->id)
            ->firstOrFail();
        $otherEnrollment = StoreCourseEnrollment::query()
            ->where('library_item_id', $this->grantCourse($otherLearner, $product)->id)
            ->firstOrFail();
        $foreignSubmission = StoreCourseLabSubmission::create([
            'activity_id' => $activity->id,
            'enrollment_id' => $otherEnrollment->id,
            'user_id' => $otherLearner->id,
            'activity_version' => 1,
            'revision' => 1,
            'source_html' => '<h1>داده فراگیر دیگر</h1>',
            'source_files' => ['index.html' => '<h1>داده فراگیر دیگر</h1>'],
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        $service = app(\App\Services\StoreCourseAssessmentService::class);
        try {
            $service->start($assessment, $learnerEnrollment);
            $this->fail('A learner must submit the linked lab before starting a practical assessment.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('assessment_practical_submission_required', $exception->getMessage());
        }

        $this->actingAs($learner)
            ->get(route('store.course.assessment.show', [$product, $assessment]))
            ->assertOk()
            ->assertSee('پیش از شروع آزمون')
            ->assertSee('disabled', false);

        $ownSubmission = StoreCourseLabSubmission::create([
            'activity_id' => $activity->id,
            'enrollment_id' => $learnerEnrollment->id,
            'user_id' => $learner->id,
            'activity_version' => 1,
            'revision' => 1,
            'source_html' => '<h1>ارسال خود فراگیر</h1>',
            'source_files' => ['index.html' => '<h1>ارسال خود فراگیر</h1>'],
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        $attempt = $service->start($assessment, $learnerEnrollment);
        try {
            $service->submit($attempt, $learnerEnrollment, [$question->id => $foreignSubmission->id]);
            $this->fail('A practical assessment must reject another learner submission.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('assessment_practical_submission_mismatch', $exception->getMessage());
        }

        $this->assertNull($attempt->fresh()->submitted_at);
        $this->assertSame([], $attempt->fresh()->answers);
    }
    public function test_instructor_can_author_a_practical_assessment_question_only_for_a_lab_in_its_course_lesson(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        [$product, $course, $section, $lesson] = $this->makeCourse('practical-assessment-authoring');
        $assessment = \App\Models\StoreCourseAssessment::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'title' => 'پروژه عملی درس اول',
            'pass_percentage' => 70,
            'is_published' => false,
        ]);

        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'تمرین درس اول',
            'runtime' => 'web',
            'starter_html' => '<h1>شروع</h1>',
            'starter_files' => ['index.html' => '<h1>شروع</h1>'],
            'created_by' => $admin->id,
        ]);

        $otherLesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'جلسه دوم',
            'slug' => 'practical-assessment-authoring-second',
            'lesson_type' => 'article',
            'content' => 'متن جلسه دوم',
            'is_published' => true,
            'sort_order' => 2,
        ]);
        $driftLesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'جلسه سوم',
            'slug' => 'practical-assessment-authoring-third',
            'lesson_type' => 'article',
            'content' => 'متن جلسه سوم',
            'is_published' => true,
            'sort_order' => 3,
        ]);
        $otherActivity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $otherLesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $otherActivity->id,
            'version' => 1,
            'title' => 'تمرین درس دوم',
            'runtime' => 'web',
            'starter_html' => '<h1>شروع</h1>',
            'starter_files' => ['index.html' => '<h1>شروع</h1>'],
            'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.questions.store', [$product, $assessment]), [
                'prompt' => 'پروژه را در محیط تمرین تکمیل و تحویل دهید.',
                'question_type' => 'practical_submission',
                'lab_activity_id' => $activity->id,
                'points' => 10,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('store_course_assessment_questions', [
            'assessment_id' => $assessment->id,
            'lab_activity_id' => $activity->id,
            'question_type' => 'practical_submission',
            'points' => 10,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.questions.store', [$product, $assessment]), [
                'prompt' => 'تمرین درس دیگری را انتخاب نکنید.',
                'question_type' => 'practical_submission',
                'lab_activity_id' => $otherActivity->id,
                'points' => 10,
            ])
            ->assertStatus(422);

        $this->assertSame(1, $assessment->questions()->count());

        $activity->update(['is_active' => false]);
        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.publish', [$product, $assessment]))
            ->assertStatus(409);
        $this->assertFalse($assessment->fresh()->is_published);

        $activity->update(['is_active' => true, 'current_version' => 99]);
        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.publish', [$product, $assessment]))
            ->assertStatus(409);
        $this->assertFalse($assessment->fresh()->is_published);

        $activity->update(['current_version' => 1, 'lesson_id' => $driftLesson->id]);
        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.publish', [$product, $assessment]))
            ->assertStatus(409);
        $this->assertFalse($assessment->fresh()->is_published);

        $activity->update(['lesson_id' => $lesson->id]);
        $this->actingAs($admin)
            ->post(route('admin.store.course.assessments.publish', [$product, $assessment]))
            ->assertRedirect();
        $this->assertTrue($assessment->fresh()->is_published);
    }

}
