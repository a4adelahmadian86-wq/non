<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\StoreCourse;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreLibraryItem;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use LogicException;

class StoreCourseEnrollmentService
{
    public function grant(StoreLibraryItem $libraryItem, StoreProduct $product): ?StoreCourseEnrollment
    {
        if ($product->type !== 'course') {
            return null;
        }

        return DB::transaction(function () use ($libraryItem, $product): StoreCourseEnrollment {
            // Canonical lock order: Order -> LibraryItem -> OrderItem -> Payment -> Course -> Enrollment.
            $order = Order::query()->whereKey($libraryItem->order_id)->lockForUpdate()->first();
            $lockedLibraryItem = StoreLibraryItem::query()->whereKey($libraryItem->id)->lockForUpdate()->firstOrFail();

            if (
                ! $order
                || (int) $lockedLibraryItem->order_id !== (int) $order->id
                || (int) $lockedLibraryItem->product_id !== (int) $product->id
                || ! $lockedLibraryItem->user_id
                || $lockedLibraryItem->revoked_at !== null
            ) {
                throw new RuntimeException('مجوز کتابخانه برای اعطای دسترسی دوره معتبر یا فعال نیست.');
            }

            if (
                (int) $order->user_id !== (int) $lockedLibraryItem->user_id
                || ! $order->isPaid()
                || data_get($order->pricing_snapshot, 'kind') !== 'store'
                || (int) $order->total_rials < 0
            ) {
                throw new RuntimeException('دسترسی دوره فقط پس از تسویه معتبر همان سفارش قابل اعطا است.');
            }

            $orderItems = StoreOrderItem::query()
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $orderItemsTotal = (int) $orderItems->sum(
                fn (StoreOrderItem $item): int => (int) $item->total_rials + (int) $item->tax_rials,
            );
            if ($orderItems->isEmpty() || $orderItemsTotal !== (int) $order->total_rials) {
                throw new RuntimeException('جمع اقلام سفارش با مبلغ نهایی سفارش مطابقت ندارد.');
            }

            $matchingOrderItems = $orderItems
                ->filter(fn (StoreOrderItem $item): bool =>
                    (int) $item->product_id === (int) $product->id
                    && (! $lockedLibraryItem->order_item_id || (int) $item->id === (int) $lockedLibraryItem->order_item_id)
                )
                ->values();

            if ($matchingOrderItems->count() !== 1 || (int) $matchingOrderItems->first()->quantity < 1) {
                throw new RuntimeException('قلم سفارش با محصول دوره و مجوز کتابخانه مطابقت ندارد.');
            }

            $orderItem = $matchingOrderItems->first();
            if ((int) $lockedLibraryItem->order_item_id !== (int) $orderItem->id) {
                // Legacy items can be backfilled only when the product line is unambiguous.
                $lockedLibraryItem->forceFill(['order_item_id' => $orderItem->id])->save();
            }

            $payments = Payment::query()
                ->where('order_id', $order->id)
                ->where('status', 'paid')
                ->whereNotNull('paid_at')
                ->lockForUpdate()
                ->get();

            if ($payments->isEmpty() || (int) $payments->sum('amount_rials') !== (int) $order->total_rials) {
                throw new RuntimeException('سوابق پرداخت موفق با مبلغ نهایی سفارش تطبیق ندارد؛ دسترسی دوره اعطا نشد.');
            }

            $course = StoreCourse::query()->where('product_id', $product->id)->lockForUpdate()->first();
            if (! $course) {
                throw new RuntimeException('ساختار دوره برای تحویل دسترسی آماده نیست.');
            }

            $existing = StoreCourseEnrollment::query()
                ->where('library_item_id', $lockedLibraryItem->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if (
                    (int) $existing->course_id !== (int) $course->id
                    || (int) $existing->product_id !== (int) $product->id
                    || (int) $existing->user_id !== (int) $lockedLibraryItem->user_id
                ) {
                    throw new RuntimeException('ثبت‌نام موجود با مجوز کتابخانه و محصول دوره سازگار نیست.');
                }

                return $existing;
            }

            $startsAt = $lockedLibraryItem->granted_at ?? now();
            $expiresAt = $course->access_duration_days
                ? $startsAt->copy()->addDays((int) $course->access_duration_days)
                : null;

            return StoreCourseEnrollment::create([
                'course_id' => $course->id,
                'product_id' => $product->id,
                'user_id' => $lockedLibraryItem->user_id,
                'library_item_id' => $lockedLibraryItem->id,
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
            ]);
        }, 3);
    }
    /**
     * Resolve and lock the canonical enrollment for a learner mutation.
     *
     * Must be called inside the same transaction that performs the mutation.
     * activeEnrollmentFor() revalidates the paid order and locks Order ->
     * LibraryItem -> OrderItem -> Payment -> Course -> Enrollment. Those locks
     * remain held by the caller's transaction, preventing a concurrent
     * entitlement revocation from racing a write.
     */
    public function lockActiveEnrollmentFor(User $user, StoreProduct $product): ?StoreCourseEnrollment
    {
        $this->assertMutationTransaction();

        return $this->resolveAndLockActiveEnrollment($user, $product);
    }

    /**
     * Re-resolve an enrollment passed from a prior read and lock its current
     * entitlement inside the caller's mutation transaction.
     */
    public function lockActiveEnrollment(StoreCourseEnrollment $enrollment): ?StoreCourseEnrollment
    {
        $this->assertMutationTransaction();

        $user = User::query()->find($enrollment->user_id);
        $product = StoreProduct::query()->find($enrollment->product_id);

        if (! $user || ! $product) {
            return null;
        }

        return $this->resolveAndLockActiveEnrollment($user, $product, (int) $enrollment->id);
    }

    private function resolveAndLockActiveEnrollment(
        User $user,
        StoreProduct $product,
        ?int $expectedEnrollmentId = null
    ): ?StoreCourseEnrollment {
        $active = $this->activeEnrollmentFor($user, $product);

        if (! $active || ($expectedEnrollmentId !== null && (int) $active->id !== $expectedEnrollmentId)) {
            return null;
        }

        $locked = StoreCourseEnrollment::query()
            ->whereKey($active->id)
            ->lockForUpdate()
            ->first();

        if (
            ! $locked
            || ($locked->starts_at && $locked->starts_at->isFuture())
            || ($locked->expires_at && ! $locked->expires_at->isFuture())
        ) {
            return null;
        }

        return $locked;
    }

    private function assertMutationTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('course_entitlement_lock_requires_transaction');
        }
    }

    /**
     * Resolve the user's canonical, currently active enrollment for a course.
     * The same entitlement validation and enrollment issuance path is used by
     * the learner area and course discussions; no parallel purchase check is introduced.
     */
    public function activeEnrollmentFor(User $user, StoreProduct $product): ?StoreCourseEnrollment
    {
        if ($product->type !== 'course') {
            return null;
        }

        $libraryItems = StoreLibraryItem::query()
            ->where('user_id', $user->id)
            ->where('product_id', $product->id)
            ->whereNull('revoked_at')
            ->orderByDesc('granted_at')
            ->get();

        foreach ($libraryItems as $libraryItem) {
            try {
                $enrollment = $this->grant($libraryItem, $product);
            } catch (RuntimeException $exception) {
                report($exception);

                continue;
            }

            if (
                $enrollment
                && (int) $enrollment->user_id === (int) $user->id
                && (! $enrollment->starts_at || $enrollment->starts_at->lte(now()))
                && (! $enrollment->expires_at || $enrollment->expires_at->isFuture())
            ) {
                return $enrollment;
            }
        }

        return null;
    }

}
