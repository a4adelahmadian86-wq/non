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
        return Schema::hasColumn('users', 'account_status');
    }

    public function suspend(User $actor, User $subject, string $reason): void
    {
        $this->assertManageable($actor, $subject);
        $this->update($subject, ['account_status' => 'suspended', 'is_blocked' => true, 'suspended_at' => now(), 'status_reason' => $this->clip($reason)]);
        $this->auditGovernance('account.suspended', $actor, 'user', $subject->id, ['reason' => $reason]);
    }

    /** بازگرداندن حساب تعلیق‌شده یا در انتظار حذف به حالت فعال. */
    public function reinstate(User $actor, User $subject): void
    {
        abort_unless($actor->isAdmin(), 403);
        if (! in_array($this->status($subject), ['suspended', 'pending_deletion', 'deleted_offline'], true)) {
            throw ValidationException::withMessages(['mobile' => 'این حساب نیاز به بازیابی ندارد.']);
        }

        $this->update($subject, [
            'account_status' => 'active', 'is_blocked' => false, 'suspended_at' => null,
            'deletion_requested_at' => null, 'deletion_effective_at' => null, 'status_reason' => null, 'deletion_hold_reason' => null,
        ]);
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
        // حذف آغازشده توسط مدیر فوراً دسترسی را می‌بندد؛ درخواست خود کاربر تا پایان مهلت قابل لغو با ورود است.
        if ($actor->id !== $subject->id) {
            $values['is_blocked'] = true;
        }

        $this->update($subject, $values);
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

        $this->update($subject, [
            'account_status' => 'active', 'is_blocked' => false,
            'deletion_requested_at' => null, 'deletion_effective_at' => null, 'status_reason' => null,
        ]);
        $this->auditGovernance('account.deletion_cancelled', $actor, 'user', $subject->id, []);
    }

    /** بدهی/تعهد باز: تا رفع، حذف نهایی انجام نمی‌شود (بخش ۲۰). */
    public function placeDeletionHold(User $admin, User $subject, string $reason): void
    {
        abort_unless($admin->isAdmin(), 403);
        $this->update($subject, ['deletion_hold_reason' => $this->clip($reason)]);
        $this->auditGovernance('account.deletion_hold_placed', $admin, 'user', $subject->id, ['reason' => $reason]);
    }

    public function releaseDeletionHold(User $admin, User $subject): void
    {
        abort_unless($admin->isAdmin(), 403);
        $this->update($subject, ['deletion_hold_reason' => null]);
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

        foreach ($ids as $id) {
            DB::table('users')->where('id', $id)->update(['account_status' => 'deleted_offline', 'is_blocked' => true, 'updated_at' => now()]);
            $this->auditGovernance('account.deleted_offline', null, 'user', (int) $id, []);
        }

        return $ids->count();
    }

    public function pendingDeletions(): \Illuminate\Support\Collection
    {
        if (! $this->ready()) {
            return collect();
        }

        return DB::table('users')->where('account_status', 'pending_deletion')->orderBy('deletion_effective_at')->limit(100)
            ->get(['id', 'name', 'mobile', 'deletion_effective_at', 'deletion_hold_reason']);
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
