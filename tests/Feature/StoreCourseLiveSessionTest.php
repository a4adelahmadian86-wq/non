<?php

namespace Tests\Feature;

use App\Models\StoreCategory;
use App\Models\StoreCourse;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLiveAttendance;
use App\Models\FarastAuditEvent;
use App\Models\StoreCourseLiveSession;
use App\Models\StoreCourseInstructor;
use App\Models\StoreCourseSection;
use App\Models\StoreLibraryItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Models\User;
use App\Services\AuditEventService;
use App\Services\AuthorizationService;
use App\Services\StoreCourseLiveSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StoreCourseLiveSessionTest extends TestCase
{
    use RefreshDatabase;

    private function courseFixture(string $suffix = 'live'): array
    {
        $mobile = ['live' => '09123456789', 'live-a' => '09123456780', 'live-b' => '09123456781'][$suffix] ?? '09123456782';
        $user = User::create(['name' => 'Live QA', 'mobile' => $mobile, 'password' => 'secret']);
        $category = StoreCategory::create(['name' => 'Live '.$suffix, 'slug' => $suffix.'-category', 'is_active' => true]);
        $product = StoreProduct::create([
            'category_id' => $category->id, 'title' => 'Live course '.$suffix, 'slug' => $suffix,
            'sku' => strtoupper($suffix), 'type' => 'course', 'price_rials' => 0,
            'status' => 'published', 'published_at' => now()->subMinute(),
        ]);
        $course = StoreCourse::create(['product_id' => $product->id, 'level' => 'beginner', 'language' => 'fa']);
        $section = StoreCourseSection::create(['course_id' => $course->id, 'title' => 'Live section', 'sort_order' => 1]);
        $lesson = StoreCourseLesson::create([
            'section_id' => $section->id, 'title' => 'Live lesson', 'slug' => $suffix.'-lesson',
            'lesson_type' => 'live', 'is_published' => true, 'sort_order' => 1,
        ]);
        $order = Order::create([
            'user_id' => $user->id, 'document_id' => null, 'subtotal_rials' => 0,
            'discount_rials' => 0, 'tax_rials' => 0, 'total_rials' => 0,
            'status' => 'paid', 'pricing_snapshot' => ['kind' => 'store'], 'paid_at' => now(),
        ]);
        $orderItem = StoreOrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id,
            'title_snapshot' => $product->title, 'sku_snapshot' => $product->sku,
            'quantity' => 1, 'unit_price_rials' => 0, 'discount_rials' => 0,
            'tax_rials' => 0, 'total_rials' => 0,
            'product_snapshot' => ['title' => $product->title, 'sku' => $product->sku],
        ]);
        Payment::create([
            'order_id' => $order->id, 'gateway' => 'test', 'amount_rials' => 0,
            'status' => 'paid', 'transaction_id' => 'LIVE-TEST-'.$suffix,
            'idempotency_key' => 'live-test-'.$suffix, 'paid_at' => now(),
        ]);
        $library = StoreLibraryItem::create([
            'user_id' => $user->id, 'product_id' => $product->id,
            'order_id' => $order->id, 'order_item_id' => $orderItem->id,
            'product_file_id' => null, 'granted_at' => now(),
        ]);
        $enrollment = StoreCourseEnrollment::create([
            'course_id' => $course->id, 'product_id' => $product->id, 'user_id' => $user->id,
            'library_item_id' => $library->id, 'starts_at' => now()->subDay(),
        ]);

        return [$user, $product, $course, $lesson, $enrollment];
    }

    public function test_manual_attendance_is_idempotent_and_bound_to_course_enrollment(): void
    {
        [$user, $product, $course, $lesson, $enrollment] = $this->courseFixture();
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id, 'lesson_id' => $lesson->id, 'created_by' => $user->id,
            'title' => 'جلسه آزمایشی', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2),
            'timezone' => 'Asia/Tehran', 'status' => 'scheduled',
        ]);

        $service = app(StoreCourseLiveSessionService::class);
        $first = $service->markAttendance($session, $enrollment, 'present', $user->id, 'حضور تأیید شد', 1800);
        $second = $service->markAttendance($session, $enrollment, 'late', $user->id, 'ورود با تأخیر', 900);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, StoreCourseLiveAttendance::query()->where('live_session_id', $session->id)->count());
        $this->assertSame('late', $second->fresh()->status);
        $this->assertSame(900, $second->fresh()->duration_seconds);
        $this->assertSame($user->id, $second->fresh()->user_id);

        $attendanceEvents = FarastAuditEvent::query()
            ->where('event_type', 'store.course.live_attendance_marked')
            ->where('aggregate_type', 'store_course_live_attendance')
            ->where('aggregate_id', $second->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $attendanceEvents);
        $this->assertNull($attendanceEvents[0]->payload_meta['previous']);
        $this->assertSame('present', $attendanceEvents[1]->payload_meta['previous']['status']);
        $this->assertSame(1800, $attendanceEvents[1]->payload_meta['previous']['duration_seconds']);
        $this->assertSame('late', $attendanceEvents[1]->payload_meta['current']['status']);
        $this->assertSame(900, $attendanceEvents[1]->payload_meta['current']['duration_seconds']);
    }

    public function test_attendance_mutation_rolls_back_when_append_only_audit_fails(): void
    {
        [$user, , $course, $lesson, $enrollment] = $this->courseFixture('live-audit-failure');
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'title' => 'جلسه با خطای ثبت سابقه',
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(2),
            'timezone' => 'Asia/Tehran',
            'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
        ]);

        $audit = \Mockery::mock(\App\Services\AuditEventService::class);
        $audit->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit ledger unavailable'));
        $this->app->instance(\App\Services\AuditEventService::class, $audit);

        try {
            app(StoreCourseLiveSessionService::class)->markAttendance($session, $enrollment, 'present', $user->id);
            $this->fail('Attendance must roll back when its audit evidence cannot be persisted.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('audit ledger unavailable', $exception->getMessage());
        }

        $this->assertSame(0, StoreCourseLiveAttendance::query()->where('live_session_id', $session->id)->count());
    }

    public function test_live_session_schedule_is_frozen_after_attendance_but_replay_and_completion_remain_available(): void
    {
        [$learner, $product, $course, $lesson, $enrollment] = $this->courseFixture('live-history-freeze');
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'created_by' => $learner->id,
            'title' => 'جلسه دارای سابقه حضور',
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(2),
            'timezone' => 'Asia/Tehran',
            'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
        ]);
        app(StoreCourseLiveSessionService::class)->markAttendance($session, $enrollment, 'present', $learner->id);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)
            ->put(route('admin.store.course.live-sessions.update', [$product, $session]), [
                'lesson_id' => $lesson->id,
                'title' => 'جلسه دارای سابقه حضور',
                'description' => null,
                'starts_at' => now()->addDays(2)->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
                'ends_at' => now()->addDays(2)->addHour()->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
                'timezone' => 'Asia/Tehran',
                'meeting_url' => null,
                'recording_url' => null,
                'capacity' => null,
                'status' => StoreCourseLiveSession::STATUS_COMPLETED,
            ])
            ->assertStatus(409);

        try {
            $session->update(['starts_at' => now()->addDays(3)]);
            $this->fail('A session schedule must not change after attendance has been recorded.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_live_session_details_locked_after_attendance', $exception->getMessage());
        }

        $session->refresh();
        $session->update([
            'recording_url' => 'https://meet.example.test/replay',
            'status' => StoreCourseLiveSession::STATUS_COMPLETED,
        ]);
        $this->assertSame(StoreCourseLiveSession::STATUS_COMPLETED, $session->fresh()->status);
        $this->assertSame('https://meet.example.test/replay', $session->fresh()->recording_url);

        try {
            $session->update(['status' => StoreCourseLiveSession::STATUS_CANCELLED]);
            $this->fail('A completed attended session must not be retroactively cancelled.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_live_session_status_transition_invalid_after_attendance', $exception->getMessage());
        }
    }

    public function test_live_session_creation_is_blocked_after_first_course_enrollment(): void
    {
        [$learner, $product, $course, $lesson] = $this->courseFixture('live-create-after-enrollment');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->post(route('admin.store.course.live-sessions.store', $product), [
                'lesson_id' => $lesson->id,
                'title' => 'جلسه جدید پس از ثبت‌نام',
                'description' => null,
                'starts_at' => now()->addDays(2)->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
                'ends_at' => now()->addDays(2)->addHour()->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
                'timezone' => 'Asia/Tehran',
                'meeting_url' => 'https://meet.example.test/new-room',
                'recording_url' => null,
                'capacity' => null,
            ])
            ->assertStatus(409);

        $this->assertSame(0, StoreCourseLiveSession::query()->where('course_id', $course->id)->count());
    }

    public function test_enrolled_live_session_schedule_is_frozen_but_meeting_link_can_be_updated(): void
    {
        [$learner, $product, $course, $lesson] = $this->courseFixture('live-schedule-after-enrollment');
        $startsAt = now()->addDays(2)->startOfMinute();
        $endsAt = $startsAt->copy()->addHour();
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'created_by' => $learner->id,
            'title' => 'جلسه تثبیت‌شده',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'timezone' => 'Asia/Tehran',
            'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
        ]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->put(route('admin.store.course.live-sessions.update', [$product, $session]), [
                'lesson_id' => $lesson->id,
                'title' => 'جلسه تثبیت‌شده',
                'description' => null,
                'starts_at' => $startsAt->copy()->addDay()->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
                'ends_at' => $endsAt->copy()->addDay()->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
                'timezone' => 'Asia/Tehran',
                'meeting_url' => null,
                'recording_url' => null,
                'capacity' => null,
                'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
            ])
            ->assertStatus(409);

        $this->actingAs($admin)
            ->put(route('admin.store.course.live-sessions.update', [$product, $session]), [
                'lesson_id' => $lesson->id,
                'title' => 'جلسه تثبیت‌شده',
                'description' => null,
                'starts_at' => $startsAt->copy()->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
                'ends_at' => $endsAt->copy()->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
                'timezone' => 'Asia/Tehran',
                'meeting_url' => 'https://meet.example.test/updated-room',
                'recording_url' => null,
                'capacity' => null,
                'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
            ])
            ->assertRedirect();

        $this->assertSame('https://meet.example.test/updated-room', $session->fresh()->meeting_url);
        $this->assertTrue($session->fresh()->starts_at->equalTo($startsAt));
    }

    public function test_cancelling_enrolled_live_session_requires_a_reason_and_no_attendance(): void
    {
        [$learner, $product, $course, $lesson] = $this->courseFixture('live-cancel-after-enrollment');
        $startsAt = now()->addDays(2)->startOfMinute();
        $endsAt = $startsAt->copy()->addHour();
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'created_by' => $learner->id,
            'title' => 'جلسه قابل لغو',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'timezone' => 'Asia/Tehran',
            'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
        ]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $payload = [
            'lesson_id' => $lesson->id,
            'title' => 'جلسه قابل لغو',
            'description' => null,
            'starts_at' => $startsAt->copy()->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
            'ends_at' => $endsAt->copy()->setTimezone('Asia/Tehran')->format('Y-m-d\TH:i'),
            'timezone' => 'Asia/Tehran',
            'meeting_url' => null,
            'recording_url' => null,
            'capacity' => null,
            'status' => StoreCourseLiveSession::STATUS_CANCELLED,
        ];

        $this->actingAs($admin)
            ->put(route('admin.store.course.live-sessions.update', [$product, $session]), $payload)
            ->assertSessionHasErrors('cancellation_reason');

        $this->actingAs($admin)
            ->put(route('admin.store.course.live-sessions.update', [$product, $session]), $payload + [
                'cancellation_reason' => 'لغو به دلیل شرایط اضطراری و عدم امکان برگزاری جلسه',
            ])
            ->assertRedirect();

        $this->assertSame(StoreCourseLiveSession::STATUS_CANCELLED, $session->fresh()->status);
        $this->assertDatabaseHas('farast_audit_events', [
            'event_type' => 'store.course.live_session_updated',
            'aggregate_type' => 'store_course_live_session',
            'aggregate_id' => $session->id,
        ]);
    }

    public function test_attendance_is_rejected_when_enrollment_expired_before_session(): void
    {
        [$user, , $course, $lesson, $enrollment] = $this->courseFixture();
        $enrollment->forceFill(['expires_at' => now()->subDay()])->saveQuietly();
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id, 'lesson_id' => $lesson->id,
            'title' => 'جلسه پس از انقضای دسترسی', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2),
            'timezone' => 'Asia/Tehran', 'status' => 'scheduled',
        ]);

        try {
            app(StoreCourseLiveSessionService::class)->markAttendance($session, $enrollment, 'present', $user->id);
            $this->fail('Expired enrollment must not receive session attendance.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('enrollment', $exception->errors());
        }

        $this->assertSame(0, StoreCourseLiveAttendance::query()->count());
    }

    public function test_cancelled_live_session_rejects_attendance_marking(): void
    {
        [$user, , $course, $lesson, $enrollment] = $this->courseFixture();
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id, 'lesson_id' => $lesson->id,
            'title' => 'جلسه لغوشده', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2),
            'timezone' => 'Asia/Tehran', 'status' => 'cancelled',
        ]);

        try {
            app(StoreCourseLiveSessionService::class)->markAttendance($session, $enrollment, 'present', $user->id);
            $this->fail('Cancelled sessions must reject attendance.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('session', $exception->errors());
        }

        $this->assertSame(0, StoreCourseLiveAttendance::query()->count());
    }

    public function test_enrolled_learner_sees_live_session_and_join_link_on_course_dashboard(): void
    {
        [$user, $product, $course, $lesson] = $this->courseFixture();
        $meetingUrl = 'https://meet.example.test/course-room';
        StoreCourseLiveSession::create([
            'course_id' => $course->id, 'lesson_id' => $lesson->id,
            'title' => 'کلاس آنلاین هفتگی', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2),
            'timezone' => 'Asia/Tehran', 'meeting_url' => $meetingUrl, 'status' => 'scheduled',
        ]);

        $this->actingAs($user)
            ->get(route('store.course.learn', $product))
            ->assertOk()
            ->assertSee('کلاس آنلاین هفتگی')
            ->assertSee($meetingUrl);
    }

    public function test_attendance_cannot_be_recorded_for_an_enrollment_from_another_course(): void
    {
        [$user, , $course, $lesson] = $this->courseFixture('live-a');
        [, , , , $otherEnrollment] = $this->courseFixture('live-b');
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id, 'lesson_id' => $lesson->id,
            'title' => 'جلسه آزمایشی', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2),
            'timezone' => 'Asia/Tehran', 'status' => 'scheduled',
        ]);

        try {
            app(StoreCourseLiveSessionService::class)->markAttendance($session, $otherEnrollment, 'present', $user->id);
            $this->fail('Cross-course attendance must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('enrollment', $exception->errors());
        }

        $this->assertSame(0, StoreCourseLiveAttendance::query()->count());
    }

    public function test_livekit_join_issues_a_token_only_for_an_active_enrolled_learner_inside_the_session_window(): void
    {
        [$learner, $product, $course, $lesson] = $this->courseFixture('live-join-authorized');
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id, 'lesson_id' => $lesson->id, 'created_by' => $learner->id,
            'title' => 'جلسه اتصال امن', 'starts_at' => now()->subMinutes(5),
            'ends_at' => now()->addMinutes(45), 'timezone' => 'Asia/Tehran',
            'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
        ]);

        $tokenService = \Mockery::mock(\App\Services\Live\LiveKitTokenService::class);
        $tokenService->shouldReceive('issue')->once()->withArgs(
            fn ($boundSession, $user, $canPublish): bool => (int) $boundSession->id === (int) $session->id
                && (int) $user->id === (int) $learner->id
                && $canPublish === false
        )->andReturn([
            'url' => 'wss://example.livekit.cloud', 'token' => 'opaque-short-lived-token',
            'room' => 'farast-course-live-'.$session->id,
            'expires_at' => now()->addMinutes(5)->toIso8601String(),
        ]);
        $this->app->instance(\App\Services\Live\LiveKitTokenService::class, $tokenService);

        $response = $this->actingAs($learner)
            ->postJson(route('store.course.live-sessions.join', [$product, $session]))
            ->assertOk()
            ->assertJson([
                'provider' => 'livekit', 'url' => 'wss://example.livekit.cloud',
                'token' => 'opaque-short-lived-token', 'room' => 'farast-course-live-'.$session->id,
            ]);

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
    }

    public function test_assigned_instructor_can_join_without_learner_enrollment_and_receives_moderator_grants(): void
    {
        [$learner, $product, $course, $lesson] = $this->courseFixture('live-instructor-join');
        $instructor = User::create([
            'name' => 'Assigned Instructor',
            'mobile' => '09123456783',
            'password' => 'secret',
        ]);
        StoreCourseInstructor::query()->create([
            'course_id' => $course->id,
            'user_id' => $instructor->id,
            'assigned_by' => $learner->id,
        ]);
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'created_by' => $learner->id,
            'title' => 'جلسه مدرس',
            'starts_at' => now()->subMinutes(5),
            'ends_at' => now()->addMinutes(45),
            'timezone' => 'Asia/Tehran',
            'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
        ]);

        $authorization = \Mockery::mock(AuthorizationService::class)->makePartial();
        $authorization->shouldReceive('hasActiveRole')
            ->once()
            ->with($instructor, 'course_instructor')
            ->andReturn(true);
        $authorization->shouldReceive('allows')
            ->once()
            ->with($instructor, 'courses.live.manage')
            ->andReturn(true);
        $this->app->instance(AuthorizationService::class, $authorization);

        $tokenService = \Mockery::mock(\App\Services\Live\LiveKitTokenService::class);
        $tokenService->shouldReceive('issue')
            ->once()
            ->withArgs(fn ($issuedSession, $issuedUser, $isInstructor): bool =>
                (int) $issuedSession->id === (int) $session->id
                && (int) $issuedUser->id === (int) $instructor->id
                && $isInstructor === true
            )
            ->andReturn([
                'url' => 'wss://example.livekit.cloud',
                'token' => 'opaque-instructor-token',
                'room' => 'farast-course-live-'.$session->id,
                'expires_at' => now()->addMinutes(5)->toIso8601String(),
            ]);
        $this->app->instance(\App\Services\Live\LiveKitTokenService::class, $tokenService);

        $this->actingAs($instructor)
            ->postJson(route('store.course.live-sessions.join', [$product, $session]))
            ->assertOk()
            ->assertJson([
                'provider' => 'livekit',
                'token' => 'opaque-instructor-token',
                'room' => 'farast-course-live-'.$session->id,
            ]);
    }

    public function test_course_assignment_without_approved_instructor_role_does_not_grant_moderator_access(): void
    {
        [$learner, $product, $course, $lesson] = $this->courseFixture('live-unapproved-instructor');
        $instructor = User::create([
            'name' => 'Unapproved Instructor',
            'mobile' => '09123456784',
            'password' => 'secret',
        ]);
        StoreCourseInstructor::query()->create([
            'course_id' => $course->id,
            'user_id' => $instructor->id,
            'assigned_by' => $learner->id,
        ]);
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'created_by' => $learner->id,
            'title' => 'جلسه مدرس تأییدنشده',
            'starts_at' => now()->subMinutes(5),
            'ends_at' => now()->addMinutes(45),
            'timezone' => 'Asia/Tehran',
            'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
        ]);

        $authorization = \Mockery::mock(AuthorizationService::class)->makePartial();
        $authorization->shouldReceive('hasActiveRole')
            ->once()
            ->with($instructor, 'course_instructor')
            ->andReturn(false);
        $authorization->shouldNotReceive('allows');
        $this->app->instance(AuthorizationService::class, $authorization);

        $tokenService = \Mockery::mock(\App\Services\Live\LiveKitTokenService::class);
        $tokenService->shouldNotReceive('issue');
        $this->app->instance(\App\Services\Live\LiveKitTokenService::class, $tokenService);

        $this->actingAs($instructor)
            ->postJson(route('store.course.live-sessions.join', [$product, $session]))
            ->assertForbidden();
    }

    public function test_livekit_join_fails_closed_with_service_unavailable_when_provider_is_disabled(): void
    {
        [$learner, $product, $course, $lesson] = $this->courseFixture('live-provider-disabled');
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'created_by' => $learner->id,
            'title' => 'جلسه با ارائه‌دهنده غیرفعال',
            'starts_at' => now()->subMinutes(5),
            'ends_at' => now()->addMinutes(45),
            'timezone' => 'Asia/Tehran',
            'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
        ]);
        config(['services.livekit.enabled' => false]);

        $this->actingAs($learner)
            ->postJson(route('store.course.live-sessions.join', [$product, $session]))
            ->assertStatus(503)
            ->assertJson(['message' => 'سرویس کلاس زنده در حال حاضر فعال نیست.']);
    }

    public function test_livekit_join_rejects_a_user_without_an_active_course_enrollment(): void
    {
        [$learner, $product, $course, $lesson, $enrollment] = $this->courseFixture('live-join-denied');
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id, 'lesson_id' => $lesson->id,
            'title' => 'جلسه بدون دسترسی', 'starts_at' => now()->subMinutes(5),
            'ends_at' => now()->addMinutes(45), 'timezone' => 'Asia/Tehran',
            'status' => StoreCourseLiveSession::STATUS_SCHEDULED,
        ]);

        StoreLibraryItem::query()->whereKey($enrollment->library_item_id)->update(['revoked_at' => now()]);

        $tokenService = \Mockery::mock(\App\Services\Live\LiveKitTokenService::class);
        $tokenService->shouldNotReceive('issue');
        $this->app->instance(\App\Services\Live\LiveKitTokenService::class, $tokenService);

        $this->actingAs($learner)
            ->postJson(route('store.course.live-sessions.join', [$product, $session]))
            ->assertForbidden();
    }
}
