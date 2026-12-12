@extends('layouts.app')
@section('content')
<section class="store-page" dir="rtl">
  <div class="store-container course-lesson-page">
    <div class="store-section-head"><div><span class="eyebrow">{{ $product->title }}</span><h1>{{ $lesson->title }}</h1><p>{{ $lesson->summary }}</p></div><a class="store-outline-btn" href="{{ route('store.course.learn',$product) }}">فهرست دوره</a></div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    <article class="store-panel course-lesson-content">
      @if($lesson->video_url)<div class="course-external-media"><i class="fa-solid fa-circle-play"></i><span>محتوای ویدئویی این جلسه</span><a href="{{ $lesson->video_url }}" target="_blank" rel="noopener noreferrer">باز کردن پخش‌کننده امن در تب جدید</a></div>@endif
      @if($lesson->content)<div class="body">{!! nl2br(e($lesson->content)) !!}</div>@endif
      @if($lesson->resources->isNotEmpty())<div class="course-lesson-resources"><h2>فایل‌ها و منابع جلسه</h2>@foreach($lesson->resources as $resource)<a href="{{ route('store.course.resource',[$product,$lesson,$resource]) }}"><i class="fa-solid fa-paperclip"></i> {{ $resource->original_name }} <small>{{ number_format($resource->size_bytes/1024,1) }} KB</small></a>@endforeach</div>@endif
      @if($lesson->lesson_type === 'lab' && $lesson->lab?->is_enabled)
      <section class="course-browser-lab" data-course-lab>
        <div class="course-lab-heading"><div><span class="eyebrow">BROWSER LAB</span><h2>محیط تمرین و آزمون</h2></div><span class="course-lab-runtime" id="courseLabRuntime">{{ strtoupper($lesson->lab->runtime) }}</span></div>
        @if($lesson->lab->instructions)<div class="course-lab-instructions body">{{ $lesson->lab->instructions }}</div>@endif
        <p class="course-lab-trust-note">اجرا در مرورگر شما انجام می‌شود. کد، پاسخ و خروجی برای بررسی ثبت می‌شوند؛ خروجی مرورگر به‌تنهایی معیار نمره رسمی نیست.</p>
        <div class="course-lab-toolbar">
          <button type="button" id="courseLabStart">شروع {{ $lesson->lab->mode === 'exam' ? 'آزمون' : 'تمرین' }}</button>
          <button type="button" id="courseLabRun" disabled>اجرا / بررسی</button>
          <button type="button" id="courseLabSubmit" disabled>ثبت پاسخ</button>
          <span id="courseLabTimer" aria-live="polite"></span>
        </div>
        <p class="course-lab-status" id="courseLabStatus" role="status" aria-live="polite">برای ایجاد نوبت تمرین یا آزمون، شروع را بزنید.</p>
        <div id="courseLabSimulation" hidden></div>
        <label class="course-lab-editor-wrap" id="courseLabEditorWrap"><span>کد یا دستورها</span><textarea id="courseLabEditor" dir="ltr" spellcheck="false" autocapitalize="off" autocomplete="off" autocorrect="off" disabled></textarea></label>
        <div class="course-lab-output-wrap"><h3>خروجی اجرا</h3><pre id="courseLabOutput" dir="ltr" aria-live="polite"></pre></div>
        <div class="course-lab-preview-wrap" id="courseLabPreviewWrap" hidden><h3>پیش‌نمایش ایزوله</h3><iframe id="courseLabPreview" sandbox="allow-scripts" title="پیش‌نمایش کد آزمایشگاه"></iframe></div>
        <script type="application/json" id="courseLabConfig">@json([
            'runtime' => $lesson->lab->runtime,
            'mode' => $lesson->lab->mode,
            'instructions' => $lesson->lab->instructions,
            'starterCode' => $lesson->lab->starter_code,
            'config' => $lesson->lab->config ?? [],
            'timeLimit' => $lesson->lab->time_limit_seconds,
            'startUrl' => route('store.course.lab.start', [$product, $lesson]),
            'submitUrlTemplate' => route('store.course.lab.submit', [$product, $lesson, '__ATTEMPT__']),
        ])</script>
      </section>
      @endif
      <form method="post" action="{{ route('store.course.annotation.update',[$product,$lesson]) }}" class="course-lesson-personal-notes">
        @csrf
        <h2>یادداشت شخصی و نشان‌گذاری</h2>
        <label for="courseLessonNote">یادداشت شما برای این جلسه</label>
        <textarea id="courseLessonNote" name="note" rows="4" maxlength="20000" placeholder="نکته‌ها، سؤال‌ها یا خلاصه شخصی خود را اینجا ذخیره کنید...">{{ old('note',$annotation?->note) }}</textarea>
        <label class="course-bookmark-toggle"><input type="checkbox" name="is_bookmarked" value="1" @checked(old('is_bookmarked',$annotation?->is_bookmarked ?? false))> این جلسه برای مرور بعدی نشان‌گذاری شود</label>
        <button type="submit" class="store-outline-btn">ذخیره یادداشت و نشان‌گذاری</button>
      </form>
      <div class="course-lesson-completion"><span>{{ $progress->completed_at?'این جلسه تکمیل شده است.':(($lesson->lesson_type === 'lab' && $lesson->lab?->is_enabled && $lesson->lab->is_required_for_completion)?'تکمیل این جلسه پس از ثبت تمرین یا قبولی در آزمون آزمایشگاه انجام می‌شود.':'پس از مشاهده کامل جلسه، آن را تکمیل‌شده علامت بزنید.') }}</span>@if(!($lesson->lesson_type === 'lab' && $lesson->lab?->is_enabled && $lesson->lab->is_required_for_completion))<button type="button" id="completeLesson" data-url="{{ route('store.course.progress',[$product,$lesson]) }}" {{ $progress->completed_at?'disabled':'' }}> <i class="fa-solid fa-check"></i> {{ $progress->completed_at?'تکمیل شده':'علامت‌گذاری به‌عنوان تکمیل‌شده' }}</button>@elseif($progress->completed_at)<button type="button" disabled><i class="fa-solid fa-check"></i> تکمیل شده</button>@endif</div>
    </article>
  </div>
