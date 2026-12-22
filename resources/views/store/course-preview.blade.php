@extends('layouts.app')
@section('content')
<section class="store-page" dir="rtl">
  <div class="store-container course-preview-page">
    <div class="store-section-head"><div><span class="eyebrow">جلسه نمونه رایگان · {{ $product->title }}</span><h1>{{ $lesson->title }}</h1><p>{{ $lesson->summary }}</p></div><a class="store-outline-btn" href="{{ route('store.product',$product->slug) }}">بازگشت به صفحه دوره</a></div>
    <article class="store-panel">
      @if($lesson->video_url)<div class="course-preview-media"><i class="fa-solid fa-circle-play"></i><span>ویدئوی نمونه</span><a href="{{ $lesson->video_url }}" target="_blank" rel="noopener noreferrer">مشاهده ویدئو در تب جدید</a></div>@endif
      @if($lesson->content)
        <section class="farast-reader farast-reader--lesson" dir="rtl" data-reader-root data-theme="dark" data-product-id="course-preview-{{ $lesson->id }}" data-reader-mode="preview" aria-label="پیش‌نمایش جلسه">
          <nav class="farast-reader-toolbar" aria-label="ابزارهای مطالعه پیش‌نمایش">
            <div class="farast-reader-toolgroup">
              <button type="button" id="reader-zoom-out" class="reader-tool" title="کوچک‌نمایی" aria-label="کوچک‌نمایی"><i class="fa-solid fa-minus"></i></button>
              <output id="reader-zoom-label" class="reader-zoom-label">۱۰۰٪</output>
              <button type="button" id="reader-zoom-in" class="reader-tool" title="بزرگ‌نمایی" aria-label="بزرگ‌نمایی"><i class="fa-solid fa-plus"></i></button>
              <button type="button" id="reader-fit" class="reader-tool reader-tool-wide" aria-label="تناسب عرض" title="تناسب عرض"><i class="fa-solid fa-arrows-left-right-to-line" aria-hidden="true"></i><span class="reader-tool-label">تناسب عرض</span></button>
            </div>
            <div class="farast-reader-toolgroup">
              <button type="button" id="reader-theme" class="reader-tool" title="تغییر پوسته" aria-label="تغییر پوسته"><i class="fa-solid fa-sun"></i></button>
            </div>
          </nav>
          <div class="farast-reader-progress" role="progressbar" aria-label="پیشرفت مطالعه پیش‌نمایش" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span id="reader-progress"></span></div>
          <main class="farast-reader-canvas" id="reader-stage" aria-label="پیش‌نمایش جلسه">
            <div class="farast-reader-pages" id="reader-pages">
              <article class="farast-reader-page-item is-active" data-index="0" data-reader-page="1">
                <div class="farast-reader-page-content">
                  <div class="farast-reader-document farast-reader-lesson-document" data-reader-document-page aria-label="محتوای پیش‌نمایش جلسه">
                    <div class="farast-pdf-text-layer" data-reader-text-layer><div class="body">{!! nl2br(e($lesson->content)) !!}</div></div>
                  </div>
                </div>
              </article>
            </div>
          </main>
        </section>
      @endif
      <div class="course-preview-cta"><span>برای مشاهده همه جلسات و منابع این دوره، به جمع دانشجویان دوره بپیوندید.</span><a class="store-primary-btn" href="{{ route('store.product',$product->slug) }}">مشاهده قیمت و تهیه دوره</a></div>
    </article>
  </div>
</section>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261107preview1">
<link rel="stylesheet" href="/css/farast-reader.css?v=20261222lessonreader1">
<style>
.course-preview-page{max-width:900px}.course-preview-page .store-panel{padding:24px}.course-preview-page .body{font-size:.88rem;line-height:2.1;color:#40536d}.course-preview-media{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:16px;background:#f4f8fd;border:1px solid var(--st-line);border-radius:12px;margin-bottom:18px}.course-preview-media i{font-size:1.5rem;color:var(--st-blue)}.course-preview-media span{font-weight:800;flex:1}.course-preview-media a{font-size:.75rem;color:var(--st-blue)}.course-preview-cta{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;border-top:1px solid var(--st-line);margin-top:20px;padding-top:18px}.course-preview-cta span{font-size:.75rem;color:var(--st-muted)}
</style>
@endpush
@push('scripts')
<script src="/js/farast-reader-storage.js?v=20261111durable4"></script>
<script src="/js/farast-reader.js?v=20261222lessonreader1"></script>
@endpush
