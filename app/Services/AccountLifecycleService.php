<?php

namespace App\Services;

use App\Models\User;
use App\Services\Concerns\RecordsGovernanceAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * چرخه حساب (D-10): فعال ← تعلیق‌شده ← در انتظار حذف ← حذف‌شده از محیط آنلاین، و بازیابی.
 * هیچ داده‌ای در این سرویس امحا نمی‌شود؛ «حذف‌شده از محیط آنلاین» فقط حساب را غیرفعال/مسدود نگه می‌دارد
 * تا امحا یا ناشناس‌سازی پس از تعیین مبنای قانونی (بخش ۱۸ و ۳۹ سند) انجام شود.
 */
class AccountLifecycleService
{
    use RecordsGovernanceAudit;

    public function ready(): bool
    {
        return Schema::hasColumn('users', 'account_status')
            && Schema::hasColumn('users', 'blocked_before_lifecycle');
    }

    public function suspend(User $actor, User $subject, string $reason): void
    {
        $this->assertManageable($actor, $subject);
        $this->beginLifecycle($subject, [
            'account_status' => 'suspended',
            'suspended_at' => now(),
            'status_reason' => $this->clip($reason),
        ], true);
        $this->auditGovernance('account.suspended', $actor, 'user', $subject->id, ['reason' => $reason]);
    }

    /** بازگرداندن حساب تعلیق‌شده یا در انتظار حذف به حالت فعال. */
    public function reinstate(User $actor, User $subject): void
    {
        abort_unless($actor->isAdmin(), 403);
        if (! in_array($this->status($subject), ['suspended', 'pending_deletion', 'deleted_offline'], true)) {
            throw ValidationException::withMessages(['mobile' => 'این حساب نیاز به بازیابی ندارد.']);
        }

        $this->restoreLifecycle($subject, [
            'account_status' => 'active',
            'suspended_at' => null,
            'deletion_requested_at' => null,
            'deletion_effective_at' => null,
            'status_reason' => null,
            'deletion_hold_reason' => null,
        ], ['suspended', 'pending_deletion', 'deleted_offline']);
        $this->auditGovernance('account.reinstated', $actor, 'user', $subject->id, []);
    }

    /** درخواست حذف توسط مدیر یا خود کاربر؛ تا پایان مهلت قابل بازیابی است. */
    public function requestDeletion(User $actor, User $subject, string $reason): void
    {
        if ($actor->id !== $subject->id) {
            $this->assertManageable($actor, $subject);
        } elseif ($subject->isAdmin()) {
            throw ValidationException::withMessages(['account' => 'حساب مدیر اصلی از این مسیر حذف نمی‌شود.']);
        }
        if ($this->status($subject) === 'pending_deletion') {
            throw ValidationException::withMessages(['account' => 'درخواست حذف قبلاً ثبت شده است.']);
        }

        $grace = max(1, (int) config('governance.deletion_grace_days', 30));
        $values = [
            'account_status' => 'pending_deletion', 'deletion_requested_at' => now(),
            'deletion_effective_at' => now()->addDays($grace), 'status_reason' => $this->clip($reason),
        ];
        // درخواست مدیر فوراً دسترسی را می‌بندد؛ درخواست خود کاربر تا پایان مهلت قابل لغو با ورود است.
        // وضعیت مسدودی قبلی جداگانه نگهداری می‌شود تا لغو/بازیابی، مسدودی امنیتی مستقل را پاک نکند.
        $this->beginLifecycle($subject, $values, $actor->id !== $subject->id);
        $this->auditGovernance('account.deletion_requested', $actor, 'user', $subject->id, ['by_self' => $actor->id === $subject->id, 'grace_days' => $grace]);
    }

    public function cancelDeletion(User $actor, User $subject): void
    {
        if ($actor->id !== $subject->id) {
            abort_unless($actor->isAdmin(), 403);
        }
        if ($this->status($subject) !== 'pending_deletion') {
            throw ValidationException::withMessages(['account' => 'درخواست حذفی در انتظار نیست.']);
        }

        $this->restoreLifecycle($subject, [
            'account_status' => 'active',
            'deletion_requested_at' => null,
            'deletion_effective_at' => null,
            'status_reason' => null,
            'deletion_hold_reason' => null,
        ], ['pending_deletion']);
        $this->auditGovernance('account.deletion_cancelled', $actor, 'user', $subject->id, []);
    }

    /** بدهی/تعهد باز: تا رفع، حذف نهایی انجام نمی‌شود (بخش ۲۰). */
    public function placeDeletionHold(User $admin, User $subject, string $reason): void
    {
        abort_unless($admin->isAdmin(), 403);
        $this->updatePendingDeletion($subject, ['deletion_hold_reason' => $this->clip($reason)]);
        $this->auditGovernance('account.deletion_hold_placed', $admin, 'user', $subject->id, ['reason' => $reason]);
    }

    public function releaseDeletionHold(User $admin, User $subject): void
    {
        abort_unless($admin->isAdmin(), 403);
        $this->updatePendingDeletion($subject, ['deletion_hold_reason' => null]);
        $this->auditGovernance('account.deletion_hold_released', $admin, 'user', $subject->id, []);
    }

