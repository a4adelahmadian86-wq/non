<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="{{ csrf_token() }}"><meta name="theme-color" content="#0b1734"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-status-bar-style" content="black-translucent"><meta name="mobile-web-app-title" content="فراست"><link rel="manifest" href="/manifest.webmanifest"><link rel="icon" href="/icons/farast-icon.svg?v=20261116ai1" type="image/svg+xml"><link rel="apple-touch-icon" href="/icons/farast-192.png"><link rel="stylesheet" href="/css/farast-pwa.css?v=20261108pwa1"><link rel="stylesheet" href="/css/farast-mobile-dock.css?v=20261108dock1">
<title>{{ $title ?? 'فراست' }}</title>
@stack('head')
@php
$isReader=request()->routeIs('store.reader');
$isEditor=request()->is('editor');
$isAdmin=request()->is('admin*');
$isDashboard=request()->routeIs(
    'dashboard', 'dashboard.*', 'governance.*', 'admin.*', 'support', 'support.*',
    'platform.billing', 'platform.documents', 'platform.workflows', 'platform.security',
    'platform.communications', 'platform.notifications', 'messenger.*', 'wallet', 'wallet.*',
    'checkout', 'checkout.*', 'documents.checkout', 'account.*', 'community.mine*',
    'assistant.history', 'assistant.memories', 'library', 'library.*',
    'store.course.learn', 'store.course.lesson', 'store.course.assessment.show', 'editor', 'editor.*',
    'announcements'
) || (auth()->check() && in_array(request()->route()?->getName(), collect(config('dashboard.navigation', []))
    ->flatMap(fn ($group) => collect($group['items'] ?? [])->pluck('route'))
    ->filter()->values()->all(), true)); $isDashboard = $isDashboard || $isAdmin; // Every /admin route uses the one shared workspace shell, even when its route name is legacy/custom.
$isAuthPage=request()->is('login*')||request()->is('register')||request()->is('forgot-password*');
$footerSocial=[]; $farastCapabilities=null;
if($isEditor&&auth()->check()){$farastCapabilities=app(\App\Services\CapabilityService::class)->forUser(auth()->user());}
if(!$isReader&&!$isEditor&&!$isAdmin&&!$isDashboard){if(\Illuminate\Support\Facades\Schema::hasTable('site_settings')){$footerRaw=\App\Models\SiteSetting::read('social_links','[]');$decodedSocial=json_decode((string)$footerRaw,true);if(is_array($decodedSocial)){$footerSocial=array_values(array_filter($decodedSocial,static fn($item)=>is_array($item)&&filter_var($item['url']??'',FILTER_VALIDATE_URL)));}}}
@endphp
@if(!$isReader)
<link rel="preload" href="/fonts/vazirmatn-variable.woff2" as="font" type="font/woff2" crossorigin><link rel="stylesheet" href="/css/vazirmatn.css?v=20261115local1"><link rel="stylesheet" href="/css/fontawesome.css?v=20261115local1">
@endif
@if(!$isReader)
<link rel="stylesheet" href="/css/farast.css"><link rel="stylesheet" href="/css/ui-polish.css"><link rel="stylesheet" href="/css/site-premium.css?v=20261107nav1">
@if(!$isReader&&!$isEditor&&!$isAdmin&&!$isDashboard&&!$isAuthPage)<link rel="stylesheet" href="/css/farast-public-chrome.css?v=20261110compact1">@endif<link rel="stylesheet" href="/css/farast-app.css?v=20261116ai1">@if(!$isDashboard)<link rel="stylesheet" href="/css/farast-search.css?v=20261115global1">@endif<link rel="stylesheet" href="/css/farast-experience.css?v=20261108ux1">@if(request()->routeIs('wallet', 'wallet.*', 'checkout', 'checkout.*', 'admin.finance', 'admin.social', 'social', 'pricing'))<link rel="stylesheet" href="/css/finance.css?v=20261110storecheckout1">@endif
@if(request()->routeIs('home'))<link rel="stylesheet" href="{{ asset('css/home.css') }}">@endif
@if($isDashboard)<link rel="stylesheet" href="/css/dashboard-navigation.css">@endif
@if($isEditor)
<meta name="farast-capabilities" content='@json($farastCapabilities)'><link rel="stylesheet" href="/css/editor-architecture.css?v=20261014e"><link rel="stylesheet" href="/css/editor-layout.css?v=20261014a"><link rel="stylesheet" href="/css/voice.css?v=20261010">
@endif
@if($isAdmin)<link rel="stylesheet" href="/css/admin.css?v=20261107-sidebar1"><link rel="stylesheet" href="/css/farast-control.css">@endif
@if($isAuthPage)<link rel="stylesheet" href="/css/auth.css">@endif

