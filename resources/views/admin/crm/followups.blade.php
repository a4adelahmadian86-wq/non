@extends('layouts.admin')

@section('admin-content')
<div class="farast-control-page" dir="rtl">
<header>
    <div>
        <span class="eyebrow">CRM / FOLLOW-UPS</span>
        <h1>پیگیری‌های مشتریان</h1>
        <p>کارهای پیگیری باز و بسته‌شدهٔ تیم — فقط پیگیری‌های مشتریان درون دامنهٔ مجاز شما نمایش داده می‌شود.</p>
    </div>
    <a href="{{ route('admin.index') }}">بازگشت به مرکز عملیات</a>
</header>

<section class="control-card">
    <form method="get" action="{{ route('admin.crm.followups.index') }}" class="inline-form" style="grid-template-columns:minmax(0,1fr) minmax(0,1fr) auto auto;align-items:end">
        <label>وضعیت
            <select name="status">
                <option value="">همه</option>
                <option value="open" @selected($filters['status'] === 'open')>باز</option>
                <option value="completed" @selected($filters['status'] === 'completed')>انجام‌شده</option>
                <option value="cancelled" @selected($filters['status'] === 'cancelled')>لغوشده</option>
            </select>
        </label>
        <label>اولویت
            <select name="priority">
                <option value="">همه</option>
                <option value="high" @selected($filters['priority'] === 'high')>بالا</option>
                <option value="normal" @selected($filters['priority'] === 'normal')>عادی</option>
                <option value="low" @selected($filters['priority'] === 'low')>کم</option>
            </select>
        </label>
        <label style="display:flex;align-items:center;gap:6px;margin:0">
            <input type="hidden" name="overdue" value="0">
            <input type="checkbox" name="overdue" value="1" @checked($filters['overdue']) style="width:auto;margin:0"> فقط دیرشده‌ها
        </label>
        <button type="submit"><i class="fa-solid fa-filter"></i> اعمال فیلتر</button>
    </form>
</section>

<section class="control-card">
    <div class="provider-head">
        <strong>فهرست پیگیری‌ها</strong>
        <span>{{ number_format($tasks->total()) }} مورد</span>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>مشتری</th>
                <th>کار پیگیری</th>
                <th>مسئول</th>
                <th>اولویت</th>
                <th>مهلت</th>
                <th>وضعیت</th>
                <th>ثبت</th>
                <th>تغییر وضعیت</th>
            </tr>
            </thead>
            <tbody>
            @forelse($tasks as $task)
                @php
                    $statusLabels = ['open' => 'باز', 'completed' => 'انجام‌شده', 'cancelled' => 'لغوشده'];
                    $priorityLabels = ['high' => 'بالا', 'normal' => 'عادی', 'low' => 'کم'];
                    $overdue = $task->status === 'open' && $task->due_at && \Illuminate\Support\Carbon::parse($task->due_at)->isPast();
                @endphp
                <tr>
                    <td><a class="control-link" style="margin:0" href="{{ route('admin.crm.customers.show', $task->customer_id) }}">{{ $task->customer_name }}</a></td>
                    <td>
                        {{ $task->title }}
                        @if($task->description)<small>{{ \Illuminate\Support\Str::limit($task->description, 140) }}</small>@endif
                    </td>
                    <td>{{ $task->assignee_name ?: '—' }}</td>
                    <td>{{ $priorityLabels[$task->priority] ?? $task->priority }}</td>
                    <td @if($overdue) style="color:#8f1f1f;font-weight:700" @endif>
                        {{ $task->due_at ? \Illuminate\Support\Carbon::parse($task->due_at)->format('Y/m/d H:i') : '—' }}
                        @if($overdue)<small>دیرشده</small>@endif
                    </td>
                    <td>{{ $statusLabels[$task->status] ?? $task->status }}</td>
                    <td>{{ $task->created_at ? \Illuminate\Support\Carbon::parse($task->created_at)->format('Y/m/d') : '—' }}</td>
                    <td>
                        <form method="post" action="{{ route('admin.crm.customers.followups.update', [$task->customer_id, $task->id]) }}" style="display:flex;gap:6px;align-items:center">
                            @csrf
                            @method('PATCH')
                            <select name="status" style="width:auto;margin:0;padding:6px 8px">
                                @foreach($statusLabels as $key => $label)
                                    <option value="{{ $key }}" @selected($task->status === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <button type="submit" style="padding:7px 10px">ثبت</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">پیگیری‌ای با این فیلترها ثبت نشده است.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div style="margin-top:14px">{{ $tasks->links() }}</div>
</section>
</div>
@endsection
