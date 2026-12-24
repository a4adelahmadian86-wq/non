@extends('layouts.admin')

@section('admin-content')
@php
    $customer = $payload['customer'];
    $metrics = $payload['metrics'];
    $timeline = $payload['timeline'];
    $notes = $payload['notes'];
    $followUps = $payload['follow_ups'];
    $customerId = $customer['id'];
    $roleLabels = [
        \App\Models\User::ROLE_ADMIN => 'مدیر اصلی',
        \App\Models\User::ROLE_ORGANIZATION_MANAGER => 'مدیر سازمان',
        \App\Models\User::ROLE_TEAM_SUPERVISOR => 'سرپرست تیم',
        \App\Models\User::ROLE_EMPLOYEE => 'کارمند',
        \App\Models\User::ROLE_OBSERVER => 'ناظر',
        \App\Models\User::ROLE_GUEST => 'مهمان',
    ];
    $typeLabels = [
        'order' => 'سفارش', 'ticket' => 'تیکت', 'typing_document' => 'سند تایپ', 'payment' => 'پرداخت',
        'usage_charge' => 'مصرف اعتبار', 'usage_refund' => 'بازپرداخت اعتبار', 'wallet_transaction' => 'کیف پول',
        'store_entitlement' => 'دسترسی فروشگاه', 'store_download' => 'دریافت فایل', 'farast_project' => 'پروژه',
        'farast_document' => 'سند فراست', 'farast_document_version' => 'نسخه سند', 'course_enrollment' => 'ثبت‌نام دوره',
        'ticket_message' => 'پیام تیکت',
    ];
    $followStatus = ['open' => 'باز', 'completed' => 'انجام‌شده', 'cancelled' => 'لغوشده'];
    $priorityLabels = ['high' => 'بالا', 'normal' => 'عادی', 'low' => 'کم'];
    $dt = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('Y/m/d H:i') : '—';
@endphp
<div class="farast-control-page" dir="rtl">
<header>
    <div>
        <span class="eyebrow">CRM / CUSTOMER 360</span>
        <h1>{{ $customer['name'] ?: 'کاربر بدون نام' }}</h1>
        <p>
            {{ $customer['mobile'] }} @if($customer['email']) · {{ $customer['email'] }} @endif
            · {{ $roleLabels[$customer['role']] ?? $customer['role'] }}
            · {{ $customer['is_blocked'] ? 'مسدود' : 'فعال' }}
            · عضویت از {{ $dt($customer['created_at']) }}
        </p>
    </div>
    <a href="{{ route('admin.crm.customers.index') }}">بازگشت به فهرست مشتریان</a>
</header>

@if($errors->any())
<div class="control-success" role="alert" style="background:#fdecec;border-color:#f1b7b7;color:#8f1f1f">
    <i class="fa-solid fa-circle-exclamation"></i> {{ $errors->first() }}
</div>
@endif

<section class="control-metrics">
    <article><small>سفارش‌ها</small><strong>{{ number_format((int) $metrics['orders_count']) }}</strong></article>
    <article><small>تیکت‌ها</small><strong>{{ number_format((int) $metrics['tickets_count']) }}</strong></article>
    <article><small>اسناد</small><strong>{{ number_format((int) $metrics['typing_documents_count']) }}</strong></article>
    <article><small>درآمد پرداختی (ریال)</small><strong>{{ number_format((int) $metrics['paid_revenue_rials']) }}</strong></article>
    <article><small>پروژه‌ها</small><strong>{{ number_format((int) $metrics['projects_count']) }}</strong></article>
    <article><small>سندهای فراست</small><strong>{{ number_format((int) $metrics['farast_documents_count']) }}</strong></article>
    <article><small>ثبت‌نام دوره</small><strong>{{ number_format((int) $metrics['course_enrollments_count']) }}</strong></article>
    <article><small>دسترسی‌های فروشگاه</small><strong>{{ number_format((int) $metrics['store_library_items_count']) }}</strong></article>
</section>

