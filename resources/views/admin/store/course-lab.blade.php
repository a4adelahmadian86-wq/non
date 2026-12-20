@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">محیط تمرین مرورگری</span><h1>{{ $lesson->title }}</h1><p>{{ $product->title }} · نسخه فعلی: {{ $activity?->current_version ?? 'ایجاد نشده' }}</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit', $product) }}">بازگشت به مدیریت دوره</a>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    <form method="post" action="{{ route($routePrefix.'.store.course.labs.update', [$product, $lesson]) }}" class="store-panel" style="display:grid;gap:14px">
      @csrf @method('PUT')
      <label>عنوان تمرین<input name="title" required maxlength="180" value="{{ old('title', $version?->title ?? 'تمرین عملی') }}"></label>
      <label>سازگاری دستگاه
        <select name="device_requirement">
          <option value="any" @selected(old('device_requirement', $version?->device_requirement ?? 'any') === 'any')>هر دستگاه دارای مرورگر سازگار</option>
          <option value="tablet_or_larger" @selected(old('device_requirement', $version?->device_requirement) === 'tablet_or_larger')>تبلت یا رایانه</option>
          <option value="desktop_recommended" @selected(old('device_requirement', $version?->device_requirement) === 'desktop_recommended')>رایانه پیشنهاد می‌شود</option>
          <option value="desktop_required" @selected(old('device_requirement', $version?->device_requirement) === 'desktop_required')>رایانه لازم است</option>
        </select>
      </label>
      <label>راهنمای فراگیر<textarea name="instructions" rows="4" maxlength="10000">{{ old('instructions', $version?->instructions) }}</textarea></label>
      <label>کد آغازین HTML/CSS/JavaScript<textarea name="starter_html" rows="18" required maxlength="50000" dir="ltr" style="font-family:monospace;text-align:left">{{ old('starter_html', $version?->starter_html ?? '<!doctype html><html lang="fa"><meta charset="utf-8"><h1>سلام!</h1><p>تمرین خود را از اینجا شروع کنید.</p></html>') }}</textarea></label>
      <label><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $activity?->is_active ?? true))> تمرین برای فراگیران فعال باشد</label>
      <p class="course-muted">هر تغییر محتوایی یک نسخه جدید می‌سازد. نسخه‌های قبلی و ارسال‌های فراگیران حذف نمی‌شوند. کد در مرورگر فراگیر و داخل iframe ایزوله اجرا می‌شود؛ این محیط برای HTML/CSS/JavaScript سبک است و جایگزین سیستم‌عامل یا دسکتاپ کامل نیست.</p>
      <button class="store-primary-btn" type="submit">ذخیره نسخه تمرین</button>
    </form>
  </div>
</section>
@endsection
