@extends('layouts.app')
@section('content')
<section class="store-page" dir="rtl">
  <div class="store-container course-lesson-page">
    <div class="store-section-head"><div><span class="eyebrow">{{ $product->title }}</span><h1>{{ $lesson->title }}</h1><p>{{ $lesson->summary }}</p></div><a class="store-outline-btn" href="{{ route('store.course.learn',$product) }}">فهرست دوره</a></div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    <article class="store-panel course-lesson-content">
      @if($lesson->video_url)<div class="course-external-media"><i class="fa-solid fa-circle-play"></i><span>محتوای ویدئویی این جلسه</span><a href="{{ $lesson->video_url }}" target="_blank" rel="noopener noreferrer">باز کردن پخش‌کننده خارجی</a><small>واترمارک اختصاصی FARAST فقط روی ویدئوهای میزبانی‌شده در این سامانه اعمال می‌شود.</small></div>@endif
      @if($lesson->content)<div class="body">{!! nl2br(e($lesson->content)) !!}</div>@endif
      @if($lesson->resources->isNotEmpty())
        <div class="course-lesson-resources">
          <h2>فایل‌ها و منابع جلسه</h2>
          @foreach($lesson->resources as $resource)
            @php($resourceUrl = route('store.course.resource', [$product, $lesson, $resource]))
            @if((str_starts_with((string) $resource->mime, 'video/') || str_starts_with((string) $resource->mime, 'audio/')) && ($resource->delivery_policy ?? 'legacy') === 'downloadable')
              <div class="course-resource-media">
                <div class="course-resource-meta"><strong>{{ $resource->original_name }}</strong><small>{{ number_format($resource->size_bytes/1024,1) }} KB</small></div>
                <a class="store-outline-btn" href="{{ $resourceUrl }}">دریافت فایل آموزشی</a>
                <p class="course-resource-attribution">این منبع طبق سیاست تعیین‌شده توسط مدیر دوره قابل دریافت است.</p>
              </div>
            @elseif(str_starts_with((string) $resource->mime, 'video/'))
              <div class="course-resource-media">
                <div class="course-resource-player">
                  <video class="course-resource-video" controls preload="none" playsinline controlsList="nodownload nofullscreen noremoteplayback" disablePictureInPicture aria-label="{{ $resource->original_name }}">
                    <source src="{{ $resourceUrl }}" type="{{ $resource->mime }}">
                    مرورگر شما از پخش این فایل ویدئویی پشتیبانی نمی‌کند.
                  </video>
                  <div class="course-resource-watermark" aria-hidden="true"><span>{{ $contentWatermark['label'] }}</span></div>
                  <button type="button" class="course-resource-fullscreen" data-course-video-fullscreen aria-label="نمایش تمام‌صفحه" title="نمایش تمام‌صفحه"><i class="fa-solid fa-expand"></i></button>
                </div>
                <div class="course-resource-meta">
                  <span>{{ $resource->original_name }}</span>
                  <small>{{ number_format($resource->size_bytes/1024,1) }} KB</small>
                </div>
                <p class="course-resource-attribution">واترمارک اختصاصی این پخش: <bdi>{{ $contentWatermark['label'] }}</bdi> · این لایه بازدارنده است و ضبط صفحه را به‌طور مطلق متوقف نمی‌کند.</p>
              </div>
            @elseif(str_starts_with((string) $resource->mime, 'audio/'))
              <div class="course-resource-media">
                <audio class="course-resource-audio" controls preload="none" controlsList="nodownload" aria-label="{{ $resource->original_name }}">
                  <source src="{{ $resourceUrl }}" type="{{ $resource->mime }}">
                  مرورگر شما از پخش این فایل صوتی پشتیبانی نمی‌کند.
                </audio>
                <div class="course-resource-meta">
                  <span>{{ $resource->original_name }}</span>
                  <small>{{ number_format($resource->size_bytes/1024,1) }} KB</small>
                </div>
                <p class="course-resource-attribution">محتوای اختصاصی فراگیر: <bdi>{{ $contentWatermark['label'] }}</bdi></p>
              </div>
            @else
              <a href="{{ $resourceUrl }}"><i class="fa-solid fa-paperclip"></i> {{ $resource->original_name }} <small>{{ number_format($resource->size_bytes/1024,1) }} KB</small></a>
            @endif
          @endforeach
        </div>
      @endif
      @if($labActivity && $labVersion)
        <section class="course-panel course-browser-lab" style="margin-top:20px">
          <div class="course-panel-title"><div><span>تمرین عملی در مرورگر · نسخه {{ $labVersion->version }}</span><h2>{{ $labVersion->title }}</h2></div></div>
          @if($labVersion->instructions)<div class="body">{!! nl2br(e($labVersion->instructions)) !!}</div>@endif
          @php($deviceLabels = ['any' => 'قابل استفاده روی هر دستگاه دارای مرورگر سازگار', 'tablet_or_larger' => 'نیازمند تبلت یا رایانه', 'desktop_recommended' => 'استفاده از رایانه پیشنهاد می‌شود', 'desktop_required' => 'برای انجام این فعالیت رایانه لازم است'])
          @php($labRuntime = is_string($labVersion->runtime ?? 'web') && array_key_exists($labVersion->runtime ?? 'web', \App\Services\CourseLabFileSet::ENTRYPOINTS) ? ($labVersion->runtime ?? 'web') : 'web')
          @php($labEntryPoint = \App\Services\CourseLabFileSet::entrypointForRuntime($labRuntime))
          @php($latestLabSubmission = $labSubmissions->first())
          <p class="course-muted">سازگاری دستگاه: {{ $deviceLabels[$labVersion->device_requirement] ?? 'سازگاری دستگاه مشخص نشده است' }}</p>
          @if($labRuntime === 'sql')
            <p class="course-muted">محیط SQLite در مرورگر و داخل Web Worker اجرا می‌شود. CSVهای دارای سرستون به جدول‌هایی با نام فایل تبدیل می‌شوند؛ پایگاه داده موقت است و با بازنشانی یا بستن صفحه از بین می‌رود.</p>
          @elseif($labRuntime === 'python')
            <p class="course-muted">محیط Python 3.14 با کتابخانه استاندارد در Web Worker اجرا می‌شود. فایل‌های جانبی در پوشه /course قابل خواندن و import هستند؛ نصب بسته‌های اضافی و دسترسی شبکه غیرفعال است و وضعیت متغیرها تا بازنشانی حفظ می‌شود.</p>
          @else
            <p class="course-muted">پیش‌نمایش HTML/CSS/JavaScript در iframe ایزوله مرورگر اجرا می‌شود؛ خروجی مرورگر به‌تنهایی نمره یا مدرک معتبر محسوب نمی‌شود.</p>
          @endif
          <p id="courseLabDeviceStatus" class="course-muted" role="status" aria-live="polite"></p>
          <p class="course-muted">پیش‌نویس در همین مرورگر و دستگاه، با تفکیک حساب و نسخه تمرین ذخیره می‌شود و پس از ثبت موفق ارسال پاک خواهد شد. پاک‌کردن داده‌های مرورگر یا استفاده از حالت خصوصی می‌تواند پیش‌نویس را از بین ببرد. برای کد تمرین، اطلاعات محرمانه یا رمزها را وارد نکنید.</p>
          @if($labRuntime === 'web')
            <p class="course-muted" role="note">کد JavaScript در iframe sandbox اجرا می‌شود؛ حلقه بی‌نهایت ممکن است زبانه را متوقف کند و بازنشانی آن توقف سخت اجرای CPU را تضمین نمی‌کند.</p>
          @else
            <p class="course-muted" role="note">کد در Worker جدا اجرا می‌شود؛ در صورت عبور از سقف زمانی، Worker terminate می‌شود. برای حفظ امنیت و پایداری، اطلاعات محرمانه یا رمزها را در کد قرار ندهید.</p>
          @endif
          <form method="post" action="{{ route('store.course.lab.submit',[$product,$lesson]) }}" id="courseLabSubmissionForm">
            @csrf
            <input type="hidden" name="activity_version" value="{{ $labVersion->version }}">
            @php($starterFiles = $labVersion->starter_files ?: [$labEntryPoint => $labVersion->starter_html])
            @php($latestFiles = $latestLabSubmission && (int) $latestLabSubmission->activity_version === (int) $labVersion->version ? ($latestLabSubmission->source_files ?: [$labEntryPoint => $latestLabSubmission->source_html]) : $starterFiles)
            @php($initialFiles = old('source_files_json') ? (json_decode(old('source_files_json'), true) ?: $latestFiles) : $latestFiles)
            @if(!isset($initialFiles[$labEntryPoint])) @php($initialFiles = [$labEntryPoint => ($starterFiles[$labEntryPoint] ?? $labVersion->starter_html)] + $initialFiles) @endif
            <input type="hidden" name="source_html" id="courseLabLegacyHtml" value="{{ $initialFiles[$labEntryPoint] ?? '' }}">
            <input type="hidden" name="source_files_json" id="courseLabSourceFilesJson">
            <div id="courseLabFileWorkspace" data-user-id="{{ auth()->id() }}" data-activity-id="{{ $labActivity->id }}" data-activity-version="{{ $labVersion->version }}" data-runtime="{{ $labRuntime }}" data-entrypoint="{{ $labEntryPoint }}" data-sql-worker-url="{{ asset('js/course-lab-sql-worker.js') }}" data-python-worker-url="{{ asset('js/course-lab-python-worker.js') }}" data-draft-source="{{ $latestLabSubmission && (int) $latestLabSubmission->activity_version === (int) $labVersion->version ? 'submission' : 'starter' }}" data-has-old-input="{{ old('source_files_json') !== null || old('source_html') !== null ? '1' : '0' }}" data-submission-succeeded="{{ session('course_lab_submission_succeeded') ? '1' : '0' }}" style="display:grid;gap:10px">
              <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap"><strong>فایل‌های پروژه</strong><button type="button" class="store-outline-btn" id="courseLabAddFile">افزودن فایل</button></div>
              <p class="course-muted">حداکثر ۲۰ فایل متنی؛ هر فایل تا ۵۰ کیلوبایت و مجموع تا ۲۰۰ کیلوبایت. فایل شروع این محیط <code dir="ltr">{{ $labEntryPoint }}</code> است.</p>
              <div id="courseLabFiles" style="display:grid;gap:12px">
                @foreach($initialFiles as $fileName => $fileContent)
                  <label data-file-field style="display:grid;gap:6px"><span dir="ltr" style="font-family:monospace;text-align:left">{{ $fileName }}</span><textarea data-file-name="{{ $fileName }}" rows="12" dir="ltr" spellcheck="false" style="width:100%;font-family:monospace;text-align:left">{{ $fileContent }}</textarea>@if($fileName !== $labEntryPoint)<button type="button" class="store-outline-btn" data-remove-file>حذف فایل</button>@endif</label>
                @endforeach
              </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin:10px 0">
              <button type="button" class="store-outline-btn" id="courseLabRun">{{ $labRuntime === 'web' ? 'اجرای پیش‌نمایش' : 'اجرای کد' }}</button>
              <button type="button" class="store-outline-btn" id="courseLabStop">{{ $labRuntime === 'web' ? 'بازنشانی پیش‌نمایش' : 'بازنشانی محیط اجرا' }}</button>
              <button type="submit" class="store-primary-btn">ثبت نسخه تمرین</button>
            </div>
          </form>
          @if($labRuntime === 'web')
            <p class="course-muted">پیش‌نمایش وب داخل iframe با sandbox اجرا می‌شود؛ این روش محدودیت سخت CPU یا توقف تضمین‌شده برای کد JavaScript غیرقابل‌توقف فراهم نمی‌کند.</p>
          @else
            <p class="course-muted">اجرای Python و SQL در Worker جدا از رابط صفحه انجام می‌شود؛ هر اجرا سقف زمانی دارد و بازنشانی، Worker را terminate می‌کند. خروجی محدود است؛ محدودیت سخت حافظه در سطح مرورگر تضمین نمی‌شود.</p>
          @endif
          <pre id="courseLabOutput" dir="ltr" role="status" aria-live="polite" style="display:{{ $labRuntime === 'web' ? 'none' : 'block' }};white-space:pre-wrap;overflow:auto;max-height:420px;min-height:80px;background:#0b1220;color:#e5edf8;border-radius:10px;padding:14px;text-align:left"></pre>
          <iframe id="courseLabPreview" title="پیش‌نمایش ایزوله تمرین" sandbox="allow-scripts" allow="camera 'none'; microphone 'none'; geolocation 'none'; payment 'none'; usb 'none'; serial 'none'; bluetooth 'none'; clipboard-read 'none'; clipboard-write 'none'; fullscreen 'none'" referrerpolicy="no-referrer" loading="lazy" style="display:{{ $labRuntime === 'web' ? 'block' : 'none' }};width:100%;height:340px;border:1px solid #dbe3ee;border-radius:12px;background:#fff"></iframe>
          @if($labSubmissions->isNotEmpty())
            <div class="course-lesson-resources"><h3>سوابق ارسال شما</h3>
              @foreach($labSubmissions as $submission)
                <details style="padding:8px 0;border-bottom:1px solid #edf1f7">
                  <summary style="cursor:pointer">نسخه {{ $submission->revision }} · تمرین نسخه {{ $submission->activity_version }} · {{ $submission->submitted_at->format('Y/m/d H:i') }}</summary>
                  @if($submission->review)
                    <p class="course-muted">وضعیت بررسی: {{ $submission->review->decision === 'accepted' ? 'پذیرفته‌شده' : 'نیازمند اصلاح' }} · بررسی‌کننده: {{ $submission->review->reviewer->name ?? 'مدرس دوره' }} · {{ $submission->review->reviewed_at->format('Y/m/d H:i') }}</p>
                    @if($submission->review->feedback)<div class="store-alert {{ $submission->review->decision === 'accepted' ? 'success' : 'error' }}" role="status">بازخورد مدرس: {{ $submission->review->feedback }}</div>@endif
                  @else
                    <p class="course-muted">وضعیت بررسی: در انتظار بررسی مدرس</p>
                  @endif
                  @foreach(($submission->source_files ?: ['index.html' => $submission->source_html]) as $fileName => $fileContent)
                    <details style="margin-top:8px"><summary dir="ltr" style="font-family:monospace;text-align:left">{{ $fileName }}</summary><pre dir="ltr" style="white-space:pre-wrap;overflow:auto;max-height:280px;background:#f7f9fc;border:1px solid #e4eaf2;border-radius:8px;padding:12px;text-align:left">{{ $fileContent }}</pre></details>
                  @endforeach
                </details>
              @endforeach
            </div>
          @endif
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
      <div class="course-lesson-completion"><span>{{ $progress->completed_at?'این جلسه تکمیل شده است.':'پس از مشاهده کامل جلسه، آن را تکمیل‌شده علامت بزنید.' }}</span><button type="button" id="completeLesson" data-url="{{ route('store.course.progress',[$product,$lesson]) }}" {{ $progress->completed_at?'disabled':'' }}> <i class="fa-solid fa-check"></i> {{ $progress->completed_at?'تکمیل شده':'علامت‌گذاری به‌عنوان تکمیل‌شده' }}</button></div>
    </article>
  </div>
