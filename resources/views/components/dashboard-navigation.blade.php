@php
    $navigation = app(\App\Services\DashboardNavigationService::class)->forUser(auth()->user());
    $isAdminNavigation = auth()->user()?->isAdmin() === true;
@endphp

<aside class="farast-dashboard-nav" aria-label="ناوبری فضای کاری" data-dashboard-nav>
    <div class="farast-dashboard-nav__brand">
        <span class="farast-dashboard-nav__mark" aria-hidden="true"><i></i><i></i><i></i><i></i><b></b></span>
        <div class="farast-dashboard-nav__brand-copy"><strong>فراست</strong><small>{{ $isAdminNavigation ? 'مرکز عملیات' : 'فضای کاری' }}</small></div>
        <div class="farast-dashboard-nav__brand-actions">
            @include('components.notification-bell')
            <button type="button" class="farast-dashboard-nav__collapse" data-dashboard-nav-toggle aria-expanded="true" aria-controls="farast-dashboard-groups" aria-label="جمع کردن منوی داشبورد" title="جمع کردن منو" disabled><i class="fa-solid fa-angles-right" aria-hidden="true"></i></button>
        </div>
    </div>
    <nav id="farast-dashboard-groups" class="farast-dashboard-nav__groups">
        @foreach($navigation as $group)
            @php $hasActive = collect($group['items'])->contains(fn ($item) => !empty($item['active'])); @endphp
            <details class="farast-dashboard-nav__group" data-dashboard-nav-group @if($hasActive) open @endif>
                <summary aria-label="{{ $group['label'] }}" title="{{ $group['label'] }}" aria-expanded="{{ $hasActive ? 'true' : 'false' }}"><span><i class="fa-solid {{ $group['icon'] }}" aria-hidden="true"></i><b>{{ $group['label'] }}</b><em class="farast-dashboard-nav__count">{{ count($group['items']) }}</em></span><i class="fa-solid fa-chevron-down farast-dashboard-nav__chevron" aria-hidden="true"></i></summary>
                <div class="farast-dashboard-nav__items">
                    @foreach($group['items'] as $item)
                        @if(!empty($item['href']) && empty($item['disabled']))
                            <a href="{{ $item['href'] }}" class="{{ !empty($item['active']) ? 'is-active' : '' }}" aria-label="{{ $item['label'] }}" title="{{ $item['label'] }}" @if(!empty($item['active'])) aria-current="page" @endif>
                                <i class="fa-solid {{ $item['icon'] }}" aria-hidden="true"></i><span>{{ $item['label'] }}</span>
                                @if(!empty($item['badge']) && (int)$item['badge'] > 0)<em class="farast-nav-badge" aria-label="{{ (int)$item['badge'] }} مورد">{{ (int)$item['badge'] > 99 ? '99+' : (int)$item['badge'] }}</em>@endif
                            </a>
                        @else
                            <span class="farast-dashboard-nav__placeholder" aria-disabled="true" title="این بخش هنوز مسیر عملیاتی ندارد">
                                <i class="fa-solid {{ $item['icon'] }}" aria-hidden="true"></i><span>{{ $item['label'] }}</span><small>در حال توسعه</small>
                            </span>
                        @endif
                    @endforeach
                </div>
            </details>
        @endforeach
    </nav>
    <div class="farast-dashboard-nav__footer">
        <a href="{{ route('dashboard.workbench') }}"><i class="fa-solid fa-sliders" aria-hidden="true"></i><span>{{ $isAdminNavigation ? 'مدیریت میزکارها' : 'میزکار من' }}</span></a>
        @if(app(\App\Services\GovernanceService::class)->canAccessPanel(auth()->user()))
        <a href="{{ route('governance.show') }}"><i class="fa-solid fa-sitemap" aria-hidden="true"></i><span>حاکمیت و دسترسی</span></a>
        @endif
        <a href="{{ route('platform.security') }}"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i><span>امنیت حساب</span></a>
        <a href="{{ route('home') }}"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i><span>بازگشت به سایت</span></a>
        <form method="post" action="{{ route('logout') }}"><button type="submit"><i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i><span>خروج از حساب</span></button>@csrf</form>
    </div>
</aside>

@push('scripts')
<script>
(() => {
    const nav = document.querySelector('[data-dashboard-nav]');
    const toggle = nav?.querySelector('[data-dashboard-nav-toggle]');
    if (!nav || !toggle) return;
    const key = 'farast.dashboard.nav.collapsed';
    const setCollapsed = (collapsed) => {
        nav.classList.toggle('is-collapsed', collapsed);
        toggle.setAttribute('aria-expanded', String(!collapsed));
        toggle.setAttribute('aria-label', collapsed ? 'باز کردن منوی داشبورد' : 'جمع کردن منوی داشبورد');
        toggle.title = collapsed ? 'باز کردن منو' : 'جمع کردن منو';
        toggle.innerHTML = collapsed
            ? '<i class="fa-solid fa-angles-left" aria-hidden="true"></i>'
            : '<i class="fa-solid fa-angles-right" aria-hidden="true"></i>';
    };
    try { setCollapsed(localStorage.getItem(key) === '1'); } catch (_) { setCollapsed(false); }

    const syncFragmentActive = () => {
        const hash = window.location.hash;
        nav.querySelectorAll('a[href]').forEach((link) => {
            const target = new URL(link.href, window.location.href);
            if (target.pathname !== window.location.pathname || target.search !== window.location.search) return;
            const active = hash ? target.hash === hash : target.hash === '';
            link.classList.toggle('is-active', active);
            if (active) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });
    };
    syncFragmentActive();
    window.addEventListener('hashchange', syncFragmentActive);

    // Keep the navigation compact: only one top-level branch may be expanded.
    const groups = [...nav.querySelectorAll('[data-dashboard-nav-group]')];
    groups.forEach((group) => {
        group.querySelector('summary')?.setAttribute('aria-expanded', String(group.open));
        group.addEventListener('toggle', () => {
            if (group.open) {
                groups.forEach((other) => {
                    if (other !== group && other.open) other.open = false;
                });
            }
            group.querySelector('summary')?.setAttribute('aria-expanded', String(group.open));
        });
    });

    toggle.addEventListener('click', () => {
        const collapsed = !nav.classList.contains('is-collapsed');
        setCollapsed(collapsed);
        try { localStorage.setItem(key, collapsed ? '1' : '0'); } catch (_) {}
    });
    // Do not expose an inert control before its state and click handler are ready.
    toggle.disabled = false;
    nav.dataset.navReady = 'true';
})();
</script>
@endpush
