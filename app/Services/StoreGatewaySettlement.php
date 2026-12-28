<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class StoreGatewaySettlement
{
    public function __construct(
        private StoreOrderDelivery $delivery,
        private StoreCouponRedemptionService $coupons,
        private WorkflowEngine $workflows,
    ) {}

    /**
     * Capture only a server-verified payment. Commit before delivery so that an
     * unavailable file or a failed enrollment cannot erase money already taken.
     */
    public function capture(Order $order, Payment $payment, string $authority, array $verification): void
    {
        if (! in_array($verification['code'] ?? null, [100, 101], true)) {
            throw new RuntimeException('پرداخت توسط درگاه تأیید نشد.');
        }

        DB::transaction(function () use ($order, $payment, $authority, $verification) {
            [$locked, $attempt] = $this->lockAndMatch($order, $payment, $authority);
            if ($locked->isPaid() && $attempt->status === 'paid') {
                return;
            }
            if (! in_array($locked->status, ['pending', 'gateway_pending'], true) || $attempt->status !== 'pending') {
                throw new RuntimeException('این تراکنش قبلاً تعیین تکلیف شده است.');
            }

            $reference = $verification['ref_id'] ?? null;
            $attempt->update([
                'status' => 'paid',
                'paid_at' => now(),
                'authority' => $authority,
                'store_recovery_at' => now()->addMinute(),
                'transaction_id' => filled($reference) ? 'ZP-'.$reference : $authority,
                'gateway_response' => [
                    'verification_code' => $verification['code'],
                    'ref_id' => $reference,
                    'store_delivery' => ['status' => 'pending', 'since' => now()->toIso8601String()],
                ],
            ]);
            $locked->update(['status' => 'paid', 'paid_at' => now()]);

            try {
                // Roll back any partial redemption separately from the payment.
                DB::transaction(fn () => $this->coupons->redeemForPaidOrder($locked));
            } catch (RuntimeException $exception) {
                report($exception);
                $response = $attempt->gateway_response;
                $response['coupon_redemption_reconciliation'] = [
                    'status' => 'required',
                    'reason_code' => 'post_capture_validation_failed',
                    'recorded_at' => now()->toIso8601String(),
                ];
                $attempt->update(['gateway_response' => $response]);
            }
        }, 3);
    }

    /** Returns true only for the request that completed delivery. */
    public function deliver(Order $order, Payment $payment, string $authority): bool
    {
        // Capture may have updated a different instance of this payment.
        $pending = $payment->newQuery()->whereKey($payment->id)->where('order_id', $order->id)
            ->where('status', 'paid')->where('gateway_response->store_delivery->status', 'pending')->exists();
        $checked = $pending ? $this->delivery->inspectFiles($order) : [];
        $delivered = DB::transaction(function () use ($order, $payment, $authority, $checked) {
            [$locked, $attempt] = $this->lockAndMatch($order, $payment, $authority);
            if (! $locked->isPaid() || $attempt->status !== 'paid' || ! $attempt->paid_at) {
                throw new RuntimeException('این سفارش پرداخت تأییدشده ندارد.');
            }
            $this->workflows->enqueuePaidOrder($locked);
            $response = $attempt->gateway_response;
            // Settled legacy orders have no pending marker. Never recreate a revoked grant.
            if (data_get($response, 'store_delivery.status') !== 'pending') {
                return false;
            }
            $this->delivery->grant($locked, $this->delivery->validateItems($locked, $checked));
            $response['store_delivery']['status'] = 'delivered';
            $response['store_delivery']['delivered_at'] = now()->toIso8601String();
            $attempt->update(['gateway_response' => $response, 'store_recovery_at' => null]);

            app(NotificationService::class)->push(
                (int) $locked->user_id,
                'order_paid',
                'خرید شما با موفقیت ثبت شد',
                'سفارش فروشگاه شماره '.$locked->id.' از طریق زرین‌پال پرداخت شد و محتوای خریداری‌شده در کتابخانه شما قرار گرفت.',
                ['order_id' => $locked->id, 'amount_rials' => (int) $locked->total_rials, 'url' => route('library')],
                true,
                'order:'.$locked->id.':paid:user:'.$locked->user_id,
            );

            return true;
        }, 3);

        if ($delivered) {
            try {
                $receipt = $order->fresh('user');
                if ($receipt?->user) {
                    app(EmailService::class)->sendOrderPaid($receipt->user, $receipt);
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return $delivered;
    }

    /** @return array{Order, Payment} */
    private function lockAndMatch(Order $order, Payment $payment, string $authority): array
    {
        $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
        $attempt = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
        if ($authority === '' || $attempt->gateway !== 'zarinpal'
            || ($attempt->authority ?? $attempt->transaction_id) !== $authority
            || (int) $attempt->order_id !== (int) $locked->id
            || (int) $locked->user_id !== (int) $order->user_id
            || ($locked->pricing_snapshot['kind'] ?? null) !== 'store'
            || $attempt->amount_rials <= 0
            || $attempt->amount_rials !== $locked->total_rials
            || $attempt->amount_rials !== $payment->amount_rials) {
            throw new RuntimeException('تراکنش درگاه با سفارش مطابقت ندارد.');
        }

        return [$locked, $attempt];
    }
}
