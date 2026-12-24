@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
@php($defaultHtml = '<!doctype html><html lang="fa"><meta charset="utf-8"><h1>سلام!</h1><p>تمرین خود را از اینجا شروع کنید.</p></html>')
@php($labFiles = old('starter_files_json') ? (json_decode(old('starter_files_json'), true) ?: []) : ($version?->starter_files ?: ['index.html' => ($version?->starter_html ?? $defaultHtml)]))
@if(!isset($labFiles['index.html'])) @php($labFiles = ['index.html' => $version?->starter_html ?? $defaultHtml] + $labFiles) @endif
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">محیط تمرین مرورگری</span><h1>{{ $lesson->title }}</h1><p>{{ $product->title }} · نسخه فعلی: {{ $activity?->current_version ?? 'ایجاد نشده' }}</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit', $product) }}">بازگشت به مدیریت دوره</a>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    <form method="post" action="{{ route($routePrefix.'.store.course.labs.update', [$product, $lesson]) }}" class="store-panel" id="courseLabAuthoringForm" style="display:grid;gap:14px">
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
      <div style="display:grid;gap:10px">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
          <strong>فایل‌های آغازین تمرین</strong>
          <button type="button" class="store-outline-btn" id="courseLabAddFile">افزودن فایل</button>
        </div>
        <p class="course-muted">هر تمرین می‌تواند تا ۲۰ فایل HTML، CSS، JavaScript، JSON یا TXT داشته باشد. فایل index.html الزامی است؛ هر فایل حداکثر ۵۰ کیلوبایت و مجموع فایل‌ها حداکثر ۲۰۰ کیلوبایت است.</p>
        <div id="courseLabAuthorFiles" style="display:grid;gap:12px">
          @foreach($labFiles as $fileName => $fileContent)
            <label class="course-lab-file-field" data-file-field>
              <span dir="ltr" style="text-align:left;font-family:monospace">{{ $fileName }}</span>
              <textarea data-file-name="{{ $fileName }}" rows="12" dir="ltr" spellcheck="false" style="width:100%;font-family:monospace;text-align:left">{{ $fileContent }}</textarea>
              @if($fileName !== 'index.html')<button type="button" class="store-outline-btn" data-remove-file>حذف این فایل</button>@endif
            </label>
          @endforeach
        </div>
        <input type="hidden" name="starter_files_json" id="courseLabStarterFilesJson" value="">
        <input type="hidden" name="starter_html" id="courseLabStarterHtml" value="{{ $labFiles['index.html'] ?? $defaultHtml }}">
      </div>
      <label><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $activity?->is_active ?? true))> تمرین برای فراگیران فعال باشد</label>
      <p class="course-muted">هر تغییر محتوایی یک نسخه جدید و غیرقابل‌ویرایش می‌سازد. نسخه‌های قبلی و ارسال‌های فراگیران حفظ می‌شوند. کد در مرورگر فراگیر و داخل iframe با sandbox اجرا می‌شود؛ این محیط جایگزین سیستم‌عامل یا دسکتاپ کامل نیست و محدودیت سخت CPU در سطح سرور ندارد.</p>
      <button class="store-primary-btn" type="submit">ذخیره نسخه تمرین</button>
    </form>
  </div>
</section>
@endsection
@push('scripts')
<script>
(()=> {
  const form = document.getElementById('courseLabAuthoringForm');
  const files = document.getElementById('courseLabAuthorFiles');
  const hidden = document.getElementById('courseLabStarterFilesJson');
  const legacy = document.getElementById('courseLabStarterHtml');
  const add = document.getElementById('courseLabAddFile');
  if (!form || !files || !hidden || !legacy || !add) return;

  const collect = () => {
    const map = {};
    files.querySelectorAll('textarea[data-file-name]').forEach(field => {
      map[field.dataset.fileName] = field.value;
    });
    if (typeof map['index.html'] !== 'string') throw new Error('فایل index.html الزامی است.');
    legacy.value = map['index.html'];
    hidden.value = JSON.stringify(map);
  };

  add.addEventListener('click', () => {
    const name = window.prompt('نام فایل با پسوند مجاز (برای نمونه styles.css یا app.js):');
    if (!name) return;
    if (!/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\.(html|css|js|json|txt)$/i.test(name)
      || files.querySelector('[data-file-name="' + CSS.escape(name) + '"]')) {
      window.alert('نام فایل معتبر نیست یا تکراری است.');
      return;
    }
    const label = document.createElement('label');
    label.className = 'course-lab-file-field';
    label.dataset.fileField = '';
    const title = document.createElement('span');
    title.dir = 'ltr';
    title.textContent = name;
    const editor = document.createElement('textarea');
    editor.dataset.fileName = name;
    editor.rows = 12;
    editor.dir = 'ltr';
    editor.spellcheck = false;
    editor.style.cssText = 'width:100%;font-family:monospace;text-align:left';
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'store-outline-btn';
    remove.dataset.removeFile = '';
    remove.textContent = 'حذف این فایل';
    label.append(title, editor, remove);
    files.append(label);
  });

  files.addEventListener('click', event => {
    const button = event.target.closest('[data-remove-file]');
    if (button) button.closest('[data-file-field]')?.remove();
  });

  form.addEventListener('submit', event => {
    try { collect(); } catch (error) {
      event.preventDefault();
      window.alert(error.message || 'ساختار فایل‌ها معتبر نیست.');
    }
  });
  collect();
})();
</script>
@endpush