</section>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261107lesson1">
<link rel="stylesheet" href="/css/course-browser-lab.css?v=20261212lab1">
<style>
.course-lesson-page{max-width:980px}.course-lesson-content{padding:24px}.course-lesson-content .body{font-size:.88rem;line-height:2.1;color:#40536d;white-space:normal}.course-external-media{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:18px;background:#f4f8fd;border:1px solid var(--st-line);border-radius:12px;margin-bottom:18px}.course-external-media>i{font-size:1.5rem;color:var(--st-blue)}.course-external-media span{font-weight:800;font-size:.82rem;flex:1}.course-external-media a{color:var(--st-blue);font-size:.75rem}.course-lesson-resources{border-top:1px solid var(--st-line);margin-top:20px;padding-top:16px}.course-lesson-resources h2{font-size:.9rem}.course-lesson-resources a{display:flex;gap:8px;align-items:center;padding:10px;border:1px solid var(--st-line);border-radius:9px;text-decoration:none;color:var(--st-ink);margin-top:7px;font-size:.76rem}.course-lesson-resources small{margin-right:auto;color:var(--st-muted)}.course-lesson-personal-notes{display:grid;gap:9px;border-top:1px solid var(--st-line);margin-top:20px;padding-top:18px}.course-lesson-personal-notes h2{font-size:.9rem;margin:0}.course-lesson-personal-notes>label{font-size:.75rem;color:var(--st-muted)}.course-lesson-personal-notes textarea{width:100%;min-height:110px;box-sizing:border-box;border:1px solid var(--st-line);border-radius:10px;padding:12px;font:inherit;line-height:1.9;resize:vertical}.course-bookmark-toggle{display:flex;align-items:center;gap:8px}.course-lesson-completion{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;border-top:1px solid var(--st-line);margin-top:22px;padding-top:16px}.course-lesson-completion span{font-size:.75rem;color:var(--st-muted)}.course-lesson-completion button{border:0;border-radius:10px;background:#0f9f6e;color:#fff;padding:11px 16px;font:inherit;font-size:.75rem;font-weight:800;cursor:pointer}.course-lesson-completion button:disabled{opacity:.65;cursor:default}@media(max-width:600px){.course-lesson-content{padding:15px}}
</style>
@endpush
@push('scripts')
@if($lesson->lesson_type === 'lab' && $lesson->lab?->is_enabled)<script src="/js/course-browser-lab.js?v=20261212lab1" defer></script>@endif
<script>
(()=>{const button=document.getElementById('completeLesson');if(!button)return;button.addEventListener('click',async()=>{button.disabled=true;const label=button.innerHTML;button.innerHTML='در حال ثبت...';try{const response=await fetch(button.dataset.url,{method:'POST',headers:{'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content||'','Accept':'application/json','Content-Type':'application/json'},body:JSON.stringify({completed:true})});const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.message||'ثبت پیشرفت انجام نشد.');button.innerHTML='<i class="fa-solid fa-check"></i> تکمیل شده';}catch(error){button.disabled=false;button.innerHTML=label;alert(error.message||'خطا در ثبت پیشرفت');}});})();
</script>
@endpush
