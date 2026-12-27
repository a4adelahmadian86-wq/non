@extends('layouts.app')

@section('content')
<section class="store-page library-page" dir="rtl">
    <div class="store-container">
        <div class="store-section-head library-heading">
            <div>
                <span class="eyebrow">کتابخانه دیجیتال شما</span>
                <h1>کتابخانه من</h1>
                <p>فایل‌های دانلودی و دوره‌های آموزشی خریداری‌شده در یک فضای امن.</p>
            </div>
            <div class="library-heading-actions">
                <span class="library-count"><i class="fa-solid fa-folder-open" aria-hidden="true"></i> {{ number_format($items->total()) }} محصول</span>
                <a class="store-outline-btn" href="{{ route('wishlist') }}"><i class="fa-regular fa-heart" aria-hidden="true"></i> علاقه‌مندی‌ها</a>
                <a class="store-outline-btn" href="{{ route('store') }}"><i class="fa-solid fa-store" aria-hidden="true"></i> بازگشت به فروشگاه</a>
            </div>
        </div>

        @if(session('status'))
            <div class="store-alert success" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>{{ session('status') }}</div>
        @endif
        @if($errors->any())
            <div class="store-alert error" role="alert"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>{{ $errors->first() }}</div>
        @endif
        <div id="libraryDownloadFeedback" class="library-feedback" role="status" aria-live="polite" aria-atomic="true" hidden></div>

        @if($openOrders->count() || $openOrders->currentPage() > 1)
            <section class="library-open-orders" aria-labelledby="open-orders-title">
                <h2 id="open-orders-title">سفارش‌های در حال پیگیری</h2>
                @foreach($openOrders as $openOrder)
                    <div class="store-section-head">
                        <span>سفارش <bdi>#{{ $openOrder->id }}</bdi> · {{ number_format($openOrder->total_rials / 10, $openOrder->total_rials % 10 ? 1 : 0) }} تومان</span>
                        <a class="store-outline-btn" href="{{ route('checkout', $openOrder) }}">
                            {{ match ($openOrder->status) { 'paid' => 'پیگیری تحویل', 'gateway_pending' => 'بررسی پرداخت', default => 'ادامه خرید' } }}
                            <span class="sr-only">سفارش {{ $openOrder->id }}</span>
                        </a>
                    </div>
                @endforeach
                {{ $openOrders->links() }}
            </section>
        @endif

        @if($items->count())
            <div class="library-toolbar">
                <label for="libraryQuickSearch"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> جست‌وجو در این صفحه</label>
                <input id="libraryQuickSearch" type="search" placeholder="نام محصول را بنویسید..." autocomplete="off">
                <span id="librarySearchCount" aria-live="polite">{{ number_format($items->count()) }} مورد</span>
            </div>
            <div class="store-product-grid library-product-grid" id="libraryProductGrid">
                @foreach($items as $item)
                    @php
                        $fileBytes = (int) ($item->file?->size_bytes ?? 0);
                        $fileSize = $fileBytes >= 1048576
                            ? number_format($fileBytes / 1048576, 2).' مگابایت'
                            : ($fileBytes > 0 ? number_format($fileBytes / 1024, 0).' کیلوبایت' : null);
                        $fileAvailable = $item->file && $item->file->is_active && in_array($item->file->scan_status, ['clean', 'legacy'], true);
                        $readerOnly = ($item->product?->download_policy ?? 'signed') === 'reader_only';
                    @endphp
                    <article class="store-product-card library-product-card" data-library-search="{{ \Illuminate\Support\Str::lower(($item->product?->title ?? '').' '.($item->product?->category?->name ?? '')) }}">
                        <div class="store-product-cover library-product-cover">
                            @if($item->product?->cover_path)
                                <img src="{{ asset($item->product->cover_path) }}" alt="{{ $item->product->title }}" loading="lazy">
                            @else
                                <div class="library-cover-placeholder"><i class="fa-solid fa-{{ $item->product?->type === 'course' ? 'graduation-cap' : 'file-lines' }}" aria-hidden="true"></i><span>FARAST DIGITAL</span></div>
                            @endif
                            <span class="library-cover-badge"><i class="fa-solid fa-check" aria-hidden="true"></i> خریداری‌شده</span>
                        </div>
                        <div class="store-product-copy library-product-copy">
                            <small>{{ $item->product?->type === 'course' ? 'دوره آموزشی' : ($item->product?->category?->name ?? 'فایل دیجیتال') }}</small>
                            <h2>{{ $item->product?->title ?? 'محصول حذف‌شده' }}</h2>
                            <p>نسخه {{ $item->file?->version ?: ($item->product?->version ?: 'اصلی') }} · خرید {{ optional($item->granted_at)->format('Y/m/d') }}</p>
                            @if($item->product?->type !== 'course')
                                <div class="library-file-meta">
                                    <span><i class="fa-solid fa-file-arrow-down" aria-hidden="true"></i> {{ $item->file?->original_name ?: 'فایل محصول' }}</span>
                                    @if($fileSize)<span><i class="fa-solid fa-database" aria-hidden="true"></i> {{ $fileSize }}</span>@endif
                                </div>
                            @endif
                            @if($item->product?->type === 'course')
                                @if($item->course_learning)
                                    <section class="library-course-progress" aria-label="پیشرفت دوره">
                                        <div class="library-course-progress-head">
                                            <span>پیشرفت جلسات آزادشده</span>
                                            <strong>{{ $item->course_learning['progress_percent'] }}٪</strong>
                                        </div>
                                        <div class="library-course-progress-track" role="progressbar"
                                             aria-valuemin="0" aria-valuemax="100"
                                             aria-valuenow="{{ $item->course_learning['progress_percent'] }}"
                                             aria-label="درصد پیشرفت جلسات آزادشده">
                                            <span style="width:{{ $item->course_learning['progress_percent'] }}%"></span>
                                        </div>
                                        <small>{{ number_format($item->course_learning['completed']) }} از {{ number_format($item->course_learning['total']) }} جلسه آزادشده تکمیل شده</small>
                                    </section>
                                    <div class="library-course-actions">
                                        @if($item->course_learning['continue_lesson'])
                                            <a class="store-primary-btn" href="{{ route('store.course.lesson', [$item->product, $item->course_learning['continue_lesson']]) }}"><i class="fa-solid fa-play" aria-hidden="true"></i> ادامه یادگیری</a>
                                        @else
                                            <a class="store-primary-btn" href="{{ route('store.course.learn', $item->product) }}"><i class="fa-solid fa-list-check" aria-hidden="true"></i> مشاهده برنامه آموزشی</a>
                                            <small>در حال حاضر جلسه‌ای برای این ثبت‌نام آزاد نشده است.</small>
                                        @endif
                                        <a class="store-outline-btn" href="{{ route('store.course.learn', $item->product) }}">داشبورد دوره</a>
                                    </div>
                                @elseif(!$item->product?->course)
                                    <a class="store-primary-btn" href="{{ route('store.course.learn', $item->product) }}"><i class="fa-solid fa-graduation-cap" aria-hidden="true"></i> ورود به دوره</a>
                                    <small class="library-course-legacy-note">اطلاعات ساختار دوره هنوز در دسترس نیست؛ در صورت بروز خطا، وضعیت دوره را از پشتیبانی پیگیری کنید.</small>
                                @else
                                    <div class="library-unavailable" role="status"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> دسترسی آموزشی معتبر هنوز آماده نیست؛ وضعیت ثبت‌نام را بررسی کنید.</div>
                                @endif
                            @elseif($readerOnly)
                                <a class="store-primary-btn library-read" href="{{ route('store.reader', $item->product->slug) }}"><i class="fa-solid fa-book-open" aria-hidden="true"></i> مطالعه در خوانشگر</a>
                            @elseif($fileAvailable)
                                <button type="button" class="store-primary-btn library-download" data-library-download="{{ $item->id }}" data-label="دریافت امن فایل">
                                    <i class="fa-solid fa-download" aria-hidden="true"></i> دریافت امن فایل
                                </button>
                            @else
                                <div class="library-unavailable" role="status"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> فایل این محصول فعلاً در دسترس نیست.</div>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
            <p class="library-no-results" id="libraryNoResults" hidden>محصولی با این نام در این صفحه پیدا نشد.</p>
            <div class="library-pagination">{{ $items->links() }}</div>
        @else
            <div class="store-empty-state library-empty">
                <span class="library-empty-icon"><i class="fa-solid fa-box-open" aria-hidden="true"></i></span>
                <h2>کتابخانه شما هنوز خالی است</h2>
                <p>پس از خرید فایل یا دوره آموزشی، دسترسی آن از اینجا فعال می‌شود.</p>
                <a class="store-primary-btn" href="{{ route('store') }}"><i class="fa-solid fa-compass" aria-hidden="true"></i> کشف محصولات فروشگاه</a>
            </div>
        @endif
    </div>
