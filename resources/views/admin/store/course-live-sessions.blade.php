@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">مدیریت آموزش زنده</span><h1>جلسات زنده و حضور و غیاب</h1><p>{{ $product->title }}</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit', $product) }}">بازگشت به محتوای دوره</a>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    <form method="post" action="{{ route($routePrefix.'.store.course.live-sessions.store', $product) }}" class="store-panel">
      @csrf
      <h2>زمان‌بندی جلسه جدید</h2>
      <div class="course-fields">
        <label>عنوان جلسه<input name="title" required maxlength="180"></label>
        <label>جلسه مرتبط (اختیاری)<select name="lesson_id"><option value="">بدون اتصال به درس</option>@foreach($course->sections as $section)@foreach($section->lessons as $lesson)@if($lesson->lesson_type==='live')<option value="{{ $lesson->id }}">{{ $section->title }} — {{ $lesson->title }}</option>@endif @endforeach @endforeach</select></label>
        <label>شروع<input type="datetime-local" name="starts_at" required></label>
        <label>پایان<input type="datetime-local" name="ends_at" required></label>
        <label>منطقه زمانی<input name="timezone" value="Asia/Tehran" required maxlength="64"></label>
        <label>ظرفیت (اختیاری)<input type="number" name="capacity" min="1"></label>
        <label>پیوند ورود (اختیاری)<input type="url" name="meeting_url" maxlength="2048" placeholder="https://..."></label>
        <label>پیوند بازپخش (اختیاری)<input type="url" name="recording_url" maxlength="2048" placeholder="https://..."></label>
        <label class="course-wide">توضیحات<textarea name="description" rows="3" maxlength="4000"></textarea></label>
      </div>
      <button class="store-primary-btn" type="submit">ثبت زمان‌بندی</button>
    </form>
    <form method="get" action="{{ route($routePrefix.'.store.course.live-sessions.index', $product) }}" class="store-panel" style="margin-top:16px">
      <label>جست‌وجوی فراگیر برای ثبت حضور
        <input name="learner" value="{{ $learnerQuery }}" maxlength="160" placeholder="نام یا شماره همراه">
      </label>
      <button class="store-outline-btn" type="submit">جست‌وجو</button>
      @if($learnerQuery !== '')<a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.live-sessions.index', $product) }}">پاک‌کردن جست‌وجو</a>@endif
      <small>برای مقیاس‌پذیری، فهرست حداکثر ۱۰۰ ثبت‌نام مرتبط را نمایش می‌دهد؛ برای یافتن فراگیران دیگر از جست‌وجو استفاده کنید.</small>
    </form>
    @forelse($sessions as $session)
      <article class="store-panel" style="margin-top:16px">
        <div class="course-panel-title"><div><h2>{{ $session->title }}</h2><p>{{ $session->starts_at->timezone($session->timezone)->format('Y-m-d H:i') }} تا {{ $session->ends_at->timezone($session->timezone)->format('Y-m-d H:i') }} · {{ $session->timezone }}</p></div><span class="course-pill">{{ $session->status }}</span></div>
        @if($session->meeting_url)<p><a href="{{ $session->meeting_url }}" target="_blank" rel="noopener noreferrer">پیوند ورود به جلسه</a></p>@endif
        @if($session->recording_url)<p><a href="{{ $session->recording_url }}" target="_blank" rel="noopener noreferrer">مشاهده بازپخش</a></p>@endif
        <p>حضور ثبت‌شده: {{ $session->present_attendance_count }} از {{ $session->attendance_count }} رکورد</p>
        <form method="post" action="{{ route($routePrefix.'.store.course.live-sessions.update', [$product, $session]) }}" class="course-fields">
          @csrf @method('PUT')
          <label>وضعیت<select name="status"><option value="scheduled" @selected($session->status==='scheduled')>زمان‌بندی‌شده</option><option value="cancelled" @selected($session->status==='cancelled')>لغوشده</option><option value="completed" @selected($session->status==='completed')>برگزارشده</option></select></label>
          <label>عنوان<input name="title" value="{{ $session->title }}" required maxlength="180"></label>
          <label>شروع<input type="datetime-local" name="starts_at" value="{{ $session->starts_at->format('Y-m-d\TH:i') }}" required></label>
          <label>پایان<input type="datetime-local" name="ends_at" value="{{ $session->ends_at->format('Y-m-d\TH:i') }}" required></label>
          <label>منطقه زمانی<input name="timezone" value="{{ $session->timezone }}" required maxlength="64"></label>
          <label>ظرفیت<input type="number" name="capacity" min="1" value="{{ $session->capacity }}"></label>
          <label>پیوند ورود<input type="url" name="meeting_url" value="{{ $session->meeting_url }}" maxlength="2048"></label>
          <label>پیوند بازپخش<input type="url" name="recording_url" value="{{ $session->recording_url }}" maxlength="2048"></label>
          <label>درس مرتبط<select name="lesson_id"><option value="">بدون اتصال</option>@foreach($course->sections as $section)@foreach($section->lessons as $lesson)@if($lesson->lesson_type==='live')<option value="{{ $lesson->id }}" @selected($session->lesson_id===$lesson->id)>{{ $section->title }} — {{ $lesson->title }}</option>@endif @endforeach @endforeach</select></label>
          <label class="course-wide">توضیحات<textarea name="description" rows="2" maxlength="4000">{{ $session->description }}</textarea></label>
          <button class="store-outline-btn" type="submit">ذخیره تغییرات جلسه</button>
        </form>
        <hr><h3>ثبت حضور فراگیر</h3>
        <form method="post" action="{{ route($routePrefix.'.store.course.live-sessions.attendance', [$product, $session]) }}" class="course-fields">
          @csrf
          <label>ثبت‌نام فراگیر<select name="enrollment_id" required><option value="">انتخاب کنید</option>@foreach($course->enrollments as $enrollment)<option value="{{ $enrollment->id }}">{{ $enrollment->user?->name }} — {{ $enrollment->user?->mobile }}</option>@endforeach</select></label>
          <label>وضعیت<select name="status"><option value="present">حاضر</option><option value="late">با تأخیر</option><option value="absent">غایب</option><option value="excused">موجه</option></select></label>
          <label>مدت حضور (ثانیه)<input type="number" name="duration_seconds" min="0" max="86400" value="0"></label>
          <label>یادداشت<input name="note" maxlength="500"></label>
          <button class="store-primary-btn" type="submit">ثبت حضور</button>
        </form>
        <p><small>در فهرست زیر حداکثر ۵۰ رکورد اخیر نمایش داده می‌شود.</small></p><ul>@foreach($session->attendance as $record)<li>{{ $record->user?->name ?? 'کاربر حذف‌شده' }} — {{ $record->status }} — {{ $record->duration_seconds }} ثانیه</li>@endforeach</ul>
      </article>
    @empty
      <div class="store-panel"><p>هنوز جلسه زنده‌ای برای این دوره زمان‌بندی نشده است.</p></div>
    @endforelse
    {{ $sessions->links() }}
  </div>
</section>
@endsection
