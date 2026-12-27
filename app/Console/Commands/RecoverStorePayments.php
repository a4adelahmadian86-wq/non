<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\Payment;
use App\Services\StoreGatewaySettlement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class RecoverStorePayments extends Command
{
    protected $signature = 'store:recover-payments {--limit=50}';

    protected $description = 'Retry captured store deliveries and release abandoned pre-redirect reservations';

    public function handle(StoreGatewaySettlement $settlement): int
    {
        // Read the due-time index instead of scanning the entire payment history.
        $due = Payment::query()->where('store_recovery_at', '<=', now())
            ->where('gateway', 'zarinpal')->whereIn('status', ['initiating', 'paid'])
            ->whereHas('order', fn ($orders) => $orders->where('pricing_snapshot->kind', 'store'))
            ->orderBy('store_recovery_at')->orderBy('id')
            ->limit(max(1, min(200, (int) $this->option('limit'))))
            ->get(['id', 'order_id']);

        $delivered = $released = $deferred = 0;
        foreach ($due as $candidate) {
            try {
                $claim = $this->claim($candidate);
                if ($claim === null) {
                    continue;
                }
                if ($claim === []) {
                    $released++;
                    continue;
                }
                [$order, $payment] = $claim;
                if ($settlement->deliver($order, $payment, (string) $payment->authority)) {
                    $delivered++;
                }
            } catch (Throwable $exception) {
                $deferred++;
                Log::warning('store.payment.recovery_deferred', [
                    'payment_id' => $candidate->id,
                    'exception' => $exception::class,
                ]);
            }
        }
        $this->info("Delivered {$delivered}, released {$released}, deferred {$deferred}.");

        return self::SUCCESS;
    }

    /** @return array{Order, Payment}|array{}|null */
    private function claim(Payment $candidate): ?array
    {
        return DB::transaction(function () use ($candidate) {
            $order = Order::query()->whereKey($candidate->order_id)->lockForUpdate()->first();
            $payment = Payment::query()->whereKey($candidate->id)->where('order_id', $candidate->order_id)
                ->where('gateway', 'zarinpal')->where('store_recovery_at', '<=', now())->lockForUpdate()->first();
            if (! $payment || ($order?->pricing_snapshot['kind'] ?? null) !== 'store') {
                return null;
            }

            if ($payment->status === 'initiating') {
                // No redirect is possible until an authority has been persisted.
                // Never release an issued authority on a timer or on a browser return.
                if ($order->status === 'gateway_pending' && ! $order->paid_at && ! $payment->paid_at
                    && $payment->authority === null && $payment->transaction_id === null
                    && ! $order->payments()->where('id', '!=', $payment->id)
                        ->whereIn('status', ['initiating', 'pending', 'paid'])->exists()) {
                    $payment->update(['status' => 'failed', 'store_recovery_at' => null]);
                    $order->update(['status' => 'pending']);

                    return [];
                }
                $payment->update(['store_recovery_at' => null]);

                return null;
            }

            $response = $payment->gateway_response;
            if (! $order->isPaid() || $payment->status !== 'paid' || ! $payment->paid_at
                || data_get($response, 'store_delivery.status') !== 'pending') {
                $payment->update(['store_recovery_at' => null]);

                return null;
            }

            // Keep the next attempt durable even if this worker stops during delivery.
            $attempt = (int) data_get($response, 'store_delivery.retries', 0);
            $response['store_delivery']['retries'] = $attempt + 1;
            $payment->update([
                'gateway_response' => $response,
                'store_recovery_at' => now()->addMinutes(min(720, 5 * 2 ** min(8, max(0, $attempt)))),
            ]);

            return [$order, $payment];
        }, 3);
    }
}
