<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreCourse;
use App\Models\StoreCourseInstructor;
use App\Models\StoreCourseSection;
use App\Models\StoreCourseLesson;
use App\Models\StoreProductFile;
use App\Models\StoreProduct;
use App\Jobs\ReviewProductForPublication;
use App\Models\User;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CourseInstructorAccessTest extends TestCase
{
    use RefreshDatabase;

    private function makeCourse(User $owner, string $slug = 'instructor-course'): StoreProduct
    {
        $category = StoreCategory::query()->create([
            'name' => 'دوره آزمایشی',
            'slug' => $slug.'-category',
            'is_active' => true,
        ]);

        $product = StoreProduct::query()->create([
            'category_id' => $category->id,
            'seller_id' => null,
            'title' => 'دوره تحت مسئولیت مدرس',
            'slug' => $slug,
            'sku' => strtoupper(str_replace('-', '', $slug)),
            'type' => 'course',
            'price_rials' => 0,
            'status' => 'draft',
        ]);

        StoreCourse::query()->create([
            'product_id' => $product->id,
            'owner_user_id' => $owner->id,
            'instructor_name' => 'نام نمایشی قدیمی',
            'level' => 'beginner',
            'language' => 'fa',
        ]);

        StoreCourseInstructor::query()->create([
            'course_id' => $product->course->id,
            'user_id' => $owner->id,
            'assigned_by' => $owner->id,
        ]);

        return $product;
    }

    private function assignInstructorRole(User $admin, User $instructor): void
    {
        app(AuthorizationService::class)->assignRole(
            $admin,
            $instructor,
            'course_instructor',
            'own'
        );
    }

    public function test_course_owner_is_assigned_separately_and_publication_requires_owner_and_active_instructor(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $owner = User::factory()->create(['name' => 'مالک آموزشی']);
        $instructor = User::factory()->create(['name' => 'مدرس مستقل']);
        $product = $this->makeCourse($admin, 'owner-required-course');
        $course = $product->course;

        $course->update(['owner_user_id' => null]);
        StoreCourseInstructor::query()
            ->where('course_id', $course->id)
            ->update(['revoked_at' => now(), 'revoked_by' => $admin->id]);

        $blockers = app(\App\Services\ProductPublicationReadiness::class)->publicationBlockers($product->fresh());
        $this->assertContains('مالک دوره تعیین نشده یا حساب مالک غیرفعال است.', $blockers);
        $this->assertContains('حداقل یک مدرس مسئول با نقش فعال و انتساب معتبر برای دوره تعیین نشده است.', $blockers);

        $this->actingAs($admin)
            ->put(route('admin.store.course.owner.update', $product), ['owner_user_id' => $owner->id])
            ->assertRedirect();

        $this->assertSame((int) $owner->id, (int) $course->fresh()->owner_user_id);
        $this->assertNull($product->fresh()->seller_id);

        $this->assignInstructorRole($admin, $instructor);
        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $readyBlockers = app(\App\Services\ProductPublicationReadiness::class)->publicationBlockers($product->fresh());
        $this->assertNotContains('مالک دوره تعیین نشده یا حساب مالک غیرفعال است.', $readyBlockers);
        $this->assertNotContains('حداقل یک مدرس مسئول با نقش فعال و انتساب معتبر برای دوره تعیین نشده است.', $readyBlockers);
    }

    public function test_approved_instructor_can_create_only_an_unpublished_draft_course(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create(['name' => 'مدرس ایجادکننده']);
        $this->assignInstructorRole($admin, $instructor);
        $category = StoreCategory::query()->create([
            'name' => 'دسته آموزشی',
            'slug' => 'instructor-create-category',
            'is_active' => true,
        ]);

        $response = $this->actingAs($instructor)->post(route('instructor.courses.store'), [
            'category_id' => $category->id,
            'title' => 'دوره پیش‌نویس مدرس',
            'subtitle' => 'زیرعنوان آزمایشی',
            'short_description' => 'معرفی کوتاه',
            'description' => 'توضیحات اولیه',
            'level' => 'beginner',
            'language' => 'fa',
        ]);

        $product = StoreProduct::query()->where('seller_id', $instructor->id)->where('title', 'دوره پیش‌نویس مدرس')->firstOrFail();

        $response->assertRedirect(route('instructor.store.course.edit', $product));
        $this->assertSame('course', $product->type);
        $this->assertSame('draft', $product->status);
        $this->assertNull($product->published_at);
        $this->assertSame(0, (int) $product->price_rials);
        $this->assertSame((int) $instructor->id, (int) $product->seller_id);
        $this->assertNull($product->course->owner_user_id);
        $this->assertDatabaseHas('store_course_instructors', [
            'course_id' => $product->course->id,
            'user_id' => $instructor->id,
            'revoked_at' => null,
        ]);
        $this->assertSame('مدرس ایجادکننده', $product->course->instructor_name);
    }

    public function test_admin_can_assign_an_authorized_instructor_and_instructor_can_manage_only_assigned_course_content(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create(['name' => 'مدرس مجاز']);
        $otherInstructor = User::factory()->create(['name' => 'مدرس دیگر']);
        $product = $this->makeCourse($admin, 'assigned-course');
        $otherProduct = $this->makeCourse($admin, 'unassigned-course');

        $this->assignInstructorRole($admin, $instructor);
        $this->assignInstructorRole($admin, $otherInstructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $this->assertDatabaseHas('store_course_instructors', [
            'course_id' => $product->course->id,
            'user_id' => $instructor->id,
            'revoked_at' => null,
        ]);

        $this->actingAs($instructor)
            ->get(route('instructor.courses.index'))
            ->assertOk()
            ->assertSee('دوره تحت مسئولیت مدرس');

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.edit', $product))
            ->assertOk()
            ->assertSee('ساختار و محتوای دوره')
            ->assertSee('مدیریت جلسات زنده و حضور و غیاب');

        $this->actingAs($instructor)
            ->post(route('instructor.store.course.sections.store', $product), [
                'title' => 'فصل مدرس',
                'description' => 'ایجاد توسط مدرس منتسب‌شده',
                'sort_order' => 1,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('store_course_sections', [
            'course_id' => $product->course->id,
            'title' => 'فصل مدرس',
        ]);

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.edit', $otherProduct))
            ->assertForbidden();

        $this->actingAs($instructor)
            ->get(route('admin.store.course.edit', $product))
            ->assertForbidden();

        $this->assertNull($product->fresh()->seller_id);
        $this->assertSame((int) $admin->id, (int) $product->course->fresh()->owner_user_id);
        $this->assertSame('نام نمایشی قدیمی', $product->course->fresh()->instructor_name);
    }

    public function test_assigned_instructor_can_submit_a_ready_draft_for_review_without_publishing_it(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create(['name' => 'مدرس ارسال‌کننده']);
        $product = $this->makeCourse($admin, 'instructor-publication-submit');
        $this->assignInstructorRole($admin, $instructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $section = StoreCourseSection::query()->create([
            'course_id' => $product->course->id,
            'title' => 'محتوای آماده انتشار',
            'sort_order' => 0,
        ]);
        StoreCourseLesson::query()->create([
            'section_id' => $section->id,
            'title' => 'درس نخست',
            'slug' => 'instructor-publication-ready-lesson',
            'lesson_type' => 'article',
            'content' => 'محتوای کامل و معتبر برای بررسی انتشار دوره.',
            'is_published' => true,
            'sort_order' => 0,
        ]);

        $blockers = app(\App\Services\ProductPublicationReadiness::class)->publicationBlockers($product->fresh());
        $this->assertSame([], $blockers);

        Queue::fake();
        $this->actingAs($instructor)
            ->post(route('instructor.store.course.submit-review', $product))
            ->assertRedirect(route('instructor.store.course.edit', $product))
            ->assertSessionHas('status');

        Queue::assertPushed(ReviewProductForPublication::class, fn (ReviewProductForPublication $job): bool => $job->productId === (int) $product->id);

        $fresh = $product->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->published_at);
        $this->assertSame('queued', data_get($fresh->metadata, 'publication_workflow.status'));
        $this->assertSame((int) $instructor->id, (int) data_get($fresh->metadata, 'publication_workflow.submitted_by'));
        $this->assertSame('instructor_workspace', data_get($fresh->metadata, 'publication_workflow.submission_source'));
        $this->assertFalse((bool) data_get($fresh->metadata, 'publication_workflow.publication_authorized'));
        $this->assertFalse((bool) data_get($fresh->metadata, 'publication_workflow.automated_publication'));

        $this->actingAs($instructor)
            ->post(route('instructor.store.course.submit-review', $product))
            ->assertStatus(409);
        Queue::assertPushedTimes(ReviewProductForPublication::class, 1);
    }

    public function test_instructor_publication_submission_is_blocked_until_course_owner_is_set(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create();
        $product = $this->makeCourse($admin, 'instructor-publication-owner-required');
        $product->course->update(['owner_user_id' => null]);
        $this->assignInstructorRole($admin, $instructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $metadataBeforeSubmission = $product->fresh()->metadata;

        Queue::fake();
        $this->actingAs($instructor)
            ->from(route('instructor.store.course.edit', $product))
            ->post(route('instructor.store.course.submit-review', $product))
            ->assertRedirect(route('instructor.store.course.edit', $product))
            ->assertSessionHasErrors('publication');

        Queue::assertNothingPushed();
        $this->assertSame($metadataBeforeSubmission, $product->fresh()->metadata);
    }

    public function test_instructor_cannot_submit_an_already_published_course_through_draft_review_flow(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create();
        $product = $this->makeCourse($admin, 'instructor-publication-already-live');
        $this->assignInstructorRole($admin, $instructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();
        $product->update(['status' => 'published', 'published_at' => now()]);

        Queue::fake();
        $this->actingAs($instructor)
            ->post(route('instructor.store.course.submit-review', $product))
            ->assertStatus(409);

        Queue::assertNothingPushed();
        $this->assertSame('published', $product->fresh()->status);
    }

    public function test_course_assignment_revocation_preserves_history_and_immediately_removes_instructor_access(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create();
        $product = $this->makeCourse($admin, 'revoked-course');
        $this->assignInstructorRole($admin, $instructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $this->actingAs($admin)
            ->delete(route('admin.store.course.instructors.destroy', [$product, $instructor]))
            ->assertRedirect();

        $this->assertDatabaseHas('store_course_instructors', [
            'course_id' => $product->course->id,
            'user_id' => $instructor->id,
        ]);
        $this->assertNotNull(DB::table('store_course_instructors')
            ->where('course_id', $product->course->id)
            ->where('user_id', $instructor->id)
            ->value('revoked_at'));

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.edit', $product))
            ->assertForbidden();

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $this->assertSame(2, DB::table('store_course_instructors')
            ->where('course_id', $product->course->id)
            ->where('user_id', $instructor->id)
            ->count());
        $this->assertSame(1, DB::table('store_course_instructors')
            ->where('course_id', $product->course->id)
            ->where('user_id', $instructor->id)
            ->whereNotNull('revoked_at')
            ->count());
        $this->assertSame(1, DB::table('store_course_instructors')
            ->where('course_id', $product->course->id)
            ->where('user_id', $instructor->id)
            ->whereNull('revoked_at')
            ->count());

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.edit', $product))
            ->assertOk();

        $this->actingAs($admin)
            ->get(route('admin.store.course.edit', $product))
            ->assertOk()
            ->assertSee('سوابق انتساب و لغو مدرس‌ها')
            ->assertSee($instructor->name);
    }

    public function test_published_course_cannot_lose_its_last_active_instructor(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $firstInstructor = User::factory()->create();
        $lastInstructor = User::factory()->create();
        $product = $this->makeCourse($admin, 'published-instructor-continuity');

        DB::table('store_course_instructors')
            ->where('course_id', $product->course->id)
            ->where('user_id', $admin->id)
            ->update(['revoked_at' => now(), 'revoked_by' => $admin->id]);

        $this->assignInstructorRole($admin, $firstInstructor);
        $this->assignInstructorRole($admin, $lastInstructor);

        foreach ([$firstInstructor, $lastInstructor] as $instructor) {
            $this->actingAs($admin)
                ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
                ->assertRedirect();
        }

        $product->update(['status' => 'published', 'published_at' => now()]);

        $this->actingAs($admin)
            ->delete(route('admin.store.course.instructors.destroy', [$product, $firstInstructor]))
            ->assertRedirect();

        $this->actingAs($admin)
            ->delete(route('admin.store.course.instructors.destroy', [$product, $lastInstructor]))
            ->assertConflict();

        $this->assertSame(1, DB::table('store_course_instructors')
            ->where('course_id', $product->course->id)
            ->whereNull('revoked_at')
            ->count());
    }

    public function test_user_without_active_instructor_role_cannot_be_assigned_to_a_course(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $ordinaryUser = User::factory()->create();
        $product = $this->makeCourse($admin, 'ordinary-user-course');

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $ordinaryUser->id])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('store_course_instructors', [
            'course_id' => $product->course->id,
            'user_id' => $ordinaryUser->id,
        ]);
    }

    public function test_assigned_instructor_can_review_and_issue_only_their_course_certificates(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create();
        $unassignedInstructor = User::factory()->create();
        $learner = User::factory()->create();
        $product = $this->makeCourse($admin, 'certificate-approval-course');
        $this->assignInstructorRole($admin, $instructor);
        $this->assignInstructorRole($admin, $unassignedInstructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $orderId = DB::table('orders')->insertGetId([
            'user_id' => $learner->id,
            'idempotency_key' => 'course-instructor-certificate-'.$learner->id,
            'subtotal_rials' => 50000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 50000,
            'status' => 'paid',
            'pricing_snapshot' => json_encode(['kind' => 'store']),
            'paid_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderItemId = DB::table('store_order_items')->insertGetId([
            'order_id' => $orderId,
            'product_id' => $product->id,
            'title_snapshot' => $product->title,
            'sku_snapshot' => $product->sku,
            'quantity' => 1,
            'unit_price_rials' => 50000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 50000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $libraryItemId = DB::table('store_library_items')->insertGetId([
            'user_id' => $learner->id,
            'product_id' => $product->id,
            'order_id' => $orderId,
            'order_item_id' => $orderItemId,
            'granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $enrollmentId = DB::table('store_course_enrollments')->insertGetId([
            'course_id' => $product->course->id,
            'product_id' => $product->id,
            'user_id' => $learner->id,
            'library_item_id' => $libraryItemId,
            'starts_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $certificateId = DB::table('store_course_certificates')->insertGetId([
            'course_id' => $product->course->id,
            'enrollment_id' => $enrollmentId,
            'user_id' => $learner->id,
            'status' => 'pending_approval',
            'issued_to_name' => $learner->name,
            'course_title' => $product->title,
            'issuer_name' => 'FARAST',
            'completion_percent' => 100,
            'assessment_snapshot' => json_encode([]),
            'approval_required' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.certificates.pending', $product))
            ->assertOk()
            ->assertSee($learner->name);

        $this->actingAs($unassignedInstructor)
            ->post(route('instructor.store.course.certificates.approve', [$product, $certificateId]))
            ->assertForbidden();

        $this->actingAs($instructor)
            ->post(route('instructor.store.course.certificates.approve', [$product, $certificateId]))
            ->assertRedirect();

        $this->assertDatabaseHas('store_course_certificates', [
            'id' => $certificateId,
            'status' => 'issued',
            'approved_by' => $instructor->id,
        ]);
    }

    public function test_assigned_instructor_can_open_only_their_course_learner_and_reporting_views(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create();
        $product = $this->makeCourse($admin, 'learner-report-course');
        $otherProduct = $this->makeCourse($admin, 'other-learner-report-course');
        $this->assignInstructorRole($admin, $instructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.learners.index', $product))
            ->assertOk()
            ->assertSee('فراگیران دوره');

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.reports', $product))
            ->assertOk()
            ->assertSee('گزارش دوره');

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.content-access', $product))
            ->assertOk()
            ->assertSee('تاریخچه دسترسی به منابع دوره');

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.learners.index', $otherProduct))
            ->assertForbidden();

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.reports', $otherProduct))
            ->assertForbidden();

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.content-access', $otherProduct))
            ->assertForbidden();
    }

    public function test_assigned_instructor_can_set_course_media_defaults_and_per_resource_delivery_policy(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create(['name' => 'مدرس سیاست محتوا']);
        $product = $this->makeCourse($admin, 'course-media-policy');
        $this->assignInstructorRole($admin, $instructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $product->course->update(['settings' => ['unrelated_existing_setting' => 'preserve-me']]);
        $section = StoreCourseSection::query()->create([
            'course_id' => $product->course->id,
            'title' => 'فصل رسانه',
            'sort_order' => 1,
        ]);
        $lesson = StoreCourseLesson::query()->create([
            'section_id' => $section->id,
            'title' => 'جلسه رسانه',
            'slug' => 'course-media-policy-lesson',
            'lesson_type' => 'video',
            'is_published' => true,
            'sort_order' => 1,
        ]);
        $file = StoreProductFile::query()->create([
            'product_id' => $product->id,
            'course_lesson_id' => $lesson->id,
            'purpose' => 'lesson_resource',
            'delivery_policy' => 'legacy',
            'version' => $product->version,
            'disk' => 'private',
            'path' => 'course-resources/policy-video.mp4',
            'original_name' => 'policy-video.mp4',
            'mime' => 'video/mp4',
            'size_bytes' => 128,
            'sha256' => str_repeat('d', 64),
            'is_primary' => false,
            'is_active' => true,
            'scan_status' => 'clean',
        ]);

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.edit', $product))
            ->assertOk()
            ->assertSee('سیاست پیش‌فرض پخش منابع صوتی و ویدئویی')
            ->assertSee('سیاست این منبع');

        $this->actingAs($instructor)
            ->put(route('instructor.store.course.update', $product), [
                'subtitle' => 'زیرعنوان',
                'instructor_name' => 'مدرس سیاست محتوا',
                'level' => 'beginner',
                'language' => 'fa',
                'certificate_min_completion_percent' => 100,
            ])
            ->assertRedirect();

        $this->assertSame('preserve-me', data_get($product->course->fresh()->settings, 'unrelated_existing_setting'));
        $this->assertSame('stream_only', data_get($product->course->fresh()->settings, 'default_media_delivery_policy'));

        $this->actingAs($instructor)
            ->put(route('instructor.store.course.resources.delivery-policy', [$product, $lesson, $file]), [
                'delivery_policy' => 'downloadable',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('store_product_files', [
            'id' => $file->id,
            'delivery_policy' => 'downloadable',
        ]);

        $this->actingAs($instructor)
            ->put(route('instructor.store.course.resources.delivery-policy', [$product, $lesson, $file]), [
                'delivery_policy' => 'invalid-policy',
            ])
            ->assertSessionHasErrors('delivery_policy');
    }

    public function test_course_pricing_requires_a_separate_explicit_permission_and_uses_the_central_margin_policy(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create();
        $product = $this->makeCourse($admin, 'pricing-permission-course');
        $this->assignInstructorRole($admin, $instructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.pricing.edit', $product))
            ->assertForbidden();

        app(AuthorizationService::class)->grantDirectPermission(
            $admin,
            $instructor,
            'courses.pricing.manage',
            'allow',
            'own'
        );

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.pricing.edit', $product))
            ->assertOk()
            ->assertSee('قیمت پایه دوره');

        $this->actingAs($instructor)
            ->put(route('instructor.store.course.pricing.update', $product), [
                'price_rials' => 75000,
                'cost_price_rials' => 1,
            ])
            ->assertRedirect();

        $this->assertSame(75000, (int) $product->fresh()->price_rials);
        $this->assertNull($product->fresh()->cost_price_rials);

        DB::table('store_products')->where('id', $product->id)->update([
            'status' => 'published',
            'published_at' => now(),
        ]);
        $this->actingAs($instructor)
            ->put(route('instructor.store.course.pricing.update', $product), ['price_rials' => 90000])
            ->assertStatus(409);
    }

    public function test_course_instructor_role_permissions_are_scoped_to_the_course_assignment_not_global_store_management(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create();
        $product = $this->makeCourse($admin, 'permission-boundary-course');
        $this->assignInstructorRole($admin, $instructor);

        $this->assertTrue(app(AuthorizationService::class)->allows($instructor, 'courses.manage_assigned'));
        $this->assertFalse(app(AuthorizationService::class)->allows($instructor, 'store.manage'));
        $this->assertFalse(app(AuthorizationService::class)->allows($instructor, 'store.products.publish'));
        $this->assertFalse(app(AuthorizationService::class)->allows($instructor, 'courses.pricing.manage'));

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.edit', $product))
            ->assertForbidden();
    }

    public function test_browser_lab_review_queue_is_limited_to_the_assigned_course_and_assessment_permission(): void
    {
        app(AuthorizationService::class)->syncDefaults();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $instructor = User::factory()->create();
        $otherInstructor = User::factory()->create();
        $product = $this->makeCourse($admin, 'lab-review-assigned-course');
        $otherProduct = $this->makeCourse($admin, 'lab-review-unassigned-course');

        $this->assignInstructorRole($admin, $instructor);
        $this->assignInstructorRole($admin, $otherInstructor);

        $this->actingAs($admin)
            ->post(route('admin.store.course.instructors.store', $product), ['instructor_id' => $instructor->id])
            ->assertRedirect();

        $product = $product->fresh();
        $this->assertSame('course', $product->type);
        $this->assertNotNull($product->course);
        $this->assertDatabaseHas('store_course_instructors', [
            'course_id' => $product->course->id,
            'user_id' => $instructor->id,
            'revoked_at' => null,
        ]);

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.edit', $product))
            ->assertOk();

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.labs.review', $product))
            ->assertOk()
            ->assertSee('ارسال‌های بررسی‌نشده فراگیران');

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.labs.review', $otherProduct))
            ->assertForbidden();

        $this->actingAs($otherInstructor)
            ->get(route('instructor.store.course.labs.review', $product))
            ->assertForbidden();

        $this->actingAs($admin)
            ->get(route('admin.store.course.labs.review', $product))
            ->assertOk();
    }

}
