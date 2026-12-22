@extends('layouts.app')
@push('head')
@php
    $shareDescription = $product->seo_description
        ?: $product->short_description
        ?: \Illuminate\Support\Str::limit(strip_tags($product->description ?: $product->title), 155);
    $activeProductImagePaths = $product->images->where('is_active', true)->pluck('path')->filter()->values();
    $socialImagePath = $product->cover_path ?: $activeProductImagePaths->first();
@endphp
<meta name="description" content="{{ $shareDescription }}">
<meta property="og:title" content="{{ $product->seo_title ?: $product->title }}">
<meta property="og:description" content="{{ $shareDescription }}">
<meta property="og:type" content="product">
<meta property="og:url" content="{{ request()->url() }}">
@if($socialImagePath)
<meta property="og:image" content="{{ asset($socialImagePath) }}">
<meta property="og:image:alt" content="{{ $product->title }}">
@endif
<meta name="twitter:card" content="{{ $socialImagePath ? 'summary_large_image' : 'summary' }}">
<meta name="twitter:title" content="{{ $product->seo_title ?: $product->title }}">
<meta name="twitter:description" content="{{ $shareDescription }}">
@if($socialImagePath)
<meta name="twitter:image" content="{{ asset($socialImagePath) }}">
<meta name="twitter:image:alt" content="{{ $product->title }}">
@endif
@php
    $ratingCount = array_sum($ratingBreakdown);
    $productStructuredData = [
        '@context' => 'https://schema.org',
        '@type' => 'Product',
        'name' => $product->title,
        'description' => $product->seo_description ?: $product->short_description ?: \Illuminate\Support\Str::limit(strip_tags($product->description ?: $product->title), 300),
        'image' => collect([$product->cover_path])->filter()->merge($activeProductImagePaths)->unique()->map(fn ($imagePath) => asset($imagePath))->values()->all(),
        'sku' => $product->sku,
        'url' => request()->url(),
        'offers' => [
            '@type' => 'Offer',
            'url' => request()->url(),
            'priceCurrency' => 'IRR',
            'price' => (int) $product->price_rials,
            'availability' => 'https://schema.org/InStock',
            'itemCondition' => 'https://schema.org/NewCondition',
        ],
    ];
    if ($ratingCount > 0 && $averageRating !== null) {
        $productStructuredData['aggregateRating'] = [
            '@type' => 'AggregateRating',
            'ratingValue' => round((float) $averageRating, 1),
            'reviewCount' => $ratingCount,
            'bestRating' => 5,
            'worstRating' => 1,
        ];
    }
@endphp
<script type="application/ld+json">@json($productStructuredData)</script>
@endpush

