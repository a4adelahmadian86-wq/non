@extends('layouts.admin')

@section('admin-content')
@php
    $roleLabels = [
        \App\Models\User::ROLE_ADMIN => 'مدیر اصلی',
        \App\Models\User::ROLE_ORGANIZATION_MANAGER => 'مدیر سازمان',
        \App\Models\User::ROLE_TEAM_SUPERVISOR => 'سرپرست تیم',
        \App\Models\User::ROLE_EMPLOYEE => 'کارمند',
        \App\Models\User::ROLE_OBSERVER => 'ناظر',
        \App\Models\User::ROLE_GUEST => 'مهمان',
    ];
@endphp
<div class="farast-control-page" dir="rtl">
<header>
    <div>
        <span class="eyebrow">CRM / CUSTOMERS</span>
        <h1>مدیریت مشتریان</h1>
        <p>پروندهٔ مشتریان به‌همراه سفارش‌ها، تیکت‌ها، اسناد و درآمد پرداختی — فقط درون دامنهٔ مجاز شما.</p>
    </div>
    <a href="{{ route('admin.index') }}">بازگشت به مرکز عملیات</a>
</header>

<section class="control-card">
    <form method="get" action="{{ route('admin.crm.customers.index') }}" class="inline-form" style="grid-template-columns:minmax(0,1fr) minmax(0,1fr) minmax(0,1fr) auto;align-items:end">
        <label>جستجو
            <input name="q" value="{{ $filters['q'] }}" placeholder="نام، موبایل یا ایمیل">
        </label>
        <label>نقش
            <select name="role">
                <option value="">همه نقش‌ها</option>
                @foreach(\App\Models\User::DASHBOARD_ROLES as $r)
                    <option value="{{ $r }}" @selected($filters['role'] === $r)>{{ $roleLabels[$r] ?? $r }}</option>
                @endforeach
            </select>
        </label>
        <label>وضعیت
            <select name="customer_status">
                <option value="">همه</option>
                <option value="active" @selected($filters['customer_status'] === 'active')>فعال</option>
                <option value="blocked" @selected($filters['customer_status'] === 'blocked')>مسدود</option>
            </select>
        </label>
        <button type="submit"><i class="fa-solid fa-filter"></i> اعمال فیلتر</button>
    </form>
</section>

<section class="control-card">
    <div class="provider-head">
        <strong>فهرست مشتریان</strong>
        <span>{{ number_format($customers->total()) }} نتیجه</span>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>مشتری</th>
                <th>نقش</th>
                <th>وضعیت</th>
                <th>سفارش‌ها</th>
                <th>تیکت‌ها</th>
                <th>اسناد</th>
                <th>درآمد پرداختی (ریال)</th>
                <th>عضویت</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            @forelse($customers as $customer)
                <tr>
                    <td>
                        {{ $customer->name ?: 'کاربر بدون نام' }}
                        <small>{{ $customer->mobile }} @if($customer->email) · {{ $customer->email }} @endif</small>
                    </td>
                    <td>{{ $roleLabels[$customer->role] ?? $customer->role }}</td>
                    <td>
                        <span class="control-status" style="margin:0;{{ $customer->is_blocked ? 'background:#fdecec;color:#8f1f1f' : 'background:#e8f8ef;color:#197044' }}">
                            {{ $customer->is_blocked ? 'مسدود' : 'فعال' }}
                        </span>
                    </td>
                    <td>{{ number_format((int) $customer->orders_count) }}</td>
                    <td>{{ number_format((int) $customer->tickets_count) }}</td>
                    <td>{{ number_format((int) $customer->documents_count) }}</td>
                    <td>{{ number_format((int) $customer->paid_revenue_rials) }}</td>
                    <td>{{ $customer->created_at?->format('Y/m/d') }}</td>
                    <td><a class="control-link" style="margin:0" href="{{ route('admin.crm.customers.show', $customer) }}">پرونده مشتری</a></td>
                </tr>
            @empty
                <tr><td colspan="9">مشتری‌ای با این فیلترها در دامنهٔ دسترسی شما یافت نشد.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div style="margin-top:14px">{{ $customers->links() }}</div>
</section>
</div>
@endsection
