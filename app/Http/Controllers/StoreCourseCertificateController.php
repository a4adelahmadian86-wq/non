<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseCertificate;
use App\Models\StoreLibraryItem;
use App\Models\StoreProduct;
use App\Services\StoreCourseCertificateService;
use App\Services\StoreCourseEnrollmentService;
use Illuminate\Http\Request;
use RuntimeException;

class StoreCourseCertificateController extends Controller
{
    public function request(Request $request, StoreProduct $product, StoreCourseCertificateService $certificates)
    {
        abort_unless($product->type === 'course' && $product->course, 404);
        $items = StoreLibraryItem::query()
            ->where('user_id', $request->user()->id)
            ->where('product_id', $product->id)
            ->whereNull('revoked_at')
            ->orderByDesc('granted_at')
            ->get();

        foreach ($items as $item) {
            try {
                $enrollment = app(StoreCourseEnrollmentService::class)->grant($item, $product);
            } catch (RuntimeException $exception) {
                report($exception);
                continue;
            }

            if ($enrollment && (int) $enrollment->user_id === (int) $request->user()->id
                && (! $enrollment->expires_at || $enrollment->expires_at->isFuture())) {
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
        }

        abort(403, 'ثبت‌نام فعال برای این دوره پیدا نشد.');
    }

    public function verify(string $verification_code)
    {
        $certificate = StoreCourseCertificate::query()
            ->where('verification_code', $verification_code)
            ->first();

        return view('store.course-certificate-verify', compact('certificate'));
    }
}
