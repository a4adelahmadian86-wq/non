@extends('layouts.app')

@php
    $title = $article['title'].' | مجله فراست';
@endphp

@push('head')
<meta name="description" content="{{ $article['excerpt'] }}">
<link rel="canonical" href="{{ route('blog.show', $article['slug']) }}">
<meta property="og:type" content="article">
<meta property="og:title" content="{{ $article['title'] }}">
<meta property="og:description" content="{{ $article['excerpt'] }}">
<meta property="og:image" content="{{ $article['image'] }}">
<meta property="og:image:alt" content="{{ $article['alt'] }}">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $article['title'] }}">
<meta name="twitter:description" content="{{ $article['excerpt'] }}">
<meta name="twitter:image" content="{{ $article['image'] }}">
<meta name="twitter:image:alt" content="{{ $article['alt'] }}">
@endpush

@section('content')
<div class="blog-reading-progress" data-reading-progress aria-hidden="true"><span></span></div>
<section class="farast-blog blog-article-page" dir="rtl">
    <div class="blog-container">
        <nav class="blog-breadcrumb" aria-label="مسیر صفحه"><a href="{{ route('home') }}">خانه</a><i class="fa-solid fa-chevron-left"></i><a href="{{ route('blog') }}">مجله</a><i class="fa-solid fa-chevron-left"></i><span>{{ $article['category'] }}</span></nav>
        <header class="blog-article-hero">
            <div class="blog-article-hero-copy">
                <a class="blog-article-category" href="{{ route('blog', ['category'=>$article['category_slug']]) }}">{{ $article['category'] }}</a>
                <h1>{{ $article['title'] }}</h1>
                <p>{{ $article['excerpt'] }}</p>
                <div class="blog-article-meta"><span>{{ $article['author'] }}</span><span>{{ $article['date'] }}</span><span><i class="fa-regular fa-clock"></i> {{ $article['read_time'] }} دقیقه مطالعه</span></div>
                <div class="blog-article-actions">
                    <button type="button" data-blog-save="{{ $article['slug'] }}" aria-pressed="false"><i class="fa-regular fa-bookmark"></i><span>ذخیره برای بعد</span></button>
                    <button type="button" data-blog-share><i class="fa-solid fa-arrow-up-from-bracket"></i><span>اشتراک‌گذاری</span></button>
                    <button type="button" data-blog-copy><i class="fa-regular fa-copy"></i><span>کپی لینک</span></button>
                </div>
            </div>
            <figure class="blog-article-cover"><img src="{{ $article['image'] }}" alt="{{ $article['alt'] }}" width="{{ $article['image_width'] }}" height="{{ $article['image_height'] }}" fetchpriority="high" decoding="async"></figure>
        </header>

        <div class="blog-reading-layout">
            <aside class="blog-reading-sidebar">
                <div class="blog-toc"><strong><i class="fa-solid fa-list"></i> در این مقاله</strong><nav aria-label="فهرست مطالب">@foreach($article['sections'] as $section)<a href="#{{ $section['id'] }}">{{ $section['title'] }}</a>@endforeach</nav></div>
                <div class="blog-reading-tools"><strong>ابزار مطالعه</strong><button type="button" data-reading-mode><i class="fa-solid fa-book-open"></i> حالت مطالعه</button><a href="{{ route('blog') }}"><i class="fa-solid fa-arrow-right"></i> بازگشت به مجله</a></div>
            </aside>
            <article class="blog-article-body" data-article-body>
                <section class="farast-reader farast-reader--embed" dir="rtl" data-reader-root data-theme="dark" data-product-id="blog-article-{{ $article['slug'] }}" data-reader-mode="article" aria-label="متن مقاله">
                  <nav class="farast-reader-toolbar" aria-label="ابزارهای مطالعه مقاله">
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
                  <div class="farast-reader-progress" role="progressbar" aria-label="پیشرفت مطالعه مقاله" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span id="reader-progress"></span></div>
                  <main class="farast-reader-canvas" id="reader-stage" aria-label="متن مقاله">
                    <div class="farast-reader-pages" id="reader-pages">
                      <div class="farast-reader-page-item is-active" data-index="0" data-reader-page="1">
                        <div class="farast-reader-page-content">
                          <div class="farast-reader-document farast-reader-lesson-document" data-reader-document-page aria-label="محتوای مقاله">
                            <div class="farast-pdf-text-layer" data-reader-text-layer>
                <p class="blog-article-intro">{{ $article['excerpt'] }}</p>
                @foreach($article['sections'] as $section)
                    <section id="{{ $section['id'] }}" class="blog-article-section">
                        <h2>{{ $section['title'] }}</h2>
                        @foreach($section['paragraphs'] as $paragraph)<p>{{ $paragraph }}</p>@endforeach
                    </section>
                @endforeach
                <div class="blog-article-tags"><strong>موضوعات:</strong>@foreach($article['tags'] as $tag)<span>#{{ $tag }}</span>@endforeach</div>
                <div class="blog-author-card"><span class="blog-author-avatar"><i class="fa-solid fa-feather-pointed"></i></span><div><strong>{{ $article['author'] }}</strong><p>یادداشت‌ها و راهنماهای کاربردی از تیم محتوای فراست</p></div><a href="{{ route('blog') }}">مطالب بیشتر</a></div>
                            </div>
                          </div>
                        </div>
                      </div>
                    </div>
                  </main>
                </section>
            </article>
        </div>

        @include('shared.discussions', ['context' => 'article', 'targetKey' => $article['slug'], 'entries' => $discussions, 'counts' => $discussionCounts, 'averageRating' => null, 'ratingBreakdown' => []])

        @if($related->isNotEmpty())
            <section class="blog-related"><div class="blog-section-heading"><div><span class="blog-eyebrow">ادامه مسیر</span><h2>شاید این‌ها هم به کارتان بیاید</h2></div><a href="{{ route('blog') }}">همه مقاله‌ها <i class="fa-solid fa-arrow-left"></i></a></div>
                <div class="blog-grid">@foreach($related as $item)<article class="blog-card"><a class="blog-card-image" href="{{ route('blog.show', $item['slug']) }}"><img src="{{ $item['image'] }}" alt="{{ $item['alt'] }}" width="{{ $item['image_width'] }}" height="{{ $item['image_height'] }}" loading="lazy" decoding="async"><span>{{ $item['category'] }}</span></a><div class="blog-card-content"><div class="blog-card-meta"><span>{{ $item['date'] }}</span><span>{{ $item['read_time'] }} دقیقه</span></div><h3><a href="{{ route('blog.show', $item['slug']) }}">{{ $item['title'] }}</a></h3><p>{{ $item['excerpt'] }}</p><div class="blog-card-footer"><span>{{ $item['author'] }}</span><a href="{{ route('blog.show', $item['slug']) }}"><i class="fa-solid fa-arrow-left"></i></a></div></div></article>@endforeach</div>
            </section>
        @endif
    </div>
</section>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/blog.css') }}?v=20261107b">
<link rel="stylesheet" href="{{ asset('css/content-discussions.css') }}?v=20261109community4">
<link rel="stylesheet" href="/css/farast-reader.css?v=20261222lessonreader1">
@endpush
@push('scripts')
<script src="/js/farast-reader-storage.js?v=20261111durable4"></script>
<script src="/js/farast-reader.js?v=20261222lessonreader1"></script>
<script src="{{ asset('js/blog.js') }}?v=20261117social1" defer></script>
@endpush