@endif
@stack('styles')
</head>
<body data-assistant-auth="{{ auth()->check() ? '1' : '0' }}" class="{{ $isEditor?'editor-page-body':'' }} {{ $isAuthPage?'auth-page':'' }} {{ !$isEditor && !$isAdmin && !$isDashboard && !$isAuthPage ? 'has-mobile-dock' : '' }}">
@if(!$isReader&&!$isEditor&&!$isAdmin&&!$isDashboard)
<a class="farast-skip-link" href="#app-main">رفتن به محتوای اصلی</a>
<header class="top premium-header" data-app-header>
  <div class="farast-public-topline"><div class="farast-public-topline__inner"><span><i class="fa-solid fa-layer-group" aria-hidden="true"></i> محصولات دیجیتال و ابزارهای کار با سند</span><a href="{{ route('editor') }}">شروع با تایپ و ویرایش سند <i class="fa-solid fa-arrow-left" aria-hidden="true"></i></a></div></div>
  <div class="header-inner">
    <a class="brand premium-brand" href="{{ route('home') }}" aria-label="فراست">
      <img class="farast-brand-icon" src="{{ asset('images/farast-ai-mark.webp') }}" alt="" width="44" height="44" aria-hidden="true" decoding="async">
      <span><b>FARAST</b><small>فراست | محصولات دیجیتال و خدمات سند</small></span>
    </a>
    <form class="header-search" id="farastGlobalSearchForm" action="{{ route('search') }}" method="get" role="search" autocomplete="off">
      <button type="submit" class="farast-global-search-submit" aria-label="جستجو"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></button>
      <input id="farastGlobalSearch" name="q" type="search" placeholder="جستجو در محصولات، مقاله‌ها و خدمات..." autocomplete="off" aria-label="جستجو در فراست" aria-autocomplete="list" aria-controls="farastSearchSuggestions" aria-expanded="false">
      <button type="button" id="farastVoiceSearch" aria-label="جستجوی صوتی"><i class="fa-solid fa-microphone" aria-hidden="true"></i></button>
      <div class="farast-search-suggestions" id="farastSearchSuggestions" role="listbox" aria-label="پیشنهادهای جستجو" hidden></div>
    </form>
    <nav class="main-nav" id="primaryNavigation" aria-label="ناوبری اصلی">
      <a href="{{ route('home') }}" @if(request()->routeIs('home')) aria-current="page" @endif><i class="fa-solid fa-house"></i><span>خانه</span></a>
      <a href="{{ route('store') }}" @if(request()->routeIs('store*')) aria-current="page" @endif><i class="fa-solid fa-store"></i><span>فروشگاه</span></a>
      <a href="{{ route('blog') }}" @if(request()->routeIs('blog*')) aria-current="page" @endif><i class="fa-solid fa-book-open"></i><span>مجله</span></a>
      <a href="{{ route('editor') }}"><i class="fa-solid fa-pen-ruler"></i><span>تایپ و خدمات</span></a>
      <a href="{{ route('pricing') }}"><i class="fa-solid fa-tags"></i><span>قیمت</span></a>
      @auth
        <a href="/wishlist"><i class="fa-regular fa-heart"></i><span>علاقه</span></a>
        <a href="{{ route('account.marketing-preferences.edit') }}"><i class="fa-solid fa-bullseye"></i><span>ترجیحات بازاریابی</span></a>
        <a href="{{ route('dashboard') }}"><i class="fa-solid fa-table-cells-large"></i><span>فضای من</span></a>
        <a href="{{ route('platform.communications') }}" @if(request()->routeIs('platform.communications')) aria-current="page" @endif><i class="fa-solid fa-tower-broadcast"></i><span>مرکز ارتباطات</span></a>
        <a href="{{ route('support') }}"><i class="fa-solid fa-headset"></i><span>پشتیبانی</span></a>
        @if(app(\App\Services\MessengerAccessService::class)->canUse(auth()->user()))
            <a href="{{ route('messenger.index') }}"><i class="fa-solid fa-comments"></i><span>پیام‌رسان</span></a>
        @endif
        @if(auth()->user()->isAdmin())<a href="/admin"><i class="fa-solid fa-user-shield"></i><span>مدیریت</span></a>@endif
      @else
        <a href="{{ route('login') }}"><i class="fa-solid fa-right-to-bracket"></i><span>ورود</span></a>
      @endauth
    </nav>
    <div class="header-actions">
      @auth @include('components.notification-bell') @endauth
      <button type="button" class="mobile-nav-toggle" data-mobile-nav-toggle aria-expanded="false" aria-controls="primaryNavigation" aria-label="باز کردن منوی سایت"><i class="fa-solid fa-bars"></i></button>
      <button type="button" class="header-icon-button" id="farastCartButton" aria-label="سبد خرید"><i class="fa-solid fa-bag-shopping"></i><b id="farastCartCount">0</b></button>
      <a class="header-cta" href="{{ route('store') }}"><i class="fa-solid fa-store"></i><span>فروشگاه</span></a>
    </div>
  </div>
