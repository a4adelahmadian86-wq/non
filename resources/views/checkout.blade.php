@extends('layouts.app')
@section('content')
@php
  $isDeposit = $order->isDeposit();
  $isStore = ($order->pricing_snapshot['kind'] ?? null) === 'store';
  $awaitingGateway = $isStore && ! $order->isPaid()
      && ($order->status === 'gateway_pending' || ($order->status === 'pending' && $gatewayPayment?->status === 'pending'));
  $awaitingDelivery = $isStore && $order->isPaid()
      && data_get($gatewayPayment?->gateway_response, 'store_delivery.status') === 'pending';
  $zarinpalOn = \App\Models\SiteSetting::read('payment_gateway', 'none') === 'zarinpal'
      && filled(\App\Models\SiteSetting::read('gateway_merchant_id'));
  $walletShortfall = max(0, (int) $order->total_rials - (int) $wallet->balance_rials);
  $displayAmount = fn ($amount) => $isStore
      ? number_format($amount / 10, $amount % 10 ? 1 : 0).' تومان'
      : number_format((int) $amount).' ریال';
@endphp
<div class="finance-page" dir="rtl">
  <div class="finance-head">
    <div>
      <span class="eyebrow">پرداخت امن فراست</span>
      <h1>{{ $isDeposit ? 'تأیید مبلغ شروع سفارش' : ($isStore ? 'پرداخت سفارش فروشگاه' : 'تأیید و پرداخت سفارش') }}</h1>
      <p>{{ $isDeposit ? 'مبلغ لازم برای شروع این سفارش در ادامه نمایش داده شده است.' : ($isStore ? 'جزئیات سفارش و وضعیت تحویل را اینجا ببینید.' : 'قیمت پیش از پرداخت دوباره از متن نهایی محاسبه می‌شود؛ تغییرات بعد از پرداخت نیازمند محاسبه مجدد است.') }}</p>
    </div>
    <div class="checkout-head-actions">
      <span class="checkout-order-ref"><i class="fa-solid fa-receipt" aria-hidden="true"></i> سفارش #{{ $order->id }}</span>
      <a class="finance-back" href="{{ $isStore ? route('store') : '/wallet' }}"><i class="fa-solid fa-{{ $isStore ? 'store' : 'wallet' }}" aria-hidden="true"></i> {{ $isStore ? 'فروشگاه' : 'کیف پول' }}</a>
    </div>
  </div>

  @if($errors->any())
    <div class="finance-alert danger" role="alert"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>{{ $errors->first() }}</div>
  @endif

  <div class="checkout-grid">
    <section class="checkout-card" aria-labelledby="checkout-summary-title">
      <div class="card-title"><span><i class="fa-solid fa-receipt" aria-hidden="true"></i></span><div><h2 id="checkout-summary-title">{{ $isDeposit ? 'شروع سفارش' : 'خلاصه سفارش' }}</h2><small>جزئیات مبلغ پیش از پرداخت</small></div></div>
      <div class="invoice-lines">
        @if($isDeposit)
          <div class="total"><span>مبلغ قابل پرداخت برای شروع</span><strong>{{ $displayAmount($order->total_rials) }}</strong></div>
        @else
          @if($isStore)
            <div class="checkout-store-items" aria-label="محصولات سفارش">
              @foreach((array) data_get($order->pricing_snapshot, 'cart_items', data_get($order->pricing_snapshot, 'items', [])) as $item)
                <div class="checkout-store-item">
                  <span><strong>{{ $item['title'] ?? 'محصول دیجیتال' }}</strong><small>{{ number_format((int) ($item['quantity'] ?? 1)) }} عدد × {{ $displayAmount($item['unit_price_rials'] ?? 0) }}</small></span>
                  <b>{{ $displayAmount($item['line_total_rials'] ?? 0) }}</b>
                </div>
              @endforeach
            </div>
          @endif
          <div><span>{{ $isStore ? 'جمع کالاها' : 'هزینه خدمات' }}</span><b>{{ $displayAmount($order->subtotal_rials) }}</b></div>
          @if($order->discount_rials > 0)<div><span>{{ $isStore ? 'تخفیف' : 'اعتبار هدیه' }}</span><b class="discount">{{ $displayAmount($order->discount_rials) }}-</b></div>@endif
          @if($order->tax_rials > 0)<div><span>مالیات و عوارض</span><b>{{ $displayAmount($order->tax_rials) }}</b></div>@endif
          @if((int) data_get($order->pricing_snapshot, 'deposit_credit_rials', 0) > 0)<div><span>مبلغ پرداخت‌شده پیشین</span><b class="discount">{{ $displayAmount((int) data_get($order->pricing_snapshot, 'deposit_credit_rials', 0)) }}-</b></div>@endif
          <div class="total"><span>{{ $isStore && $order->isPaid() ? 'مبلغ پرداخت‌شده' : 'مبلغ قابل پرداخت' }}</span><strong>{{ $displayAmount($order->total_rials) }}</strong></div>
        @endif
      </div>
      <div class="legal-box"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i><p>{{ $isStore ? 'فایل‌ها و دوره‌های خریداری‌شده از کتابخانه شما در دسترس‌اند.' : ($isDeposit ? 'این پرداخت به همین سفارش ثبت می‌شود و در تسویه نهایی همان خدمت منظور خواهد شد.' : 'مبلغ نهایی بر مبنای نسخه نهایی سند محاسبه می‌شود و پرداخت‌های قبلی مرتبط با همین سفارش در تسویه لحاظ می‌شوند.') }}</p></div>
    </section>

    <section class="checkout-card pay-card" aria-labelledby="checkout-payment-title">
      @if($isStore && ($awaitingGateway || $order->status !== 'pending'))
        <div class="card-title">
          <span><i class="fa-solid fa-receipt" aria-hidden="true"></i></span>
          <h2 id="checkout-payment-title">{{ $order->isPaid() ? 'پرداخت ثبت شد' : ($awaitingGateway ? 'در انتظار تأیید درگاه' : 'پرداخت بسته شده است') }}</h2>
        </div>
        @if($awaitingDelivery || ($awaitingGateway && $gatewayPayment?->status === 'pending'))
          <p role="status">{{ $awaitingDelivery ? 'تحویل سفارش هنوز کامل نشده است. برای دریافت محتوا دوباره پرداخت نکنید.' : 'اگر از حسابتان وجه کسر شده، ابتدا وضعیت پرداخت را بررسی کنید. این بررسی هزینه‌ای ندارد.' }}</p>
          <form method="post" action="{{ route('checkout.zarinpal.recheck', $order) }}">
            @csrf
            <button class="pay-button" type="submit">{{ $awaitingDelivery ? 'پیگیری تحویل' : 'بررسی وضعیت پرداخت' }}</button>
          </form>
          @if($awaitingGateway && $zarinpalOn && $gatewayPayment->authority)
            <a class="finance-back" href="{{ app(\App\Services\ZarinpalService::class)->startPayUrl($gatewayPayment->authority) }}" rel="noreferrer">ادامه همان پرداخت در زرین‌پال</a>
          @endif
        @elseif($awaitingGateway)
          <p role="status">درخواست درگاه در حال پردازش است. کمی بعد این صفحه را دوباره بررسی کنید.</p>
        @endif
        <a class="finance-back" href="{{ route('library') }}">مشاهده کتابخانه و سفارش‌ها</a>
      @else
      <div class="card-title"><span><i class="fa-solid fa-credit-card" aria-hidden="true"></i></span><div><h2 id="checkout-payment-title">روش پرداخت</h2><small>روش مناسب خود را انتخاب کنید</small></div></div>
      <div class="wallet-balance" aria-label="موجودی کیف پول">
        <span>موجودی فعلی کیف پول</span>
        <strong>{{ $displayAmount($wallet->balance_rials) }}</strong>
      </div>

      <form method="post" action="{{ route('checkout.wallet',$order) }}">
        @csrf
        <label class="terms-check"><input type="checkbox" name="accept_terms" value="1" required><span>قوانین پرداخت و شرایط استفاده را مطالعه کرده‌ام و می‌پذیرم.</span></label>
        <button class="pay-button" type="submit" {{ $wallet->balance_rials < $order->total_rials ? 'disabled aria-describedby=wallet-insufficient' : '' }}><i class="fa-solid fa-wallet" aria-hidden="true"></i> پرداخت با کیف پول · {{ $displayAmount($order->total_rials) }}</button>
      </form>
      @if($wallet->balance_rials < $order->total_rials)
        <div class="insufficient" id="wallet-insufficient" role="status">
          <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
          <div><strong>موجودی کیف پول کافی نیست</strong><span>برای تکمیل این پرداخت، {{ $displayAmount($walletShortfall) }} دیگر نیاز دارید.</span><a href="{{ route('wallet') }}">افزایش موجودی کیف پول <i class="fa-solid fa-arrow-left" aria-hidden="true"></i></a></div>
        </div>
      @endif

      @if($isStore && $zarinpalOn && (int)$order->total_rials >= 1000)
        <div class="checkout-method-divider"><span>یا پرداخت با درگاه</span></div>
        <form method="post" action="{{ route('checkout.zarinpal',$order) }}">
          @csrf
          <label class="terms-check"><input type="checkbox" name="accept_terms" value="1" required><span>قوانین پرداخت را می‌پذیرم و به درگاه زرین‌پال منتقل می‌شوم.</span></label>
          <button class="pay-button pay-button-gateway" type="submit"><i class="fa-solid fa-building-columns" aria-hidden="true"></i> پرداخت مستقیم زرین‌پال · {{ $displayAmount($order->total_rials) }}</button>
        </form>
      @endif

      <div class="payment-security" aria-label="ویژگی‌های امنیت پرداخت"><span><i class="fa-solid fa-lock" aria-hidden="true"></i> اتصال امن</span><span><i class="fa-solid fa-file-invoice" aria-hidden="true"></i> ثبت قابل پیگیری</span><span><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> محاسبه سمت سرور</span></div>
      @endif
    </section>
  </div>
</div>
@endsection
