@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">مدیریت فراگیران</span><h1>فراگیران دوره</h1><p>{{ $product->title }} · {{ $enrollments->total() }} ثبت‌نام در سوابق دوره</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit', $product) }}">بازگشت به مدیریت دوره</a>
    </div>
    <form method="get" class="store-panel" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap">
      <label style="flex:1;min-width:220px">جست‌وجوی نام یا شماره همراه
        <input type="search" name="q" value="{{ $search }}" maxlength="120" placeholder="نام یا شماره همراه فراگیر">
      </label>
      <button class="store-primary-btn" type="submit">جست‌وجو</button>
    </form>
    <div class="store-panel" style="overflow:auto">
      <table class="store-table" style="width:100%">
        <thead><tr><th>فراگیر</th><th>ثبت‌نام</th><th>پیشرفت</th><th>وضعیت دسترسی</th></tr></thead>
        <tbody>
        @forelse($enrollments as $enrollment)
          @php($active = $enrollment->libraryItem && !$enrollment->libraryItem->revoked_at && $enrollment->starts_at->lte(now()) && (!$enrollment->expires_at || $enrollment->expires_at->isFuture()))
          <tr>
            <td><strong>{{ $enrollment->user?->name ?? 'کاربر حذف‌شده' }}</strong><br><small>{{ $enrollment->user?->mobile ?? '—' }}</small></td>
            <td>{{ $enrollment->starts_at?->format('Y/m/d') ?? '—' }}</td>
            <td>{{ $enrollment->progress_percent }}٪ <small>({{ $enrollment->completed_lessons_count }} از {{ $totalLessons }} درس منتشرشده)</small></td>
            <td>{{ $active ? 'فعال' : ($enrollment->libraryItem?->revoked_at ? 'لغوشده' : 'منقضی یا هنوز آغازنشده') }}</td>
          </tr>
        @empty
          <tr><td colspan="4">برای این جست‌وجو ثبت‌نامی پیدا نشد.</td></tr>
        @endforelse
        </tbody>
      </table>
      {{ $enrollments->links() }}
    </div>
    <p class="store-alert">این نما برای مشاهده و پیگیری آموزشی است. وضعیت خرید، لغو دسترسی و تغییرات مالی از مسیرهای مرکزی سفارش و مجوز کتابخانه مدیریت می‌شوند و از این صفحه قابل دستکاری نیستند.</p>
  </div>
</section>
@endsection
