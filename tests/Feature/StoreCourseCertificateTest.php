<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\StoreCategory;
use App\Models\StoreCourse;
use App\Models\StoreCourseAssessment;
use App\Models\StoreCourseAssessmentAttempt;
use App\Models\StoreCourseCertificate;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLessonProgress;
use App\Models\StoreCourseLiveAttendance;
use App\Models\StoreCourseLiveSession;
use App\Models\StoreCourseSection;
use App\Models\StoreLibraryItem;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Models\User;
use App\Services\StoreCourseCertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StoreCourseCertificateTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $suffix = 'certificate'): array
    {
        $user = User::create(['name' => 'Certificate Learner', 'mobile' => $suffix === 'certificate' ? '09123456890' : '09123456891', 'password' => 'secret']);
        $category = StoreCategory::create(['name' => 'Certificates '.$suffix, 'slug' => $suffix.'-certificates', 'is_active' => true]);
        $product = StoreProduct::create([
            'category_id' => $category->id, 'title' => 'Certificate Course '.$suffix, 'slug' => $suffix.'-course',
            'sku' => strtoupper($suffix), 'type' => 'course', 'price_rials' => 0,
            'status' => 'published', 'published_at' => now()->subMinute(),
        ]);
        $course = StoreCourse::create([
            'product_id' => $product->id, 'level' => 'beginner', 'language' => 'fa',
            'certificate_enabled' => true, 'certificate_min_completion_percent' => 100,
            'certificate_min_attendance_percent' => 0, 'certificate_requires_instructor_approval' => false,
        ]);
        $section = StoreCourseSection::create(['course_id' => $course->id, 'title' => 'Certificate section', 'sort_order' => 1]);
        $lesson = StoreCourseLesson::create([
            'section_id' => $section->id, 'title' => 'Certificate lesson', 'slug' => $suffix.'-lesson',
            'lesson_type' => 'article', 'is_published' => true, 'sort_order' => 1,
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
            'status' => 'paid', 'transaction_id' => 'CERT-'.$suffix,
            'idempotency_key' => 'cert-'.$suffix, 'paid_at' => now(),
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

    private function completeLesson(StoreCourseEnrollment $enrollment, StoreCourseLesson $lesson): void
    {
        StoreCourseLessonProgress::create([
            'enrollment_id' => $enrollment->id, 'lesson_id' => $lesson->id,
            'last_position_seconds' => 0, 'completed_at' => now(),
        ]);
    }

    public function test_certificate_is_issued_once_and_publicly_verifiable_after_completion(): void
    {
        [$user, , $course, $lesson, $enrollment] = $this->fixture();
        $this->completeLesson($enrollment, $lesson);

        $service = app(StoreCourseCertificateService::class);
        $certificate = $service->request($enrollment);
        $again = $service->request($enrollment);

        $this->assertSame($certificate->id, $again->id);
        $this->assertDatabaseHas('farast_audit_events', [
            'event_type' => 'store.course.certificate_request_repeated',
            'aggregate_type' => 'store_course_certificate',
            'aggregate_id' => $certificate->id,
        ]);
        $this->assertSame(StoreCourseCertificate::STATUS_ISSUED, $certificate->status);
        $this->assertStringStartsWith('FARAST-', $certificate->certificate_number);
        $this->assertSame(64, strlen($certificate->verification_code));
        $this->assertSame($user->name, $certificate->issued_to_name);
        $this->assertDatabaseHas('farast_audit_events', [
            'event_type' => 'store.course.certificate_issued',
            'aggregate_type' => 'store_course_certificate',
            'aggregate_id' => $certificate->id,
        ]);

        $this->get(route('store.course.certificate.verify', $certificate->verification_code))
            ->assertOk()
            ->assertSee('گواهی معتبر است')
            ->assertSee($course->product->title)
            ->assertSee($user->name);
    }

    public function test_drip_released_lessons_still_count_toward_certificate_completion(): void
    {
        [$user, , $course, $lesson, $enrollment] = $this->fixture('certificate-drip');
        $this->completeLesson($enrollment, $lesson);
        $course->update(['drip_enabled' => true]);
        StoreCourseLesson::create([
            'section_id' => $lesson->section_id, 'title' => 'Later lesson', 'slug' => 'certificate-drip-later',
            'lesson_type' => 'article', 'is_published' => true, 'drip_after_days' => 30, 'sort_order' => 2,
        ]);

        try {
            app(StoreCourseCertificateService::class)->request($enrollment);
            $this->fail('A future drip lesson must count toward certificate completion.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('certificate', $exception->errors());
        }

        $this->assertSame(0, StoreCourseCertificate::query()->count());
    }

    public function test_learner_can_request_and_see_issued_certificate_from_course_dashboard(): void
    {
        [$user, $product, , $lesson, $enrollment] = $this->fixture('certificate-route');
        $this->completeLesson($enrollment, $lesson);

        $this->actingAs($user)
            ->post(route('store.course.certificate.request', $product))
            ->assertRedirect(route('store.course.learn', $product))
            ->assertSessionHas('status');

        $this->get(route('store.course.learn', $product))
            ->assertOk()
            ->assertSee('گواهی شما صادر شده است')
            ->assertSee('استعلام گواهی');
        $this->assertDatabaseHas('store_course_certificates', [
            'enrollment_id' => $enrollment->id,
            'status' => StoreCourseCertificate::STATUS_ISSUED,
        ]);
    }

    public function test_required_assessment_must_be_passed_before_certificate_issue(): void
    {
        [$user, , $course, $lesson, $enrollment] = $this->fixture('certificate-assessment');
        $this->completeLesson($enrollment, $lesson);
        $assessment = StoreCourseAssessment::create([
            'course_id' => $course->id, 'title' => 'Final exam', 'pass_percentage' => 70,
            'is_published' => true, 'is_required_for_certificate' => true,
        ]);

        try {
            app(StoreCourseCertificateService::class)->request($enrollment);
            $this->fail('A required assessment without a passed attempt must block issuance.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('certificate', $exception->errors());
        }

        StoreCourseAssessmentAttempt::create([
            'assessment_id' => $assessment->id, 'enrollment_id' => $enrollment->id, 'user_id' => $user->id,
            'attempt_number' => 1, 'answers' => [], 'earned_points' => 8, 'total_points' => 10,
            'score_percentage' => 80, 'passed' => true, 'started_at' => now()->subMinutes(5),
            'submitted_at' => now(), 'review_status' => 'auto_graded',
        ]);

        $certificate = app(StoreCourseCertificateService::class)->request($enrollment);
        $this->assertSame(StoreCourseCertificate::STATUS_ISSUED, $certificate->status);
        $this->assertSame(80, $certificate->assessment_snapshot[0]['score_percentage']);
    }

    public function test_live_attendance_threshold_is_enforced(): void
    {
        [$user, , $course, $lesson, $enrollment] = $this->fixture('certificate-attendance');
        $this->completeLesson($enrollment, $lesson);
        $course->update(['certificate_min_attendance_percent' => 100]);
        $session = StoreCourseLiveSession::create([
            'course_id' => $course->id, 'lesson_id' => null, 'title' => 'Required live class',
            'starts_at' => now()->subHours(2), 'ends_at' => now()->subHour(),
            'timezone' => 'Asia/Tehran', 'status' => 'completed',
        ]);

        try {
            app(StoreCourseCertificateService::class)->request($enrollment);
            $this->fail('Missing attendance must block certificate issuance.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('certificate', $exception->errors());
        }

        StoreCourseLiveAttendance::create([
            'live_session_id' => $session->id, 'enrollment_id' => $enrollment->id,
            'user_id' => $user->id, 'status' => 'present', 'source' => 'manual',
            'duration_seconds' => 3600,
        ]);

        $certificate = app(StoreCourseCertificateService::class)->request($enrollment);
        $this->assertSame(100, $certificate->attendance_percent);
        $this->assertSame(StoreCourseCertificate::STATUS_ISSUED, $certificate->status);
    }

    public function test_issued_certificate_snapshot_cannot_be_changed_or_deleted(): void
    {
        [, , , $lesson, $enrollment] = $this->fixture('certificate-immutable');
        $this->completeLesson($enrollment, $lesson);
        $certificate = app(StoreCourseCertificateService::class)->request($enrollment);

        try {
            $certificate->update(['course_title' => 'Tampered title']);
            $this->fail('Issued certificate snapshots must be immutable.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_certificate_snapshot_is_immutable', $exception->getMessage());
        }

        try {
            $certificate->delete();
            $this->fail('Certificate history must not be deleted.');
        } catch (\LogicException $exception) {
            $this->assertSame('course_certificate_history_cannot_be_deleted', $exception->getMessage());
        }

        $this->assertDatabaseHas('store_course_certificates', ['id' => $certificate->id]);
    }

    public function test_authorized_store_manager_can_revoke_an_issued_certificate_and_public_verification_reflects_revocation(): void
    {
        [$user, $product, , $lesson, $enrollment] = $this->fixture('certificate-revocation');
        $this->completeLesson($enrollment, $lesson);
        $certificate = app(StoreCourseCertificateService::class)->request($enrollment);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->get(route('admin.store.course.certificates.pending', $product))
            ->assertOk()
            ->assertSee('گواهی‌های صادرشده و معتبر')
            ->assertSee($certificate->certificate_number);

        $this->actingAs($admin)
            ->post(route('admin.store.course.certificates.revoke', [$product, $certificate]), [
                'reason' => 'احراز تخلف مستند در فرایند صدور گواهی',
            ])
            ->assertRedirect()
            ->assertSessionHas('status');

        $revoked = $certificate->fresh();
        $this->assertSame(StoreCourseCertificate::STATUS_REVOKED, $revoked->status);
        $this->assertSame($admin->id, $revoked->revoked_by);
        $this->assertNotNull($revoked->revoked_at);
        $this->assertSame('احراز تخلف مستند در فرایند صدور گواهی', $revoked->revocation_reason);
        $this->assertDatabaseHas('farast_audit_events', [
            'event_type' => 'store.course.certificate_revoked',
            'aggregate_type' => 'store_course_certificate',
            'aggregate_id' => $certificate->id,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.store.course.certificates.pending', $product))
            ->assertOk()
            ->assertSee('گواهی‌های ابطال‌شده')
            ->assertSee('احراز تخلف مستند در فرایند صدور گواهی');

        $this->get(route('store.course.certificate.verify', $certificate->verification_code))
            ->assertOk()
            ->assertSee('گواهی ابطال‌شده')
            ->assertSee('باطل‌شده')
            ->assertDontSee('گواهی معتبر است');

        $sameCertificate = app(StoreCourseCertificateService::class)->request($enrollment);
        $this->assertSame($certificate->id, $sameCertificate->id);
        $this->assertSame(StoreCourseCertificate::STATUS_REVOKED, $sameCertificate->status);
    }

    public function test_instructor_approval_keeps_certificate_pending_without_public_code(): void
    {
        [$user, , $course, $lesson, $enrollment] = $this->fixture('certificate-approval');
        $this->completeLesson($enrollment, $lesson);
        $course->update(['certificate_requires_instructor_approval' => true]);

        $service = app(StoreCourseCertificateService::class);
        $pending = $service->request($enrollment);

        $this->assertSame(StoreCourseCertificate::STATUS_PENDING_APPROVAL, $pending->status);
        $this->assertNull($pending->verification_code);
        $this->assertNull($pending->issued_at);
        $this->assertDatabaseHas('farast_audit_events', [
            'event_type' => 'store.course.certificate_requested',
            'aggregate_type' => 'store_course_certificate',
            'aggregate_id' => $pending->id,
        ]);

        $issued = $service->approveAfterInstructorReview($pending, $user->id);
        $this->assertSame(StoreCourseCertificate::STATUS_ISSUED, $issued->status);
        $this->assertNotNull($issued->verification_code);
        $this->assertNotNull($issued->approved_at);
        $this->assertDatabaseHas('farast_audit_events', [
            'event_type' => 'store.course.certificate_approved_by_instructor',
            'aggregate_type' => 'store_course_certificate',
            'aggregate_id' => $issued->id,
        ]);
    }

    public function test_certificate_creation_rolls_back_when_audit_recording_fails(): void
    {
        [, , , $lesson, $enrollment] = $this->fixture('certificate-audit-rollback');
        $this->completeLesson($enrollment, $lesson);

        $this->mock(\App\Services\AuditEventService::class, function ($mock): void {
            $mock->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit_unavailable'));
        });

        try {
            app(StoreCourseCertificateService::class)->request($enrollment);
            $this->fail('Certificate issuance must roll back when its audit record cannot be committed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('audit_unavailable', $exception->getMessage());
        }

        $this->assertDatabaseCount('store_course_certificates', 0);
    }

    public function test_certificate_approval_rolls_back_when_audit_recording_fails(): void
    {
        [, , $course, $lesson, $enrollment] = $this->fixture('certificate-approval-audit-rollback');
        $this->completeLesson($enrollment, $lesson);
        $course->update(['certificate_requires_instructor_approval' => true]);
        $service = app(StoreCourseCertificateService::class);
        $pending = $service->request($enrollment);

        $this->mock(\App\Services\AuditEventService::class, function ($mock): void {
            $mock->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit_unavailable'));
        });

        try {
            $service->approveAfterInstructorReview($pending, $enrollment->user_id);
            $this->fail('Certificate approval must roll back when its audit record cannot be committed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('audit_unavailable', $exception->getMessage());
        }

        $this->assertSame(StoreCourseCertificate::STATUS_PENDING_APPROVAL, $pending->fresh()->status);
        $this->assertNull($pending->fresh()->verification_code);
    }

    public function test_certificate_revocation_rolls_back_when_audit_recording_fails(): void
    {
        [, , , $lesson, $enrollment] = $this->fixture('certificate-revocation-audit-rollback');
        $this->completeLesson($enrollment, $lesson);
        $service = app(StoreCourseCertificateService::class);
        $certificate = $service->request($enrollment);

        $this->mock(\App\Services\AuditEventService::class, function ($mock): void {
            $mock->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit_unavailable'));
        });

        try {
            $service->revoke($certificate, $enrollment->user_id, 'دلیل آزمایشی معتبر');
            $this->fail('Certificate revocation must roll back when its audit record cannot be committed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('audit_unavailable', $exception->getMessage());
        }

        $this->assertSame(StoreCourseCertificate::STATUS_ISSUED, $certificate->fresh()->status);
        $this->assertNull($certificate->fresh()->revoked_at);
    }

    public function test_assessment_access_rejects_a_revoked_library_entitlement(): void
    {
        [$user, $product, $course, , $enrollment] = $this->fixture('assessment-revoked');
        $assessment = StoreCourseAssessment::create([
            'course_id' => $course->id,
            'title' => 'Published assessment',
            'pass_percentage' => 70,
            'is_published' => true,
        ]);
        StoreLibraryItem::query()->whereKey($enrollment->library_item_id)
            ->update(['revoked_at' => now()]);

        $this->actingAs($user)
            ->get(route('store.course.assessment.show', [$product, $assessment]))
            ->assertNotFound();
    }

    public function test_certificate_service_rejects_a_revoked_library_entitlement(): void
    {
        [, , , $lesson, $enrollment] = $this->fixture('certificate-revoked-entitlement');
        $this->completeLesson($enrollment, $lesson);

        StoreLibraryItem::query()->whereKey($enrollment->library_item_id)
            ->update(['revoked_at' => now()]);

        try {
            app(StoreCourseCertificateService::class)->request($enrollment);
            $this->fail('A revoked library entitlement must not issue a course certificate.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('certificate', $exception->errors());
        }

        $this->assertDatabaseCount('store_course_certificates', 0);
    }

    public function test_certificate_request_rejects_an_enrollment_that_has_not_started(): void
    {
        [$user, $product, , , $enrollment] = $this->fixture('certificate-future-start');
        DB::table('store_course_enrollments')->where('id', $enrollment->id)->update(['starts_at' => now()->addDay()]);

        $this->actingAs($user)
            ->post(route('store.course.certificate.request', $product))
            ->assertForbidden();

        $this->assertDatabaseCount('store_course_certificates', 0);
    }

}
