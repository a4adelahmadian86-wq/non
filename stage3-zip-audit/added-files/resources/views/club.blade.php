@extends('layouts.app')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/user-dashboard.css') }}?v=20261107a">
<link rel="stylesheet" href="{{ asset('css/dashboard-workbench.css') }}?v=20261209a">
@endpush

@section('content')
@php
  $toman = fn ($rials) => number_format(intdiv((int) $rials, 10)).' تومان';
  $current = $tier['current']; $next = $tier['next'];
@endphp
<div class="container user-dashboard workbench" dir="rtl">
    <header class="user-dashboard__hero">
        <div>
            <span class="user-dashboard__eyebrow"><i class="fa-solid fa-gem"></i> باشگاه مشتریان</span>
            <h1>اعتبار هدیه شما: {{ $club->faracoin($balance) }} فراکوین</h1>
            <p>معادل {{ $toman($balance) }}. هر فراکوین = ۱٬۰۰۰ تومان. اعتبار هدیه فقط در همین سایت خرج می‌شود، قابل برداشت نیست و با کیف پول و کد تخفیف فرق دارد؛ می‌توانید بخشی از هر خرید را با آن و بقیه را با کیف پول یا درگاه بپردازید.</p>
        </div>
        <div class="user-dashboard__hero-actions">
            <a class="user-dashboard__button user-dashboard__button--primary" href="{{ route('store') }}"><i class="fa-solid fa-store"></i> رفتن به فروشگاه</a>
        </div>
    </header>

    @if(session('status'))<div class="workbench__flash" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="workbench__flash workbench__flash--error" role="alert">{{ $errors->first() }}</div>@endif

    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">سطح شما</span><h2>{{ $current['label'] }} — {{ $current['cashback_percent'] }}٪ بازگشت اعتبار روی پرداخت نقدی هر خرید</h2>
            <p>@if($next) تا سطح «{{ $next['label'] }}» ({{ $next['cashback_percent'] }}٪): {{ $toman($next['min_spend_rials'] - $tier['spend_rials']) }} خرید نقدی دیگر @else بالاترین سطح را دارید. @endif</p></div></div>
    </section>

    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">خوانشگر</span><h2>بسته فعلی شما: {{ app(\App\Services\ReaderAccessService::class)->tierLabel($readerTier) }}</h2>
            <p>بسته پایه همیشه و برای همه رایگان است. با خرید اولین فایل، ۳۰ روز بسته استاندارد فعال می‌شود.</p></div></div>
    </section>

    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">دعوت دوستان</span><h2>کد شما: <span dir="ltr">{{ $profile->referral_code }}</span></h2>
            <p>لینک دعوت: <span dir="ltr">{{ url('/r/'.$profile->referral_code) }}</span><br>
               پس از اولین خرید دوست شما (حداقل {{ $toman(config('club.referral.min_cash_rials')) }} پرداخت نقدی)، {{ config('club.referral.referrer_faracoin') }} فراکوین به شما و {{ config('club.referral.referred_faracoin') }} فراکوین به دوست‌تان داده می‌شود.</p></div></div>
    </section>

    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">ماموریت‌ها</span><h2>کسب فراکوین</h2></div></div>
        @foreach($missions as $m)
            <div class="workbench__item workbench__item--role">
                <span><strong>{{ $m['title'] }}</strong> — {{ $m['faracoin'] }} فراکوین {{ $m['period'] === 'monthly' ? '(ماهانه)' : '' }}</span>
                @if($m['status'] === 'claimable')
                    <form method="post" action="{{ route('club.claim', ['mission' => $m['key']]) }}">@csrf<button class="user-dashboard__button user-dashboard__button--primary">دریافت پاداش</button></form>
                @elseif($m['status'] === 'claimed')
                    <em>دریافت شد ✓</em>
                @else
                    <em>شرط هنوز محقق نشده</em>
                @endif
            </div>
        @endforeach
    </section>

    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head"><div><span class="user-dashboard__kicker">گردش حساب</span><h2>آخرین تراکنش‌های اعتبار هدیه</h2></div></div>
        @forelse($history as $h)
            <div class="workbench__item workbench__item--role">
                <span>{{ $h->description ?: $h->source }}</span>
                <strong dir="ltr">{{ $h->delta_rials > 0 ? '+' : '-' }}{{ $club->faracoin(abs((int) $h->delta_rials)) }} FC</strong>
                <small>{{ \Illuminate\Support\Carbon::parse($h->created_at)->format('Y-m-d H:i') }}</small>
            </div>
        @empty
            <div class="user-dashboard__empty user-dashboard__empty--small"><span>هنوز تراکنشی ندارید.</span></div>
        @endforelse
    </section>
</div>
@endsection
