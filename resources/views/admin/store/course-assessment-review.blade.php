@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page" dir="rtl">
  <div class="store-container" style="max-width:1080px">
    <div class="store-section-head">
      <div><span class="eyebrow">ارزیابی آموزشی</span><h1>صف بررسی پاسخ‌های تشریحی</h1><p>{{ $product->title }}</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.assessments.index',$product) }}">بازگشت به آزمون‌ها</a>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif

    @forelse($attempts as $attempt)
      <article class="store-panel" style="display:grid;gap:14px;margin-bottom:14px">
        <header style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
          <div><h2>{{ $attempt->assessment->title }}</h2><p>فراگیر: {{ $attempt->user->name }} · تلاش {{ $attempt->attempt_number }} · ثبت {{ $attempt->submitted_at?->format('Y/m/d H:i') }}</p></div>
          <span class="course-review-badge">در انتظار بررسی</span>
        </header>
        <form method="post" action="{{ route($routePrefix.'.store.course.assessments.grade',[$product,$attempt]) }}" style="display:grid;gap:14px">
          @csrf
          @foreach($attempt->assessment->questions->where('question_type','short_answer') as $question)
            @php($answer = $attempt->answers[(string)$question->id] ?? [])
            <fieldset class="course-review-question">
              <legend>{{ $question->prompt }} <small>حداکثر {{ $question->points }} امتیاز</small></legend>
              <div class="course-review-answer">{{ $answer['response'] ?? 'پاسخی ثبت نشده است.' }}</div>
              <label>نمره این پاسخ
                <input type="number" name="grades[{{ $question->id }}]" min="0" max="{{ $question->points }}" required>
              </label>
            </fieldset>
          @endforeach
          <label>بازخورد کلی برای فراگیر<textarea name="feedback" rows="3" maxlength="5000" placeholder="نکات اصلاحی یا توضیح نتیجه ارزیابی (اختیاری)"></textarea></label>
          <button type="submit" class="store-primary-btn" onclick="return confirm('پس از ثبت ارزیابی، نتیجه این تلاش غیرقابل‌ویرایش خواهد بود. ادامه می‌دهید؟')">ثبت نهایی ارزیابی</button>
        </form>
      </article>
    @empty
      <div class="store-panel" style="text-align:center;padding:36px"><h2>پاسخی در انتظار بررسی نیست</h2><p>پس از ارسال آزمون‌های دارای سؤال تشریحی، تلاش‌های نیازمند ارزیابی در این صفحه نمایش داده می‌شوند.</p></div>
    @endforelse
  </div>
</section>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261212assessment-review1">
<style>
.course-review-badge{align-self:flex-start;border-radius:99px;background:#fff3d8;color:#8a5a00;padding:6px 12px;font-size:.72rem;font-weight:800}.course-review-question{border:1px solid var(--st-line);border-radius:12px;padding:14px;display:grid;gap:10px}.course-review-question legend{font-weight:800;font-size:.86rem;padding:0 6px}.course-review-question legend small{font-weight:400;color:var(--st-muted)}.course-review-answer{white-space:pre-wrap;line-height:2;background:#f7f9fc;border-radius:9px;padding:12px;font-size:.82rem}.course-review-question label,.store-container>form>label{display:grid;gap:6px;font-size:.8rem}.course-review-question input,.store-container textarea{width:100%;padding:10px;border:1px solid var(--st-line);border-radius:9px;font:inherit;box-sizing:border-box}
</style>
@endpush
