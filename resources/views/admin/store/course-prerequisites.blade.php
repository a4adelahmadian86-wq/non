@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page" dir="rtl">
  <div class="store-container" style="max-width:1000px">
    <div class="store-section-head">
      <div><span class="eyebrow">ساختار آموزشی</span><h1>پیش‌نیاز جلسات</h1><p>{{ $product->title }}</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit',$product) }}">بازگشت به مدیریت دوره</a>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    <div class="store-panel" style="display:grid;gap:14px">
      <p>فراگیر تا زمانی که جلسه پیش‌نیاز را تکمیل نکرده باشد، نمی‌تواند جلسه وابسته را باز کند. از ایجاد زنجیره‌های دوری جلوگیری می‌شود.</p>
      @foreach($course->sections as $section)
        <section style="display:grid;gap:10px">
          <h2>{{ $section->title }}</h2>
          @foreach($section->lessons as $lesson)
            <form method="post" action="{{ route($routePrefix.'.store.course.prerequisites.update',[$product,$lesson]) }}" class="course-prerequisite-row">
              @csrf
              <div><strong>{{ $lesson->title }}</strong><small>{{ $lesson->is_published?'منتشرشده':'پیش‌نویس' }}</small></div>
              <select name="prerequisite_lesson_id">
                <option value="">بدون پیش‌نیاز</option>
                @foreach($course->sections as $optionSection)
                  @foreach($optionSection->lessons as $optionLesson)
                    @if($optionLesson->id !== $lesson->id)
                      <option value="{{ $optionLesson->id }}" @selected($lesson->prerequisite_lesson_id == $optionLesson->id)>{{ $optionSection->title }} — {{ $optionLesson->title }}</option>
                    @endif
                  @endforeach
                @endforeach
              </select>
              <button type="submit" class="store-outline-btn">ذخیره</button>
            </form>
          @endforeach
        </section>
      @endforeach
    </div>
  </div>
</section>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261212prerequisites1">
<style>
.course-prerequisite-row{display:grid;grid-template-columns:minmax(150px,1fr) minmax(220px,2fr) auto;gap:10px;align-items:center;border-top:1px solid var(--st-line);padding:10px 0}.course-prerequisite-row div{display:grid;gap:4px}.course-prerequisite-row small{color:var(--st-muted);font-size:.7rem}.course-prerequisite-row select{padding:10px;border:1px solid var(--st-line);border-radius:9px;font:inherit;min-width:0}@media(max-width:650px){.course-prerequisite-row{grid-template-columns:1fr}.course-prerequisite-row button{width:100%}}
</style>
@endpush