@section('content')
<section class="store-page" dir="rtl" data-product-id="{{ $product->id }}">
  <div class="store-container">
    <div class="store-breadcrumb">
      <a href="{{ route('store') }}">فروشگاه</a><span>›</span>
      @if($product->category)
        <a href="{{ route('store', ['category'=>$product->category->slug]) }}">{{ $product->category->name }}</a><span>›</span>
      @endif
      <span>{{ $product->title }}</span>
    </div>

    <nav class="store-product-jump" aria-label="دسترسی سریع به بخش‌های محصول">
      @if(filled($product->description) || filled($product->short_description))
        <a href="#store-product-description"><i class="fa-solid fa-align-right" aria-hidden="true"></i> توضیحات</a>
      @endif
      @if($hasPreview)
        <a href="#store-product-sample"><i class="fa-solid fa-book-open" aria-hidden="true"></i> نمونه</a>
      @endif
      @if($product->type === 'course' && $product->course)
        <a href="#store-product-curriculum"><i class="fa-solid fa-list-check" aria-hidden="true"></i> سرفصل‌ها</a>
      @endif
      <a href="#store-product-details"><i class="fa-solid fa-file-lines" aria-hidden="true"></i> مشخصات</a>
      <a href="#store-buy-card"><i class="fa-solid fa-bag-shopping" aria-hidden="true"></i> قیمت و خرید</a>
      <a href="#store-discussions"><i class="fa-regular fa-comments" aria-hidden="true"></i> نظرها و پرسش‌ها</a>
    </nav>
    <div class="store-detail-grid">
      <section>
        @php
          $galleryImages = $product->images->where('is_active', true)->values();
          $mainGalleryImage = $galleryImages->firstWhere('path', $product->cover_path) ?: $galleryImages->first();
          $mainImagePath = $product->cover_path ?: $mainGalleryImage?->path;
          $mainImageAlt = $mainGalleryImage?->alt ?: $product->title;
          $additionalGalleryImages = $galleryImages->reject(fn ($image) => $image->path === $mainImagePath)->values();
        @endphp
        @if($mainImagePath)
          <div class="store-product-media" aria-label="تصاویر اختصاصی محصول">
            <button type="button" class="store-detail-cover store-gallery-open" data-gallery-src="{{ asset($mainImagePath) }}" data-gallery-alt="{{ $mainImageAlt }}" aria-label="بزرگ‌نمایی تصویر اصلی محصول">
              <img src="{{ asset($mainImagePath) }}" alt="{{ $mainImageAlt }}" fetchpriority="high" decoding="async">
              <span><i class="fa-solid fa-magnifying-glass-plus" aria-hidden="true"></i> بزرگ‌نمایی تصویر</span>
            </button>
            @if($additionalGalleryImages->isNotEmpty())
              <div class="store-product-gallery" aria-label="سایر تصاویر اختصاصی محصول">
                @foreach($additionalGalleryImages as $image)
                  <button type="button" class="store-gallery-open" data-gallery-src="{{ asset($image->path) }}" data-gallery-alt="{{ $image->alt ?: $product->title }}" aria-label="بزرگ‌نمایی تصویر {{ $loop->iteration + 1 }}"><img src="{{ asset($image->path) }}" alt="{{ $image->alt ?: $product->title }}" loading="lazy" decoding="async"><span><i class="fa-solid fa-magnifying-glass-plus" aria-hidden="true"></i> بزرگ‌نمایی</span></button>
                @endforeach
              </div>
            @endif
          </div>
        @else
          <div class="store-detail-cover" role="img" aria-label="تصویر اختصاصی برای {{ $product->title }} ثبت نشده است">
            <span class="store-cover-placeholder" aria-hidden="true">
              <i class="fa-solid fa-{{ $product->type === 'course' ? 'graduation-cap' : 'file-lines' }}"></i>
              <b>FARAST</b>
            </span>
          </div>
        @endif

        @if($hasPreview)
          <section class="store-product-sample" id="store-product-sample" aria-label="نمونه قابل مطالعه">
            <div>
              <strong><i class="fa-solid fa-book-open" aria-hidden="true"></i> نمونه قابل مطالعه</strong>
              <span>نمونه امن محصول آماده شده است؛ محتوای آن فقط با انتخاب شما در خوانشگر باز می‌شود.</span>
            </div>
            <a class="store-primary-btn" href="{{ route('store.reader', $product->slug) }}">
              <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> مشاهده نمونه
            </a>
          </section>
        @else
          <span id="store-product-sample" aria-hidden="true"></span>
        @endif
        <span id="store-product-preview" aria-hidden="true"></span>

        @if(filled($product->description) || filled($product->short_description))
          <article class="store-panel" id="store-product-description">
            <h2>{{ $product->type === 'course' ? 'درباره این دوره' : 'درباره این فایل' }}</h2>
            <section class="farast-reader farast-reader--embed" dir="rtl" data-reader-root data-theme="dark" data-product-id="product-description-{{ $product->id }}" data-reader-mode="product" aria-label="توضیحات محصول">
              <nav class="farast-reader-toolbar" aria-label="ابزارهای مطالعه توضیحات">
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
              <div class="farast-reader-progress" role="progressbar" aria-label="پیشرفت مطالعه توضیحات" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span id="reader-progress"></span></div>
              <main class="farast-reader-canvas" id="reader-stage" aria-label="توضیحات محصول">
                <div class="farast-reader-pages" id="reader-pages">
                  <article class="farast-reader-page-item is-active" data-index="0" data-reader-page="1">
                    <div class="farast-reader-page-content">
                      <div class="farast-reader-document farast-reader-lesson-document" data-reader-document-page aria-label="متن توضیحات">
                        <div class="farast-pdf-text-layer" data-reader-text-layer><div class="body">{!! nl2br(e($product->description ?: $product->short_description)) !!}</div></div>
                      </div>
                    </div>
                  </article>
                </div>
              </main>
            </section>
          </article>
        @else
          <span id="store-product-description" aria-hidden="true"></span>
        @endif
        @if($product->type === 'course' && $product->course)
          <div class="store-panel course-public-curriculum" id="store-product-curriculum">
            <div class="store-panel-head"><h2>سرفصل‌ها و برنامه آموزشی</h2><span>{{ $product->course->sections->sum(fn($section)=>$section->lessons->where('is_published',true)->count()) }} جلسه منتشرشده</span></div>
            <div class="course-public-meta">
              @if($product->course->instructor_name)<span><i class="fa-solid fa-chalkboard-user"></i> مدرس: {{ $product->course->instructor_name }}</span>@endif
              @php
                $courseLevelLabels = ['beginner' => 'مقدماتی', 'intermediate' => 'متوسط', 'advanced' => 'پیشرفته', 'all' => 'همه سطوح'];
              @endphp
              @if(isset($courseLevelLabels[$product->course->level]))
                <span><i class="fa-solid fa-signal"></i> سطح: {{ $courseLevelLabels[$product->course->level] }}</span>
              @endif
              @if($product->course->duration_minutes)<span><i class="fa-regular fa-clock"></i> {{ $product->course->duration_minutes }} دقیقه آموزش</span>@endif
            </div>
            @forelse($product->course->sections as $section)
              @php
                $visibleLessons = $section->lessons->where('is_published', true);
              @endphp
              @if($visibleLessons->isNotEmpty())
                <div class="course-public-section"><strong>{{ $loop->iteration }}. {{ $section->title }}</strong><span>{{ $visibleLessons->count() }} جلسه</span></div>
                @foreach($visibleLessons as $lesson)
                  <div class="course-public-lesson"><i class="fa-solid fa-{{ $lesson->lesson_type==='video'?'play':($lesson->lesson_type==='audio'?'headphones':'file-lines') }}"></i><span>{{ $lesson->title }}</span>@if($lesson->is_preview)<a class="course-preview-link" href="{{ route('store.course.preview',[$product,$lesson]) }}">نمونه رایگان</a>@endif @if($lesson->duration_seconds)<small>{{ gmdate('i:s',$lesson->duration_seconds) }}</small>@endif</div>
                @endforeach
              @endif
            @empty
              <div class="store-preview-empty">سرفصل‌های این دوره هنوز منتشر نشده‌اند.</div>
            @endforelse
          </div>
        @endif
        @include('shared.discussions', ['context' => 'product', 'targetKey' => (string) $product->id, 'entries' => $discussions, 'counts' => $discussionCounts, 'averageRating' => $averageRating, 'ratingBreakdown' => $ratingBreakdown, 'canReview' => $canReview, 'isCourse' => $product->type === 'course', 'courseLessons' => $courseLessons])
      </section>

      <aside class="store-buy-card" id="store-buy-card">
        <small>{{ $product->type === 'course' ? 'دوره آموزشی' : ($product->category?->name ?? 'فایل دیجیتال') }}</small>
        <h1>{{ $product->title }}</h1>
        @if(filled($product->short_description) && filled($product->description) && trim(strip_tags((string) $product->short_description)) !== trim(strip_tags((string) $product->description)))
          <p class="lead">{{ $product->short_description }}</p>
        @endif
        <div class="store-product-rating" aria-label="امتیاز کاربران">
          @if($ratingCount > 0 && $averageRating !== null)
            <span class="store-product-rating__score"><i class="fa-solid fa-star" aria-hidden="true"></i> {{ number_format((float) $averageRating, 1) }}</span>
            <span class="store-product-rating__detail">{{ number_format($ratingCount) }} امتیاز ثبت‌شده</span>
            <a href="#store-discussions">مشاهده دیدگاه‌ها</a>
          @else
            <span class="store-product-rating__empty"><i class="fa-regular fa-star" aria-hidden="true"></i> هنوز امتیازی ثبت نشده</span>
            <a href="#store-discussions">اولین دیدگاه را ثبت کنید</a>
          @endif
        </div>
        @if($product->tags->isNotEmpty())
          <div class="store-product-tags" aria-label="برچسب‌های محصول">
            @foreach($product->tags as $tag)<span>{{ $tag->name }}</span>@endforeach
          </div>
        @endif
        <div class="price">
          @if((int)$product->price_rials===0) رایگان
          @else
            {{ number_format((int)$product->price_rials/10) }} تومان
            @if($product->compare_at_price_rials && $product->compare_at_price_rials > $product->price_rials)
              <del style="font-size:.8rem;color:#6b7c93;font-weight:600;margin-right:8px">{{ number_format((int)$product->compare_at_price_rials/10) }}</del>
            @endif
          @endif
        </div>

        @if($smartOffer && $smartOffer->coupon)
          <section class="store-smart-offer" aria-label="پیشنهاد اختصاصی فراست">
            <div class="store-smart-offer__heading"><i class="fa-solid fa-sparkles" aria-hidden="true"></i><strong>پیشنهاد اختصاصی برای شما</strong><span>ویژه همین محصول</span></div>
            <p>با توجه به علاقه‌مندی شما به این محصول، این پیشنهاد اختصاصی برای مدت محدود فعال شده است.</p>
            <div class="store-smart-offer__value"><strong>{{ number_format((int) $smartOffer->coupon->value / 10) }} تومان</strong><span>تخفیف اختصاصی</span></div>
            <div class="store-smart-offer__code"><code>{{ $smartOffer->coupon->code }}</code><button type="button" data-copy-smart-coupon="{{ $smartOffer->coupon->code }}" data-track-smart-offer="{{ route('store.smart-offer.interaction', $smartOffer) }}"><i class="fa-regular fa-copy" aria-hidden="true"></i> کپی کد</button></div>
            <small>مهلت استفاده تا {{ $smartOffer->expires_at?->format('Y/m/d H:i') }} · فقط برای حساب شما و همین محصول</small>
          </section>
        @endif

        <button type="button" class="add-to-cart" data-product-id="{{ $product->id }}" aria-live="polite">
          <i class="fa-solid fa-bag-shopping"></i>
          {{ (int)$product->price_rials===0 ? 'افزودن (رایگان)' : 'افزودن به سبد' }}
        </button>
        <a class="store-outline-btn" href="{{ route('cart') }}" style="margin-top:8px;justify-content:center;width:100%">مشاهده سبد خرید</a>
        <button type="button" class="store-share-product" data-share-product><i class="fa-solid fa-share-nodes" aria-hidden="true"></i> اشتراک‌گذاری محصول</button>

        @auth
          <div class="store-buy-actions">
            <button type="button" class="store-outline-btn wishlist-btn {{ $inWishlist ? 'is-on' : '' }}" data-product-id="{{ $product->id }}" data-list="wishlist">
              <i class="fa-{{ $inWishlist ? 'solid' : 'regular' }} fa-heart"></i> علاقه‌مندی
            </button>
            <button type="button" class="store-outline-btn wishlist-btn {{ $inLater ? 'is-on' : '' }}" data-product-id="{{ $product->id }}" data-list="later">
              <i class="fa-regular fa-clock"></i> بعداً
            </button>
          </div>
          <a class="store-text-link" href="{{ route('wishlist') }}">لیست علاقه‌مندی‌ها</a>
        @else
          <p class="store-login-hint"><a href="{{ route('login') }}">وارد شوید</a> تا علاقه‌مندی و خرید ثبت شود.</p>
        @endauth

        <div class="meta" id="store-product-details">
          @php
            $deliveryFile = $product->type !== 'course' ? $product->files->first() : null;
            $productVersion = filled($product->version) ? trim((string) $product->version) : null;
            $fileVersion = filled($deliveryFile?->version) ? trim((string) $deliveryFile->version) : null;
            $licenseValue = filled($product->license_type) ? trim((string) $product->license_type) : null;
            $licenseLabel = $licenseValue === 'standard' ? 'استاندارد' : null;
            $fileExtension = $deliveryFile ? strtoupper(pathinfo((string) $deliveryFile->original_name, PATHINFO_EXTENSION)) : null;
            $fileSizeBytes = $deliveryFile ? (int) $deliveryFile->size_bytes : 0;
          @endphp
          @if($productVersion)
            <span><i class="fa-solid fa-code-branch"></i> نسخه محصول: {{ $productVersion }}</span>
          @endif
          @if($fileVersion)
            <span><i class="fa-solid fa-code-branch"></i> نسخه فایل اصلی: {{ $fileVersion }}</span>
          @endif
          @if($fileExtension)
            <span><i class="fa-solid fa-file-lines"></i> فرمت فایل: {{ $fileExtension }}</span>
          @endif
          @if($fileSizeBytes > 0)
            <span><i class="fa-solid fa-hard-drive"></i> حجم فایل: {{ $fileSizeBytes >= 1048576 ? number_format($fileSizeBytes / 1048576, 2).' مگابایت' : ($fileSizeBytes >= 1024 ? number_format($fileSizeBytes / 1024, 1).' کیلوبایت' : number_format($fileSizeBytes).' بایت') }}</span>
          @endif
          <span><i class="fa-solid fa-shield-halved"></i> {{ $product->type === 'course' ? 'دسترسی به دوره در کتابخانه آموزشی' : (($product->download_policy ?? 'signed') === 'reader_only' ? 'مطالعه در خوانشگر پس از پرداخت' : 'دریافت در کتابخانه پس از پرداخت') }}</span>
          @if($licenseLabel)
            <span><i class="fa-solid fa-file-contract"></i> مجوز استفاده: {{ $licenseLabel }}</span>
          @endif
        </div>
      </aside>
    </div>

    @if($related->count())
      <section class="store-shelf" style="margin-top:28px">
        <div class="store-shelf-head"><h2>محصولات مشابه</h2><span>پیشنهاد بر اساس دسته</span></div>
        <div class="store-shelf-track">
          @foreach($related as $p)
            @include('store.partials.card', ['product' => $p])
          @endforeach
        </div>
      </section>
    @endif

    @if($alsoViewed->count())
      <section class="store-shelf">
        <div class="store-shelf-head"><h2>بر اساس بازدیدهای اخیر شما</h2><span>از سابقه بازدید شما</span></div>
        <div class="store-shelf-track">
          @foreach($alsoViewed as $p)
            @include('store.partials.card', ['product' => $p])
          @endforeach
        </div>
      </section>
    @endif
  </div>
  <dialog class="store-gallery-dialog" aria-label="نمایش بزرگ تصویر محصول">
    <form method="dialog"><button class="store-gallery-close" aria-label="بستن تصویر"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></form>
    <img src="" alt="" data-gallery-dialog-image>
  </dialog>