</header>

@endif
<main id="app-main" class="{{ $isDashboard ? 'dashboard-shell' : '' }}">
@if($isDashboard && auth()->check())<div class="dashboard-shell-inner">@include('components.dashboard-navigation')@endif
@yield('content')
@if($isDashboard && auth()->check())</div>@endif
</main>
@if(!$isReader && !$isEditor && !$isAdmin && !$isDashboard && !$isAuthPage)
<nav class="farast-mobile-dock" aria-label="ناوبری سریع فراست">
  <a href="{{ route('home') }}" @if(request()->routeIs('home')) aria-current="page" @endif>
    <i class="fa-solid fa-house" aria-hidden="true"></i><span>خانه</span>
  </a>
  <a href="{{ route('store') }}" @if(request()->routeIs('store*')) aria-current="page" @endif>
    <i class="fa-solid fa-store" aria-hidden="true"></i><span>فروشگاه</span>
  </a>
  <a class="farast-mobile-dock__primary" href="{{ route('editor') }}" @if(request()->routeIs('editor')) aria-current="page" @endif>
    <i class="fa-solid fa-pen-ruler" aria-hidden="true"></i><span>شروع کار</span>
  </a>
  @auth
    <a href="{{ route('dashboard') }}" @if(request()->routeIs('dashboard')) aria-current="page" @endif>
      <i class="fa-solid fa-grid-2" aria-hidden="true"></i><span>فضای من</span>
    </a>
  @else
    <a href="{{ route('login') }}">
      <i class="fa-solid fa-user" aria-hidden="true"></i><span>ورود</span>
    </a>
  @endauth
</nav>
@endif

