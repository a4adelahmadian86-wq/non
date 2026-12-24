@extends('layouts.admin')
@section('admin-content')
@php
$routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin');
$defaultHtml = '<!doctype html><html lang="fa"><meta charset="utf-8"><h1>سلام!</h1><p>تمرین خود را از اینجا شروع کنید.</p></html>';
$defaultSql = "CREATE TABLE learners (id INTEGER PRIMARY KEY, name TEXT NOT NULL);\nINSERT INTO learners (name) VALUES ('Ada'), ('Grace');\nSELECT * FROM learners;";
$defaultPython = "def greet(name):\n    return f'سلام، {name}!'\n\nprint(greet('فراگیر'))";
$requestedRuntime = old('runtime', $version?->runtime ?? 'web');
$labRuntime = is_string($requestedRuntime) && array_key_exists($requestedRuntime, \\App\\Services\\CourseLabFileSet::ENTRYPOINTS) ? $requestedRuntime : 'web';
$labEntryPoint = \App\Services\CourseLabFileSet::entrypointForRuntime($labRuntime);
$defaultEntryPointContent = match ($labRuntime) {
    'sql' => $defaultSql,
    'python' => $defaultPython,
    default => $defaultHtml,
};
$labFiles = old('starter_files_json')
    ? (json_decode(old('starter_files_json'), true) ?: [])
    : ($version?->starter_files ?: [$labEntryPoint => ($version?->starter_html ?? $defaultEntryPointContent)]);