</section>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261107lesson1">
<style>
.course-lesson-page{max-width:980px}.course-lesson-content{padding:24px}.course-lesson-content .body{font-size:.88rem;line-height:2.1;color:#40536d;white-space:normal}.course-external-media{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:18px;background:#f4f8fd;border:1px solid var(--st-line);border-radius:12px;margin-bottom:18px}.course-external-media>i{font-size:1.5rem;color:var(--st-blue)}.course-external-media span{font-weight:800;font-size:.82rem;flex:1}.course-external-media a{color:var(--st-blue);font-size:.75rem}.course-lesson-resources{border-top:1px solid var(--st-line);margin-top:20px;padding-top:16px}.course-lesson-resources h2{font-size:.9rem}.course-lesson-resources a{display:flex;gap:8px;align-items:center;padding:10px;border:1px solid var(--st-line);border-radius:9px;text-decoration:none;color:var(--st-ink);margin-top:7px;font-size:.76rem}.course-lesson-resources small{margin-right:auto;color:var(--st-muted)}.course-resource-media{display:grid;gap:8px;padding:12px;margin-top:10px;border:1px solid var(--st-line);border-radius:12px;background:#f8fafc}.course-resource-player{position:relative;isolation:isolate;overflow:hidden;background:#0b1220;border-radius:9px}.course-resource-video{display:block;width:100%;max-height:520px;background:#0b1220;border-radius:9px}.course-resource-watermark{position:absolute;inset:0;z-index:2;overflow:hidden;pointer-events:none}.course-resource-watermark span{position:absolute;left:4%;top:8%;max-width:82%;padding:5px 9px;border:1px solid rgba(255,255,255,.24);border-radius:5px;background:rgba(0,0,0,.28);color:rgba(255,255,255,.76);font-size:clamp(10px,1.3vw,14px);font-weight:700;letter-spacing:.02em;line-height:1.4;text-align:center;overflow-wrap:anywhere;text-shadow:0 1px 3px #000;white-space:normal;animation:course-resource-watermark-drift 30s ease-in-out infinite alternate}.course-resource-fullscreen{position:absolute;top:10px;left:10px;z-index:3;display:grid;place-items:center;width:34px;height:34px;border:1px solid rgba(255,255,255,.32);border-radius:8px;background:rgba(0,0,0,.48);color:#fff;cursor:pointer}.course-resource-player:fullscreen{display:flex;align-items:center;justify-content:center;width:100vw;height:100vh;background:#000}.course-resource-player:fullscreen .course-resource-video{width:100%;height:100%;max-height:100vh;object-fit:contain;border-radius:0}.course-resource-player:fullscreen .course-resource-watermark{position:absolute}.course-resource-attribution{margin:0;color:var(--st-muted);font-size:.68rem;line-height:1.7;overflow-wrap:anywhere}.course-resource-audio{display:block;width:100%}.course-resource-meta{display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:.74rem}.course-resource-attribution bdi{font-weight:700;color:var(--st-ink)}@keyframes course-resource-watermark-drift{0%{left:4%;top:8%;transform:translate(0,0)}25%{left:96%;top:18%;transform:translate(-100%,0)}50%{left:96%;top:88%;transform:translate(-100%,-100%)}75%{left:4%;top:88%;transform:translate(0,-100%)}100%{left:50%;top:50%;transform:translate(-50%,-50%)}}@media(prefers-reduced-motion:reduce){.course-resource-watermark span{animation:none;left:4%;top:auto;bottom:8%;transform:none}}.course-resource-meta span{font-weight:700;overflow-wrap:anywhere}.course-resource-meta a{margin:0;padding:0;border:0;color:var(--st-blue);font-size:.72rem}.course-resource-meta small{margin-right:auto}.course-lesson-personal-notes{display:grid;gap:9px;border-top:1px solid var(--st-line);margin-top:20px;padding-top:18px}.course-lesson-personal-notes h2{font-size:.9rem;margin:0}.course-lesson-personal-notes>label{font-size:.75rem;color:var(--st-muted)}.course-lesson-personal-notes textarea{width:100%;min-height:110px;box-sizing:border-box;border:1px solid var(--st-line);border-radius:10px;padding:12px;font:inherit;line-height:1.9;resize:vertical}.course-bookmark-toggle{display:flex;align-items:center;gap:8px}.course-lesson-completion{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;border-top:1px solid var(--st-line);margin-top:22px;padding-top:16px}.course-lesson-completion span{font-size:.75rem;color:var(--st-muted)}.course-lesson-completion button{border:0;border-radius:10px;background:#0f9f6e;color:#fff;padding:11px 16px;font:inherit;font-size:.75rem;font-weight:800;cursor:pointer}.course-lesson-completion button:disabled{opacity:.65;cursor:default}@media(max-width:600px){.course-lesson-content{padding:15px}}
</style>

@endpush
@push('scripts')
<script>
document.querySelectorAll('[data-course-video-fullscreen]').forEach((button) => {
  const player = button.closest('.course-resource-player');
  if (!player) return;
  button.addEventListener('click', () => {
    if (document.fullscreenElement === player) {
      if (document.exitFullscreen) document.exitFullscreen().catch(() => {});
      return;
    }
    const fallbackFullscreen = () => {
      const video = player.querySelector('video');
      if (video && typeof video.webkitEnterFullscreen === 'function') video.webkitEnterFullscreen();
    };
    try {
      if (player.requestFullscreen) {
        const request = player.requestFullscreen();
        if (request && typeof request.catch === 'function') request.catch(fallbackFullscreen);
      } else {
        fallbackFullscreen();
      }
    } catch (error) {
      fallbackFullscreen();
    }
  });
  document.addEventListener('fullscreenchange', () => {
    const active = document.fullscreenElement === player;
    button.setAttribute('aria-label', active ? 'خروج از تمام‌صفحه' : 'نمایش تمام‌صفحه');
    button.title = active ? 'خروج از تمام‌صفحه' : 'نمایش تمام‌صفحه';
  });
});
(()=> {
  const workspace = document.getElementById('courseLabFileWorkspace');
  const filesContainer = document.getElementById('courseLabFiles');
  const sourceFilesInput = document.getElementById('courseLabSourceFilesJson');
  const legacyHtmlInput = document.getElementById('courseLabLegacyHtml');
  const frame = document.getElementById('courseLabPreview');
  const output = document.getElementById('courseLabOutput');
  const run = document.getElementById('courseLabRun');
  const stop = document.getElementById('courseLabStop');
  const form = document.getElementById('courseLabSubmissionForm');
  const submit = form?.querySelector('button[type="submit"]');
  const deviceStatus = document.getElementById('courseLabDeviceStatus');
  if (!workspace || !filesContainer || !sourceFilesInput || !legacyHtmlInput || !frame || !output || !run || !stop || !form || !submit || !deviceStatus) return;

  const runtimeEntrypoints = @json(\App\Services\CourseLabFileSet::ENTRYPOINTS);
  const runtime = Object.prototype.hasOwnProperty.call(runtimeEntrypoints, workspace.dataset.runtime) ? workspace.dataset.runtime : 'web';
  const entrypoint = workspace.dataset.entrypoint || runtimeEntrypoints[runtime];
  const requirement = @json($labVersion?->device_requirement ?? 'any');
  const minWidth = requirement === 'desktop_required' ? 1024 : (requirement === 'tablet_or_larger' ? 768 : 0);
  let isRunning = false;
  let runtimeWorker = null;
  let runtimePort = null;
  let activeRunId = 0;
  let activeRunToken = '';
  let loadTimer = null;
  let executionTimer = null;

  const isCompatible = () => minWidth === 0 || window.matchMedia('(min-width: ' + minWidth + 'px)').matches;
  const updateDeviceGate = () => {
    const compatible = isCompatible();
    run.disabled = !compatible || isRunning;
    submit.disabled = !compatible;
    if (!compatible) {
      deviceStatus.textContent = requirement === 'desktop_required'
        ? 'این تمرین به فضای نمایشگر رایانه نیاز دارد. در این اندازه صفحه فقط می‌توانید دستورالعمل را بخوانید؛ اجرا و ثبت ارسال غیرفعال است.'
        : 'این تمرین حداقل به فضای نمایشگر تبلت نیاز دارد. در این اندازه صفحه اجرا و ثبت ارسال غیرفعال است.';
    } else if (requirement === 'desktop_recommended' && window.matchMedia('(max-width: 767px)').matches) {
      deviceStatus.textContent = 'این تمرین روی تلفن همراه محدود است؛ استفاده از تبلت یا رایانه پیشنهاد می‌شود.';
    } else {
      deviceStatus.textContent = 'اندازه صفحه با پروفایل اعلام‌شده این تمرین سازگار است.';
    }
  };
  updateDeviceGate();
  window.addEventListener('resize', updateDeviceGate);

  const collectFiles = () => {
    const map = Object.create(null);
    const seenNames = new Set();
    const fields = Array.from(filesContainer.querySelectorAll('textarea[data-file-name]'));
    if (fields.length < 1 || fields.length > 20) throw new Error('هر تمرین باید بین ۱ تا ۲۰ فایل داشته باشد.');
    let totalBytes = 0;
    for (const field of fields) {
      const name = field.dataset.fileName;
      if (typeof name !== 'string' || !/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\.(html|css|js|json|txt|sql|py|csv)$/i.test(name)) {
        throw new Error('نام فایل معتبر نیست. پسوندهای HTML، CSS، JS، JSON، TXT، SQL، PY و CSV مجازند.');
      }
      const canonicalName = name.toLowerCase();
      if (seenNames.has(canonicalName)) throw new Error('نام فایل‌ها نباید تکراری باشد؛ بزرگی و کوچکی حروف تفاوتی ندارد.');
      seenNames.add(canonicalName);
      const contents = field.value;
      const bytes = new Blob([contents]).size;
      if (bytes > 50000) throw new Error('حجم هر فایل نباید از ۵۰ کیلوبایت بیشتر باشد.');
      totalBytes += bytes;
      if (totalBytes > 200000) throw new Error('مجموع حجم فایل‌ها نباید از ۲۰۰ کیلوبایت بیشتر باشد.');
      map[name] = contents;
    }
    if (typeof map[entrypoint] !== 'string') throw new Error('فایل شروع ' + entrypoint + ' برای این محیط الزامی است.');
    legacyHtmlInput.value = map[entrypoint];
    sourceFilesInput.value = JSON.stringify(map);
    return map;
  };

  const addFileField = (name, value = '') => {
    const label = document.createElement('label');
    label.dataset.fileField = '';
    label.style.cssText = 'display:grid;gap:6px';
    const title = document.createElement('span');
    title.dir = 'ltr'; title.style.cssText = 'font-family:monospace;text-align:left'; title.textContent = name;
    const editor = document.createElement('textarea');
    editor.dataset.fileName = name; editor.rows = 12; editor.dir = 'ltr'; editor.spellcheck = false; editor.value = value;
    editor.style.cssText = 'width:100%;font-family:monospace;text-align:left';
    label.append(title, editor);
    if (name !== entrypoint) {
      const remove = document.createElement('button');
      remove.type = 'button'; remove.className = 'store-outline-btn'; remove.dataset.removeFile = ''; remove.textContent = 'حذف فایل';
      label.append(remove);
    }
    filesContainer.append(label);
  };

  const legacyStorageKey = 'farast:course-lab:draft:' + workspace.dataset.userId + ':' + workspace.dataset.activityId + ':' + workspace.dataset.activityVersion;
  const storageKey = legacyStorageKey + ':' + runtime;
  try {
    if (workspace.dataset.submissionSucceeded === '1') {
      localStorage.removeItem(storageKey);
      localStorage.removeItem(legacyStorageKey);
    } else if (workspace.dataset.hasOldInput !== '1') {
      const saved = localStorage.getItem(storageKey) || (runtime === 'web' ? localStorage.getItem(legacyStorageKey) : null);
      if (saved !== null && saved.length <= 1250000) {
        const map = JSON.parse(saved);
        if (map && typeof map === 'object' && !Array.isArray(map) && typeof map[entrypoint] === 'string') {
          filesContainer.querySelectorAll('textarea[data-file-name]').forEach(field => {
            if (Object.prototype.hasOwnProperty.call(map, field.dataset.fileName) && typeof map[field.dataset.fileName] === 'string') {
              field.value = map[field.dataset.fileName];
            }
          });
          Object.keys(map).forEach(name => {
            const duplicateName = Array.from(filesContainer.querySelectorAll('textarea[data-file-name]'))
              .some(field => field.dataset.fileName.toLowerCase() === name.toLowerCase());
            if (duplicateName) return;
            if (!/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\.(html|css|js|json|txt|sql|py|csv)$/i.test(name) || typeof map[name] !== 'string') return;
            if (filesContainer.querySelectorAll('textarea[data-file-name]').length >= 20) return;
            addFileField(name, map[name]);
          });
        }
      }
    }
  } catch (error) {
    // Storage restrictions or malformed drafts must not block the exercise.
  }

  const saveDraft = () => {
    let map;
    try { map = collectFiles(); }
    catch (error) { deviceStatus.textContent = error.message || 'ساختار فایل‌ها معتبر نیست.'; return; }
    try { localStorage.setItem(storageKey, JSON.stringify(map)); }
    catch (error) { deviceStatus.textContent = 'ذخیره خودکار پیش‌نویس در این مرورگر در دسترس نیست؛ پیش از بستن زبانه، کد را ثبت کنید.'; }
  };

  document.getElementById('courseLabAddFile')?.addEventListener('click', () => {
    const name = window.prompt('نام فایل با پسوند مجاز (HTML, CSS, JS, JSON, TXT, SQL, PY یا CSV):');
    if (!name) return;
    const duplicateName = Array.from(filesContainer.querySelectorAll('textarea[data-file-name]'))
      .some(field => field.dataset.fileName.toLowerCase() === name.toLowerCase());
    if (!/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\.(html|css|js|json|txt|sql|py|csv)$/i.test(name) || duplicateName) {
      window.alert('نام فایل معتبر نیست یا با نام فایل دیگری تکرار شده است.'); return;
    }
    if (filesContainer.querySelectorAll('textarea[data-file-name]').length >= 20) { window.alert('حداکثر ۲۰ فایل مجاز است.'); return; }
    addFileField(name); saveDraft();
  });
  filesContainer.addEventListener('input', saveDraft);
  filesContainer.addEventListener('click', event => {
    const button = event.target.closest('[data-remove-file]');
    if (button) { button.closest('[data-file-field]')?.remove(); saveDraft(); }
  });

  const policy = "<meta http-equiv=\"Content-Security-Policy\" content=\"default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data: blob:; media-src data: blob:; font-src data:; connect-src 'none'; navigate-to 'none'; form-action 'none'; base-uri 'none'; object-src 'none'; frame-src 'none'\">";
  const renderWebPreview = map => {
    let html = map['index.html'];
    const linkedCss = new Set();
    html = html.replace(/<link\b[^>]*href=["']([^"']+\.css)["'][^>]*>/gi, (tag, href) => {
      const name = href.split('/').pop();
      const css = map[name];
      if (typeof css !== 'string') return '';
      linkedCss.add(name.toLowerCase());
      return '<style>' + css.replace(/<\/style/gi, '<\\/style') + '</sty' + 'le>';
    });
    html = html.replace(/<script\b([^>]*?)src=["']([^"']+\.js)["']([^>]*)><\/script>/gi, (tag, before, href, after) => {
      const js = map[href.split('/').pop()];
      return typeof js === 'string' ? '<script>' + js.replace(/<\/script/gi, '<\\/script') + '</scr' + 'ipt>' : '';
    });
    const inlineCss = Object.entries(map)
      .filter(([name]) => name.toLowerCase().endsWith('.css') && !linkedCss.has(name.toLowerCase()))
      .map(([, css]) => '<style>' + css.replace(/<\/style/gi, '<\\/style') + '</sty' + 'le>').join('');
    const baseStyle = '<style>body{font-family:system-ui,sans-serif;padding:16px;direction:rtl}</sty' + 'le>';
    if (/<html\b/i.test(html)) {
      const headAssets = policy + baseStyle + inlineCss;
      if (/<head\b[^>]*>/i.test(html)) html = html.replace(/<head\b[^>]*>/i, match => match + headAssets);
      else html = html.replace(/<html\b[^>]*>/i, match => match + '<head>' + headAssets + '</head>');
      frame.srcdoc = html;
    } else {
      frame.srcdoc = '<!doctype html><html lang="fa"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' + policy + baseStyle + inlineCss + '</head><body>' + html + '</body></html>';
    }
  };

  const formatSqlResults = results => {
    if (!Array.isArray(results) || results.length === 0) return 'دستور SQL اجرا شد؛ خروجی جدولی ندارد.';
    return results.map((result, index) => {
      const lines = [(result.columns || []).join(' | ')];
      (result.values || []).forEach(row => lines.push(row.map(value => value === null ? 'NULL' : String(value)).join(' | ')));
      if (result.truncated) lines.push('… ادامه ردیف‌ها برای جلوگیری از خروجی بسیار بزرگ نمایش داده نشد.');
      return 'نتیجه ' + (index + 1) + '\n' + lines.join('\n');
    }).join('\n\n');
  };

  const createRunToken = () => {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    return Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
  };
  const clearRuntimeTimers = () => {
    if (loadTimer) clearTimeout(loadTimer);
    if (executionTimer) clearTimeout(executionTimer);
    loadTimer = null;
    executionTimer = null;
  };
  const terminateRuntimeWorker = () => {
    clearRuntimeTimers();
    if (runtimePort) runtimePort.close();
    runtimePort = null;
    if (runtimeWorker) runtimeWorker.terminate();
    runtimeWorker = null;
    activeRunToken = '';
    isRunning = false;
    updateDeviceGate();
  };
  const ensureRuntimeWorker = () => {
    if (runtimeWorker) return runtimeWorker;
    runtimeWorker = runtime === 'python'
      ? new Worker(workspace.dataset.pythonWorkerUrl, { type: 'module' })
      : new Worker(workspace.dataset.sqlWorkerUrl);
    const channel = new MessageChannel();
    runtimePort = channel.port1;
    runtimePort.onmessage = event => {
      const data = event.data || {};
      if (data.id !== activeRunId || data.token !== activeRunToken) return;
      if (data.type === 'loading') {
        output.textContent = runtime === 'python' ? 'در حال بارگذاری Python 3.14…' : 'در حال آماده‌سازی SQLite…';
        return;
      }
      if (data.type === 'ready') {
        if (loadTimer) clearTimeout(loadTimer);
        loadTimer = null;
        executionTimer = setTimeout(() => {
          if (data.id !== activeRunId || data.token !== activeRunToken) return;
          terminateRuntimeWorker();
          output.textContent = 'زمان اجرای مجاز تمام شد؛ Worker متوقف شد. برای اجرای دوباره، کد را اصلاح کنید.';
        }, 10000);
        return;
      }
      if (data.type === 'result') {
        clearRuntimeTimers();
        isRunning = false;
        activeRunToken = '';
        run.disabled = !isCompatible();
        output.textContent = runtime === 'sql' ? formatSqlResults(data.results) : ((data.output || 'اجرا انجام شد؛ خروجی متنی تولید نشد.') + (data.truncated ? '\n… ادامه خروجی برای جلوگیری از مصرف بیش‌ازحد نمایش داده نشد.' : ''));
        return;
      }
      if (data.type === 'error') {
        clearRuntimeTimers();
        isRunning = false;
        activeRunToken = '';
        run.disabled = !isCompatible();
        output.textContent = (data.output ? data.output + '\n' : '') + (data.error || 'خطای اجرا') + (data.truncated ? '\n… ادامه خروجی نمایش داده نشد.' : '');
      }
    };
    runtimePort.start();
    runtimeWorker.postMessage({ type: 'course-lab-init' }, [channel.port2]);
    runtimeWorker.onerror = event => {
      const message = event.message || 'بارگذاری محیط اجرا ناموفق بود.';
      terminateRuntimeWorker();
      output.textContent = message;
    };
    return runtimeWorker;
  };

  const executeRuntime = files => {
    activeRunId += 1;
    const id = activeRunId;
    isRunning = true;
    run.disabled = true;
    output.textContent = runtime === 'python' ? 'در حال آماده‌سازی Python 3.14…' : 'در حال آماده‌سازی SQLite…';
    try {
      const token = createRunToken();
      activeRunToken = token;
      ensureRuntimeWorker();
      loadTimer = setTimeout(() => {
        if (id !== activeRunId || token !== activeRunToken) return;
        terminateRuntimeWorker();
        output.textContent = 'بارگذاری محیط اجرا بیش از حد طول کشید؛ Worker متوقف شد.';
      }, runtime === 'python' ? 60000 : 15000);
      runtimePort.postMessage({ type: 'run', id, token, code: files[entrypoint], files });
    } catch (error) {
      terminateRuntimeWorker();
      output.textContent = error.message || 'ساخت محیط اجرا ناموفق بود.';
    }
  };

  const render = () => {
    const map = collectFiles();
    if (runtime === 'web') renderWebPreview(map);
    else executeRuntime(map);
  };
  run.addEventListener('click', () => {
    if (!isCompatible()) { updateDeviceGate(); return; }
    try { render(); } catch (error) { deviceStatus.textContent = error.message || 'ساختار فایل‌های تمرین معتبر نیست.'; }
  });
  stop.addEventListener('click', () => {
    if (runtime === 'web') {
      frame.srcdoc = '<!doctype html><html><body></body></html>';
    } else {
      activeRunId += 1;
      terminateRuntimeWorker();
      output.textContent = 'محیط اجرا بازنشانی شد؛ اجرای بعدی از یک محیط تازه آغاز می‌شود.';
    }
  });
  form.addEventListener('submit', event => {
    if (!isCompatible()) {
      event.preventDefault();
      updateDeviceGate();
      return;
    }
    try { collectFiles(); } catch (error) {
      event.preventDefault();
      deviceStatus.textContent = error.message || 'ساختار فایل‌های تمرین معتبر نیست.';
    }
  });
  window.addEventListener('pagehide', terminateRuntimeWorker, { once: true });
})();

</script>
<script>
(()=>{const button=document.getElementById('completeLesson');if(!button)return;button.addEventListener('click',async()=>{button.disabled=true;const label=button.innerHTML;button.innerHTML='در حال ثبت...';try{const response=await fetch(button.dataset.url,{method:'POST',headers:{'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content||'','Accept':'application/json','Content-Type':'application/json'},body:JSON.stringify({completed:true})});const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.message||'ثبت پیشرفت انجام نشد.');button.innerHTML='<i class="fa-solid fa-check"></i> تکمیل شده';}catch(error){button.disabled=false;button.innerHTML=label;alert(error.message||'خطا در ثبت پیشرفت');}});})();
</script>
@endpush
