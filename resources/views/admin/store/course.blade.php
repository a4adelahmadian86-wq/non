@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? 'admin')
@php($assetReviews = (array) data_get($product->metadata, 'ai_supervisor.asset_reviews', []))
<section class="store-page" dir="rtl">
  <div class="store-container course-admin">
    <div class="store-section-head">
      <div><span class="eyebrow">مرکز مدیریت دوره</span><h1>ساختار و محتوای دوره</h1><p>{{ $product->title }} · مدیریت حرفه‌ای فصل‌ها، جلسات و منابع</p></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap">@if($routePrefix === 'admin')<a class="store-outline-btn" href="{{ route('admin.store.edit',$product) }}" data-product-workspace-url="{{ route('admin.store.edit',$product) }}">اطلاعات محصول</a><a class="store-outline-btn" href="{{ route('admin.store.index') }}">همه محصولات</a>@else<a class="store-outline-btn" href="{{ route('instructor.courses.index') }}">بازگشت به دوره‌های من</a>@endif</div>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif

    @if($routePrefix === 'instructor')
      @php($publicationWorkflowStatus = (string) data_get($product->metadata, 'publication_workflow.status', 'draft'))
      @php($publicationBlockers = app(\App\Services\ProductPublicationReadiness::class)->publicationBlockers($product))
      <section class="store-panel" aria-labelledby="course-publication-status-title">
        <div class="course-panel-title"><div><span>چرخه انتشار</span><h2 id="course-publication-status-title">وضعیت بررسی و انتشار دوره</h2></div></div>
        <p>
          @switch($publicationWorkflowStatus)
            @case('queued') درخواست بررسی در صف قرار دارد. @break
            @case('reviewing') بررسی دوره در حال انجام است. @break
            @case('awaiting_admin_approval') بررسی اولیه انجام شده و تصمیم نهایی مدیریت لازم است. @break
            @case('awaiting_manual_approval') بررسی به تصمیم یا بازبینی دستی مدیریت نیاز دارد. @break
            @case('awaiting_supervisor') بررسی خودکار در دسترس نبوده یا نیازمند تلاش مجدد است. @break
            @case('blocked') در بررسی قبلی موانع انتشار شناسایی شده‌اند. @break
            @case('stale') محتوای دوره پس از بررسی تغییر کرده و بررسی تازه لازم است. @break
            @case('published') دوره منتشر شده است. @break
            @default پیش‌نویس؛ هنوز برای بررسی ارسال نشده است.
          @endswitch
        </p>
        @if($publicationBlockers !== [])
          <p><strong>موارد لازم پیش از ارسال:</strong></p>
          <ul>@foreach($publicationBlockers as $blocker)<li>{{ $blocker }}</li>@endforeach</ul>
        @endif
        @if($product->status !== 'published' && in_array($publicationWorkflowStatus, ['draft', 'blocked', 'stale', 'awaiting_supervisor'], true) && $publicationBlockers === [])
          <form method="post" action="{{ route('instructor.store.course.submit-review', $product) }}">
            @csrf
            <button type="submit" class="store-primary-btn">ارسال دوره برای بررسی انتشار</button>
          </form>
        @elseif($publicationWorkflowStatus === 'awaiting_admin_approval')
          <p>تا تصمیم مدیریت، درخواست دیگری ثبت نکنید؛ نتیجه از همین بخش قابل پیگیری است.</p>
        @endif
      </section>
    @endif

    @php($courseAuthorization = app(\App\Services\AuthorizationService::class))
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      @if($courseAuthorization->allows(auth()->user(), 'courses.live.manage'))
        <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.live-sessions.index',$product) }}">مدیریت جلسات زنده و حضور و غیاب</a>
      @endif
      @if($courseAuthorization->allows(auth()->user(), 'courses.manage_learners'))
        <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.learners.index',$product) }}">فهرست فراگیران</a>
      @endif
      @if($courseAuthorization->allows(auth()->user(), 'courses.reports.view'))
        <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.reports',$product) }}">گزارش عملکرد دوره</a>
      @endif
      @if($courseAuthorization->allows(auth()->user(), 'courses.reports.view'))
        <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.content-access',$product) }}">تاریخچه دسترسی محتوای دوره</a>
      @endif
      @if($courseAuthorization->allows(auth()->user(), 'courses.certificates.approve'))
        <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.certificates.pending',$product) }}">صف تأیید گواهی‌ها</a>
      @endif
      @if($courseAuthorization->allows(auth()->user(), 'courses.pricing.manage'))
        <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.pricing.edit',$product) }}">قیمت‌گذاری دوره</a>
      @endif
      @if($courseAuthorization->allows(auth()->user(), 'courses.assess'))
        <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.assessments.index',$product) }}">مدیریت آزمون‌ها و ارزیابی</a>
      @endif
      @if($courseAuthorization->allows(auth()->user(), 'courses.assess'))
        <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.labs.review',$product) }}">صف بررسی تمرین‌های عملی</a>
      @endif
    </div>

    <form method="post" action="{{ route($routePrefix.'.store.course.update',$product) }}" class="store-panel course-settings">
      @csrf @method('PUT')
      <div class="course-panel-title"><div><span>تنظیمات اصلی</span><h2>مشخصات آموزشی</h2></div><span class="course-pill">گام ۱</span></div>
      <div class="course-fields">
        <label>زیرعنوان دوره<input name="subtitle" maxlength="220" value="{{ old('subtitle',$course->subtitle) }}" placeholder="مثلاً از مقدماتی تا اجرای پروژه واقعی"></label>
        <label>نام مدرس<input name="instructor_name" maxlength="160" value="{{ old('instructor_name',$course->instructor_name) }}" placeholder="نام مدرس یا تیم آموزشی"></label>
        <label>سطح دوره<select name="level">@foreach(['beginner'=>'مقدماتی','intermediate'=>'متوسط','advanced'=>'پیشرفته','all'=>'همه سطوح'] as $v=>$l)<option value="{{ $v }}" @selected(old('level',$course->level)===$v)>{{ $l }}</option>@endforeach</select></label>
        <label>زبان<select name="language"><option value="fa" @selected(old('language',$course->language)==='fa')>فارسی</option><option value="en" @selected(old('language',$course->language)==='en')>انگلیسی</option><option value="ar" @selected(old('language',$course->language)==='ar')>عربی</option></select></label>
        <label>مدت کل (دقیقه)<input type="number" min="0" name="duration_minutes" value="{{ old('duration_minutes',$course->duration_minutes) }}" placeholder="مثلاً ۴۸۰"></label>
        <label>مدت اعتبار دسترسی (روز)<input type="number" min="1" name="access_duration_days" value="{{ old('access_duration_days',$course->access_duration_days) }}" placeholder="خالی = بدون انقضا"></label>
        <label>سیاست پیش‌فرض پخش منابع صوتی و ویدئویی
          <select name="default_media_delivery_policy">
            @foreach(['legacy'=>'رفتار فعلی (سازگاری با منابع قدیمی)','stream_only'=>'فقط پخش آنلاین (بدون دکمه دریافت)','downloadable'=>'دریافت فایل مجاز'] as $policy=>$label)
              <option value="{{ $policy }}" @selected(old('default_media_delivery_policy',data_get($course->settings,'default_media_delivery_policy','stream_only'))===$policy)>{{ $label }}</option>
            @endforeach
          </select>
        </label>
        <small class="course-wide">حالت «فقط پخش آنلاین» مسیر دریافت در رابط کاربری را غیرفعال می‌کند؛ این قابلیت DRM نیست و ضبط صفحه یا استخراج فنی مرورگر را به‌طور قطعی متوقف نمی‌کند.</small>
        <label>حداقل تکمیل برای گواهی (%)<input type="number" min="1" max="100" name="certificate_min_completion_percent" value="{{ old('certificate_min_completion_percent',$course->certificate_min_completion_percent) }}"></label>
        <label>حداقل حضور در کلاس زنده برای گواهی (%)<input type="number" min="0" max="100" name="certificate_min_attendance_percent" value="{{ old('certificate_min_attendance_percent',$course->certificate_min_attendance_percent) }}"></label>
      </div>
      <div class="course-toggles">
        <label><input type="checkbox" name="certificate_enabled" value="1" @checked(old('certificate_enabled',$course->certificate_enabled))> صدور گواهی پایان دوره</label>
        <input type="hidden" name="certificate_requires_instructor_approval" value="0"><label><input type="checkbox" name="certificate_requires_instructor_approval" value="1" @checked(old('certificate_requires_instructor_approval',$course->certificate_requires_instructor_approval))> صدور گواهی پس از تأیید مدرس منتسب‌شده</label>
        <small class="course-wide">در صورت فعال‌بودن تأیید مدرس، گواهی پس از احراز شروط آموزشی وارد صف تأیید مدرس مسئول می‌شود.</small>
        <label><input type="checkbox" name="drip_enabled" value="1" @checked(old('drip_enabled',$course->drip_enabled))> انتشار تدریجی جلسات بر اساس زمان ثبت‌نام</label>
      </div>
      <button class="store-primary-btn" type="submit">ذخیره تنظیمات دوره</button>
    </form>


    @if($routePrefix === 'admin')
      <section class="store-panel course-instructor-assignments" aria-labelledby="course-instructors-title">
        @php($activeAuthorizedInstructorCount = $course->instructors->filter(fn($instructor) => $courseAuthorization->hasActiveRole($instructor, 'course_instructor') && $courseAuthorization->allows($instructor, 'courses.manage_assigned'))->count())
        <div class="course-panel-title"><div><span>مسئولیت آموزشی</span><h2 id="course-instructors-title">مدرسان مسئول دوره</h2></div><span class="course-pill">{{ $activeAuthorizedInstructorCount }} مدرس دارای نقش و انتساب فعال</span></div>
        <p>مالک دوره و مسئولیت آموزشی مدرس دو مفهوم مستقل‌اند. مالک دوره باید توسط مدیریت تعیین شود؛ مدرس فقط از طریق نقش فعال و انتساب همین دوره به محتوای آموزشی آن دسترسی می‌گیرد.</p>
        <p><strong>مالک فعلی دوره:</strong> {{ $course->owner?->name ?? 'هنوز تعیین نشده است؛ انتشار دوره تا تعیین مالک مسدود می‌ماند.' }}</p>
        <form method="post" action="{{ route('admin.store.course.owner.update', $product) }}" class="course-inline-fields">
          @csrf @method('PUT')
          <select name="owner_user_id" required>
            <option value="">انتخاب مالک دوره</option>
            @foreach($availableOwners as $candidateOwner)
              <option value="{{ $candidateOwner->id }}" @selected((int) $course->owner_user_id === (int) $candidateOwner->id)>{{ $candidateOwner->name }} · {{ $candidateOwner->mobile }}</option>
            @endforeach
          </select>
          <button type="submit" class="store-primary-btn">ثبت مالک دوره</button>
        </form>
        <form method="post" action="{{ route('admin.store.course.instructors.store', $product) }}" class="course-inline-fields">
          @csrf
          <select name="instructor_id" required>
            <option value="">انتخاب مدرس دارای نقش فعال</option>
            @foreach($availableInstructors as $candidate)
              @if(!$course->instructors->contains('id', $candidate->id))
                <option value="{{ $candidate->id }}">{{ $candidate->name }} · {{ $candidate->mobile }}</option>
              @endif
            @endforeach
          </select>
          <button type="submit" class="store-primary-btn">انتساب مدرس به دوره</button>
        </form>
        <div class="course-resources">
          @forelse($course->instructors as $instructor)
            <div class="course-resource-row">
              <span><strong>{{ $instructor->name }}</strong> <small>{{ $instructor->mobile }} · @if($courseAuthorization->hasActiveRole($instructor, 'course_instructor') && $courseAuthorization->allows($instructor, 'courses.manage_assigned')) نقش و انتساب فعال @else انتساب ثبت شده، اما نقش یا مجوز مدرس فعال نیست @endif</small></span>
              <form method="post" action="{{ route('admin.store.course.instructors.destroy', [$product, $instructor]) }}" onsubmit="return confirm('مسئولیت این مدرس از دوره برداشته شود؟')">
                @csrf @method('DELETE')
                <button type="submit" class="course-danger-link">لغو انتساب</button>
              </form>
            </div>
          @empty
            <p>هنوز مدرسی به این دوره منتسب نشده است.</p>
          @endforelse
        </div>
        @php($revokedInstructorAssignments = $course->instructorAssignments->whereNotNull('revoked_at'))
        @if($revokedInstructorAssignments->isNotEmpty())
          <details class="course-instructor-history">
            <summary>مشاهده سوابق انتساب و لغو مدرس‌ها ({{ $revokedInstructorAssignments->count() }})</summary>
            <div class="course-resources">
              @foreach($revokedInstructorAssignments->sortByDesc('revoked_at') as $assignment)
                <div class="course-resource-row">
                  <span>
                    <strong>{{ $assignment->instructor?->name ?? 'حساب مدرس حذف‌شده' }}</strong>
                    <small>
                      انتساب: {{ $assignment->created_at?->format('Y-m-d H:i') ?? 'نامشخص' }}
                      · لغو: {{ $assignment->revoked_at?->format('Y-m-d H:i') ?? 'نامشخص' }}
                      · ثبت‌کننده: {{ $assignment->assigner?->name ?? 'نامشخص' }}
                      · لغوکننده: {{ $assignment->revoker?->name ?? 'نامشخص' }}
                    </small>
                  </span>
                </div>
              @endforeach
            </div>
          </details>
        @endif
      </section>
    @endif

    @if($courseLevelResources->isNotEmpty())
      <section class="store-panel course-resources" aria-labelledby="course-unassigned-assets-title">
        <div class="course-panel-title"><div><span>دارایی‌های اولیه دوره</span><h2 id="course-unassigned-assets-title">فایل‌های ذخیره‌شده در سطح دوره</h2></div><span class="course-pill">{{ $courseLevelResources->count() }} فایل</span></div>
        <p>این فایل‌ها در مرحله ثبت اولیه دوره و بدون ساخت جلسه بارگذاری شده‌اند. برای استفاده آموزشی، هر فایل را به جلسه مناسب متصل کنید؛ فایل دوباره بارگذاری یا کپی نمی‌شود.</p>
        @foreach($courseLevelResources as $resource)
          <div class="course-resource-row">
            <span><i class="fa-solid fa-paperclip"></i> {{ $resource->original_name }} <small>{{ number_format($resource->size_bytes/1024,1) }} KB · {{ $resource->scan_status === 'clean' ? 'آنتی‌ویروس تأیید کرده' : ($resource->scan_status === 'warning' ? 'نیازمند بازبینی امنیتی' : 'بررسی ساختاری تکمیل شده') }}</small></span>
            @if($course->sections->sum(fn($section) => $section->lessons->count()) > 0)
              <form method="post" action="#" data-intake-resource-attach data-action-template="{{ route($routePrefix.'.store.course.resources.attach-intake', [$product, '__LESSON__', $resource]) }}" class="course-resource-upload">
                @csrf
                <select name="lesson_id" required>
                  <option value="">انتخاب فصل و جلسه</option>
                  @foreach($course->sections as $section)
                    @foreach($section->lessons as $lesson)
                      <option value="{{ $lesson->id }}">{{ $section->title }} / {{ $lesson->title }}</option>
                    @endforeach
                  @endforeach
                </select>
                <button type="submit" class="store-outline-btn">اتصال به جلسه</button>
              </form>
            @else
              <small>پس از ساخت اولین فصل و جلسه، امکان تخصیص این فایل فعال می‌شود.</small>
            @endif
          </div>
        @endforeach
      </section>
    @endif

    <div class="course-curriculum-head"><div><span class="eyebrow">CURRICULUM BUILDER</span><h2>برنامه آموزشی</h2><p>هر فصل می‌تواند چندین جلسه و هر جلسه منابع مستقل داشته باشد.</p></div><div class="course-counts"><b>{{ $course->sections->count() }}</b><span>فصل</span><b>{{ $course->sections->sum(fn($s)=>$s->lessons->count()) }}</b><span>جلسه</span></div></div>

    <form method="post" action="{{ route($routePrefix.'.store.course.sections.store',$product) }}" class="store-panel course-add-section">
      @csrf
      <strong>افزودن فصل جدید</strong>
      <div class="course-inline-fields"><input name="title" required maxlength="180" placeholder="عنوان فصل؛ مثلاً مبانی و شروع کار"><input name="description" maxlength="2000" placeholder="توضیح کوتاه فصل (اختیاری)"><input type="number" min="0" name="sort_order" placeholder="ترتیب" value="{{ $course->sections->count() }}"></div>
      <button type="submit" class="store-primary-btn">افزودن فصل</button>
    </form>

    @forelse($course->sections as $section)
      <article class="store-panel course-section-card">
        <div class="course-section-top">
          <div class="course-section-number">{{ $loop->iteration }}</div>
          <div class="course-section-meta"><h3>{{ $section->title }}</h3><span>{{ $section->lessons->count() }} جلسه · ترتیب {{ $section->sort_order }}</span></div>
          <form method="post" action="{{ route($routePrefix.'.store.course.sections.delete',[$product,$section]) }}" onsubmit="return confirm('این فصل و تمام جلسات و منابع آن حذف شوند؟')">@csrf @method('DELETE')<button class="course-danger-link" type="submit">حذف فصل</button></form>
        </div>
        <form method="post" action="{{ route($routePrefix.'.store.course.sections.update',[$product,$section]) }}" class="course-section-edit">
          @csrf @method('PUT')
          <input name="title" value="{{ $section->title }}" required maxlength="180" aria-label="عنوان فصل">
          <input name="description" value="{{ $section->description }}" maxlength="2000" placeholder="توضیح فصل" aria-label="توضیح فصل">
          <input type="number" name="sort_order" value="{{ $section->sort_order }}" min="0" aria-label="ترتیب فصل">
          <button type="submit" class="store-outline-btn">ذخیره فصل</button>
        </form>

        <div class="course-lessons">
          @foreach($section->lessons as $lesson)
            <details class="course-lesson" @if($errors->any()) open @endif>
              <summary><span class="course-lesson-icon"><i class="fa-solid fa-{{ $lesson->lesson_type==='video'?'play':($lesson->lesson_type==='article'?'file-lines':'paperclip') }}"></i></span><span class="course-lesson-title">{{ $lesson->title }}</span><span class="course-lesson-meta">{{ $lesson->lesson_type }} · {{ $lesson->is_published?'منتشر':'پیش‌نویس' }} @if($lesson->is_preview) · نمونه رایگان @endif</span><i class="fa-solid fa-chevron-down"></i></summary>
              <div class="course-lesson-body">
                <p><a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.labs.edit',[$product,$lesson]) }}">مدیریت تمرین عملی مرورگری</a></p>
                <form method="post" action="{{ route($routePrefix.'.store.course.lessons.update',[$product,$lesson]) }}" class="course-lesson-form">
                  @csrf @method('PUT')
                  <label>عنوان جلسه<input name="title" required maxlength="180" value="{{ $lesson->title }}"></label>
                  <label>نوع محتوا<select name="lesson_type">@foreach(['video'=>'ویدئو','audio'=>'صوت','article'=>'متن آموزشی','file'=>'فایل','live'=>'جلسه زنده'] as $v=>$l)<option value="{{ $v }}" @selected($lesson->lesson_type===$v)>{{ $l }}</option>@endforeach</select></label>
                  <label>لینک ویدئو / صوت<input type="url" name="video_url" maxlength="2048" value="{{ $lesson->video_url }}" placeholder="https://..."></label>
                  <label>مدت (ثانیه)<input type="number" name="duration_seconds" min="0" value="{{ $lesson->duration_seconds }}"></label>
                  <label>انتشار پس از (روز)<input type="number" name="drip_after_days" min="0" value="{{ $lesson->drip_after_days }}" placeholder="اختیاری"></label>
                  <label>ترتیب جلسه<input type="number" name="sort_order" min="0" value="{{ $lesson->sort_order }}"></label>
                  <label class="course-wide">خلاصه جلسه<textarea name="summary" rows="2" maxlength="2000">{{ $lesson->summary }}</textarea></label>
                  <label class="course-wide">محتوای متنی / توضیحات<textarea name="content" rows="4" maxlength="50000">{{ $lesson->content }}</textarea></label>
                  <div class="course-toggles course-wide"><label><input type="checkbox" name="is_preview" value="1" @checked($lesson->is_preview)> قابل مشاهده به‌عنوان جلسه نمونه</label><label><input type="checkbox" name="is_published" value="1" @checked($lesson->is_published)> جلسه منتشر شود</label></div>
                  <button class="store-primary-btn" type="submit">ذخیره جلسه</button>
                </form>
                <div class="course-resources"><strong>منابع این جلسه</strong>
                  @forelse($lesson->resources as $resource)
                    @php($resourceReview = $assetReviews['lesson-resource:'.$resource->id] ?? null)
                    <div class="course-resource-row">
                      <span><i class="fa-solid fa-paperclip"></i> {{ $resource->original_name }} <small>{{ number_format($resource->size_bytes/1024,1) }} KB · {{ $resource->scan_status==='clean'?'اسکن سالم':'وضعیت بررسی نامشخص' }}</small></span>
                      @if(str_starts_with((string) $resource->mime, 'video/') || str_starts_with((string) $resource->mime, 'audio/'))
                        <form method="post" action="{{ route($routePrefix.'.store.course.resources.delivery-policy',[$product,$lesson,$resource]) }}" class="course-resource-policy">
                          @csrf @method('PUT')
                          <label>سیاست این منبع
                            <select name="delivery_policy">
                              @foreach(['legacy'=>'رفتار قبلی','stream_only'=>'فقط پخش آنلاین','downloadable'=>'دانلود مجاز'] as $policy=>$label)
                                <option value="{{ $policy }}" @selected(($resource->delivery_policy ?? 'legacy')===$policy)>{{ $label }}</option>
                              @endforeach
                            </select>
                          </label>
                          <button type="submit" class="store-outline-btn">ذخیره</button>
                        </form>
                      @endif
                      @if($resourceReview && hash_equals((string) ($resourceReview['sha256'] ?? ''), (string) $resource->sha256))
                        @include('admin.store.partials.asset-review', ['assetReview' => $resourceReview, 'label' => 'گزارش ناظر منبع درس'])
                      @endif
                      @if($routePrefix === 'admin')<form method="post" action="{{ route($routePrefix.'.store.course.resources.review',[$product,$lesson,$resource]) }}">@csrf<button type="submit" class="store-outline-btn" @disabled(!data_get($product->metadata,'ai_supervisor.enabled',false) || !config('services.product_supervisor.url') || !config('services.product_supervisor.token'))>بررسی هوشمند</button></form>@endif
                      <form method="post" action="{{ route($routePrefix.'.store.course.resources.delete',[$product,$lesson,$resource]) }}" onsubmit="return confirm('منبع حذف شود؟')">@csrf @method('DELETE')<button type="submit" class="course-danger-link">حذف</button></form>
                    </div>
                  @empty <p>هنوز منبعی برای این جلسه ثبت نشده است.</p> @endforelse
                  <form method="post" action="{{ route($routePrefix.'.store.course.resources.upload',[$product,$lesson]) }}" enctype="multipart/form-data" class="course-resource-upload">@csrf<input type="file" name="file" required accept=".pdf,.zip,.tar,.gz,.bz2,.docx,.xlsx,.pptx,.txt,.csv,.md,.jpg,.jpeg,.png,.webp,.gif,.mp3,.wav,.ogg,.flac,.m4a,.mp4,.webm,.mov"><button type="submit" class="store-outline-btn">بارگذاری منبع</button></form>
                  <small>حداکثر بارگذاری ۲۵۶ مگابایت؛ بررسی ساختاری داخلی پیش از ثبت انجام می‌شود و بررسی هوشمند هر منبع تا ۲۵ مگابایت اجرا می‌شود. بررسی ساختاری به‌معنای پاک‌بودن آنتی‌ویروس نیست.</small>
                </div>
                <form method="post" action="{{ route($routePrefix.'.store.course.lessons.delete',[$product,$lesson]) }}" onsubmit="return confirm('جلسه و تمام منابع آن حذف شوند؟')">@csrf @method('DELETE')<button type="submit" class="course-danger-link">حذف جلسه</button></form>
              </div>
            </details>
          @endforeach
        </div>

        <form method="post" action="{{ route($routePrefix.'.store.course.lessons.store',[$product,$section]) }}" class="course-add-lesson">
          @csrf<strong>افزودن جلسه به این فصل</strong>
          <div class="course-inline-fields"><input name="title" required maxlength="180" placeholder="عنوان جلسه"><select name="lesson_type"><option value="video">ویدئو</option><option value="audio">صوت</option><option value="article">متن آموزشی</option><option value="file">فایل</option><option value="live">جلسه زنده</option></select><input type="url" name="video_url" placeholder="لینک ویدئو (اختیاری)"><input type="number" min="0" name="duration_seconds" placeholder="مدت (ثانیه)" value="0"></div>
          <div class="course-lesson-form">
            <label>خلاصه جلسه<input name="summary" maxlength="2000" placeholder="توضیح کوتاه برای دانشجو"></label>
            <label>انتشار پس از (روز)<input type="number" name="drip_after_days" min="0" placeholder="خالی = بلافاصله"></label>
            <label>ترتیب جلسه<input type="number" name="sort_order" min="0" value="0"></label>
            <label class="course-wide">محتوای متنی اولیه<textarea name="content" rows="3" maxlength="50000" placeholder="متن آموزشی یا توضیحات جلسه (اختیاری)"></textarea></label>
          </div>
          <div class="course-toggles"><label><input type="checkbox" name="is_preview" value="1"> جلسه نمونه رایگان</label><label><input type="checkbox" name="is_published" value="1"> انتشار جلسه</label></div>
          <button type="submit" class="store-outline-btn">افزودن جلسه</button>
        </form>
      </article>
    @empty
      <div class="store-panel course-empty"><i class="fa-solid fa-list-check"></i><h3>هنوز فصلی ساخته نشده است</h3><p>برای شروع، اولین فصل دوره را اضافه کنید؛ سپس جلسات و منابع هر فصل را بسازید.</p></div>
    @endforelse
  </div>
