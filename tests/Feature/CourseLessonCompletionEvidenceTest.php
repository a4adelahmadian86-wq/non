<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\StoreCategory;
use App\Models\StoreCourse;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLabActivity;
use App\Models\StoreCourseLabActivityVersion;
use App\Models\StoreCourseLabSubmission;
use App\Models\StoreCourseLabSubmissionReview;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLiveAttendance;
use App\Models\StoreCourseLiveSession;
use App\Models\StoreCourseSection;
use App\Models\StoreLibraryItem;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Models\User;
use App\Services\StoreCourseEnrollmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourseLessonCompletionEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $lessonType = 'article'): array
    {
        $suffix = strtolower($lessonType).'-'.bin2hex(random_bytes(4));
        $user = User::create([
            'name' => 'Course Completion QA',
            'mobile' => '09'.random_int(100000000, 999999999),
            'password' => 'secret',
        ]);
        $category = StoreCategory::create([
            'name' => 'Course completion',
            'slug' => $suffix.'-category',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'Course completion '.$suffix,
            'slug' => $suffix,
            'sku' => strtoupper(str_replace('-', '', $suffix)),
            'type' => 'course',
            'price_rials' => 0,
            'status' => 'published',
            'published_at' => now()->subMinute(),
        ]);
        $course = StoreCourse::create([
            'product_id' => $product->id,
            'level' => 'beginner',
            'language' => 'fa',
        ]);
        $section = StoreCourseSection::create([
            'course_id' => $course->id,
            'title' => 'Completion section',
            'sort_order' => 1,
        ]);
        $lesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'Completion lesson',
            'slug' => $suffix.'-lesson',
            'lesson_type' => $lessonType,
            'content' => 'Learning content',
            'is_published' => true,
            'sort_order' => 1,
        ]);

        $order = Order::create([
            'user_id' => $user->id,
            'document_id' => null,
            'subtotal_rials' => 0,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 0,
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
            'unit_price_rials' => 0,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 0,
            'product_snapshot' => ['title' => $product->title, 'sku' => $product->sku],
        ]);
        Payment::create([
            'order_id' => $order->id,
            'gateway' => 'test',
            'amount_rials' => 0,
            'status' => 'paid',
            'transaction_id' => 'COURSE-COMPLETION-'.$suffix,
            'idempotency_key' => 'course-completion-'.$suffix,
            'paid_at' => now(),
        ]);
        $libraryItem = StoreLibraryItem::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'granted_at' => now()->subDays(2),
        ]);
        $enrollment = app(StoreCourseEnrollmentService::class)->grant($libraryItem, $product);

        return [$user, $product, $course, $lesson, $enrollment];
    }

    private function postCompletion(User $user, StoreProduct $product, StoreCourseLesson $lesson)
    {
        return $this->actingAs($user)->postJson(
            route('store.course.progress', [$product, $lesson]),
            ['completed' => true]
        );
    }

    public function test_article_lesson_keeps_learner_confirmed_completion_behavior(): void
    {
        [$user, $product, , $lesson] = $this->fixture('article');

        $this->postCompletion($user, $product, $lesson)
            ->assertOk()
            ->assertJsonPath('completed', true);
    }

    public function test_lab_lesson_requires_latest_submission_to_be_accepted_before_completion(): void
    {
        [$user, $product, $course, $lesson, $enrollment] = $this->fixture('article');
        $activity = StoreCourseLabActivity::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'current_version' => 1,
            'is_active' => true,
        ]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 1,
            'title' => 'Practical exercise',
            'starter_html' => '<p>Start</p>',
            'created_by' => $user->id,
        ]);

        $first = StoreCourseLabSubmission::create([
            'activity_id' => $activity->id,
            'enrollment_id' => $enrollment->id,
            'user_id' => $user->id,
            'activity_version' => 1,
            'revision' => 1,
            'source_html' => '<p>First attempt</p>',
            'source_files' => ['index.html' => '<p>First attempt</p>'],
            'status' => 'submitted',
            'submitted_at' => now()->subMinute(),
        ]);
        StoreCourseLabSubmissionReview::create([
            'submission_id' => $first->id,
            'reviewer_id' => $user->id,
            'decision' => 'accepted',
            'feedback' => 'Accepted',
            'reviewed_at' => now()->subSeconds(30),
        ]);
        $activity->update(['current_version' => 2]);
        StoreCourseLabActivityVersion::create([
            'activity_id' => $activity->id,
            'version' => 2,
            'title' => 'Practical exercise revision',
            'starter_html' => '<p>Updated start</p>',
            'created_by' => $user->id,
        ]);

        $second = StoreCourseLabSubmission::create([
            'activity_id' => $activity->id,
            'enrollment_id' => $enrollment->id,
            'user_id' => $user->id,
            'activity_version' => 2,
            'revision' => 2,
            'source_html' => '<p>Updated attempt</p>',
            'source_files' => ['index.html' => '<p>Updated attempt</p>'],
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        $this->postCompletion($user, $product, $lesson)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('completed');

        StoreCourseLabSubmissionReview::create([
            'submission_id' => $second->id,
            'reviewer_id' => $user->id,
            'decision' => 'accepted',
            'feedback' => 'Updated attempt accepted',
            'reviewed_at' => now(),
        ]);

        $this->postCompletion($user, $product, $lesson)
            ->assertOk()
            ->assertJsonPath('completed', true);
    }

    public function test_linked_live_lesson_requires_completed_session_and_present_or_late_attendance(): void
    {
        [$user, $product, $course, $lesson, $enrollment] = $this->fixture('live');
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'created_by' => $user->id,
            'title' => 'Completed live class',
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->subHour(),
            'timezone' => 'UTC',
            'status' => StoreCourseLiveSession::STATUS_COMPLETED,
        ]);
        $attendance = StoreCourseLiveAttendance::create([
            'live_session_id' => $session->id,
            'enrollment_id' => $enrollment->id,
            'user_id' => $user->id,
            'marked_by' => $user->id,
            'status' => StoreCourseLiveAttendance::STATUS_ABSENT,
            'source' => 'manual',
            'duration_seconds' => 0,
        ]);

        $this->postCompletion($user, $product, $lesson)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('completed');

        $attendance->update([
            'status' => StoreCourseLiveAttendance::STATUS_LATE,
            'duration_seconds' => 900,
        ]);

        $this->postCompletion($user, $product, $lesson)
            ->assertOk()
            ->assertJsonPath('completed', true);
    }

    public function test_live_lesson_cannot_be_completed_before_linked_session_ends(): void
    {
        [$user, $product, $course, $lesson, $enrollment] = $this->fixture('live');
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'created_by' => $user->id,
            'title' => 'Future live class',
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(2),
            'timezone' => 'UTC',
            'status' => StoreCourseLiveSession::STATUS_COMPLETED,
        ]);
        StoreCourseLiveAttendance::create([
            'live_session_id' => $session->id,
            'enrollment_id' => $enrollment->id,
            'user_id' => $user->id,
            'marked_by' => $user->id,
            'status' => StoreCourseLiveAttendance::STATUS_PRESENT,
            'source' => 'manual',
            'duration_seconds' => 900,
        ]);

        $this->postCompletion($user, $product, $lesson)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('completed');
    }
}
