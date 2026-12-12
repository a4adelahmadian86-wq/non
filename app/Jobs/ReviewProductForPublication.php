<?php

namespace App\Jobs;

use App\Models\StoreProduct;
use App\Models\User;
use App\Services\AuditEventService;
use App\Services\AuthorizationService;
use App\Services\ProductPublicationReadiness;
use App\Services\ProductSupervisorClient;
use App\Services\ProductSupervisorSnapshotBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReviewProductForPublication implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 180;
    public array $backoff = [45, 120];

    public function __construct(public int $productId)
    {
        $this->onQueue('product-supervisor');
    }

    public function handle(
        ProductSupervisorClient $supervisor,
        ProductSupervisorSnapshotBuilder $snapshotBuilder,
        ProductPublicationReadiness $readiness,
        AuthorizationService $authorization
    ): void {
        $product = StoreProduct::query()->find($this->productId);
        if (! $product) {
            return;
        }

        $workflow = (array) data_get($product->metadata, 'publication_workflow', []);
        if (! in_array($workflow['status'] ?? null, ['queued', 'awaiting_supervisor', 'retry_requested'], true)) {
            return;
        }

        $this->storeWorkflow($product, [
            'status' => 'reviewing',
            'last_attempt_at' => now()->toISOString(),
            'attempts' => ((int) ($workflow['attempts'] ?? 0)) + 1,
            'automated_publication' => false,
            'publication_authorized' => false,
        ]);
        $product->refresh();

        if (! $supervisor->configured()) {
            $this->storeWorkflow($product, [
                'status' => 'awaiting_supervisor',
                'last_error_code' => 'supervisor_not_configured',
                'publication_authorized' => false,
                'automated_publication' => false,
            ]);
            return;
        }

        $settings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $settings['enabled'] = true;
        $settings['mode'] = 'review_gate';
        $defaultChecks = [
            'content' => true,
            'pricing' => true,
            'seo' => true,
            'media' => true,
            'policy' => true,
            'course' => true,
        ];
        $configuredChecks = (array) ($settings['checks'] ?? []);
        $settings['checks'] = $configuredChecks === [] ? $defaultChecks : $configuredChecks;

        $snapshot = $snapshotBuilder->buildReviewSnapshot($product, $settings);
        if (($snapshot['checks'] ?? []) === []) {
            $this->storeWorkflow($product, [
                'status' => 'blocked',
                'last_error_code' => 'no_supervisor_checks_enabled',
                'publication_authorized' => false,
                'automated_publication' => false,
            ]);
            return;
        }
        $snapshotHash = $snapshotBuilder->fingerprint($snapshot);

        $review = $supervisor->review($snapshot);
        $review['snapshot_hash'] = $snapshotHash;
        $review['automated_publication'] = false;
        $review['publication_authorized'] = false;

        $product = StoreProduct::query()->findOrFail($this->productId);
        $freshSettings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $freshSettings['enabled'] = true;
        $freshSettings['mode'] = 'review_gate';
        $freshSettings['checks'] = $settings['checks'];
        $freshSnapshot = $snapshotBuilder->buildReviewSnapshot($product, $freshSettings);
        if (! hash_equals($snapshotHash, $snapshotBuilder->fingerprint($freshSnapshot))) {
            $this->storeWorkflow($product, [
                'status' => 'stale',
                'last_error_code' => 'product_changed_during_supervisor_review',
                'review_id' => $review['review_id'] ?? null,
                'publication_authorized' => false,
                'automated_publication' => false,
            ]);
            return;
        }

        $verdict = (string) ($review['verdict'] ?? 'blocked');

        DB::transaction(function () use ($product, $review, $verdict, $snapshotHash, $snapshotBuilder, $readiness, $authorization) {
            $locked = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            // Lock the reviewed data and verify the snapshot again under the
            // product lock immediately before any publication state transition.
            if ($locked->type === 'course') {
                $course = $locked->course()->lockForUpdate()->first();
                if ($course) {
                    $sectionIds = \App\Models\StoreCourseSection::query()
                        ->where('course_id', $course->id)
                        ->lockForUpdate()
                        ->pluck('id')
                        ->all();
                    if ($sectionIds) {
                        \App\Models\StoreCourseLesson::query()
                            ->whereIn('section_id', $sectionIds)
                            ->lockForUpdate()
                            ->get(['id']);
                    }
                }
            }
            $locked->files()->lockForUpdate()->get(['id']);
            \App\Models\StoreProductDocument::query()->where('product_id', $locked->id)->lockForUpdate()->get(['id']);
            $locked->images()->lockForUpdate()->get(['id']);
            $locked->previews()->lockForUpdate()->get(['id']);
            $locked->faqs()->lockForUpdate()->get(['id']);
            $locked->audiences()->lockForUpdate()->get(['id']);

            $freshSettings = (array) data_get($locked->metadata, 'ai_supervisor', []);
            $freshSettings['enabled'] = true;
            $freshSettings['mode'] = 'review_gate';
            $freshSnapshot = $snapshotBuilder->buildReviewSnapshot($locked, $freshSettings);
            if (! hash_equals($snapshotHash, $snapshotBuilder->fingerprint($freshSnapshot))) {
                $metadata = (array) ($locked->metadata ?? []);
                $supervisorMeta = (array) data_get($metadata, 'ai_supervisor', []);
                $supervisorMeta['last_review'] = $review;
                $supervisorMeta['last_reviewed_at'] = now()->toISOString();
                $metadata['ai_supervisor'] = $supervisorMeta;

                $workflow = (array) data_get($metadata, 'publication_workflow', []);
                $workflow['status'] = 'stale';
                $workflow['review_id'] = (string) ($review['review_id'] ?? '');
                $workflow['last_error_code'] = 'product_changed_before_supervisor_result_commit';
                $workflow['stale_at'] = now()->toISOString();
                $workflow['publication_authorized'] = false;
                $workflow['automated_publication'] = false;
                $metadata['publication_workflow'] = $workflow;
                $locked->metadata = $metadata;
                $locked->save();

                app(AuditEventService::class)->record(
                    'store.product.publication_supervisor_result_stale',
                    null,
                    null,
                    'store_product',
                    $locked->id,
                    ['review_id' => $workflow['review_id'], 'snapshot_hash' => $snapshotHash],
                    'system'
                );

                return;
            }

            $blockers = $readiness->publicationBlockers($locked);
            $manualBlockers = $readiness->publicationBlockers($locked, true);
            $structuralOnlyManualApproval = $blockers !== [] && $manualBlockers === [];
            $submitterId = (int) data_get($locked->metadata, 'publication_workflow.submitted_by', 0);
            $submitter = $submitterId > 0 ? User::query()->find($submitterId) : null;

            if ($blockers !== []) {
                $status = $structuralOnlyManualApproval ? 'awaiting_manual_approval' : 'blocked';
            } elseif ($verdict === 'approved') {
                $status = $submitter && $authorization->allows($submitter, 'store.products.publish')
                    ? 'published'
                    : 'awaiting_admin_approval';
            } else {
                // Any rejection or requested change requires an explicit human decision.
                $status = 'awaiting_manual_approval';
            }

            $metadata = (array) ($locked->metadata ?? []);
            $supervisorMeta = (array) data_get($metadata, 'ai_supervisor', []);
            $supervisorMeta['last_review'] = $review;
            $supervisorMeta['last_reviewed_at'] = now()->toISOString();
            $metadata['ai_supervisor'] = $supervisorMeta;

            $workflow = (array) data_get($metadata, 'publication_workflow', []);
            $workflow['status'] = $status;
            $workflow['ai_verdict'] = $verdict;
            $workflow['review_id'] = (string) ($review['review_id'] ?? '');
            $workflow['review_score'] = (int) ($review['score'] ?? 0);
            $workflow['review_summary'] = mb_substr((string) ($review['summary'] ?? ''), 0, 700);
            $workflow['review_findings'] = array_slice((array) ($review['findings'] ?? []), 0, 12);
            $workflow['reviewed_at'] = now()->toISOString();
            $workflow['publication_blockers'] = $blockers;
            $workflow['manual_structural_scan_override_available'] = $structuralOnlyManualApproval;
            $workflow['publication_authorized'] = false;
            $workflow['automated_publication'] = false;
            $workflow['last_error_code'] = null;

            if ($status === 'published') {
                $locked->status = 'published';
                $locked->published_at = now();
                $workflow['published_by'] = $submitterId;
                $workflow['published_at'] = now()->toISOString();
                $workflow['publication_authorized'] = true;
            } else {
                $locked->status = 'draft';
                $locked->published_at = null;
            }

            $metadata['publication_workflow'] = $workflow;
            $locked->metadata = $metadata;
            $locked->save();

            app(AuditEventService::class)->record(
                'store.product.publication_supervisor_completed',
                null,
                null,
                'store_product',
                $locked->id,
                [
                    'review_id' => $workflow['review_id'],
                    'verdict' => $verdict,
                    'workflow_status' => $status,
                    'publication_authorized' => $workflow['publication_authorized'],
                    'publication_blockers' => $blockers,
                    'manual_structural_scan_override_available' => $structuralOnlyManualApproval,
                ],
                'system'
            );
        }, 3);
    }

    public function failed(Throwable $exception): void
    {
        $product = StoreProduct::query()->find($this->productId);
        if (! $product) {
            return;
        }

        Log::warning('Product publication supervisor job failed', [
            'product_id' => $this->productId,
            'exception' => class_basename($exception),
        ]);
        $this->storeWorkflow($product, [
            'status' => 'awaiting_supervisor',
            'last_error_code' => 'supervisor_review_failed',
            'last_attempt_at' => now()->toISOString(),
            'automated_publication' => false,
            'publication_authorized' => false,
        ]);
    }

    private function storeWorkflow(StoreProduct $product, array $updates): void
    {
        DB::transaction(function () use ($product, $updates) {
            $locked = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $metadata = (array) ($locked->metadata ?? []);
            $workflow = (array) data_get($metadata, 'publication_workflow', []);
            $metadata['publication_workflow'] = array_replace($workflow, $updates);
            $locked->update(['metadata' => $metadata]);
        }, 3);
    }
}