</section>
<script data-product-editor-script>
document.querySelectorAll('[data-intake-resource-attach]').forEach((form) => {
  form.addEventListener('submit', () => {
    const lessonId = form.querySelector('[name="lesson_id"]')?.value;
    if (!lessonId) return;
    form.action = form.dataset.actionTemplate.replace('__LESSON__', encodeURIComponent(lessonId));
  });
});
</script>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261107course1">
<style>
.course-admin{max-width:1120px}.course-admin .store-section-head p,.course-curriculum-head p{color:var(--st-muted);font-size:.8rem;margin:5px 0 0}.course-admin .store-panel{padding:22px}.course-panel-title,.course-curriculum-head,.course-section-top{display:flex;align-items:center;justify-content:space-between;gap:14px}.course-panel-title span:first-child{color:var(--st-blue);font-size:.7rem;font-weight:800}.course-panel-title h2,.course-curriculum-head h2{margin:3px 0;font-size:1.1rem}.course-pill{background:#edf4ff;color:var(--st-blue);border-radius:99px;padding:6px 12px;font-size:.72rem;font-weight:800}.course-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin:18px 0}.course-fields label,.course-lesson-form label{display:grid;gap:7px;font-size:.78rem;font-weight:700;color:#40536d}.course-fields input,.course-fields select,.course-inline-fields input,.course-inline-fields select,.course-section-edit input,.course-lesson-form input,.course-lesson-form select,.course-lesson-form textarea{width:100%;min-width:0;padding:11px 12px;border:1px solid var(--st-line);border-radius:10px;background:#fff;color:var(--st-ink);font:inherit;font-size:.8rem;box-sizing:border-box}.course-toggles{display:flex;gap:18px;flex-wrap:wrap;margin:12px 0 18px}.course-toggles label{display:flex;align-items:center;gap:8px;font-size:.78rem;color:#4c607a}.course-curriculum-head{margin:28px 0 14px}.course-counts{display:flex;align-items:center;gap:6px;color:var(--st-muted);font-size:.72rem}.course-counts b{background:#edf4ff;color:var(--st-blue);padding:5px 9px;border-radius:8px;margin-right:8px}.course-add-section,.course-add-lesson{display:grid;gap:12px}.course-add-section>strong,.course-add-lesson>strong{font-size:.84rem}.course-inline-fields{display:grid;grid-template-columns:2fr 2fr .7fr;gap:9px}.course-add-lesson .course-inline-fields{grid-template-columns:1.5fr 1fr 2fr 1fr}.course-section-card{margin-top:14px}.course-section-number{width:38px;height:38px;border-radius:12px;background:#edf4ff;color:var(--st-blue);display:grid;place-items:center;font-weight:900}.course-section-meta{flex:1}.course-section-meta h3{margin:0;font-size:.92rem}.course-section-meta span{font-size:.7rem;color:var(--st-muted)}.course-danger-link{border:0;background:none;color:#bf3434;font:inherit;font-size:.75rem;cursor:pointer}.course-section-edit{display:grid;grid-template-columns:1.3fr 2fr .6fr auto;gap:8px;margin:16px 0}.course-lessons{display:grid;gap:8px}.course-lesson{border:1px solid var(--st-line);border-radius:12px;overflow:hidden}.course-lesson summary{display:flex;align-items:center;gap:10px;padding:12px;cursor:pointer;list-style:none}.course-lesson summary::-webkit-details-marker{display:none}.course-lesson-icon{width:30px;height:30px;border-radius:9px;background:#f1f5fa;display:grid;place-items:center;color:#526a88}.course-lesson-title{font-size:.78rem;font-weight:800;flex:1}.course-lesson-meta{font-size:.68rem;color:var(--st-muted)}.course-lesson-body{padding:14px;border-top:1px solid var(--st-line);display:grid;gap:14px}.course-lesson-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.course-wide{grid-column:1/-1}.course-resources{background:#f8fafd;border:1px solid var(--st-line);border-radius:12px;padding:14px;display:grid;gap:9px}.course-resources>strong{font-size:.8rem}.course-resource-row{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;padding:8px 0;border-bottom:1px solid var(--st-line);font-size:.74rem}.course-resource-row small{display:block;color:var(--st-muted);font-size:.66rem}.course-resource-row .product-asset-review{flex-basis:100%;background:#f5f8fc;border:1px solid var(--st-line);border-radius:9px;padding:9px}.course-resource-row .product-asset-review-list,.course-resource-row .product-asset-review-warnings{margin:7px 0 0;padding-right:18px;font-size:.65rem;line-height:1.7}.course-resource-row .product-asset-review-list li,.course-resource-row .product-asset-review-warnings li{margin:4px 0}.course-resource-row .product-asset-review-list span,.course-resource-row .product-asset-review-list small{display:block}.course-resource-upload{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.course-resource-policy{display:flex;align-items:end;gap:8px;flex-wrap:wrap}.course-resource-policy label{display:grid;gap:5px;font-size:.68rem;color:var(--st-muted)}.course-resource-policy select{max-width:210px;padding:8px;border:1px solid var(--st-line);border-radius:8px;background:#fff;color:var(--st-ink);font:inherit;font-size:.72rem}.course-resources>p,.course-resources>small{color:var(--st-muted);font-size:.7rem}.course-add-lesson{border-top:1px dashed var(--st-line);padding-top:16px;margin-top:18px}.course-empty{text-align:center;padding:42px}.course-empty i{font-size:1.8rem;color:var(--st-blue)}.course-empty h3{margin:10px 0 5px}.course-empty p{font-size:.78rem;color:var(--st-muted)}@media(max-width:760px){.course-fields,.course-lesson-form{grid-template-columns:1fr}.course-inline-fields,.course-add-lesson .course-inline-fields,.course-section-edit{grid-template-columns:1fr}.course-curriculum-head{align-items:flex-start;flex-direction:column}.course-lesson summary{flex-wrap:wrap}.course-lesson-meta{width:100%;padding-right:40px}.course-admin .store-panel{padding:15px}}
</style>
@endpush
