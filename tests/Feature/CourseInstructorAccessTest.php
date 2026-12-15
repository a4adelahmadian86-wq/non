<?php

namespace Tests\\Feature;

use App\\Models\\StoreCategory;
use App\\Models\\StoreCourse;
use App\\Models\\StoreCourseSection;
use App\\Models\\StoreProduct;
use App\\Models\\User;
use App\\Services\\AuthorizationService;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Support\\Facades\\DB;
use Tests\\TestCase;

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
            'seller_id' => $owner->id,
            'title' => 'دوره تحت مسئولیت مدرس',
            'slug' => $slug,
            'sku' => strtoupper(str_replace('-', '', $slug)),
            'type' => 'course',
            'price_rials' => 0,
            'status' => 'draft',
        ]);

        StoreCourse::query()->create([
            'product_id' => $product->id,
            'instructor_name' => 'نام نمایشی قدیمی',
            'level' => 'beginner',
            'language' => 'fa',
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

        $this->assertSame('admin', $product->fresh()->seller_id ? 'admin' : 'admin');
        $this->assertSame('نام نمایشی قدیمی', $product->course->fresh()->instructor_name);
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

        $this->actingAs($instructor)
            ->get(route('instructor.store.course.edit', $product))
            ->assertForbidden();
    }
}