@if(!$isEditor&&!$isAdmin&&!$isDashboard)<aside class="farast-cart-drawer" id="farastCartDrawer" aria-hidden="true"><div class="farast-cart-head"><strong>سبد خرید</strong><button type="button" data-cart-close aria-label="بستن"><i class="fa-solid fa-xmark"></i></button></div><div class="farast-cart-body" id="farastCartBody"></div><div class="farast-cart-foot"><span>جمع</span><strong id="farastCartTotal">۰ تومان</strong><button type="button" id="farastCartCheckout" disabled>ادامه پرداخت</button></div></aside><div class="farast-cart-backdrop" id="farastCartBackdrop" hidden></div><div class="farast-connectivity" id="farastConnectivity" aria-live="polite" hidden><div class="farast-connectivity-card"><div class="farast-connectivity-copy"><strong id="farastConnectivityTitle">اتصال اینترنت در دسترس نیست</strong><span id="farastConnectivityMessage">بخش‌های ذخیره‌شده در دسترس می‌مانند.</span></div><button type="button" id="farastConnectivityRetry" aria-label="تلاش دوباره"><i class="fa-solid fa-rotate-right"></i></button></div></div><button type="button" id="farastSoundToggle" class="farast-sound-toggle" aria-label="فعال یا غیرفعال کردن صدای رابط" aria-pressed="false"><i class="fa-solid fa-volume-high"></i></button>@endif
@if(!$isEditor&&!$isAdmin&&!$isDashboard)<footer class="site-footer farast-site-footer" dir="rtl">
  <div class="footer-top farast-footer-compact">
    <div class="footer-about">
      <a class="footer-brand" href="{{ route('home') }}" aria-label="فراست"><img class="farast-brand-icon farast-brand-icon--footer" src="{{ asset('images/farast-ai-mark.webp') }}" alt="" width="39" height="39" aria-hidden="true" decoding="async"><b>فراست</b></a>
      <p>ابزارهای کار با سند و مجموعه‌ای از فایل‌ها و دوره‌های دیجیتال.</p>
      @if(count($footerSocial))
        <div class="footer-social" aria-label="شبکه‌های اجتماعی">
          @foreach($footerSocial as $social)
            <a href="{{ $social['url'] }}" target="_blank" rel="noopener noreferrer" aria-label="{{ $social['title'] ?? $social['name'] ?? 'شبکه اجتماعی فراست' }}"><i class="{{ $social['icon'] ?? 'fa-solid fa-arrow-up-right-from-square' }}"></i></a>
          @endforeach
        </div>
      @endif
    </div>
    <div class="footer-column"><h3>محصولات</h3><a href="{{ route('store') }}">فروشگاه</a><a href="{{ route('editor') }}">تایپ و ویرایش سند</a><a href="{{ route('pricing') }}">تعرفه خدمات</a></div>
    <div class="footer-column"><h3>راهنما</h3><a href="{{ route('blog') }}">مجله فراست</a><a href="/announcements">اطلاعیه‌ها</a><a href="/privacy">حریم خصوصی</a><a href="/terms">قوانین استفاده</a></div>
    <div class="footer-column"><h3>حساب کاربری</h3><a href="{{ route('dashboard') }}">فضای کاربری</a><a href="{{ route('platform.security') }}">امنیت حساب</a><a href="/wishlist">علاقه‌مندی‌ها</a><a href="{{ route('account.marketing-preferences.edit') }}">ترجیحات بازاریابی</a><a href="/support">پشتیبانی</a></div>
  </div>
  <div class="footer-bottom farast-footer-bottom">
    <section class="farast-footer-trust" aria-labelledby="farast-footer-trust-title">
      <div class="farast-footer-trust__heading"><span class="farast-footer-trust__icon"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i></span><div><strong id="farast-footer-trust-title">اعتبار و نمادهای اعتماد</strong><small>وضعیت نمادهای رسمی و اطلاعات شفافیت</small></div></div>
      <a class="farast-footer-trust__link" href="{{ route('trust') }}">مشاهده اطلاعات و وضعیت نمادها <i class="fa-solid fa-arrow-left" aria-hidden="true"></i></a>
    </section>
    <div class="farast-footer-bottom__meta">
      <span>© {{ now()->year }} فراست — تمامی حقوق محفوظ است.</span>
      <div><a href="/refund-policy">بازگشت وجه</a><a href="/terms">قوانین</a><a href="/privacy">حریم خصوصی</a></div>
      <a class="footer-back-top" href="#app-main"><i class="fa-solid fa-arrow-up"></i> بالا</a>
    </div>
  </div>
