<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Payment;
use App\Models\StoreCart;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Services\StoreCartService;
use App\Services\StoreOrderDelivery;
use App\Services\MarketingSignalService;
use App\Services\PricingEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class StoreCartController extends Controller
{
    public function index(Request $request, StoreCartService $cart)
    {
        $current = $cart->current($request);
        $payload = $cart->payload($current, $request);

        $recentIds = collect($request->session()->get('store_recent_ids', []))->take(8);
        $recent = $recentIds->isEmpty()
            ? collect()
            : StoreProduct::published()->whereIn('id', $recentIds)->get()->sortBy(fn ($p) => $recentIds->search($p->id));

        return view('store.cart', ['cart' => $payload, 'recent' => $recent]);
    }

    public function summary(Request $request, StoreCartService $cart)
    {
        return response()->json(['ok' => true] + $cart->payload($cart->current($request), $request));
    }

    public function add(Request $request, StoreCartService $cart, StoreProduct $product)
    {
        $data = $request->validate(['quantity' => 'nullable|integer|min:1|max:99']);
        $current = $cart->add($request, $product, (int) ($data['quantity'] ?? 1));
        if ($request->user()) {
            app(MarketingSignalService::class)->record($request->user(), 'cart_added', (int) $product->id);
        }

        return response()->json(['ok' => true] + $cart->payload($current, $request));
    }

    public function update(Request $request, StoreCartService $cart, StoreProduct $product)
    {
        $data = $request->validate(['quantity' => 'required|integer|min:0|max:99']);
        $current = $cart->update($request, $product, (int) $data['quantity']);

        return response()->json(['ok' => true] + $cart->payload($current, $request));
    }

    public function remove(Request $request, StoreCartService $cart, StoreProduct $product)
    {
        $current = $cart->remove($request, $product);

        return response()->json(['ok' => true] + $cart->payload($current, $request));
    }

    public function applyCoupon(Request $request, StoreCartService $cart)
    {
        $data = $request->validate(['code' => 'required|string|max:40']);
        if ($request->user()) {
            foreach ($cart->current($request)->items as $cartItem) {
                app(MarketingSignalService::class)->record($request->user(), 'coupon_attempted', (int) $cartItem->product_id);
            }
        }
        try {
            $payload = $cart->applyCoupon($request, $data['code']);
            if ($request->expectsJson()) {
                return response()->json(['ok' => true] + $payload);
            }

            return back()->with('status', 'کد تخفیف اعمال شد.');
        } catch (\RuntimeException $e) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
            }

            return back()->withErrors(['coupon' => $e->getMessage()]);
        }
    }

    public function clearCoupon(Request $request, StoreCartService $cart)
    {
        $payload = $cart->clearCoupon($request);
        if ($request->expectsJson()) {
            return response()->json(['ok' => true] + $payload);
        }

        return back()->with('status', 'کد تخفیف حذف شد.');
    }

    public function checkout(Request $request, StoreCartService $cart)
    {
        abort_unless($request->user(), 401);
        $data = $request->validate([
            'accept_terms' => ['accepted'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
            'checkout_fingerprint' => ['nullable', 'string', 'size:64'],
        ]);
        $key = trim((string) $request->header('Idempotency-Key', $data['idempotency_key'] ?? ''));
        $key = $key !== '' ? $key : (string) Str::uuid();
        abort_if(strlen($key) > 120, 422, 'کلید تکرارپذیری درخواست معتبر نیست.');

        [$order, $created] = DB::transaction(function () use ($cart, $request, $data, $key) {
            $current = $cart->current($request, true);
            $payload = $cart->payload($current, $request);
            $existing = Order::query()->where('user_id', $request->user()->id)
                ->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing) {
                $fingerprint = (string) ($existing->pricing_snapshot['request_fingerprint'] ?? '');
                abort_unless(
                    ($existing->pricing_snapshot['kind'] ?? null) === 'store'
                    && (! isset($data['checkout_fingerprint']) || hash_equals($fingerprint, $data['checkout_fingerprint']))
                    && ($current->items->isEmpty() || (empty($payload['unavailable']) && hash_equals($fingerprint, $payload['checkout_fingerprint']))),
                    409,
                    'کلید تکرارپذیری قبلاً برای محتوای سفارش دیگری استفاده شده است.'
                );

                return [$existing, false];
            }
            if ($payload['unavailable']) {
                throw ValidationException::withMessages(['cart' => 'پیش از ادامه، موارد ناموجود را از سبد حذف کنید.']);
            }
            if (! $payload['items']) {
                throw ValidationException::withMessages(['cart' => 'سبد خرید خالی است.']);
            }
            if (isset($data['checkout_fingerprint']) && ! hash_equals($payload['checkout_fingerprint'], $data['checkout_fingerprint'])) {
                throw ValidationException::withMessages(['cart' => 'سبد خرید یا مبلغ قابل پرداخت تغییر کرده است. جمع جدید را بررسی و تأیید کنید.']);
            }

            return [$this->placeOrder($request, $current, $payload, $key), true];
        }, 3);

        if ($created) {
            $request->session()->forget('store_coupon_code');
        }
        if ($order->total_rials === 0 && $order->isPaid()) {
            return redirect()->route('library')->with('status', 'سفارش رایگان ثبت شد؛ فایل یا دسترسی دوره در کتابخانه شما فعال است.');
        }

        return redirect()->route('checkout', $order);
    }

    private function placeOrder(Request $request, StoreCart $current, array $payload, string $idempotencyKey): Order
    {
        $subtotal = $payload['subtotal_rials'];
        $discount = $payload['discount_rials'];
        $taxable = $payload['taxable_rials'];
        $tax = $payload['tax_rials'];
        $total = $payload['total_rials'];

        $order = Order::create([
            'user_id' => $request->user()->id,
            'document_id' => null,
            'idempotency_key' => $idempotencyKey,
            'subtotal_rials' => $subtotal,
            'discount_rials' => $discount,
            'tax_rials' => $tax,
            'total_rials' => $total,
            'status' => 'pending',
            'pricing_snapshot' => [
                'kind' => 'store',
                'request_fingerprint' => $payload['checkout_fingerprint'],
                'tax_rate' => $payload['tax_rate'],
                'cart_items' => $payload['items'],
                'coupon_code' => $payload['coupon_code'],
                'coupon_assignment_id' => $payload['coupon_assignment_id'] ?? null,
                'coupon_product_id' => $payload['coupon_product_id'] ?? null,
                'coupon_redemption_pending' => (bool) $payload['coupon_code'],
            ],
            'free_pages_applied' => 0,
            'terms_accepted_at' => now(),
        ]);

        $orderItems = [];
        $cartItems = $current->items->values();
        $remainingDiscount = $discount;
        $remainingTax = $tax;
        $remainingSubtotal = $subtotal;
        $remainingTaxable = $taxable;
        $targetProductId = (int) ($payload['coupon_product_id'] ?? 0);

        foreach ($cartItems as $index => $item) {
            $product = $item->product;
            $file = null;
            if ($product->type === 'course') {
                if (! $product->course || ! $product->course->sections()->whereHas('lessons', fn ($query) => $query->where('is_published', true))->exists()) {
                    throw ValidationException::withMessages(['cart' => 'برنامه آموزشی این دوره هنوز برای تحویل آماده نیست.']);
                }
            } else {
                $file = $product->files()
                    ->where('purpose', 'product_download')
                    ->where('is_active', true)
                    ->whereIn('scan_status', app(\App\Services\ProductPublicationReadiness::class)->acceptedScanStatuses($product, true))
                    ->orderByDesc('is_primary')
                    ->orderByDesc('id')
                    ->lockForUpdate()->first();
                if (! $file || ! app(\App\Services\ProductPublicationReadiness::class)->isDeliverableFile($product, $file)) {
                    throw ValidationException::withMessages(['cart' => 'فایل اصلی محصول پس از اسکن امنیتی برای تحویل آماده نیست.']);
                }
            }

            $unit = (int) $product->price_rials;
            $quantity = (int) $item->quantity;
            $line = app(PricingEngine::class)->lineAmount($unit, $quantity);
            $isLast = $index === $cartItems->count() - 1;

            if ($targetProductId > 0) {
                $lineDiscount = (int) $product->id === $targetProductId
                    ? min($line, $remainingDiscount)
                    : 0;
            } else {
                $lineDiscount = $isLast
                    ? $remainingDiscount
                    : min($line, $remainingSubtotal > 0 ? app(PricingEngine::class)->allocateProRata($remainingDiscount, $line, $remainingSubtotal) : 0);
            }
            $remainingDiscount -= $lineDiscount;

            $lineTaxable = app(PricingEngine::class)->totals($line, $lineDiscount)['taxable'];
            $lineTax = $isLast
                ? $remainingTax
                : min($remainingTax, $remainingTaxable > 0 ? app(PricingEngine::class)->allocateProRata($remainingTax, $lineTaxable, $remainingTaxable) : 0);
            $remainingTax -= $lineTax;
            $remainingSubtotal -= $line;
            $remainingTaxable -= $lineTaxable;

            $orderItem = StoreOrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product->id,
                'title_snapshot' => $product->title,
                'sku_snapshot' => $product->sku,
                'quantity' => $quantity,
                'unit_price_rials' => $unit,
                'discount_rials' => $lineDiscount,
                'tax_rials' => $lineTax,
                'total_rials' => $lineTaxable,
                'product_snapshot' => [
                    'title' => $product->title,
                    'sku' => $product->sku,
                    'type' => $product->type,
                    'version' => $product->version,
                    'cost_price_rials' => $product->cost_price_rials === null ? null : (int) $product->cost_price_rials,
                    'cost_snapshot_captured_at' => now()->toIso8601String(),
                    // Pin digital delivery to the exact asset chosen when the order was placed.
                    'file_id' => $file?->id,
                    'file_sha256' => $file?->sha256,
                ],
            ]);
            $orderItems[] = [$orderItem, $product, $file];
        }

        if ($remainingDiscount !== 0 || $remainingTax !== 0 || $remainingSubtotal !== 0 || $remainingTaxable !== 0) {
            throw new \RuntimeException('توزیع مالی سفارش با جمع مبالغ سبد مطابقت ندارد؛ سفارش ثبت نشد.');
        }

        $current->delete();

        if ($total === 0) {
            Payment::create([
                'order_id' => $order->id,
                'gateway' => 'free',
                'amount_rials' => 0,
                'status' => 'paid',
                'transaction_id' => 'STORE-FREE-'.$order->id.'-'.now()->timestamp,
                'idempotency_key' => 'free-order-'.$order->id,
                'paid_at' => now(),
            ]);
            $order->update(['status' => 'paid', 'paid_at' => now()]);
            app(\App\Services\StoreCouponRedemptionService::class)->redeemForPaidOrder($order);

            app(StoreOrderDelivery::class)->grant($order, $orderItems);
            app(\App\Services\WorkflowEngine::class)->enqueuePaidOrder($order);
        }

        return $order->fresh();
    }
}