if (! isset($labFiles[$labEntryPoint])) {
    $labFiles = [$labEntryPoint => $defaultEntryPointContent] + $labFiles;
}
@endphp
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
      <label>محیط اجرا
        <select name="runtime" id="courseLabRuntime">
          <option value="web" @selected($labRuntime === 'web')>HTML / CSS / JavaScript</option>
          <option value="sql" @selected($labRuntime === 'sql')>SQL (SQLite)</option>
          <option value="python" @selected($labRuntime === 'python')>Python 3.14</option>
        </select>
      </label>
      <p class="course-muted" id="courseLabRuntimeHelp">
        @if($labRuntime === 'sql')
          اجرای SQLite در پایگاه داده موقت مرورگر؛ فایل‌های CSV دارای سطر سرستون به جدول‌هایی با نام فایل تبدیل می‌شوند. نام جدول CSV را در main.sql دوباره ایجاد نکنید.
        @elseif($labRuntime === 'python')
          اجرای Python 3.14 در Web Worker؛ فایل‌های جانبی در پوشه /course در دسترس‌اند. فقط کتابخانه استاندارد فعال است و نصب بسته/شبکه غیرفعال است.
        @else
          پیش‌نمایش HTML/CSS/JavaScript در iframe ایزوله مرورگر.
        @endif
      </p>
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
        <p class="course-muted">هر تمرین حداکثر ۲۰ فایل مستقل با پسوند HTML، CSS، JS، JSON، TXT، SQL، PY یا CSV می‌پذیرد. فایل شروع بر اساس محیط اجرا: <code dir="ltr">index.html</code>، <code dir="ltr">main.sql</code> یا <code dir="ltr">main.py</code>. هر فایل حداکثر ۵۰ کیلوبایت و مجموع فایل‌ها حداکثر ۲۰۰ کیلوبایت است.</p>
        <div id="courseLabAuthorFiles" style="display:grid;gap:12px">
          @foreach($labFiles as $fileName => $fileContent)
            <label class="course-lab-file-field" data-file-field>
              <span dir="ltr" style="text-align:left;font-family:monospace">{{ $fileName }}</span>
              <textarea data-file-name="{{ $fileName }}" rows="12" dir="ltr" spellcheck="false" style="width:100%;font-family:monospace;text-align:left">{{ $fileContent }}</textarea>
              @if($fileName !== $labEntryPoint)<button type="button" class="store-outline-btn" data-remove-file>حذف این فایل</button>@endif
            </label>
          @endforeach
        </div>
        <input type="hidden" name="starter_files_json" id="courseLabStarterFilesJson" value="">
        <input type="hidden" name="starter_html" id="courseLabStarterHtml" value="{{ $labFiles[$labEntryPoint] ?? $defaultEntryPointContent }}">
      </div>
      <label><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $activity?->is_active ?? true))> تمرین برای فراگیران فعال باشد</label>
      <p class="course-muted">هر تغییر محتوایی یک نسخه جدید و غیرقابل‌ویرایش می‌سازد. نسخه‌های قبلی و ارسال‌های فراگیران حفظ می‌شوند. Python و SQLite داخل Web Worker اجرا می‌شوند؛ زمان اجرای هر بار محدود است و با بازنشانی Worker متوقف می‌شود. برای HTML/JavaScript محدودیت سخت CPU یا حافظه در سطح مرورگر تضمین نمی‌شود. اجرای Python فقط کتابخانه استاندارد دارد و هیچ بسته یا سرویس پولی لازم نیست.</p>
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
  const runtimeSelect = document.getElementById('courseLabRuntime');
  const runtimeHelp = document.getElementById('courseLabRuntimeHelp');
  if (!form || !files || !hidden || !legacy || !add || !runtimeSelect) return;

  const entrypoints = @json(\App\Services\CourseLabFileSet::ENTRYPOINTS);
  const defaults = {
    web: '<!doctype html><html lang="fa"><meta charset="utf-8"><h1>سلام!</h1><p>تمرین خود را از اینجا شروع کنید.</p></html>',
    sql: "CREATE TABLE learners (id INTEGER PRIMARY KEY, name TEXT NOT NULL);\nINSERT INTO learners (name) VALUES ('Ada'), ('Grace');\nSELECT * FROM learners;",
    python: "def greet(name):\n    return f'سلام، {name}!'\n\nprint(greet('فراگیر'))"
  };
  const currentEntrypoint = () => entrypoints[runtimeSelect.value] || entrypoints.web;
  const validName = name => /^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\.(html|css|js|json|txt|sql|py|csv)$/i.test(name);
  const fields = () => Array.from(files.querySelectorAll('textarea[data-file-name]'));
  const hasName = name => fields().some(field => field.dataset.fileName.toLowerCase() === name.toLowerCase());

  const addField = (name, value = '') => {
    const label = document.createElement('label');
    label.className = 'course-lab-file-field';
    label.dataset.fileField = '';
    const title = document.createElement('span');
    title.dir = 'ltr';
    title.style.cssText = 'text-align:left;font-family:monospace';
    title.textContent = name;
    const editor = document.createElement('textarea');
    editor.dataset.fileName = name;
    editor.rows = 12;
    editor.dir = 'ltr';
    editor.spellcheck = false;
    editor.value = value;
    editor.style.cssText = 'width:100%;font-family:monospace;text-align:left';
    label.append(title, editor);
    files.append(label);
    syncRemoveButtons();
    return editor;
  };

  const syncRemoveButtons = () => {
    files.querySelectorAll('[data-file-field]').forEach(label => {
      const field = label.querySelector('textarea[data-file-name]');
      if (!field) return;
      const isEntrypoint = field.dataset.fileName === currentEntrypoint();
      let remove = label.querySelector('[data-remove-file]');
      if (isEntrypoint && remove) remove.remove();
      if (!isEntrypoint && !remove) {
        remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'store-outline-btn';
        remove.dataset.removeFile = '';
        remove.textContent = 'حذف این فایل';
        label.append(remove);
      }
    });
  };

  const ensureEntrypoint = () => {
    const entrypoint = currentEntrypoint();
    if (!hasName(entrypoint)) addField(entrypoint, defaults[runtimeSelect.value] || defaults.web);
    syncRemoveButtons();
    if (runtimeHelp) {
      runtimeHelp.textContent = runtimeSelect.value === 'sql'
        ? 'اجرای SQLite در پایگاه داده موقت داخل مرورگر؛ داده‌ها با بازنشانی یا بستن محیط از بین می‌روند.'
        : runtimeSelect.value === 'python'
          ? 'اجرای Python 3.14 در Web Worker با کتابخانه استاندارد؛ نصب بسته و دسترسی شبکه غیرفعال است.'
          : 'پیش‌نمایش HTML/CSS/JavaScript در iframe ایزوله مرورگر.';
    }
  };

  const collect = () => {
    const map = Object.create(null);
    const allFields = fields();
    if (allFields.length < 1 || allFields.length > 20) throw new Error('هر تمرین باید بین ۱ تا ۲۰ فایل داشته باشد.');
    let totalBytes = 0;
    const seen = new Set();
    for (const field of allFields) {
      const name = field.dataset.fileName;
      if (!validName(name)) throw new Error('نام فایل یا پسوند آن معتبر نیست.');
      const canonical = name.toLowerCase();
      if (seen.has(canonical)) throw new Error('نام فایل‌ها نباید تکراری باشد؛ بزرگی و کوچکی حروف تفاوتی ندارد.');
      seen.add(canonical);
      const bytes = new Blob([field.value]).size;
      if (bytes > 50000) throw new Error('حجم هر فایل نباید از ۵۰ کیلوبایت بیشتر باشد.');
      totalBytes += bytes;
      if (totalBytes > 200000) throw new Error('مجموع حجم فایل‌ها نباید از ۲۰۰ کیلوبایت بیشتر باشد.');
      map[name] = field.value;
    }
    const entrypoint = currentEntrypoint();
    if (typeof map[entrypoint] !== 'string') throw new Error('فایل شروع ' + entrypoint + ' برای این محیط الزامی است.');
    legacy.value = map[entrypoint];
    hidden.value = JSON.stringify(map);
  };

  add.addEventListener('click', () => {
    const name = window.prompt('نام فایل با پسوند مجاز (HTML, CSS, JS, JSON, TXT, SQL, PY یا CSV):');
    if (!name) return;
    if (!validName(name) || hasName(name)) {
      window.alert('نام فایل معتبر نیست یا تکراری است.');
      return;
    }
    if (fields().length >= 20) {
      window.alert('هر تمرین حداکثر ۲۰ فایل دارد.');
      return;
    }
    addField(name);
  });

  files.addEventListener('click', event => {
    const button = event.target.closest('[data-remove-file]');
    if (button) button.closest('[data-file-field]')?.remove();
  });

  runtimeSelect.addEventListener('change', () => {
    ensureEntrypoint();
    try { collect(); } catch (error) { window.alert(error.message || 'ساختار فایل‌ها معتبر نیست.'); }
  });

  form.addEventListener('submit', event => {
    try { ensureEntrypoint(); collect(); } catch (error) {
      event.preventDefault();
      window.alert(error.message || 'ساختار فایل‌ها معتبر نیست.');
    }
  });

  ensureEntrypoint();
  collect();
})();
</script>
@endpush