</footer>@endif
<button type="button" id="farastInstallApp" class="farast-install-app" aria-label="نصب اپلیکیشن فراست" hidden><i class="fa-solid fa-download" aria-hidden="true"></i><span>نصب فراست</span></button>
<div id="farastPwaHelp" class="farast-pwa-help" role="dialog" aria-modal="false" aria-labelledby="farastPwaHelpTitle" hidden><button type="button" class="farast-pwa-help__close" aria-label="بستن">×</button><strong id="farastPwaHelpTitle">افزودن فراست به صفحه اصلی</strong><p>در نوار پایین مرورگر روی «اشتراک‌گذاری» بزنید و سپس «افزودن به صفحه اصلی» را انتخاب کنید.</p></div>
@if(!$isReader)
<button id="farast-assistant-lazy-launcher" type="button" aria-label="بارگذاری همراه صوتی فراست" title="همراه صوتی فراست" aria-busy="false" style="position:fixed;left:calc(env(safe-area-inset-left,0px) + 18px);bottom:calc(env(safe-area-inset-bottom,0px) + 88px);z-index:100051;width:58px;height:58px;border:1px solid rgba(255,255,255,.42);border-radius:21px;cursor:pointer;background:linear-gradient(135deg,#21d4fd 0%,#5877f7 42%,#a855f7 72%,#ec38bc 100%);color:#fff;box-shadow:0 8px 24px rgba(104,91,238,.34),inset 0 1px 0 rgba(255,255,255,.35);display:grid;place-items:center;font-size:23px">
    <i class="fa-solid fa-microphone-lines" aria-hidden="true"></i>
