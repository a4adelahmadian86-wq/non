@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page course-access-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div>
        <span class="eyebrow">حفاظت و دسترسی محتوای آموزشی</span>
        <h1>تاریخچه دسترسی به منابع دوره</h1>
        <p>{{ $product->title }}</p>
      </div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit', $product) }}">بازگشت به مدیریت دوره</a>
    </div>

    <div class="store-grid course-access-summary">
      <article class="store-panel"><span>درخواست‌های دسترسی در ۳۰ روز</span><h2>{{ number_format($summary['events_30d']) }}</h2></article>
      <article class="store-panel"><span>فراگیران دارای دسترسی ثبت‌شده</span><h2>{{ number_format($summary['learners_30d']) }}</h2></article>
      <article class="store-panel"><span>نشانه‌های چندشناسه مرورگر در ۱۵ دقیقه اخیر</span><h2>{{ number_format($summary['multi_device_signals']) }}</h2></article>
    </div>

    <div class="store-alert" role="note">
      این گزارش فقط رویداد درخواست منابع داخلی دوره را ثبت می‌کند. مشاهده یک فراگیر از چند شناسه مرورگر در بازه نزدیک صرفاً یک نشانه برای بررسی انسانی است، نه اثبات تخلف. هیچ محدودیت، اخطار یا مسدودسازی خودکاری بر اساس این داده‌ها اعمال نمی‌شود. شناسه خام نشست، نشانی IP و متن User-Agent در این گزارش ذخیره نمی‌شوند.
    </div>

    <section class="store-panel course-access-section">
      <div class="course-access-heading">
        <div><h2>نشانه‌های دسترسی از چند مرورگر/محیط</h2><p>بازه بررسی: ۱۵ دقیقه اخیر تا {{ now()->format('H:i') }}</p></div>
      </div>
      @if($signals->isEmpty())
        <p class="course-access-empty">در بازه بررسی، نشانه چنددستگاهی ثبت‌شده‌ای وجود ندارد.</p>
      @else
        <div class="table-responsive">
          <table class="store-table">
            <thead><tr><th>شناسه ثبت‌نام</th><th>شناسه‌های مرورگر متمایز</th><th>درخواست‌ها</th><th>آخرین دسترسی</th></tr></thead>
            <tbody>
              @foreach($signals as $signal)
                <tr>
                  <td>ثبت‌نام #{{ $signal->enrollment_id }}</td>
                  <td>{{ number_format((int) $signal->distinct_devices) }}</td>
                  <td>{{ number_format((int) $signal->access_count) }}</td>
                  <td>{{ \Illuminate\Support\Carbon::parse($signal->last_accessed_at)->format('Y/m/d H:i:s') }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </section>

    <section class="store-panel course-access-section">
      <div class="course-access-heading"><div><h2>تاریخچه ۳۰ روز اخیر</h2><p>هر ردیف نشان‌دهنده یک درخواست موفق برای دریافت یا پخش منبع است.</p></div></div>
      <div class="table-responsive">
        <table class="store-table">
          <thead><tr><th>شناسه ثبت‌نام</th><th>درس و منبع</th><th>نوع دسترسی</th><th>سیاست منبع</th><th>دستگاه ثبت‌شده</th><th>حجم منبع</th><th>زمان</th></tr></thead>
          <tbody>
            @forelse($events as $event)
              <tr>
                <td>ثبت‌نام #{{ $event->enrollment_id }}</td>
                <td><strong>{{ $event->lesson?->title ?: 'درس حذف‌شده' }}</strong><small>{{ $event->resource?->original_name ?: 'منبع حذف‌شده' }}</small></td>
                <td>{{ $event->access_type === 'stream' ? 'پخش آنلاین' : 'دریافت فایل' }}</td>
                <td>{{ ['legacy'=>'رفتار قبلی','stream_only'=>'فقط پخش آنلاین','downloadable'=>'دانلود مجاز'][$event->delivery_policy] ?? 'نامشخص' }}</td>
                <td>{{ $event->device_label ?: 'شناسه مرورگر در دسترس نبود' }}</td>
                <td>{{ number_format((int) $event->content_bytes / 1024, 1) }} KB</td>
                <td>{{ $event->accessed_at?->format('Y/m/d H:i:s') }}</td>
              </tr>
            @empty
              <tr><td colspan="7" class="course-access-empty">هنوز رویداد دسترسی برای منابع این دوره ثبت نشده است.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <div class="course-access-pagination">{{ $events->links() }}</div>
    </section>
  </div>
</section>
<style>
.course-access-page .store-container{max-width:1180px}.course-access-summary{margin:18px 0}.course-access-summary .store-panel{padding:18px}.course-access-summary .store-panel span{color:var(--st-muted);font-size:.76rem}.course-access-summary h2{margin:8px 0 0;font-size:1.55rem}.course-access-section{margin-top:16px;padding:20px}.course-access-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:14px}.course-access-heading h2{margin:0;font-size:1rem}.course-access-heading p,.course-access-empty{color:var(--st-muted);font-size:.76rem}.course-access-heading p{margin:5px 0 0}.course-access-page .store-table{width:100%;border-collapse:collapse;font-size:.76rem}.course-access-page .store-table th,.course-access-page .store-table td{padding:11px 9px;border-bottom:1px solid var(--st-line);text-align:right;vertical-align:top}.course-access-page .store-table th{color:var(--st-muted);font-weight:700;white-space:nowrap}.course-access-page .store-table td small{display:block;color:var(--st-muted);margin-top:4px}.course-access-pagination{margin-top:14px}
</style>
@endsection
