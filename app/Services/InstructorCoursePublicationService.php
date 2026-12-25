<?php

namespace App\Services;

use App\Jobs\ReviewProductForPublication;
use App\Models\StoreCourseInstructor;
use App\Models\StoreProduct;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class InstructorCoursePublicationService
{
    public function submit(StoreProduct $product, User $instructor, ProductPublicationReadiness $readiness, AuthorizationService $authorization): StoreProduct
    {
        abort_unless(
            $authorization->hasActiveRole($instructor, 'course_instructor')
                && $authorization->allows($instructor, 'courses.manage_assigned'),
            403,
            'حساب مدرس یا مجوز مدیریت دوره فعال نیست.'
        );

        $instructorId = (int) $instructor->id;
        $productId = (int) $product->id;

        DB::transaction(function () use ($productId, $instructorId, $readiness): void {
            $lockedProduct = StoreProduct::query()->whereKey($productId)->lockForUpdate()->firstOrFail();
            abort_unless($lockedProduct->type === 'course', 404);
            abort_unless($lockedProduct->status === 'draft' && $lockedProduct->published_at === null, 409,
                'برای تغییر دوره منتشرشده، ابتدا باید مسیر بازبینی نسخهٔ جدید تعریف و تأیید شود؛ ارسال مجدد از این مسیر مجاز نیست.');

            $course = $lockedProduct->course()->lockForUpdate()->firstOrFail();
            $assignment = StoreCourseInstructor::query()
                ->where('course_id', $course->id)
                ->where('user_id', $instructorId)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->first();
            abort_unless($assignment, 403, 'مدرس در حال حاضر مسئول این دوره نیست.');

            $metadata = (array) ($lockedProduct->metadata ?? []);
            $workflow = (array) data_get($metadata, 'publication_workflow', []);
            $currentStatus = (string) ($workflow['status'] ?? 'draft');
            abort_if(in_array($currentStatus, ['queued', 'reviewing'], true), 409,
                'درخواست بررسی این دوره قبلاً ثبت شده و هنوز تعیین تکلیف نشده است.');
            abort_if(in_array($currentStatus, ['awaiting_admin_approval', 'awaiting_manual_approval'], true), 409,
                'این دوره در انتظار تصمیم مدیریت است و نباید درخواست بررسی موازی دریافت کند.');

            $blockers = $readiness->publicationBlockers($lockedProduct);
            if ($blockers !== []) {
                throw ValidationException::withMessages([
                    'publication' => 'پیش از ارسال برای بررسی، موارد زیر را تکمیل کنید: '.implode(' ', $blockers),
                ]);
            }

            $submittedAt = now()->toISOString();
            $workflow = array_replace($workflow, [
                'status' => 'queued',
                'submitted_by' => $instructorId,
                'submitted_at' => $submittedAt,
                'submission_source' => 'instructor_workspace',
                'publication_authorized' => false,
                'automated_publication' => false,
                'publication_blockers' => [],
                'last_error_code' => null,
            ]);
            $metadata['publication_workflow'] = $workflow;
            $lockedProduct->metadata = $metadata;
            $lockedProduct->save();

            app(AuditEventService::class)->record(
                'store.course.submitted_for_publication_review',
                $instructorId,
                null,
                'store_product',
                $productId,
                [
                    'course_id' => (int) $course->id,
                    'previous_workflow_status' => $currentStatus,
                    'workflow_status' => 'queued',
                    'submitted_at' => $submittedAt,
                ],
                'instructor_workspace'
            );
        }, 3);

        try {
            ReviewProductForPublication::dispatch($productId);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($productId, $instructorId): void {
                $lockedProduct = StoreProduct::query()->whereKey($productId)->lockForUpdate()->firstOrFail();
                $metadata = (array) ($lockedProduct->metadata ?? []);
                $workflow = (array) data_get($metadata, 'publication_workflow', []);
                if (($workflow['status'] ?? null) !== 'queued') {
                    return;
                }

                $workflow['status'] = 'awaiting_supervisor';
                $workflow['last_error_code'] = 'supervisor_dispatch_failed';
                $workflow['publication_authorized'] = false;
                $workflow['automated_publication'] = false;
                $metadata['publication_workflow'] = $workflow;
                $lockedProduct->metadata = $metadata;
                $lockedProduct->save();

                app(AuditEventService::class)->record(
                    'store.course.publication_review_dispatch_failed',
                    $instructorId,
                    null,
                    'store_product',
                    $productId,
                    ['error_code' => 'supervisor_dispatch_failed'],
                    'instructor_workspace'
                );
            }, 3);
        }

        return StoreProduct::query()->findOrFail($productId);
    }
}
