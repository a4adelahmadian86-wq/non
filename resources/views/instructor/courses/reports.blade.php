@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">گزارش عملکرد آموزشی</span><h1>گزارش دوره</h1><p>{{ $product->title }}</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit', $product) }}">بازگشت به مدیریت دوره</a>
    </div>
    <div class="store-grid">
      <article class="store-panel"><span>کل ثبت‌نام‌ها</span><h2>{{ number_format($report['enrollments_total']) }}</h2></article>
      <article class="store-panel"><span>دسترسی‌های فعال</span><h2>{{ number_format($report['enrollments_active']) }}</h2></article>
      <article class="store-panel"><span>تکمیل‌کنندگان دوره</span><h2>{{ number_format($report['enrollments_completed']) }}</h2></article>
      <article class="store-panel"><span>میانگین پیشرفت</span><h2>{{ number_format($report['average_progress_percent']) }}٪</h2></article>
      <article class="store-panel"><span>درس‌های منتشرشده</span><h2>{{ number_format($report['published_lessons']) }}</h2></article>
    </div>
    <p class="store-alert">گزارش بر اساس ثبت‌نام‌ها و سوابق تکمیل ثبت‌شده در سیستم آموزشی موجود محاسبه شده است. این گزارش جایگزین گزارش مالی، تسویه مدرس یا محاسبه سهم درآمد نیست.</p>
  </div>
</section>
@endsection