</section>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261110product6">
<link rel="stylesheet" href="/css/content-discussions.css?v=20261109community4">
<style>


.store-smart-offer{display:grid;gap:9px;margin:13px 0;padding:14px;border:1px solid #b9d7f5;border-radius:14px;background:linear-gradient(145deg,#f1f7ff,#fbfdff);color:#294568}
.store-smart-offer__heading{display:flex;align-items:center;gap:8px;flex-wrap:wrap;color:#245d9e;font-size:.8rem}
.store-smart-offer__heading>i{color:#397bd0}
.store-smart-offer__heading>span{margin-inline-start:auto;padding:4px 8px;border-radius:99px;background:#e2efff;color:#3569a5;font-size:.62rem;font-weight:800}
.store-smart-offer p{margin:0;color:#60758f;font-size:.7rem;line-height:1.8}
.store-smart-offer__value{display:flex;align-items:baseline;gap:7px}
.store-smart-offer__value strong{font-size:1.25rem;color:#176a52;font-variant-numeric:tabular-nums}
.store-smart-offer__value span,.store-smart-offer>small{font-size:.65rem;color:#71839a}
.store-smart-offer__code{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 10px;border:1px dashed #a9c5e4;border-radius:9px;background:#fff}
.store-smart-offer__code code{font-size:.9rem;font-weight:900;letter-spacing:.06em;color:#244c7b}
.store-smart-offer__code button{border:0;border-radius:7px;padding:7px 10px;background:#e8f1fc;color:#285f9e;font:inherit;font-size:.67rem;font-weight:800;cursor:pointer}
.store-smart-offer__code button:disabled{opacity:.65;cursor:default}
@media(max-width:560px){.store-smart-offer__code{align-items:stretch}.store-smart-offer__code button{white-space:nowrap}}
.store-product-media{display:grid;gap:10px;margin:0 0 14px}
.store-detail-cover.store-gallery-open{width:100%;height:min(420px,55vw);padding:0;border:1px solid var(--st-line);border-radius:var(--st-radius);background:#f5f7fa;cursor:zoom-in}
.store-detail-cover.store-gallery-open img{display:block;width:100%;height:100%;object-fit:contain}
.store-detail-cover.store-gallery-open>span{opacity:0}
.store-detail-cover.store-gallery-open:hover>span,.store-detail-cover.store-gallery-open:focus-visible>span{opacity:1}
.store-product-sample{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin:0 0 14px;padding:13px 15px;border:1px solid #dfe8f4;border-radius:13px;background:#f8fafd}
.store-product-sample>div{display:grid;gap:4px;min-width:0}
.store-product-sample strong{display:flex;align-items:center;gap:8px;color:#294568;font-size:.78rem}
.store-product-sample strong i{color:#3975c8}
.store-product-sample span{color:#718198;font-size:.68rem;line-height:1.7}
.store-product-sample .store-primary-btn{white-space:nowrap}
@media(max-width:560px){.store-detail-cover.store-gallery-open{height:min(360px,78vw)}.store-product-sample{align-items:stretch}.store-product-sample .store-primary-btn{justify-content:center;width:100%}}

.store-product-rating{display:flex;align-items:center;gap:9px;flex-wrap:wrap;margin:8px 0 14px;padding:9px 11px;border:1px solid #e5ebf4;border-radius:11px;background:#f8fafd;font-size:.7rem}
.store-product-rating__score{display:inline-flex;align-items:center;gap:5px;color:#9a6500;font-weight:900;font-variant-numeric:tabular-nums}
.store-product-rating__score i{color:#e6a52a}
.store-product-rating__detail,.store-product-rating__empty{color:#687b95}
.store-product-rating>a{margin-inline-start:auto;color:#356bb0;text-decoration:none;font-weight:800}
.store-product-rating>a:hover{text-decoration:underline}
.store-product-tags{display:flex;flex-wrap:wrap;gap:6px;margin:10px 0 14px}
.store-product-tags span{padding:5px 9px;border-radius:99px;background:#f1f5fb;color:#536783;font-size:.65rem;font-weight:700}

.store-product-gallery{display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:10px;margin:12px 0 16px}
.store-product-gallery figure{margin:0;overflow:hidden;border:1px solid var(--st-line);border-radius:12px;background:#f5f7fa}
.store-product-gallery img{display:block;width:100%;aspect-ratio:4/3;object-fit:cover}

.course-public-curriculum{margin-top:14px}.course-public-meta{display:flex;gap:10px;flex-wrap:wrap;margin:10px 0 14px}.course-public-meta span{font-size:.7rem;color:var(--st-muted);background:#f4f7fc;border-radius:8px;padding:7px 9px}.course-public-section{display:flex;justify-content:space-between;gap:12px;padding:11px 10px;background:#f6f9fd;border:1px solid var(--st-line);border-radius:9px;margin-top:10px}.course-public-section strong{font-size:.78rem}.course-public-section span{font-size:.68rem;color:var(--st-muted)}.course-public-lesson{display:flex;align-items:center;gap:9px;padding:9px 12px;border-bottom:1px solid #edf1f6;font-size:.75rem}.course-public-lesson>span{flex:1}.course-public-lesson>i{color:var(--st-blue)}.course-public-lesson small{font-size:.64rem;color:var(--st-muted);background:#f0f4fa;border-radius:99px;padding:4px 7px}.course-public-lesson .course-preview-link{font-size:.64rem;color:#0f8d68;background:#e8f8f1;border-radius:99px;padding:4px 8px;text-decoration:none;white-space:nowrap}
/* Product detail navigation and mobile purchase priority */
#store-product-sample,#store-product-description,#store-product-curriculum,#store-product-details,#store-buy-card,#store-discussions{scroll-margin-top:112px}
@media(max-width:960px){.store-detail-grid>.store-buy-card{order:-1}}
</style>
<link rel="stylesheet" href="/css/farast-reader.css?v=20261222lessonreader1">
@endpush
@push('scripts')
<script>
(()=>{
  const csrf=document.querySelector('meta[name="csrf-token"]')?.content||'';
  const galleryDialog=document.querySelector('.store-gallery-dialog');
  const galleryDialogImage=galleryDialog?.querySelector('[data-gallery-dialog-image]');
  document.querySelectorAll('.store-gallery-open').forEach(button=>button.addEventListener('click',()=>{
    if(!galleryDialog||!galleryDialogImage)return;
    galleryDialogImage.src=button.dataset.gallerySrc||'';
    galleryDialogImage.alt=button.dataset.galleryAlt||'';
    if(typeof galleryDialog.showModal==='function')galleryDialog.showModal();
  }));
  galleryDialog?.addEventListener('click',event=>{if(event.target===galleryDialog)galleryDialog.close();});
  document.querySelectorAll('[data-copy-smart-coupon]').forEach(button=>button.addEventListener('click',async()=>{
    const code=button.dataset.copySmartCoupon||'';
    if(!code)return;
    try{
      await navigator.clipboard.writeText(code);
      button.innerHTML='<i class="fa-solid fa-check" aria-hidden="true"></i> کپی شد';
      button.disabled=true;
    }catch(error){
      window.prompt('کد اختصاصی را کپی کنید:',code);
    }
    const trackUrl=button.dataset.trackSmartOffer;
    if(trackUrl){
      fetch(trackUrl,{method:'POST',headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json'}}).catch(()=>{});
    }
  }));
  document.querySelector('[data-share-product]')?.addEventListener('click',async event=>{
    const button=event.currentTarget;
    const shareData={title:document.querySelector('.store-buy-card h1')?.textContent?.trim()||document.title,text:document.querySelector('.store-buy-card .lead')?.textContent?.trim()||'',url:window.location.href};
    try{
      if(navigator.share){await navigator.share(shareData);}
      else if(navigator.clipboard?.writeText){await navigator.clipboard.writeText(shareData.url);button.innerHTML='<i class="fa-solid fa-check" aria-hidden="true"></i> پیوند کپی شد';}
      else{window.prompt('پیوند محصول را کپی کنید:',shareData.url);}
    }catch(error){if(error?.name!=='AbortError')window.prompt('پیوند محصول را کپی کنید:',shareData.url);}
  });
  document.querySelectorAll('.add-to-cart').forEach(b=>b.addEventListener('click',async()=>{
    if(b.dataset.adding==='1'||b.dataset.added==='1')return;
    b.dataset.adding='1';
    b.disabled=true;
    const originalLabel=b.innerHTML;
    try{
      const r=await fetch('/cart/products/'+b.dataset.productId,{method:'POST',headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json','Content-Type':'application/json'},body:JSON.stringify({quantity:1})});
      const j=await r.json();
      if(!r.ok||j.ok===false) throw new Error(j.message||'افزودن محصول به سبد خرید انجام نشد.');
      b.dataset.added='1';
      b.innerHTML='<i class="fa-solid fa-check" aria-hidden="true"></i> در سبد خرید قرار گرفت';
      b.setAttribute('aria-label','این محصول به سبد خرید اضافه شده است؛ برای تغییر تعداد، سبد خرید را مشاهده کنید.');
      if(window.FarastCart?.refresh) window.FarastCart.refresh();
      const c=document.getElementById('farastCartCount'); if(c&&j.count!=null) c.textContent=j.count;
    }catch(e){
      b.disabled=false;
      b.innerHTML=originalLabel;
      alert(e.message||'خطا در افزودن محصول');
    }finally{
      delete b.dataset.adding;
    }
  }));
  document.querySelectorAll('.wishlist-btn').forEach(b=>b.addEventListener('click',async()=>{
    b.disabled=true;
    try{
      const r=await fetch('/wishlist/'+b.dataset.productId,{method:'POST',headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json','Content-Type':'application/json'},body:JSON.stringify({list_type:b.dataset.list})});
      const j=await r.json(); if(!r.ok) throw new Error(j.message||'خطا');
      b.classList.toggle('is-on', !!j.active);
      const icon=b.querySelector('i');
      if(icon && b.dataset.list==='wishlist'){
        icon.className=j.active?'fa-solid fa-heart':'fa-regular fa-heart';
      }
    }catch(e){alert(e.message)} finally{b.disabled=false}
  }));
  document.querySelectorAll('[data-add-cart]').forEach(b=>b.addEventListener('click',async()=>{
    b.disabled=true; const t=b.textContent;
    try{
      const r=await fetch('/cart/products/'+b.dataset.addCart,{method:'POST',headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json','Content-Type':'application/json'},body:JSON.stringify({quantity:1})});
      const j=await r.json(); if(!r.ok) throw new Error(j.message||'خطا');
      b.textContent='اضافه شد';
      if(window.FarastCart?.refresh) window.FarastCart.refresh();
      setTimeout(()=>{b.textContent=t;b.disabled=false},1000);
    }catch(e){alert(e.message);b.disabled=false;b.textContent=t}
  }));
})();
</script>
@endpush
@push('scripts')
<script src="/js/farast-reader-storage.js?v=20261111durable4"></script>
<script src="/js/farast-reader.js?v=20261222lessonreader1"></script>
@endpush
