@extends('layouts.app')
@section('content')
@php
    $adminUser = auth()->user();
@endphp
<div class="farast-admin farast-admin-workspace" dir="rtl">
    <main class="farast-admin-main">
        <header class="farast-admin-topbar">
            <div class="farast-admin-heading">
                <div class="farast-admin-kicker"><span></span> @yield('admin-kicker', 'FARAST CONTROL CENTER')</div>
                @if(trim($__env->yieldContent('admin-title')))
                    <h1>@yield('admin-title')</h1>
                @endif
                @if(trim($__env->yieldContent('admin-subtitle')))
                    <p>@yield('admin-subtitle')</p>
                @elseif(! trim($__env->yieldContent('admin-title')))
                    <p>محیط مدیریت یکپارچه · همه عملیات از یک مرکز</p>
                @endif
            </div>
            <div class="farast-admin-top-actions">
                @yield('admin-actions')
                @if($adminUser)
                <div class="farast-admin-user">
                    <span>{{ mb_substr($adminUser->name ?: 'م', 0, 1) }}</span>
                    <div><b>{{ $adminUser->name ?: 'مدیر فراست' }}</b><small>{{ $adminUser->mobile }}</small></div>
                    <form method="post" action="{{ route('logout') }}">@csrf<button type="submit" aria-label="خروج از حساب" title="خروج از حساب"><i class="fa-solid fa-right-from-bracket"></i></button></form>
                </div>
                @endif
            </div>
        </header>
        @if(session('status'))
            <div class="farast-admin-toast" role="status"><i class="fa-solid fa-circle-check"></i><span>{{ session('status') }}</span></div>
        @endif
        @yield('admin-content')
    </main>
</div>
@endsection
