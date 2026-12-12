@php
    $__u = auth()->user();
    $__roleLabel = $__u->isAdmin() ? 'مدیر اصلی' : app(\App\Services\DashboardWorkbenchService::class)->roleLabel((string) ($__u->role ?: 'user'));
@endphp
<div class="dash-topbar" data-dashboard-topbar>
    <form class="dash-topbar__search" action="{{ route('search') }}" method="get" role="search">
        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" placeholder="جستجو در محصولات، مقاله‌ها و خدمات..." aria-label="جستجو در فراست" autocomplete="off">
    </form>
    <nav class="dash-topbar__links" aria-label="میانبرهای سراسری">
        <a href="{{ route('store') }}"><i class="fa-solid fa-store" aria-hidden="true"></i><span>فروشگاه</span></a>
        <a href="{{ route('cart') }}"><i class="fa-solid fa-bag-shopping" aria-hidden="true"></i><span>سبد خرید</span></a>
        <a href="{{ route('editor') }}"><i class="fa-solid fa-pen-ruler" aria-hidden="true"></i><span>ویرایشگر</span></a>
    </nav>
    <a class="dash-topbar__user" href="{{ route('platform.security') }}" title="امنیت و تنظیمات حساب">
        <span class="dash-topbar__avatar">{{ mb_substr($__u->name ?: 'ف', 0, 1) }}</span>
        <span class="dash-topbar__who"><b>{{ $__u->name ?: 'کاربر فراست' }}</b><small>{{ $__roleLabel }}</small></span>
    </a>
</div>
