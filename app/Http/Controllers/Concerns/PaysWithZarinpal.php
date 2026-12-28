<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\StoreDeliveryUnavailable;
use App\Models\Order;
use App\Models\Payment;
use App\Services\StoreGatewaySettlement;
use App\Services\StoreOrderDelivery;
use App\Services\ZarinpalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait PaysWithZarinpal
{
    public function payWithZarinpal(Request $request, Order $order, ZarinpalService $zarinpal)
    {
        abort_unless($order->user_id === auth()->id(), 404);
        abort_unless(($order->pricing_snapshot['kind'] ?? null) === 'store', 422, 'درگاه مستقیم فعلاً برای سفارش فروشگاه فعال است.');
        $request->validate(['accept_terms' => ['accepted']]);

        if (! $zarinpal->enabled()) {
            return back()->withErrors(['payment' => 'درگاه زرین‌پال پیکربندی نشده است.']);
        }

        $amount = (int) $order->total_rials;
        if ($amount <= 0) {
            return back()->withErrors(['payment' => 'مبلغ سفارش برای درگاه معتبر نیست.']);
        }

        // Reserve the order before contacting the gateway. Wallet payment cannot
        // proceed while this external payment attempt is being initialized.
        try {
            $delivery = app(StoreOrderDelivery::class);
            $checked = $order->status === 'pending' ? $delivery->inspectFiles($order) : [];
            [$lockedOrder, $payment] = DB::transaction(function () use ($order, $amount, $delivery, $checked) {
                $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                abort_unless($locked->status === 'pending', 409, 'این سفارش در حال پرداخت یا قبلاً تعیین تکلیف شده است.');
                abort_unless((int) $locked->total_rials === $amount, 409, 'مبلغ سفارش تغییر کرده است.');
                abort_if($locked->payments()->whereIn('status', ['initiating', 'pending', 'paid'])->exists(), 409);
                $delivery->validateItems($locked, $checked);

                $locked->update(['status' => 'gateway_pending']);
                $attempt = Payment::create([
                    'order_id' => $locked->id,
                    'gateway' => 'zarinpal',
                    'idempotency_key' => 'zarinpal-attempt-'.Str::uuid(),
                    'amount_rials' => $amount,
                    'status' => 'initiating',
                    'store_recovery_at' => now()->addMinutes(5),
                ]);

                return [$locked->fresh(), $attempt];
            });
        } catch (StoreDeliveryUnavailable $error) {
            return back()->withErrors(['payment' => $error->getMessage()]);
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['payment' => 'شروع پرداخت ممکن نشد. وضعیت سفارش را بررسی کنید.']);
        }

        try {
            $result = $zarinpal->request(
                $amount,
                'پرداخت سفارش فروشگاه #'.$lockedOrder->id,
                route('checkout.zarinpal.callback'),
                auth()->user()->mobile ?? null,
                auth()->user()->email ?? null
            );

            abort_unless(! empty($result['authority']) && ! empty($result['url']), 502, 'پاسخ درگاه معتبر نیست.');

            DB::transaction(function () use ($payment, $result) {
                $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
                abort_unless($lockedPayment->status === 'initiating', 409, 'درخواست پرداخت قبلاً تعیین تکلیف شده است.');
                $lockedPayment->update([
                    'authority' => $result['authority'],
                    'transaction_id' => $result['authority'],
                    'status' => 'pending',
                    'store_recovery_at' => null,
                ]);
            });
        } catch (\Throwable $e) {
            DB::transaction(function () use ($lockedOrder, $payment) {
                $locked = Order::query()->whereKey($lockedOrder->id)->lockForUpdate()->first();
                $attempt = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
                if ($attempt && $attempt->status === 'initiating' && $attempt->authority === null && $attempt->transaction_id === null) {
                    $attempt->update(['status' => 'failed', 'store_recovery_at' => null]);
                    if ($locked && $locked->status === 'gateway_pending'
                        && ! $locked->payments()->whereIn('status', ['initiating', 'pending', 'paid'])->exists()) {
                        $locked->update(['status' => 'pending']);
                    }
                }
            });

            report($e);

            return back()->withErrors(['payment' => 'اتصال به درگاه برقرار نشد. کمی بعد دوباره تلاش کنید.']);
        }

        $request->session()->put('zarinpal_order_id', $order->id);
        $request->session()->put('zarinpal_authority', $result['authority']);

        return redirect()->away($result['url']);
    }

    public function zarinpalCallback(Request $request, ZarinpalService $zarinpal, StoreGatewaySettlement $settlement)
    {
        $authority = $request->query('Authority');
        $status = $request->query('Status');

        // Authority is unique per gateway. Session data is only a navigation hint:
        // a second tab or a fresh login must not change which order is settled.
        $payment = is_string($authority) && $authority !== '' && strlen($authority) <= 191
            ? Payment::query()->with('order')->where('gateway', 'zarinpal')
                ->where(function ($query) use ($authority) {
                    $query->where('authority', $authority)
                        ->orWhere(fn ($legacy) => $legacy->whereNull('authority')->where('transaction_id', $authority));
                })
                ->whereHas('order', fn ($orders) => $orders->where('user_id', $request->user()->id))
                ->orderByDesc('authority')->first()
            : null;
        if (! $payment || ($payment->authority ?? $payment->transaction_id) !== $authority
            || ($payment->order?->pricing_snapshot['kind'] ?? null) !== 'store') {
            $previous = Order::query()->whereKey((int) $request->session()->get('zarinpal_order_id'))
                ->where('user_id', $request->user()->id)->first();
            $redirect = $previous ? redirect()->route('checkout', $previous) : redirect()->route('library');

            return $redirect->withErrors(['payment' => 'بازگشت از درگاه معتبر نبود. وضعیت سفارش را از کتابخانه بررسی کنید.']);
        }

        if (! $payment->order->isPaid() && (! is_string($status) || strtoupper($status) !== 'OK')) {
            return redirect()->route('checkout', $payment->order)
                ->withErrors(['payment' => 'پرداخت هنوز تأیید نشده است. اگر مبلغ کسر شده، وضعیت را بررسی کنید.']);
        }

        return $this->verifyStorePayment($request, $payment->order, $payment, $zarinpal, $settlement);
    }

    public function recheckZarinpal(Request $request, Order $order, ZarinpalService $zarinpal, StoreGatewaySettlement $settlement)
    {
        abort_unless((int) $order->user_id === (int) $request->user()->id
            && ($order->pricing_snapshot['kind'] ?? null) === 'store', 404);
        $payment = $order->payments()->where('gateway', 'zarinpal')
            ->where('status', $order->isPaid() ? 'paid' : 'pending')->latest('id')->first();
        if (! $payment) {
            return redirect()->route('checkout', $order)->withErrors(['payment' => 'تراکنش قابل بررسی پیدا نشد.']);
        }

        return $this->verifyStorePayment($request, $order, $payment, $zarinpal, $settlement);
    }

    private function verifyStorePayment(Request $request, Order $order, Payment $payment, ZarinpalService $zarinpal, StoreGatewaySettlement $settlement)
    {
        $authority = (string) ($payment->authority ?? $payment->transaction_id);
        if ($authority === '' || $payment->amount_rials <= 0 || $payment->amount_rials !== $order->total_rials
            || ! (($order->isPaid() && $payment->status === 'paid')
                || (in_array($order->status, ['gateway_pending', 'pending'], true) && $payment->status === 'pending'))) {
            return redirect()->route('checkout', $order)->withErrors(['payment' => 'وضعیت یا مبلغ تراکنش با سفارش مطابقت ندارد.']);
        }

        if (! $order->isPaid()) {
            try {
                $verified = $zarinpal->verify($authority, $payment->amount_rials);
                if (! in_array($verified['code'] ?? null, [100, 101], true)) {
                    return redirect()->route('checkout', $order)
                        ->withErrors(['payment' => 'درگاه هنوز پرداخت را تأیید نکرده است. در صورت کسر وجه، دوباره پرداخت نکنید.']);
                }
                $settlement->capture($order, $payment, $authority, $verified);
            } catch (\Throwable $exception) {
                report($exception);

                return redirect()->route('checkout', $order)
                    ->withErrors(['payment' => 'بررسی پرداخت کامل نشد. بدون پرداخت دوباره، وضعیت سفارش را پیگیری کنید.']);
            }
        }

        if ((int) $request->session()->get('zarinpal_order_id') === (int) $order->id) {
            $request->session()->forget(['zarinpal_order_id', 'zarinpal_authority']);
        }
        try {
            $delivered = $settlement->deliver($order, $payment, $authority);
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->route('checkout', $order)
                ->withErrors(['payment' => 'پرداخت ثبت شده است. تحویل کامل نشد و نیازی به پرداخت مجدد نیست.']);
        }

        return redirect()->route('library')->with('status', $delivered
            ? 'پرداخت زرین‌پال موفق بود؛ فایل یا دوره در کتابخانه شما فعال شد.'
            : 'این سفارش قبلاً پرداخت شده است.');
    }
}
