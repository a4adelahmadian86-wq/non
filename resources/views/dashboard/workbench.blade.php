@extends('layouts.app')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/user-dashboard.css') }}?v=20261107a">
<link rel="stylesheet" href="{{ asset('css/dashboard-workbench.css') }}?v=20261209a">
@endpush

@section('content')
<div class="container user-dashboard workbench" dir="rtl">
    <header class="user-dashboard__hero">
        <div>
            <span class="user-dashboard__eyebrow"><i class="fa-solid fa-sliders"></i> میزکار</span>
            <h1>{{ $isAdmin ? 'مدیریت میزکارها' : 'میزکار من' }}</h1>
            <p>پنل یکی است؛ آنچه می‌بینید بر پایه مسئولیت و مجوزهای واقعی شما تنظیم می‌شود. ترتیب منو ثابت است.</p>
        </div>
        <div class="user-dashboard__hero-actions">
            <a class="user-dashboard__button user-dashboard__button--quiet" href="{{ route('dashboard') }}"><i class="fa-solid fa-arrow-right"></i> بازگشت به داشبورد</a>
        </div>
    </header>

    @if(session('status'))<div class="workbench__flash" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="workbench__flash workbench__flash--error" role="alert">{{ $errors->first() }}</div>@endif

    {{-- شخصی‌سازی میزکار خود کاربر --}}
    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head">
            <div><span class="user-dashboard__kicker">شخصی‌سازی</span><h2>میزکار شخصی من</h2>
                <p>فقط از میان امکاناتی که مجوز واقعی آن را دارید می‌توانید اضافه یا حذف کنید. موارد قفل‌شده را مدیر اصلی اجباری کرده است.</p></div>
        </div>

        @if($canPersonalize)
            <form method="post" action="{{ route('dashboard.workbench.update') }}">
                @csrf
                @foreach($groups as $group)
                    <fieldset class="workbench__group">
                        <legend><i class="fa-solid {{ $group['icon'] }}"></i> {{ $group['label'] }}</legend>
                        <div class="workbench__items">
                            @foreach($group['items'] as $item)
                                @php $locked = in_array($item['key'], $mandatory, true); @endphp
                                <label class="workbench__item {{ $locked ? 'is-locked' : '' }}">
                                    <input type="checkbox" name="selected[]" value="{{ $item['key'] }}" @checked(in_array($item['key'], $visible, true) || $locked) @disabled($locked)>
                                    <i class="fa-solid {{ $item['icon'] }}"></i>
                                    <span>{{ $item['label'] }}</span>
                                    @if($locked)<em><i class="fa-solid fa-lock"></i> اجباری</em>@endif
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach
                <div class="workbench__actions">
                    <button type="submit" class="user-dashboard__button user-dashboard__button--primary"><i class="fa-solid fa-floppy-disk"></i> ذخیره میزکار</button>
                </div>
            </form>
            <form method="post" action="{{ route('dashboard.workbench.reset') }}" class="workbench__reset">
                @csrf @method('DELETE')
                <button type="submit" class="user-dashboard__button user-dashboard__button--quiet"><i class="fa-solid fa-rotate-left"></i> بازگشت به پیش‌فرض نقش</button>
            </form>
        @else
            <div class="user-dashboard__empty user-dashboard__empty--small"><i class="fa-solid fa-lock"></i>
                <span>میزکار حساب شما توسط مدیریت تنظیم می‌شود. پس از ارتقای حساب، امکان شخصی‌سازی فعال خواهد شد.</span></div>
        @endif
    </section>

    {{-- میزکار پیش‌فرض نقش‌ها: فقط مدیر اصلی --}}
    @if($isAdmin)
    <section class="user-dashboard__panel">
        <div class="user-dashboard__panel-head">
            <div><span class="user-dashboard__kicker">مدیر اصلی</span><h2>میزکار پیش‌فرض نقش‌ها</h2>
                <p>مشخص کنید هر نقش چه چیزهایی را به‌طور پیش‌فرض ببیند و کدام‌ها اجباری باشند. مجوز واقعی همچنان جداگانه و در سمت سرور بررسی می‌شود؛ این فهرست فقط نمایش را تنظیم می‌کند.</p></div>
        </div>

        <nav class="workbench__tabs" aria-label="نقش‌ها">
            @foreach($roles as $key => $label)
                <a href="{{ route('dashboard.workbench', ['role' => $key]) }}" class="{{ $selectedRole === $key ? 'is-active' : '' }}">{{ $label }}</a>
            @endforeach
        </nav>

        <form method="post" action="{{ route('dashboard.workbench.roles.update', ['role' => $selectedRole]) }}">
            @csrf
            @foreach($catalog as $group)
                <fieldset class="workbench__group">
                    <legend><i class="fa-solid {{ $group['icon'] }}"></i> {{ $group['label'] }}</legend>
                    <div class="workbench__items workbench__items--role">
                        @foreach($group['items'] as $item)
                            @php
                                $on = $roleProfile['enabled'] === null || in_array($item['key'], $roleProfile['enabled'], true);
                                $must = in_array($item['key'], $roleProfile['mandatory'], true);
                            @endphp
                            <div class="workbench__item workbench__item--role">
                                <i class="fa-solid {{ $item['icon'] }}"></i>
                                <span>{{ $item['label'] }}</span>
                                <label><input type="checkbox" name="enabled[]" value="{{ $item['key'] }}" @checked($on)> فعال</label>
                                <label><input type="checkbox" name="mandatory[]" value="{{ $item['key'] }}" @checked($must)> اجباری</label>
                            </div>
                        @endforeach
                    </div>
                </fieldset>
            @endforeach
            <div class="workbench__actions">
                <button type="submit" class="user-dashboard__button user-dashboard__button--primary"><i class="fa-solid fa-floppy-disk"></i> ذخیره پیش‌فرض {{ $roles[$selectedRole] }}</button>
            </div>
        </form>
        <form method="post" action="{{ route('dashboard.workbench.roles.reset', ['role' => $selectedRole]) }}" class="workbench__reset">
            @csrf @method('DELETE')
            <button type="submit" class="user-dashboard__button user-dashboard__button--quiet"><i class="fa-solid fa-rotate-left"></i> بازگشت این نقش به حالت پیش‌فرض سیستم</button>
        </form>
    </section>
    @endif
</div>
@endsection