</section>
@endsection

@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261108-library2">
<style>
.library-course-progress{display:grid;gap:7px;margin:12px 0 14px;padding:12px;border:1px solid var(--st-line,#e2e8f0);border-radius:10px;background:#f8fafc}
.library-course-progress-head{display:flex;justify-content:space-between;align-items:center;gap:10px;font-size:.72rem;color:var(--st-muted,#64748b)}
.library-course-progress-head strong{font-size:.82rem;color:var(--st-ink,#172033)}
.library-course-progress-track{height:7px;overflow:hidden;border-radius:99px;background:#e2e8f0}
.library-course-progress-track span{display:block;height:100%;border-radius:inherit;background:#0f9f6e}
.library-course-progress small,.library-course-actions small{font-size:.68rem;color:var(--st-muted,#64748b)}
.library-course-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}\n.library-course-legacy-note{display:block;margin-top:7px;font-size:.68rem;color:var(--st-muted,#64748b)}
</style>
@endpush
@push('scripts')
<script>
(()=>{
 const csrf=document.querySelector('meta[name="csrf-token"]')?.content||'';
 const search=document.getElementById('libraryQuickSearch');
 const cards=[...document.querySelectorAll('.library-product-card')];
 const count=document.getElementById('librarySearchCount');
 const empty=document.getElementById('libraryNoResults');
 search?.addEventListener('input',()=>{
   const query=search.value.trim().toLocaleLowerCase();
   let visible=0;
   cards.forEach(card=>{
     const match=(card.dataset.librarySearch||'').includes(query);
     card.hidden=!match;
     if(match)visible++;
   });
   if(count)count.textContent=visible.toLocaleString('fa-IR')+' مورد';
   if(empty)empty.hidden=visible!==0;
 });
 const feedback=document.getElementById('libraryDownloadFeedback');
 const showFeedback=(message,type='error')=>{
   if(!feedback)return;
   feedback.hidden=false;
   feedback.className='library-feedback '+type;
   feedback.textContent=message;
 };
 document.querySelectorAll('.library-download').forEach(btn=>btn.addEventListener('click',async()=>{
   if(btn.disabled)return;
   const original=btn.dataset.label||'دریافت امن فایل';
   btn.disabled=true;
   btn.setAttribute('aria-busy','true');
   btn.innerHTML='<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> آماده‌سازی فایل...';
   if(feedback)feedback.hidden=true;
   try{
     const response=await fetch('/library/'+encodeURIComponent(btn.dataset.libraryDownload)+'/download',{
       method:'POST',
       credentials:'same-origin',
       headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json'}
     });
     const body=await response.text();
     let data={};
     try{data=body?JSON.parse(body):{};}catch(_){data={};}
     if(!response.ok||!data.url)throw new Error(data.message||'دریافت فایل انجام نشد. لطفاً دوباره تلاش کنید.');
     showFeedback('لینک امن آماده شد؛ انتقال به دریافت فایل...','success');
     window.location.assign(data.url);
   }catch(error){
     showFeedback(error.message||'ارتباط با سرور برقرار نشد. لطفاً دوباره تلاش کنید.','error');
     btn.disabled=false;
     btn.removeAttribute('aria-busy');
     btn.innerHTML='<i class="fa-solid fa-download" aria-hidden="true"></i> '+original;
   }
 }));
})();
</script>
@endpush
