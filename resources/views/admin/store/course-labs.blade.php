@extends('layouts.admin')
@section('admin-content')
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">آزمایشگاه مرورگری</span><h1>محیط‌های تمرین و آزمون</h1><p>{{ $product->title }} · {{ $course->title }}</p></div>
      <a class="store-outline-btn" href="{{ route('admin.store.course.edit', $product) }}">بازگشت به ساختار دوره</a>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    <div class="store-card" style="padding:16px">
      @forelse($lessons as $lesson)
        <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px 0;border-bottom:1px solid #e5e7eb">
          <div><strong>{{ $lesson->title }}</strong><div class="muted">{{ $lesson->section?->title }} · {{ $lesson->lesson_type }}</div></div>
          <div style="display:flex;align-items:center;gap:10px"><span class="badge">{{ $lesson->lab?->is_enabled ? 'فعال' : ($lesson->lab ? 'غیرفعال' : 'پیکربندی نشده') }}</span><a class="store-outline-btn" href="{{ route('admin.store.course.labs.edit', [$product, $lesson]) }}">تنظیم آزمایشگاه</a></div>
        </div>
      @empty
        <p>برای این دوره هنوز جلسه‌ای تعریف نشده است.</p>
      @endforelse
    </div>
  </div>
</section>
@endsection
