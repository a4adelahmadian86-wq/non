<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseCertificate;
use App\Models\StoreProduct;
use App\Services\StoreCourseCertificateService;
use App\Services\StoreCourseEnrollmentService;
use App\Services\AuthorizationService;
use Illuminate\Http\Request;

class StoreCourseCertificateController extends Controller
{
    public function request(Request $request, StoreProduct $product, StoreCourseCertificateService $certificates)
    {
        abort_unless($product->type === 'course' && $product->course, 404);

        $enrollment = app(StoreCourseEnrollmentService::class)
            ->activeEnrollmentFor($request->user(), $product);

        abort_if(! $enrollment, 403, 'ثبت‌نام معتبر و فعال برای این دوره پیدا نشد.');

        $certificate = $certificates->request($enrollment);
        $event = match ($certificate->status) {
            StoreCourseCertificate::STATUS_ISSUED => 'store.course.certificate_issued',
            StoreCourseCertificate::STATUS_PENDING_APPROVAL => 'store.course.certificate_requested',
            default => 'store.course.certificate_request_blocked_by_revocation',
        };
        app(\App\Services\AuditEventService::class)->record(
            $event,
            $request->user()->id,
            null,
            'store_course_certificate',
            $certificate->id,
            ['course_id' => $certificate->course_id, 'status' => $certificate->status],
            'learner_portal'
        );

        return redirect()->route('store.course.learn', $product)->with(
            'status',
            match ($certificate->status) {
                StoreCourseCertificate::STATUS_PENDING_APPROVAL => 'شرایط آموزشی احراز شد؛ گواهی پس از تأیید مدرس صادر می‌شود.',
                StoreCourseCertificate::STATUS_REVOKED => 'گواهی قبلی این ثبت‌نام باطل شده است؛ برای صدور مجدد با پشتیبانی آموزشی تماس بگیرید.',
                default => 'گواهی پایان دوره صادر شد و صفحه استعلام آن در دسترس است.',
            }
        );
    }

    public function pending(Request $request, StoreProduct $product, AuthorizationService $authorization)
    {
        $this->assertCourseInstructorOrAdmin($request, $product, $authorization);
        $course = $product->course;
        $certificates = StoreCourseCertificate::query()
            ->where('course_id', $course->id)
            ->where('status', StoreCourseCertificate::STATUS_PENDING_APPROVAL)
            ->with(['user', 'enrollment'])
            ->orderBy('created_at')
            ->paginate(25);
        $issuedCertificates = $request->routeIs('admin.*')
            ? StoreCourseCertificate::query()
                ->where('course_id', $course->id)
                ->where('status', StoreCourseCertificate::STATUS_ISSUED)
                ->with(['user', 'revoker'])
                ->orderByDesc('issued_at')
                ->paginate(25, ['*'], 'issued_page')
            : collect();
        $revokedCertificates = $request->routeIs('admin.*')
            ? StoreCourseCertificate::query()
                ->where('course_id', $course->id)
                ->where('status', StoreCourseCertificate::STATUS_REVOKED)
                ->with(['user', 'revoker'])
                ->orderByDesc('revoked_at')
                ->paginate(25, ['*'], 'revoked_page')
            : collect();
        $routePrefix = $request->routeIs('instructor.*') ? 'instructor' : 'admin';

        return view('instructor.courses.certificates', compact('product', 'course', 'certificates', 'issuedCertificates', 'revokedCertificates', 'routePrefix'));
    }

    public function approve(
        Request $request,
        StoreProduct $product,
        StoreCourseCertificate $certificate,
        StoreCourseCertificateService $certificates,
        AuthorizationService $authorization,
    ) {
        $this->assertCourseInstructorOrAdmin($request, $product, $authorization);
        abort_unless((int) $certificate->course_id === (int) $product->course->id, 404);

        $issued = $certificates->approveAfterInstructorReview($certificate, (int) $request->user()->id);
        app(\App\Services\AuditEventService::class)->record(
            'store.course.certificate_approved_by_instructor',
            $request->user()->id,
            null,
            'store_course_certificate',
            $issued->id,
            ['course_id' => $issued->course_id, 'learner_id' => $issued->user_id],
            'instructor_workspace'
        );

        return back()->with('status', 'گواهی پس از بررسی مدرس تأیید و صادر شد.');
    }

    public function revoke(
        Request $request,
        StoreProduct $product,
        StoreCourseCertificate $certificate,
        StoreCourseCertificateService $certificates,
        AuthorizationService $authorization,
    ) {
        abort_unless($product->type === 'course' && $product->course, 404);
        abort_unless(
            $request->user()?->isAdmin() || $authorization->allows($request->user(), 'store.manage'),
            403
        );
        abort_unless((int) $certificate->course_id === (int) $product->course->id, 404);

        $data = $request->validate([
            'reason' => 'required|string|min:1|max:500',
        ]);

        $revoked = $certificates->revoke($certificate, (int) $request->user()->id, $data['reason']);
        app(\App\Services\AuditEventService::class)->record(
            'store.course.certificate_revoked',
            $request->user()->id,
            null,
            'store_course_certificate',
            $revoked->id,
            [
                'course_id' => $revoked->course_id,
                'learner_id' => $revoked->user_id,
                'certificate_number' => $revoked->certificate_number,
                'reason' => $revoked->revocation_reason,
            ],
            'admin_console'
        );

        return back()->with('status', 'گواهی با ثبت دلیل و سابقه مدیریتی باطل شد.');
    }

    private function assertCourseInstructorOrAdmin(Request $request, StoreProduct $product, AuthorizationService $authorization): void
    {
        abort_unless($product->type === 'course' && $product->course, 404);
        if ($request->user()?->isAdmin() || $authorization->allows($request->user(), 'store.manage')) {
            return;
        }

        abort_unless($authorization->allows($request->user(), 'courses.certificates.approve'), 403);
        abort_unless(
            $product->course()
                ->whereHas('instructors', fn ($query) => $query->where('users.id', $request->user()->id))
                ->exists(),
            403
        );
    }

    public function verify(string $verification_code)
    {
        $certificate = StoreCourseCertificate::query()
            ->where('verification_code', $verification_code)
            ->first();

        return view('store.course-certificate-verify', compact('certificate'));
    }
}
