@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page" dir="rtl">
  <div class="store-container" style="max-width:900px">
    <div class="store-section-head">
      <div><span class="eyebrow">قیمت‌گذاری آموزشی</span><h1>قیمت پایه دوره</h1><p>{{ $product->title }}</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit', $product) }}">بازگشت به مدیریت دوره</a>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    <div class="store-panel" style="display:grid;gap:12px">
      <h2>وضعیت قیمت و پیشنهاد مرکزی</h2>
      <p>قیمت فعلی: <strong>{{ number_format($preview['current_price_rials']) }} ریال</strong></p>
      <p>قیمت پایه امن پیشنهادی: <strong>{{ $preview['minimum_safe_base_price_rials'] === null ? 'قابل محاسبه نیست؛ بهای تمام‌شده ثبت نشده است' : number_format($preview['minimum_safe_base_price_rials']).' ریال' }}</strong></p>
      <p>حاشیه سود حداقلی محاسبه‌شده: {{ number_format($preview['minimum_margin_rials']) }} ریال</p>
      @if($preview['campaign_price_rials'] !== null)
        <p>قیمت کمپین پیشنهادی: <strong>{{ number_format($preview['campaign_price_rials']) }} ریال</strong></p>
      @else
        <p>با داده فعلی، قیمت کمپین امنی از موتور پیشنهاد قیمت به دست نیامده است.</p>
      @endif
      @if($product->status === 'draft')
        <form method="post" action="{{ route($routePrefix.'.store.course.pricing.update', $product) }}" style="display:grid;gap:12px">
          @csrf @method('PUT')
          <label>قیمت پایه (ریال)
            <input type="number" name="price_rials" min="0" max="999999999999" step="1" value="{{ old('price_rials', $product->price_rials) }}" required>
          </label>
          <button class="store-primary-btn" type="submit">ذخیره قیمت پایه پیش‌نویس</button>
        </form>
      @else
        <p class="store-alert">این دوره منتشر شده است؛ تغییر قیمت زنده فقط از مسیر پیشنهاد قیمت و تأیید بارگذار انجام می‌شود.</p>
      @endif
      @if($preview['can_propose'])
        <form method="post" action="{{ route($routePrefix.'.store.price-proposals.create', $product) }}">
          @csrf
          <button class="store-outline-btn" type="submit">درخواست پیشنهاد هوشمند قیمت و کمپین</button>
        </form>
      @else
        <p class="store-alert">برای پیشنهاد هوشمند، قیمت پایه باید مثبت باشد و داده‌های لازم برای ارزیابی ایمنی قیمت موجود باشند.</p>
      @endif
    </div>
    <p class="store-alert">این دسترسی فقط برای قیمت پایه است. تخفیف‌های نهایی، کدهای تخفیف، تخصیص تخفیف، مالیات، پرداخت و بازپرداخت همچنان از موتور قیمت‌گذاری و زیرساخت تجاری مرکزی استفاده می‌کنند. اختیار این صفحه فقط پس از اعطای مجوز مستقل «مدیریت قیمت پایه دوره» فعال می‌شود و به همه مدرسان به‌صورت پیش‌فرض داده نشده است.</p>
  </div>
</section>
@endsection