<div class="control-grid" style="grid-template-columns:minmax(0,1fr) minmax(0,1fr)">
<section class="control-card">
    <div class="provider-head">
        <strong><i class="fa-solid fa-note-sticky"></i> یادداشت‌های داخلی</strong>
        <span>{{ $notes->count() }} مورد</span>
    </div>
    <form method="post" action="{{ route('admin.crm.customers.notes.store', $customerId) }}" style="display:grid;gap:10px">
        @csrf
        <label>یادداشت جدید
            <textarea name="note" rows="3" required minlength="2" maxlength="5000" placeholder="یادداشت داخلی تیم درباره این مشتری (فقط برای کارکنان مجاز قابل مشاهده است)"></textarea>
        </label>
        <button type="submit"><i class="fa-solid fa-floppy-disk"></i> ثبت یادداشت</button>
    </form>
    <div style="margin-top:14px;display:grid;gap:10px">
        @forelse($notes as $note)
            <div style="border:1px solid #e4e9f0;border-radius:10px;padding:10px 12px">
                <p style="margin:0 0 6px">{{ $note->note }}</p>
                <small style="color:#7c8a9e">{{ $note->author_name ?: 'سیستم' }} · {{ $dt($note->created_at) }}</small>
            </div>
        @empty
            <div class="control-status">هنوز یادداشتی برای این مشتری ثبت نشده است.</div>
        @endforelse
    </div>
</section>

<section class="control-card">
    <div class="provider-head">
        <strong><i class="fa-solid fa-calendar-check"></i> پیگیری‌ها</strong>
        <span>{{ $followUps->count() }} مورد</span>
    </div>
    <form method="post" action="{{ route('admin.crm.customers.followups.store', $customerId) }}" style="display:grid;gap:10px">
        @csrf
        <label>عنوان پیگیری
            <input name="title" required maxlength="180" value="{{ old('title') }}" placeholder="مثلاً تماس برای بررسی رضایت">
        </label>
        <label>توضیح
            <textarea name="description" rows="2" maxlength="4000" placeholder="جزئیات اختیاری">{{ old('description') }}</textarea>
        </label>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
            <label>اولویت
                <select name="priority">
                    <option value="normal">عادی</option>
                    <option value="high">بالا</option>
                    <option value="low">کم</option>
                </select>
            </label>
            <label>مهلت
                <input type="datetime-local" name="due_at" value="{{ old('due_at') }}">
            </label>
        </div>
        <button type="submit"><i class="fa-solid fa-plus"></i> ثبت پیگیری</button>
    </form>
    <div style="margin-top:14px;display:grid;gap:10px">
        @forelse($followUps as $followUp)
            <div style="border:1px solid #e4e9f0;border-radius:10px;padding:10px 12px;display:grid;gap:8px">
                <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap">
                    <div>
                        <b>{{ $followUp->title }}</b>
                        @if($followUp->description)<small style="display:block;color:#7c8a9e">{{ $followUp->description }}</small>@endif
                        <small style="display:block;color:#7c8a9e">مسئول: {{ $followUp->assignee_name ?: '—' }} · اولویت: {{ $priorityLabels[$followUp->priority] ?? $followUp->priority }} · مهلت: {{ $dt($followUp->due_at) }}</small>
                    </div>
                    <span class="control-status" style="margin:0">{{ $followStatus[$followUp->status] ?? $followUp->status }}</span>
                </div>
                <form method="post" action="{{ route('admin.crm.customers.followups.update', [$customerId, $followUp->id]) }}" style="display:flex;gap:8px;align-items:center">
                    @csrf
                    @method('PATCH')
                    <select name="status" style="width:auto;margin:0;padding:6px 8px">
                        @foreach($followStatus as $key => $label)
                            <option value="{{ $key }}" @selected($followUp->status === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <button type="submit" style="padding:7px 10px">ذخیره وضعیت</button>
                </form>
            </div>
        @empty
            <div class="control-status">پیگیری‌ای برای این مشتری ثبت نشده است.</div>
        @endforelse
    </div>
</section>
</div>

<section class="control-card">
    <div class="provider-head">
        <strong><i class="fa-solid fa-timeline"></i> رویدادهای اخیر پرونده</strong>
        <span>{{ $timeline->count() }} رویداد</span>
    </div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>زمان</th><th>نوع</th><th>عنوان</th><th>وضعیت</th></tr></thead>
            <tbody>
            @forelse($timeline as $event)
                <tr>
                    <td>{{ $dt($event['created_at'] ?? null) }}</td>
                    <td>{{ $typeLabels[$event['type'] ?? ''] ?? ($event['type'] ?? '—') }}</td>
                    <td>{{ $event['title'] ?? '—' }}</td>
                    <td>{{ $event['status'] ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="4">رویدادی برای این مشتری ثبت نشده است.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
</div>
@endsection