    /** پایان مهلت: حساب از محیط آنلاین خارج (مسدود) می‌شود؛ داده امحا نمی‌شود. تعداد پردازش‌شده را برمی‌گرداند. */
    public function finalizeDue(): int
    {
        if (! $this->ready()) {
            return 0;
        }

        $ids = DB::table('users')->where('account_status', 'pending_deletion')
            ->whereNotNull('deletion_effective_at')->where('deletion_effective_at', '<=', now())
            ->whereNull('deletion_hold_reason')->where('role', '!=', User::ROLE_ADMIN)->pluck('id');

        $processed = 0;
        foreach ($ids as $id) {
            // Re-check eligibility in the UPDATE itself: a stale candidate
            // must not overwrite a concurrent reinstatement or deletion hold.
            $updated = DB::table('users')
                ->where('id', $id)
                ->where('account_status', 'pending_deletion')
                ->whereNotNull('deletion_effective_at')
                ->where('deletion_effective_at', '<=', now())
                ->whereNull('deletion_hold_reason')
                ->where('role', '!=', User::ROLE_ADMIN)
                ->update(['account_status' => 'deleted_offline', 'is_blocked' => true, 'updated_at' => now()]);

            if ($updated === 1) {
                $processed++;
                $this->auditGovernance('account.deleted_offline', null, 'user', (int) $id, []);
            }
        }

        return $processed;
    }

    public function pendingDeletions(): \Illuminate\Support\Collection
    {
        if (! $this->ready()) {
            return collect();
        }

        return DB::table('users')->where('account_status', 'pending_deletion')->orderBy('deletion_effective_at')->limit(100)
            ->get(['id', 'name', 'mobile', 'deletion_effective_at', 'deletion_hold_reason']);
    }

    /**
     * Start a lifecycle transition only from an active, unblocked account.
     * Preserve the previous block state so cancellation/reinstatement cannot
     * silently remove an independent security block.
     */
    private function beginLifecycle(User $user, array $values, bool $block): void
    {
        if (! $this->ready()) {
            abort(503, 'migration چرخه حساب اجرا نشده است.');
        }

        DB::transaction(function () use ($user, $values, $block): void {
            $current = DB::table('users')->where('id', $user->id)->lockForUpdate()->first(['account_status', 'is_blocked']);
            if (! $current) {
                abort(404);
            }
            if ((string) ($current->account_status ?: 'active') !== 'active' || (bool) $current->is_blocked) {
                throw ValidationException::withMessages(['account' => 'این حساب فعال و بدون مسدودی قبلی نیست؛ ابتدا وضعیت آن را جداگانه بررسی کنید.']);
            }

            $values['blocked_before_lifecycle'] = (bool) $current->is_blocked;
            if ($block) {
                $values['is_blocked'] = true;
            }
            $this->update($user, $values);
        });
    }

    /** Restore the exact block state that existed before the lifecycle transition. */
    private function restoreLifecycle(User $user, array $values, array $expectedStatuses): void
    {
        DB::transaction(function () use ($user, $values, $expectedStatuses): void {
            $current = DB::table('users')->where('id', $user->id)->lockForUpdate()->first(['account_status', 'is_blocked', 'blocked_before_lifecycle']);
            if (! $current) {
                abort(404);
            }
            if (! in_array((string) ($current->account_status ?: 'active'), $expectedStatuses, true)) {
                throw ValidationException::withMessages(['account' => 'وضعیت حساب هم‌زمان تغییر کرده است؛ صفحه را تازه‌سازی کنید.']);
            }

            $values['is_blocked'] = $current->blocked_before_lifecycle === null
                ? (bool) $current->is_blocked
                : (bool) $current->blocked_before_lifecycle;
            $values['blocked_before_lifecycle'] = null;
            $this->update($user, $values);
        });
    }

    private function status(User $user): string
    {
        return (string) (DB::table('users')->where('id', $user->id)->value('account_status') ?: 'active');
    }

    private function assertManageable(User $actor, User $subject): void
    {
        abort_unless($actor->isAdmin(), 403);
        if ($subject->id === $actor->id) {
            throw ValidationException::withMessages(['mobile' => 'این عملیات روی حساب خودتان مجاز نیست.']);
        }
        if ($subject->isAdmin()) {
            throw ValidationException::withMessages(['mobile' => 'حساب مدیر اصلی از این مسیر تغییر نمی‌کند.']);
        }
    }

    /** Update a deletion hold atomically with the pending-state check. */
    private function updatePendingDeletion(User $user, array $values): void
    {
        if (! $this->ready()) {
            abort(503, 'migration چرخه حساب اجرا نشده است.');
        }

        DB::transaction(function () use ($user, $values): void {
            $current = DB::table('users')->where('id', $user->id)->lockForUpdate()->first(['account_status']);
            if (! $current) {
                abort(404);
            }
            if ((string) $current->account_status !== 'pending_deletion') {
                throw ValidationException::withMessages(['account' => 'وضعیت حساب دیگر در انتظار حذف نیست؛ صفحه را تازه‌سازی کنید.']);
            }

            DB::table('users')->where('id', $user->id)->update($values + ['updated_at' => now()]);
        });
    }

    private function update(User $user, array $values): void
    {
        if (! $this->ready()) {
            abort(503, 'migration چرخه حساب اجرا نشده است.');
        }
        DB::table('users')->where('id', $user->id)->update($values + ['updated_at' => now()]);
    }

    private function clip(string $text): string
    {
        return mb_substr(trim($text), 0, 250);
    }
}