</button>
<style>@media(max-width:600px){#farast-assistant-lazy-launcher{left:calc(env(safe-area-inset-left,0px) + 16px)!important;bottom:calc(env(safe-area-inset-bottom,0px) + 82px)!important;width:54px!important;height:54px!important;border-radius:19px!important}}</style>
@endif

@if(!$isReader)@include('components.support-chat-widget')@endif
@if($isReader)
<script src="/js/farast-pwa.js?v=20261108pwa1"></script><script src="/js/farast-tab-lock.js"></script>
@else
<script src="/js/farast-pwa.js?v=20261108pwa1"></script><script src="/js/farast-tab-lock.js"></script><script src="/js/farast.js"></script><script src="/js/farast-sound.js"></script>@if(!$isAdmin&&!$isDashboard)<script src="/js/farast-app.js"></script><script src="/js/store-cart.js?v=20260929c1"></script>@endif

@endif
@if($isEditor)<script src="/js/editor-layout.js?v=20261014a"></script><script src="/js/editor-core.js?v=20261014g"></script><script src="/js/editor-agent.js?v=20261010a"></script><script src="/js/farast-voice.js?v=20261031serveronly5"></script>@endif
@stack('scripts')@if(!$isReader)<script>
(() => {
  const shell = document.querySelector('.farast-admin');
  const sidebar = shell?.querySelector('.farast-admin-nav');
  const nav = sidebar?.querySelector('nav');
  if (!shell || !sidebar || !nav) return;

  nav.id = nav.id || 'farast-admin-sidebar-links';
  const toggle = document.createElement('button');
  toggle.type = 'button';
  toggle.className = 'farast-admin-nav-toggle';
  toggle.setAttribute('aria-controls', nav.id);
  toggle.innerHTML = '<i class="fa-solid fa-angles-right" aria-hidden="true"></i><span></span>';
  sidebar.insertBefore(toggle, nav);

  const storageKey = 'farast-admin-sidebar-state-v1';
  const readPreference = () => {
    try { return window.localStorage.getItem(storageKey); } catch (_) { return null; }
  };
  const savePreference = value => {
    try { window.localStorage.setItem(storageKey, value); } catch (_) {}
  };
  const applyState = expanded => {
    shell.classList.toggle('is-nav-expanded', expanded);
    shell.classList.toggle('is-nav-collapsed', !expanded);
    toggle.setAttribute('aria-expanded', String(expanded));
    toggle.setAttribute('aria-label', expanded ? 'جمع کردن منوی مدیریت' : 'باز کردن منوی مدیریت');
    toggle.title = expanded ? 'جمع کردن منوی مدیریت' : 'باز کردن منوی مدیریت';
    toggle.querySelector('i').className = expanded
      ? 'fa-solid fa-angles-right' : 'fa-solid fa-angles-left';
    toggle.querySelector('span').textContent = expanded ? 'جمع کردن منو' : 'باز کردن منو';
  };

  const preference = readPreference();
  const initiallyExpanded = preference === 'expanded'
    ? true
    : preference === 'collapsed'
      ? false
      : !window.matchMedia('(max-width: 1200px)').matches;
  applyState(initiallyExpanded);

  toggle.addEventListener('click', () => {
    const expanded = !shell.classList.contains('is-nav-expanded');
    applyState(expanded);
    savePreference(expanded ? 'expanded' : 'collapsed');
  });
})();
</script><script>
(() => {
  const toggle = document.querySelector('[data-mobile-nav-toggle]');
  const nav = document.getElementById('primaryNavigation');
  if (!toggle || !nav) return;
  const close = () => {
    nav.classList.remove('is-open');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.setAttribute('aria-label', 'باز کردن منوی سایت');
    toggle.innerHTML = '<i class="fa-solid fa-bars"></i>';
  };
  toggle.addEventListener('click', () => {
    const open = !nav.classList.contains('is-open');
    nav.classList.toggle('is-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'بستن منوی سایت' : 'باز کردن منوی سایت');
    toggle.innerHTML = open ? '<i class="fa-solid fa-xmark"></i>' : '<i class="fa-solid fa-bars"></i>';
  });
  nav.querySelectorAll('a').forEach(link => link.addEventListener('click', close));
  document.addEventListener('keydown', event => { if (event.key === 'Escape') close(); });
  document.addEventListener('click', event => {
    if (!nav.contains(event.target) && !toggle.contains(event.target)) close();
  });
})();
</script>
<script>
(() => {
  const button = document.getElementById('farast-assistant-lazy-launcher');
  if (!button) return;
  let loading = false;
  button.addEventListener('click', () => {
    if (loading || document.getElementById('farast-global-assistant')) return;
    loading = true;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    const stylesheet = document.createElement('link');
    stylesheet.rel = 'stylesheet';
    stylesheet.href = '/css/farast-assistant.css?v=20261106micStates2';
    const script = document.createElement('script');
    script.src = '/js/farast-assistant.js?v=20261107voiceSession1';
    script.async = true;
    const cssReady = new Promise((resolve, reject) => { stylesheet.onload = resolve; stylesheet.onerror = reject; });
    const scriptReady = new Promise((resolve, reject) => { script.onload = resolve; script.onerror = reject; });
    document.head.appendChild(stylesheet);
    document.body.appendChild(script);
    Promise.all([cssReady, scriptReady]).then(() => {
      const launcher = document.getElementById('farast-assistant-launcher');
      if (!launcher) throw new Error('assistant launcher did not initialize');
      button.remove();
      launcher.click();
    }).catch(() => {
      document.getElementById('farast-global-assistant')?.remove();
      stylesheet.remove();
      script.remove();
      loading = false;
      button.disabled = false;
      button.setAttribute('aria-busy', 'false');
      button.setAttribute('aria-label', 'بارگذاری دوباره همراه صوتی فراست');
      button.title = 'بارگذاری انجام نشد؛ برای تلاش دوباره کلیک کنید';
    });
  });
})();
</script><script>document.documentElement.classList.add('js-ready');</script>@endif
</body></html>
