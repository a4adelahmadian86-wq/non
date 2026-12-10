<?php

namespace App\Services\Concerns;

use App\Models\User;
use App\Services\AuditEventService;

trait RecordsGovernanceAudit
{
    /** ثبت ممیزی؛ خطای ثبت هرگز عملیات اصلی را مختل نمی‌کند اما گزارش می‌شود. */
    protected function auditGovernance(string $event, ?User $actor, string $aggregateType, ?int $aggregateId, array $meta = []): void
    {
        try {
            app(AuditEventService::class)->record($event, $actor?->id, null, $aggregateType, $aggregateId, $meta);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
