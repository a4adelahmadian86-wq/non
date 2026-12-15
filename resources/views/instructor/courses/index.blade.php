@extends('layouts.admin')
@section('admin-content')
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">فضای مدرس</span><h1>دوره‌های تحت مسئولیت من</h1><p>فقط دوره‌هایی نمایش داده می‌شوند که انتساب فعال شما به آن‌ها ثبت شده است.</p></div>
      @if(app(\App\Services\AuthorizationService::class)->allows(auth()->user(), 'courses.create'))<a class="store-primary-btn" href="{{ route('instructor.courses.create') }}">ایجاد پیش‌نویس دوره</a>@endif
    </div>
    @if($courses->isEmpty())
      <div class="store-panel"><h2>هنوز دوره‌ای به شما منتسب نشده است</h2><p>پس از انتساب دوره توسط مدیریت مجاز، آن را در همین بخش خواهید دید.</p></div>
    @else
      <div class="store-grid">
        @foreach($courses as $product)
          <article class="store-panel">
            <h2>{{ $product->title }}</h2>
            <p>{{ $product->course?->subtitle }}</p>
            <p>وضعیت محصول: {{ $product->status === 'published' ? 'منتشرشده' : 'در حال آماده‌سازی' }}</p>
            <a class="store-primary-btn" href="{{ route('instructor.store.course.edit', $product) }}">مدیریت محتوای دوره</a>
          </article>
        @endforeach
      </div>
      {{ $courses->links() }}
    @endif
  </div>
</section>
@endsection
