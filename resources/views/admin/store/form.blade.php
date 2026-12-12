@extends('layouts.admin')
@section('admin-content')
@php($isEdit = $product->exists)
@php($intakeMode = $intakeMode ?? false)
@php($intakeSession = $intakeSession ?? null)
@php($publicationWorkflow = (array) data_get($product->metadata, 'publication_workflow', []))
@php($primaryProductFileForStatus = $isEdit ? $product->files->first(fn ($file) => $file->purpose === 'product_download' && $file->is_active && $file->is_primary) : null)
@php($hasStructuralCourseResourceForStatus = $isEdit && $product->files->contains(fn ($file) => $file->purpose === 'lesson_resource' && $file->is_active && $file->scan_status === 'structural' && $file->lesson?->is_published))
@php($hasStructuralPublicationFileForStatus = $primaryProductFileForStatus?->scan_status === 'structural' || $hasStructuralCourseResourceForStatus)
<section class="store-page" dir="rtl">
  <div class="store-container product-editor">
    <div class="store-section-head">
      <div><span class="eyebrow">مرکز مدیریت محصولات</span><h1>{{ $isEdit ? 'ویرایش محصول' : ($intakeMode ? 'تکمیل مشخصات محصول' : 'ایجاد محصول جدید') }}</h1><p>{{ $intakeMode ? 'فایل‌ها در مرحله قبل ذخیره و بازبینی شده‌اند؛ اکنون اطلاعات واقعی محصول را ثبت کنید.' : 'اطلاعات فروش، محتوا و نوع دسترسی را از یک نقطه مدیریت کنید.' }}</p></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap"><a class="store-outline-btn" href="{{ route('admin.store.index') }}">فهرست محصولات</a>@if($isEdit)<a class="store-outline-btn" href="{{ route('store.product',$product->slug) }}" target="_blank" rel="noopener">پیش‌نمایش فروشگاه</a>@if($product->type === 'course')<a class="store-outline-btn" href="{{ route('admin.store.course.edit',$product) }}" data-course-workspace-url="{{ route('admin.store.course.edit',$product) }}">مدیریت دوره</a><a class="store-outline-btn" href="{{ route('admin.store.course.assessments.index',$product) }}">مدیریت آزمون‌ها</a><a class="store-outline-btn" href="{{ route('admin.store.course.prerequisites.index',$product) }}">پیش‌نیاز جلسات</a>@endif @endif</div>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    @if($isEdit)
      <section class="store-panel product-readiness" aria-labelledby="product-readiness-title">
        <div class="product-readiness-head">
          <div><span>کنترل پیش از انتشار</span><h2 id="product-readiness-title">آمادگی محصول برای فروش</h2></div>
          <strong class="{{ $publicationReady ? 'is-ready' : 'is-pending' }}">{{ $publicationReady ? 'آماده انتشار' : 'نیازمند تکمیل' }}</strong>
        </div>
        <div class="product-readiness-list">
          @foreach($readiness as $item)
            <div class="{{ $item['ready'] ? 'is-ready' : ($item['required'] ? 'is-pending' : 'is-optional') }}">
              <i class="fa-solid {{ $item['ready'] ? 'fa-circle-check' : ($item['required'] ? 'fa-circle-exclamation' : 'fa-circle-minus') }}" aria-hidden="true"></i>
              <span>{{ $item['label'] }}</span>
              <small>{{ $item['ready'] ? 'تکمیل شده' : ($item['required'] ? 'الزامی' : 'اختیاری') }}</small>
            </div>
          @endforeach
        </div>
        <p>این بررسی وضعیت واقعی اطلاعات ذخیره‌شده را نشان می‌دهد. کنترل نهایی انتشار همچنان در سرور انجام می‌شود.</p>
      </section>
    @endif
    @if($isEdit && in_array($publicationWorkflow['status'] ?? null, ['awaiting_admin_approval', 'awaiting_manual_approval'], true))
      <section class="store-panel product-publication-review" aria-labelledby="publication-review-title">
        <div class="product-editor-heading"><div><span>دروازه انتشار</span><h2 id="publication-review-title">تصمیم ناظر و تأیید مدیر</h2></div><span class="product-editor-step">{{ ($publicationWorkflow['status'] ?? '') === 'awaiting_manual_approval' ? 'نیازمند بررسی انسانی' : 'تأیید نهایی مدیر' }}</span></div>
        <p>{{ ($publicationWorkflow['status'] ?? '') === 'awaiting_manual_approval' ? 'نتیجه ناظر یا یکی از کنترل‌های فنی، انتشار خودکار را متوقف کرده است. مدیر مجاز می‌تواند پس از بررسی انسانی همه موارد و ثبت دلیل، تصمیم نهایی بگیرد.' : 'ناظر هوشمند محصول را تأیید کرده است؛ با این حال انتشار خودکار برای ارسال‌کننده مجاز نبوده و تأیید مدیر لازم است.' }}</p>
        @if(filled($publicationWorkflow['review_summary'] ?? null))<blockquote>{{ $publicationWorkflow['review_summary'] }}</blockquote>@endif
        @if(!empty($publicationWorkflow['review_findings']))
          <ul>@foreach($publicationWorkflow['review_findings'] as $finding)<li>{{ is_array($finding) ? ($finding['message'] ?? $finding['title'] ?? json_encode($finding, JSON_UNESCAPED_UNICODE)) : $finding }}</li>@endforeach</ul>
        @endif
        @if(!empty($publicationWorkflow['publication_blockers']))
          <div class="store-alert error"><strong>موانع انتشار خودکار:</strong> {{ implode(' · ', $publicationWorkflow['publication_blockers']) }}</div>
        @endif
        @if($hasStructuralPublicationFileForStatus)
          <div class="store-alert warning">فایل اصلی یا منابع جلسات منتشرشده فقط بررسی ساختاری شده‌اند و وضعیت پاک آنتی‌ویروس برای آن‌ها ثبت نشده است. تأیید دستی با ثبت دلیل، مجوز انسانیِ جداگانه است و وضعیت فایل‌ها را به «پاک آنتی‌ویروس» تبدیل نمی‌کند.</div>
        @endif
        @if($canPublishProducts ?? false)
          <form method="post" action="{{ route('admin.store.publication.manual-approve', $product) }}" class="product-file-upload" onsubmit="return confirm('تأیید انسانی شما ثبت و محصول منتشر می‌شود. آیا بررسی کامل انجام شده است؟')">
            @csrf
            <label class="product-field product-field-wide">دلیل و مستند تأیید انسانی *<textarea name="reason" required minlength="10" maxlength="1000" rows="3" placeholder="یادداشت کنید چه مواردی را بررسی کردید و چرا تصمیم به انتشار گرفته‌اید."></textarea></label>
            <button type="submit" class="store-primary-btn">ثبت تأیید انسانی و انتشار</button>
          </form>
        @else
          <p class="product-help">حساب فعلی مجوز انتشار دستی ندارد؛ درخواست باید به مدیر دارای مجوز ارجاع شود.</p>
        @endif
      </section>
    @endif

    <div class="product-workflow {{ $isEdit ? 'has-media' : 'has-upload' }}" aria-label="مراحل آماده‌سازی محصول">
      <a href="#product-identity"><span>۱</span><b>مشخصات</b><small>هویت و دسته‌بندی</small></a>
      <a href="#product-pricing"><span>۲</span><b>قیمت‌گذاری</b><small>قیمت و انتشار</small></a>
      <a href="#product-content"><span>۳</span><b>محتوا</b><small>معرفی و توضیحات</small></a>
      @if($isEdit)<a href="#product-media"><span>۴</span><b>رسانه</b><small>کاور و تصاویر</small></a>
      @elseif($intakeMode)<a href="#product-upload-step"><span>۴</span><b>فایل اصلی</b><small>بررسی‌شده</small></a>
      @else<a href="#product-upload-step" data-product-upload-nav><span>۴</span><b>فایل اصلی</b><small>آپلود امن محصول</small></a>@endif
      <a href="#product-discovery"><span>{{ $isEdit ? '۵' : '۵' }}</span><b>نمایش</b><small>سئو و فروشگاه</small></a>
      <a href="#product-ai-supervisor"><span>۶</span><b>ناظر هوشمند</b><small>کنترل کیفیت محصول</small></a>
    </div>
    <form method="post" action="{{ $isEdit ? route('admin.store.update',$product) : ($intakeMode ? route('admin.store.intakes.submit',$intakeSession) : route('admin.store.store')) }}" class="store-panel product-editor-form" id="productEditorForm">
      @csrf @if($isEdit) @method('PUT') @endif
      @if($isEdit)
        <input type="hidden" name="ai_content_source_fingerprints" data-ai-content-provenance>
        <input type="hidden" name="ai_content_signature" data-ai-content-signature>
        <input type="hidden" name="ai_content_request_id" data-ai-content-request>
        <input type="hidden" name="ai_content_model" data-ai-content-model>
        <input type="hidden" name="ai_content_field_evidence" data-ai-content-field-evidence>
        <div data-ai-content-tag-inputs hidden></div>
      @endif
      <div class="product-editor-heading" id="product-identity"><div><span>گام اول · هویت محصول</span><h2>مشخصات و دسته‌بندی</h2></div><span class="product-editor-step">اطلاعات ضروری</span></div>
      <div class="product-editor-grid">
        <label class="product-field product-field-wide">نام محصول / دوره *<input name="title" data-product-title value="{{ old('title',$product->title) }}" required maxlength="220" placeholder="عنوان دقیق و قابل فهم برای مشتری"></label>
        <label class="product-field">نوع محصول *@if($isEdit || $intakeMode)<input type="hidden" name="type" value="{{ $product->type }}">@endif<select name="type" data-product-type required @disabled($isEdit || $intakeMode)><option value="digital_file" @selected(old('type',$product->type)==='digital_file')>محصول فایل دانلودی</option><option value="course" @selected(old('type',$product->type)==='course')>دوره آموزشی</option></select><small>{{ ($isEdit || $intakeMode) ? 'نوع محصول در گام اول انتخاب شده و برای جلوگیری از اختلاط فایل‌ها و ساختار دوره قابل تغییر نیست.' : 'نوع محصول تعیین می‌کند چه ابزارهایی در مرحله بعد نمایش داده شود.' }}</small></label>
        <label class="product-field">دسته‌بندی *<select name="category_id" required><option value="">انتخاب دسته</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old('category_id',$product->category_id)==$category->id)>{{ $category->name }}</option>@endforeach</select></label>
              </div>
      <div class="product-editor-subhead" id="product-pricing"><span>گام دوم</span><strong>قیمت‌گذاری و وضعیت فروش</strong><small>قیمت‌ها در پایگاه داده به ریال ذخیره می‌شوند.</small></div>
        <div class="product-editor-grid">
        <label class="product-field">قیمت فروش (ریال) *<input type="number" name="price_rials" value="{{ old('price_rials',$product->price_rials ?? 0) }}" min="0" max="999999999999" required inputmode="numeric"><small class="product-price-preview" data-price-preview>معادل ۰ تومان</small></label>
        <label class="product-field">بهای تمام‌شده محصول (ریال)<input type="number" name="cost_price_rials" value="{{ old('cost_price_rials',$product->cost_price_rials) }}" min="0" max="999999999999" inputmode="numeric"><small>برای صدور خودکار تخفیف باید بهای تمام‌شده واقعی را ثبت کنید؛ در صورت خالی بودن، موتور تخفیف صادر نمی‌کند.</small></label>
        <label class="product-field">حداقل سود محفوظ پس از تخفیف (ریال)<input type="number" name="marketing_min_margin_rials" value="{{ old('marketing_min_margin_rials',$product->marketing_min_margin_rials ?? 0) }}" min="0" max="999999999999" inputmode="numeric"><small>موتور تخفیف هیچ پیشنهادی نمی‌دهد که قیمت نهایی را از بهای تمام‌شده به‌علاوه این مبلغ پایین‌تر ببرد.</small></label>
        <label class="product-field">قیمت قبل از تخفیف (ریال)<input type="number" name="compare_at_price_rials" value="{{ old('compare_at_price_rials',$product->compare_at_price_rials) }}" min="0" max="999999999999" inputmode="numeric"><small>برای نمایش تخفیف، باید از قیمت فروش بیشتر باشد.</small></label>
        <label class="product-field" data-download-policy-field>روش تحویل پس از خرید
          <select name="download_policy" data-download-policy>
            <option value="signed" @selected(old('download_policy',$product->download_policy ?? 'signed') === 'signed')>دانلود فایل اصلی پس از خرید</option>
            <option value="reader_only" @selected(old('download_policy',$product->download_policy ?? 'signed') === 'reader_only')>فقط مطالعه آنلاین؛ بدون دانلود مستقیم</option>
          </select>
          <small>حالت مطالعه آنلاین فقط وقتی قابل انتشار است که استخراج کامل، صفحات خوانشگر و نسخه کامل خصوصی آماده باشند.</small>
        </label>
        @if($isEdit)
          @php($statusOptions = ['draft'=>'پیش‌نویس','archived'=>'بایگانی'])
          @if($product->status === 'published' || ($canPublishProducts ?? false))
            @php($statusOptions = ['draft'=>'پیش‌نویس','published'=>'منتشرشده','archived'=>'بایگانی'])
          @endif
          <label class="product-field">وضعیت انتشار *<select name="status" required>@foreach($statusOptions as $value=>$label)<option value="{{ $value }}" @selected(old('status',$product->status)===$value)>{{ $label }}</option>@endforeach</select><small>انتشار نیازمند مجوز مستقل، تکمیل الزامات محصول و بررسی فایل اصلی یا جلسات دوره است.</small></label>
          @if($hasStructuralPublicationFileForStatus)
            <div class="store-alert warning">فایل اصلی یا منابع جلسات منتشرشده فقط بررسی ساختاری شده‌اند؛ این وضعیت معادل پاک‌بودن آنتی‌ویروس نیست. انتشار دستی نیازمند دلیل ثبت‌شده و مجوز انتشار است.</div>
            @if($product->status !== 'published' && ($canPublishProducts ?? false))
              <label class="product-field">دلیل انتشار دستی بدون تأیید آنتی‌ویروس<input name="manual_publication_reason" value="{{ old('manual_publication_reason') }}" maxlength="1000" placeholder="دلیل تصمیم مدیر را ثبت کنید."><small>اگر وضعیت را «منتشرشده» انتخاب کنید، ثبت این دلیل الزامی است.</small></label>
            @endif
          @endif
        @else
          <input type="hidden" name="status" value="draft"><div class="product-draft-note"><i class="fa-solid fa-shield-halved"></i><span><b>شروع امن با پیش‌نویس</b><small>محصول ابتدا خصوصی ساخته می‌شود؛ پس از بارگذاری محتوا و بررسی نهایی می‌توانید آن را منتشر کنید.</small></span></div>
        @endif
        <label class="product-field">نسخه / ویرایش<input name="version" value="{{ old('version',$product->version) }}" maxlength="60" placeholder="مثلاً 1.0"></label>
        <label class="product-field">ترتیب نمایش<input type="number" name="sort_order" value="{{ old('sort_order',$product->sort_order ?? 0) }}" min="0"></label>
        <label class="product-field">تعداد صفحات نمونه<input type="number" name="preview_pages" value="{{ old('preview_pages',$product->preview_pages ?? 3) }}" min="0" max="50"></label>
        <label class="product-field product-field-check"><input type="checkbox" name="featured" value="1" @checked(old('featured',$product->featured))> نمایش به‌عنوان محصول ویژه</label>
      </div>
      <div class="product-editor-subhead" id="product-content"><span>گام سوم</span><strong>محتوا و معرفی محصول</strong><small>به مشتری کمک کنید پیش از خرید ارزش محصول را دقیق بشناسد.</small></div>
      @if($isEdit)
        <section class="product-ai-content" data-product-ai-content
          data-generate-url="{{ route('admin.store.ai-content.generate', $product) }}"
          data-knowledge-status="{{ $aiContentReadiness['status'] }}"
          aria-labelledby="product-ai-content-title">
          <div class="product-ai-content-head">
            <div>
              <span>تکمیل محتوا از پایگاه دانش محصول</span>
              <h3 id="product-ai-content-title">تولید هوشمند عنوان، توضیحات و سئو</h3>
              <p>برای تولید، اطلاعات محصول، گزارش ساختاریافته، شواهد کوتاه و در صورت وجود گزیده محدود درس‌ها پس از پالایش شناسه‌های حساس شناخته‌شده (ایمیل، تلفن، شماره کارت/شبا و کلیدهای دسترسی) به Gemini ارسال می‌شود. نام فایل، فایل خام، chunkهای کامل، مسیر ذخیره‌سازی و رکوردهای سفارش/مشتری/پرداخت ارسال نمی‌شوند. بررسی فایل پیش از این مرحله در ناظر سایت و فقط از مسیر Groq پس از تأیید ZDR انجام می‌شود؛ متن گزیده همچنان محتوای محصول است، پس اطلاعات اشخاص را در فایل محصول قرار ندهید.</p>
            </div>
            <button type="button" class="store-primary-btn" data-ai-content-generate @disabled($aiContentReadiness['status'] !== 'available')>
              <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> تکمیل خودکار با هوش مصنوعی
            </button>
          </div>
          <div class="product-ai-content-status {{ $aiContentReadiness['status'] === 'available' ? 'is-ready' : 'is-pending' }}" data-ai-content-status role="status" aria-live="polite">
            @if($aiContentReadiness['stored_content_stale'])
              پیشنهادهای قبلی با نسخه فعلی فایل یا درس‌ها هم‌خوان نیستند؛ پس از تکمیل پردازش، پیشنهاد تازه بساز.
            @elseif($aiContentReadiness['status'] === 'available')
              دانش آماده است · {{ number_format($aiContentReadiness['source_count']) }} منبع فایل · {{ number_format($aiContentReadiness['lesson_count']) }} درس · {{ number_format($aiContentReadiness['facts_included']) }} واقعیت دارای شاهد
            @else
              {{ collect($aiContentReadiness['reasons'])->pluck('message')->filter()->unique()->implode(' ') ?: 'برای فعال شدن این قابلیت، ابتدا فایل یا محتوای دوره باید کامل پردازش شود.' }}
            @endif
          </div>
          <div class="product-ai-content-options">
            <label class="product-field">لحن محتوا
              <select data-ai-content-tone><option value="professional">حرفه‌ای و قابل اعتماد</option><option value="friendly">صمیمی و روان</option><option value="technical">تخصصی و فنی</option></select>
            </label>
            <label class="product-field">کلیدواژه کانونی (اختیاری)
              <input data-ai-content-focus-keyword maxlength="120" placeholder="عبارت اصلی مورد نظر برای سئو">
            </label>
            <label class="product-field product-field-wide">راهنمای تکمیلی (اختیاری)
              <textarea data-ai-content-instructions rows="2" maxlength="500" placeholder="مثلاً مخاطب هدف یا نکته‌ای که باید برجسته شود؛ مدل اجازه ساختن اطلاعات بدون شاهد را ندارد."></textarea>
            </label>
          </div>
          <small class="product-ai-content-foot">پیشنهادها ابتدا در پیش‌نمایش می‌آیند. تولید از سهمیه هوش مصنوعی استفاده می‌کند و در صورت فعال بودن تعرفه مصرفی ممکن است اعتبار هم مصرف شود. هیچ فیلدی بدون تأیید شما تغییر نمی‌کند.</small>
        </section>
        <div class="product-ai-content-modal" data-ai-content-modal hidden>
          <div class="product-ai-content-dialog" role="dialog" aria-modal="true" aria-labelledby="ai-content-dialog-title">
            <div class="product-ai-content-dialog-head">
              <div><span>پیش‌نمایش و انتخاب فیلدها</span><h3 id="ai-content-dialog-title">محتوای پیشنهادی محصول</h3></div>
              <button type="button" data-ai-content-close aria-label="بستن">×</button>
            </div>
            <p class="product-ai-content-evidence" data-ai-content-evidence></p>
            <div class="product-ai-content-preview-grid">
              <label class="product-field"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="title" checked> عنوان محصول</span><textarea rows="2" data-ai-content-field="title"></textarea></label>
              <label class="product-field"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="short_description" checked> معرفی کوتاه</span><textarea rows="3" data-ai-content-field="short_description"></textarea></label>
              <label class="product-field product-field-wide"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="description" checked> توضیحات کامل</span><textarea rows="10" data-ai-content-field="description"></textarea></label>
              <label class="product-field"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="seo_title" checked> عنوان سئو</span><textarea rows="2" data-ai-content-field="seo_title"></textarea></label>
              <label class="product-field"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="seo_description" checked> توضیحات سئو</span><textarea rows="3" data-ai-content-field="seo_description"></textarea></label>
              <label class="product-field"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="slug" checked> نشانی پیشنهادی (Slug)</span><input data-ai-content-field="slug"></label>
              <label class="product-field"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="focus_keyword" checked> کلیدواژه کانونی</span><input data-ai-content-field="focus_keyword"></label>
              <label class="product-field"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="version" checked> نسخه محصول</span><input data-ai-content-field="version" maxlength="60" placeholder="فقط در صورت وجود شاهد"></label>
              <label class="product-field"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="license_type" checked> نوع مجوز استفاده</span><input data-ai-content-field="license_type" maxlength="60" placeholder="فقط در صورت وجود شاهد"></label>
              <label class="product-field"><span class="product-ai-content-field-title"><input type="checkbox" data-ai-content-accept="secondary_keywords" checked> کلیدواژه‌های فرعی</span><textarea rows="2" data-ai-content-field="secondary_keywords"></textarea></label>
            </div>
            <div class="product-ai-content-suggestions">
              <div><strong><label><input type="checkbox" data-ai-content-accept="tags" checked> برچسب‌های پیشنهادی</label></strong><div data-ai-content-tags></div></div>
              <div><strong><label><input type="checkbox" data-ai-content-accept="category" checked> دسته‌بندی پیشنهادی</label></strong><p data-ai-content-category>—</p></div>
              <div><strong>نکات برجسته</strong><ul data-ai-content-points></ul></div>
              <div><strong>منابع مورد استفاده</strong><ul data-ai-content-sources></ul></div>
              <div class="product-ai-content-evidence-facts"><strong>شواهد استفاده‌شده</strong><ul data-ai-content-used-facts></ul></div>
              <div><strong>متن درس‌های بررسی‌شده</strong><ul data-ai-content-lessons></ul></div>
              <div><strong>موارد فاقد منبع کافی</strong><ul data-ai-content-unknowns></ul></div>
            </div>
            <label class="product-ai-content-overwrite"><input type="checkbox" data-ai-content-only-empty checked> فقط فیلدهای خالی را پر کن و مقادیر فعلی را حفظ کن</label>
            <div class="product-ai-content-actions"><button type="button" class="store-primary-btn" data-ai-content-apply>اعمال فیلدهای انتخاب‌شده در فرم</button><button type="button" class="store-outline-btn" data-ai-content-close>بازگشت و ویرایش دستی</button></div>
          </div>
        </div>
      @else
        <section class="product-ai-content product-ai-content-pending" aria-label="تکمیل هوشمند محتوای محصول">
          <div class="product-ai-content-head">
            <div>
              <span>تکمیل محتوا از پایگاه دانش محصول</span>
              <h3>تولید هوشمند عنوان، توضیحات و سئو</h3>
              <p>برای جلوگیری از حدس، ابتدا محصول را به‌صورت پیش‌نویس ذخیره و فایل‌های آن را بارگذاری کن؛ پس از تکمیل بررسی و ثبت گزارش دانش، این دکمه فعال می‌شود.</p>
            </div>
            <button type="button" class="store-primary-btn" disabled>
              <i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> تکمیل خودکار با هوش مصنوعی
            </button>
          </div>
          <div class="product-ai-content-status is-pending" role="status">ابتدا پیش‌نویس را ذخیره کن؛ تولید محتوا پیش از بررسی کامل منابع مجاز نیست.</div>
        </section>
      @endif

      <label class="product-field product-field-wide">معرفی کوتاه<textarea name="short_description" data-product-short-description rows="2" maxlength="2000" placeholder="در یک یا دو جمله بگویید این محصول چه ارزشی برای مشتری ایجاد می‌کند.">{{ old('short_description',$product->short_description) }}</textarea></label>
      <label class="product-field product-field-wide">توضیحات کامل<textarea name="description" rows="6" maxlength="20000" placeholder="شرح کامل محتوا، کاربردها، پیش‌نیازها و آنچه خریدار دریافت می‌کند.">{{ old('description',$product->description) }}</textarea></label>

      @if(($intakeMode || $isEdit) && $product->type === 'digital_file')
        <section class="store-panel product-marketing-details" data-product-marketing-details aria-labelledby="product-marketing-details-title">
          <div class="product-editor-heading">
            <div><span>مشخصات تکمیلی در همین فرایند</span><h2 id="product-marketing-details-title">پرسش‌های متداول و مخاطبان</h2><p>این اطلاعات همراه محصول و فایل‌های بررسی‌شده، در یک تراکنش ذخیره و به ناظر محصول ارسال می‌شوند.</p></div>
          </div>
          <div class="product-editor-subhead"><strong>پرسش‌های متداول</strong><small>پاسخ‌های دقیق و مبتنی بر محتوای واقعی محصول وارد کنید.</small></div>
          <input type="hidden" name="faqs_present" value="1">
          <input type="hidden" name="audiences_present" value="1">
          <div data-faq-rows>
            @foreach(old('faqs', $product->faqs->toArray()) as $index => $faq)
              <div class="product-editor-grid" data-marketing-row>
                <label class="product-field">پرسش<input name="faqs[{{ $index }}][question]" value="{{ $faq['question'] ?? '' }}" maxlength="500" required></label>
                <label class="product-field product-field-wide">پاسخ<textarea name="faqs[{{ $index }}][answer]" rows="2" maxlength="10000" required>{{ $faq['answer'] ?? '' }}</textarea></label>
                @if(!empty($faq['id']))<input type="hidden" name="faqs[{{ $index }}][id]" value="{{ $faq['id'] }}">@endif
                <input type="hidden" name="faqs[{{ $index }}][sort_order]" value="{{ $faq['sort_order'] ?? $index }}">
                <button type="button" class="store-outline-btn" data-remove-marketing-row>حذف این پرسش</button>
              </div>
            @endforeach
          </div>
          <button type="button" class="store-outline-btn" data-add-faq>افزودن پرسش متداول</button>
          <div class="product-editor-subhead"><strong>مخاطبان هدف</strong><small>گروه‌هایی که این محصول برای نیازهایشان طراحی شده است.</small></div>
          <div data-audience-rows>
            @foreach(old('audiences', $product->audiences->toArray()) as $index => $audience)
              <div class="product-editor-grid" data-marketing-row>
                <label class="product-field">نام گروه مخاطب<input name="audiences[{{ $index }}][name]" value="{{ $audience['name'] ?? '' }}" maxlength="160" required></label>
                <label class="product-field product-field-wide">توضیح<textarea name="audiences[{{ $index }}][description]" rows="2" maxlength="2000">{{ $audience['description'] ?? '' }}</textarea></label>
                @if(!empty($audience['id']))<input type="hidden" name="audiences[{{ $index }}][id]" value="{{ $audience['id'] }}">@endif
                <input type="hidden" name="audiences[{{ $index }}][sort_order]" value="{{ $audience['sort_order'] ?? $index }}">
                <button type="button" class="store-outline-btn" data-remove-marketing-row>حذف این مخاطب</button>
              </div>
            @endforeach
          </div>
          <button type="button" class="store-outline-btn" data-add-audience>افزودن گروه مخاطب</button>
        </section>
      @endif



      @if($intakeMode)
        <section class="product-upload-next-step" id="product-upload-step" aria-labelledby="product-upload-step-title">
          <div class="product-editor-heading"><div><span>گام چهارم · فایل اصلی</span><h2 id="product-upload-step-title">تأیید فایل‌های محصول</h2></div><span class="product-editor-step">بررسی تکمیل شده</span></div>
          <p>فایل‌های محصول در مرحله بازرسی خصوصی بررسی و تأیید شده‌اند. پیش از ادامه، فهرست فایل‌ها و گزارش بررسی را در بخش بالای همین صفحه مرور کنید.</p>
        </section>
      @endif

      <div class="product-editor-subhead" id="product-discovery"><span>گام {{ $isEdit ? "پنجم" : "چهارم" }}</span><strong>نمایش در فروشگاه و موتورهای جست‌وجو</strong><small>در صورت خالی بودن، عنوان و توضیحات اصلی می‌توانند مبنای نمایش قرار گیرند.</small></div>
      <label class="product-field product-field-wide">عنوان سئو<input name="seo_title" data-seo-title value="{{ old('seo_title',$product->seo_title) }}" maxlength="220" placeholder="عنوان مناسب برای موتورهای جستجو"></label>
      <label class="product-field product-field-wide">توضیحات سئو<textarea name="seo_description" data-seo-description rows="2" maxlength="320" placeholder="خلاصه جذاب و دقیق برای نتیجه جستجو">{{ old('seo_description',$product->seo_description) }}</textarea></label>
      <label class="product-field">کلیدواژه کانونی سئو<input name="seo_focus_keyword" value="{{ old('seo_focus_keyword', data_get($product->metadata, 'seo.focus_keyword')) }}" maxlength="120" placeholder="عبارت اصلی جستجو"></label>
      <label class="product-field product-field-wide">کلیدواژه‌های فرعی سئو<input name="seo_secondary_keywords" value="{{ old('seo_secondary_keywords', implode('، ', (array) data_get($product->metadata, 'seo.secondary_keywords', []))) }}" maxlength="1000" placeholder="با ویرگول جدا کنید"></label>
      <section class="product-search-preview" aria-label="پیش‌نمایش نتیجه جست‌وجو">
        <span>پیش‌نمایش زنده نتیجه جست‌وجو</span>
        <strong data-seo-preview-title>{{ old('seo_title', $product->seo_title ?: $product->title ?: 'عنوان محصول شما') }}</strong>
        <small data-seo-preview-url>{{ url('/store/product') }}/{{ old('slug', $product->slug ?: 'product-url') }}</small>
        <p data-seo-preview-description>{{ old('seo_description', $product->seo_description ?: $product->short_description ?: 'توضیحات محصول شما در این قسمت نمایش داده می‌شود.') }}</p>
      </section>
      <div class="product-editor-grid product-discovery-links">
        <label class="product-field product-field-wide">برچسب‌های محصول
          <select name="tag_ids[]" multiple size="5" aria-describedby="product-tags-help">
            @foreach($tags as $tag)<option value="{{ $tag->id }}" @selected(in_array($tag->id, old('tag_ids', $product->tags->pluck('id')->all())))>{{ $tag->name }}</option>@endforeach
          </select>
          <small id="product-tags-help">برای انتخاب چند مورد، در رایانه Ctrl یا در موبایل لمس چندگانه را استفاده کنید. برچسب‌ها برای دسته‌بندی و کشف بهتر محصولات استفاده می‌شوند.</small>
        </label>
        <div class="product-field product-field-wide product-related-auto" aria-live="polite">
          <strong>محصولات مرتبط (تشخیص خودکار)</strong>
          @if($isEdit && $relatedProducts->isNotEmpty())
            <div class="product-related-auto-list">
              @foreach($relatedProducts as $relatedProduct)
                <span>{{ $relatedProduct->title }} <small>{{ $relatedProduct->type === 'course' ? 'دوره' : 'فایل' }}</small></span>
              @endforeach
            </div>
            <small>پیشنهادها بر اساس دسته‌بندی و برچسب‌های مشترک محاسبه و هنگام ذخیره به‌روزرسانی می‌شوند.</small>
          @elseif($isEdit)
            <small>هنوز محصول هم‌موضوعی پیدا نشده است؛ با تکمیل دسته‌بندی و برچسب‌ها، پیشنهادها به‌روزرسانی می‌شوند.</small>
          @else
            <small>پس از ثبت مشخصات اولیه و دسته‌بندی، سامانه محصولات مرتبط را خودکار شناسایی می‌کند.</small>
          @endif
        </div>
      </div>
      <section class="product-ai-supervisor" id="product-ai-supervisor" aria-labelledby="product-ai-supervisor-title">
        <div class="product-ai-supervisor-head">
          <div class="product-ai-mark"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i></div>
          <div><span>گام {{ $isEdit ? "ششم" : "پنجم" }} · کنترل کیفیت هوشمند</span><h2 id="product-ai-supervisor-title">هوش مصنوعی ناظر محصول</h2><p>برای هر محصول، سیاست نظارت مستقل تعریف کنید؛ تنظیمات در کنار خود محصول ذخیره می‌شوند.</p></div>
          <label class="product-ai-switch"><input type="checkbox" name="ai_supervisor[enabled]" value="1" @checked(old('ai_supervisor.enabled', data_get($product->metadata, 'ai_supervisor.enabled', false)))><span></span><b>فعال‌سازی ناظر</b></label>
        </div>
        <div class="product-ai-supervisor-body">
          <div class="product-ai-notice"><i class="fa-solid fa-circle-info"></i><span><b>پیکربندی مستقل از موتور هوش فعلی</b><small>این ناظر از سرویس مستقل مخصوص کنترل کیفیت محصول استفاده می‌کند و هیچ وابستگی به موتور یا رندر فعلی سایت ندارد.</small></span></div>
          @if($isEdit)
            @php($lastSupervisorReview = data_get($product->metadata, 'ai_supervisor.last_review'))
            <div class="product-ai-runtime">
              <div class="product-ai-runtime-head">
                <div><span>موتور ناظر مستقل</span><strong>بررسی کیفیت محصول</strong><small>این عملیات فقط یک گزارش پیشنهاد می‌دهد و هیچ‌گاه محصول را خودکار منتشر یا ویرایش نمی‌کند.</small><small>{{ config('services.product_supervisor.url') && config('services.product_supervisor.token') ? 'اتصال سرویس پیکربندی شده است.' : 'اتصال سرویس مستقل هنوز تکمیل نشده است.' }}</small></div>
                <button type="submit" form="productSupervisorReviewForm" class="store-primary-btn" @disabled(!data_get($product->metadata, 'ai_supervisor.enabled', false) || !config('services.product_supervisor.url') || !config('services.product_supervisor.token'))>اجرای بررسی هوشمند</button>
              </div>
              @if($lastSupervisorReview && $supervisorReviewFresh)
                <div class="product-ai-result">
                  <div class="product-ai-result-top">
                    <strong class="verdict-{{ $lastSupervisorReview['verdict'] ?? 'needs_changes' }}">{{ ['approved'=>'بدون ایراد مهم','needs_changes'=>'نیازمند اصلاح','blocked'=>'دارای مانع جدی'][$lastSupervisorReview['verdict'] ?? 'needs_changes'] ?? 'نیازمند بازبینی' }}</strong>
                    <span>امتیاز کیفیت: {{ (int) ($lastSupervisorReview['score'] ?? 0) }} از ۱۰۰</span>
                  </div>
                  <p>{{ $lastSupervisorReview['summary'] ?? 'گزارش ناظر ثبت شد.' }}</p>
                  @if(!empty($lastSupervisorReview['findings']))
                    <div class="product-ai-findings">
                      @foreach($lastSupervisorReview['findings'] as $finding)
                        <article class="severity-{{ $finding['severity'] ?? 'info' }}">
                          <div><b>{{ $finding['title'] ?? 'نکته بررسی' }}</b><span>{{ ['critical'=>'بحرانی','warning'=>'هشدار','info'=>'اطلاع'][$finding['severity'] ?? 'info'] ?? 'اطلاع' }}</span></div>
                          <p>{{ $finding['detail'] ?? '' }}</p>
                          <small>اقدام پیشنهادی: {{ $finding['recommendation'] ?? 'بازبینی توسط مدیر' }}</small>
                        </article>
                      @endforeach
                    </div>
                  @endif
                  <small class="product-ai-result-meta">مدل: {{ $lastSupervisorReview['model'] ?? '—' }} · شناسه بررسی: {{ $lastSupervisorReview['review_id'] ?? '—' }} · زمان: {{ $lastSupervisorReview['generated_at'] ?? '—' }}</small>
                  <small class="product-ai-result-meta">نتیجه ناظر جایگزین تصمیم مدیر نیست و انتشار محصول همچنان از کنترل‌های سمت سرور عبور می‌کند.</small>
                </div>
              @elseif($lastSupervisorReview)
                <p class="product-ai-no-result">گزارش قبلی به دلیل تغییر مشخصات، رسانه یا محتوای دوره دیگر معتبر نیست. برای تصمیم‌گیری، بررسی تازه اجرا کنید.</p>
              @else
                <p class="product-ai-no-result">هنوز گزارشی برای این محصول ثبت نشده است. ابتدا ناظر را فعال و سپس بررسی را اجرا کنید.</p>
              @endif
            </div>
          @else
            <div class="product-ai-runtime"><p class="product-ai-no-result">پس از ایجاد پیش‌نویس، موتور ناظر مستقل از صفحه ویرایش محصول قابل اجرا خواهد بود.</p></div>
          @endif
          <div class="product-editor-grid">
            <label class="product-field">رفتار ناظر
              <select name="ai_supervisor[mode]">
                <option value="suggest" @selected(old('ai_supervisor.mode', data_get($product->metadata, 'ai_supervisor.mode', 'suggest')) === 'suggest')>پیشنهاد و هشدار؛ تصمیم با مدیر</option>
                <option value="review_gate" @selected(old('ai_supervisor.mode', data_get($product->metadata, 'ai_supervisor.mode', 'suggest')) === 'review_gate')>نیازمند تأیید ناظر پیش از انتشار</option>
              </select>
              <small>این انتخاب، سیاست مورد انتظار را ذخیره می‌کند؛ تا زمان اتصال سرویس ناظر اختصاصی، هیچ تصمیم خودکاری درباره انتشار اعمال نمی‌شود.</small>
            </label>
            <label class="product-field product-field-wide">دستورالعمل اختصاصی ناظر
              <textarea name="ai_supervisor[instructions]" rows="3" maxlength="4000" placeholder="مثلاً ادعاهای آموزشی را با محتوای واقعی دوره تطبیق بده و از وعده‌های قطعی درآمد خودداری کن.">{{ old('ai_supervisor.instructions', data_get($product->metadata, 'ai_supervisor.instructions', '')) }}</textarea>
              <small>قواعد اختصاصی این محصول؛ دستورالعمل عمومی سامانه را جایگزین نمی‌کند.</small>
            </label>
          </div>
          <div class="product-ai-checks-title"><strong>دامنه بررسی ناظر</strong><small>مواردی را که باید در ارزیابی این محصول بررسی شوند انتخاب کنید.</small></div>
          <div class="product-ai-checks">
            @php($aiChecks = ['content'=>'کیفیت محتوا و کامل‌بودن معرفی','pricing'=>'منطق قیمت‌گذاری و تخفیف','seo'=>'عنوان، توضیحات و سئوی محصول','media'=>'کاور، تصاویر و پیش‌نمایش‌ها','policy'=>'حقوق استفاده، ادعاها و سیاست‌ها','course'=>'ساختار آموزشی و جلسات دوره'])
            @foreach($aiChecks as $key => $label)
              <label><input type="checkbox" name="ai_supervisor[checks][{{ $key }}]" value="1" @checked(old('ai_supervisor.checks.'.$key, data_get($product->metadata, 'ai_supervisor.checks.'.$key, true)))><span>{{ $label }}</span></label>
            @endforeach
          </div>
          <div class="product-ai-footer"><i class="fa-solid fa-lock"></i><span>تنظیمات ناظر در metadata همین محصول نگهداری می‌شود و به سایر محصولات نشت نمی‌کند.</span></div>
        </div>
      </section>

      <div class="product-editor-actions"><button type="submit" class="store-primary-btn" id="productSaveButton">{{ $isEdit ? 'ذخیره اطلاعات محصول' : ($intakeMode ? 'ثبت محصول و ارسال به صف بررسی' : 'ذخیره پیش‌نویس و رفتن به مرحله آپلود فایل') }}</button><span>{{ $isEdit ? 'اطلاعات ذخیره‌شده در تمام بخش‌های فروشگاه و دوره استفاده می‌شود.' : ($intakeMode ? 'محصول ابتدا خصوصی ثبت می‌شود و تا پایان بررسی ناظر و تأیید مجاز منتشر نخواهد شد.' : 'پس از ذخیره پیش‌نویس، فضای آپلود امن برای انتخاب و بررسی فایل باز می‌شود.') }}</span></div>
    </form>
    @if(!$isEdit && !$intakeMode && $product->type !== 'course')
      <section class="store-panel product-upload-next-step" id="product-upload-step" data-product-upload-step aria-labelledby="product-upload-step-title">
        <div class="product-editor-heading"><div><span>گام چهارم · فایل اصلی</span><h2 id="product-upload-step-title">انتخاب و بارگذاری فایل محصول</h2></div><span class="product-editor-step">مرحله بعد از ذخیره</span></div>
        <p>برای اینکه فایل به همین محصول متصل شود و در فضای خصوصی قرنطینه، بررسی و پردازش شود، ابتدا پیش‌نویس محصول را ذخیره کنید. بلافاصله پس از ذخیره، به همین بخش در صفحه محصول منتقل می‌شوید و می‌توانید یک یا چند فایل را انتخاب کنید.</p>
        <ul><li>انتخاب چند فایل یا کشیدن و رها کردن</li><li>بررسی نوع، ساختار، حجم و هش فایل پیش از تأیید</li><li>تعیین فایل اصلی و نگهداری خصوصی</li><li>نمایش وضعیت مطالعه، استخراج صفحات و تولید صوت پس از ذخیره</li></ul>
        <button type="submit" form="productEditorForm" class="store-primary-btn">ذخیره پیش‌نویس و ورود به انتخاب فایل</button>
      </section>
    @endif

    @if($isEdit)
      <form id="productSupervisorReviewForm" method="post" action="{{ route('admin.store.ai-supervisor.review', $product) }}">@csrf</form>
    @endif

    @if($isEdit)
      @php($assetReviews = (array) data_get($product->metadata, 'ai_supervisor.asset_reviews', []))
      <div class="store-panel product-files-panel" id="product-media">
        <div class="product-editor-heading"><div><span>رسانه محصول</span><h2>تصویر کاور</h2></div><span class="product-editor-step">حداکثر ۸ مگابایت</span></div>
        @if($product->cover_path)<img src="{{ asset($product->cover_path) }}" alt="کاور {{ $product->title }}" style="display:block;width:min(320px,100%);aspect-ratio:16/9;object-fit:cover;border-radius:12px;margin:12px 0">@else<p>هنوز کاوری ثبت نشده است.</p>@endif
        <form method="post" action="{{ route('admin.store.cover.upload',$product) }}" enctype="multipart/form-data" class="product-file-upload" data-upload-form>@csrf<input type="file" name="cover" accept=".jpg,.jpeg,.png,.webp" required><button type="submit" class="store-outline-btn">بارگذاری کاور و اسکن امنیتی</button><small class="product-selected-file" data-file-name>فایلی انتخاب نشده است.</small></form>
        @if($product->cover_path)
          <form method="post" action="{{ route('admin.store.ai-supervisor.cover.review',$product) }}" class="product-file-upload">@csrf<button type="submit" class="store-outline-btn" @disabled(!data_get($product->metadata,'ai_supervisor.enabled',false))>تحلیل هوشمند تصویر کاور</button></form>
          @include('admin.store.partials.asset-review', ['assetReview' => $assetReviews['cover'] ?? null, 'label' => 'گزارش ناظر کاور'])
        @endif
        <small class="product-help">فرمت‌های JPG، PNG و WebP · حداکثر ۸ مگابایت</small>
      </div>
      <div class="store-panel product-files-panel product-gallery-panel">
        <div class="product-editor-heading"><div><span>گالری تصاویر</span><h2>تصاویر تکمیلی محصول</h2></div><span class="product-editor-step">{{ $product->images->count() }} تصویر</span></div>
        <p>تصاویر گالری در صفحه عمومی محصول نمایش داده می‌شوند. همه تصاویر پیش از انتشار اسکن امنیتی می‌شوند.</p>
        <div class="product-gallery-grid">
          @forelse($product->images as $image)
            <div class="product-gallery-item">
              <img src="{{ asset($image->path) }}" alt="{{ $image->alt ?: $product->title }}" loading="lazy">
              <div><small>{{ $image->alt ?: 'بدون متن جایگزین' }}</small>
                <form method="post" action="{{ route('admin.store.ai-supervisor.images.review',[$product,$image]) }}">@csrf<button type="submit" class="store-outline-btn" @disabled(!data_get($product->metadata,'ai_supervisor.enabled',false) || !config('services.product_supervisor.url') || !config('services.product_supervisor.token'))>تحلیل تصویر</button></form>
                <form method="post" action="{{ route('admin.store.images.delete',[$product,$image]) }}" onsubmit="return confirm('این تصویر از گالری حذف شود؟')">@csrf @method('DELETE')<button type="submit" class="product-danger">حذف</button></form>
              </div>
              @include('admin.store.partials.asset-review', ['assetReview' => $assetReviews['image:'.$image->id] ?? null, 'label' => 'گزارش ناظر تصویر'])
            </div>
          @empty
            <div class="course-empty">هنوز تصویری به گالری اضافه نشده است.</div>
          @endforelse
        </div>
        <form method="post" action="{{ route('admin.store.images.upload',$product) }}" enctype="multipart/form-data" class="product-file-upload" data-upload-form>
          @csrf
          <input type="file" name="image" accept=".jpg,.jpeg,.png,.webp" required>
          <input type="text" name="alt" maxlength="180" placeholder="متن جایگزین تصویر (اختیاری)">
          <small class="product-selected-file" data-file-name>فایلی انتخاب نشده است.</small>
          <button type="submit" class="store-outline-btn">افزودن تصویر و اسکن امنیتی</button>
        </form>
        <small class="product-help">JPG، PNG یا WebP · حداکثر ۸ مگابایت</small>
      </div>
    @endif

    @if($isEdit && $product->type==='course')
      <div class="store-panel product-next-step"><div><strong>مرحله بعد: طراحی برنامه آموزشی</strong><p>فصل‌ها، جلسات، ویدئوها، فایل‌های ضمیمه و تنظیمات گواهی را مدیریت کنید.</p></div><a class="store-primary-btn" href="{{ route('admin.store.course.edit',$product) }}" data-course-workspace-url="{{ route('admin.store.course.edit',$product) }}">ورود به مدیریت دوره <i class="fa-solid fa-arrow-left"></i></a></div>
    @elseif($isEdit)
      <div class="store-panel product-files-panel" id="product-files">
        <div class="product-editor-heading"><div><span>محتوای قابل دریافت</span><h2>فایل‌های محصول</h2></div><span class="product-editor-step">اسکن امنیتی الزامی</span></div>
        <p>فایل‌ها در فضای خصوصی نگهداری می‌شوند. فقط فایل اصلیِ اسکن‌شده و فعال پس از خرید قابل دریافت خواهد بود.</p>
        <div class="product-file-list">@forelse($product->files->where('purpose','product_download') as $file)
          @php($fileReview = $assetReviews['file:'.$file->id] ?? null)
          @php($documentState = $file->document?->processing_status ?? 'pending')
          @php($documentStateLabels = ['pending'=>'در انتظار مطالعه','processing'=>'در حال مطالعه','awaiting_provider'=>'در انتظار اتصال موتور مطالعه','extracted'=>'استخراج انجام شد؛ تحلیل معنایی ناقص','completed'=>'مطالعه و تحلیل تکمیل شد','partial'=>'پردازش ناقص','failed'=>'خطا در مطالعه','stale'=>'نسخه فایل تغییر کرده است'])
          <div class="product-file-row"><span><i class="fa-solid fa-file-arrow-down"></i><b>{{ $file->original_name }}</b><small>{{ number_format($file->size_bytes/1024,1) }} KB · {{ $file->scan_status==='clean'?'بررسی داخلی گذرانده':'نیازمند بررسی مجدد' }} @if($file->is_primary) · فایل اصلی @endif</small><small>مطالعه محتوا: {{ $documentStateLabels[$documentState] ?? 'وضعیت نامشخص' }}</small>
            @if(data_get($file->document?->structure_json, 'ai_review.summary'))
              <small class="product-asset-review-inline">{{ data_get($file->document?->structure_json, 'ai_review.summary') }}</small>
            @endif
            @if(data_get($file->document?->structure_json, 'sample.selected_pages'))
              <small>فایل نمونه یک‌بار ساخته شده · صفحات {{ implode('، ', data_get($file->document?->structure_json, 'sample.selected_pages', [])) }}</small>
            @endif
            @if(data_get($file->document?->structure_json, 'audio.status'))
              <small>نسخه صوتی: {{ ['completed'=>'ساخته و ذخیره شد','awaiting_semantic_review'=>'در انتظار تکمیل مطالعه محتوایی','awaiting_provider'=>'در انتظار موتور تبدیل متن به صدا','partial'=>'تولید صوت ناقص','failed'=>'خطا در تولید صوت'][data_get($file->document?->structure_json, 'audio.status')] ?? 'در حال آماده‌سازی' }}</small>
            @endif
          </span>
          @if($fileReview && hash_equals((string) ($fileReview['sha256'] ?? ''), (string) $file->sha256))
            @include('admin.store.partials.asset-review', ['assetReview' => $fileReview, 'label' => 'گزارش ناظر فایل'])
          @endif
          <form method="post" action="{{ route('admin.store.ai-supervisor.files.review',[$product,$file]) }}">@csrf<button type="submit" class="store-outline-btn" @disabled(!data_get($product->metadata,'ai_supervisor.enabled',false) || !config('services.product_supervisor.url') || !config('services.product_supervisor.token'))>بررسی محتوای فایل</button></form>
          <form method="post" action="{{ route('admin.store.files.delete',[$product,$file]) }}" onsubmit="return confirm('فایل حذف شود؟')">@csrf @method('DELETE')<button type="submit" class="product-danger">حذف</button></form></div>
        @empty <div class="course-empty">هنوز فایلی بارگذاری نشده است.</div>@endforelse</div>
        <section class="product-ingestion" data-product-ingestion
          data-preflight-url="{{ route('admin.store.files.preflight',$product) }}"
          data-confirm-url-template="{{ route('admin.store.files.confirm',[$product,'__INGESTION__']) }}"
          data-cancel-url-template="{{ route('admin.store.files.cancel',[$product,'__INGESTION__']) }}"
          data-status-url-template="{{ route('admin.store.files.processing',[$product,'__FILE__']) }}">
          <input type="hidden" data-ingestion-csrf value="{{ csrf_token() }}">
          <input type="file" data-ingestion-input multiple hidden accept=".pdf,.zip,.tar,.tar.gz,.tar.bz2,.jpg,.jpeg,.png,.webp,.gif,.docx,.xlsx,.pptx,.txt,.csv,.md,.mp3,.wav,.ogg,.flac,.m4a,.mp4,.webm,.mov">
          <input type="file" data-ingestion-folder multiple webkitdirectory directory hidden>
          <div class="product-ingestion-dropzone" data-ingestion-pick tabindex="0" role="button" aria-label="انتخاب یا رها کردن فایل محصول">
            <span class="product-ingestion-icon"><i class="fa-solid fa-cloud-arrow-up"></i></span>
            <strong>فایل را اینجا رها کنید یا برای انتخاب کلیک کنید</strong>
            <span>می‌توانید فایل یا پوشه را روی هر قسمت از همین صفحه بکشید و رها کنید.</span>
            <small>PDF، Word، Excel، PowerPoint، تصویر، صوت، ویدئو، ZIP، TAR و متن · حداکثر ۵۰ مگابایت برای هر فایل</small>
          </div>
          <div class="product-ingestion-folder-action"><button type="button" class="store-outline-btn" data-ingestion-folder-pick>انتخاب یک پوشه</button><small>فایل‌های پوشه به‌صورت فهرست قابل بازبینی اضافه می‌شوند.</small></div>
          <label class="product-ingestion-primary"><input type="checkbox" data-ingestion-primary checked> اولین فایل، فایل اصلی محصول باشد</label>
          <div class="product-ingestion-queue" data-ingestion-queue aria-live="polite"></div>
          <div class="product-ingestion-global-drop" data-ingestion-global hidden><span><i class="fa-solid fa-cloud-arrow-down"></i></span><b>فایل را رها کنید تا پنجره بازبینی باز شود</b><small>هنوز چیزی ذخیره یا منتشر نمی‌شود.</small></div>
          <div class="product-ingestion-modal" data-ingestion-modal hidden role="dialog" aria-modal="true" aria-labelledby="ingestion-modal-title">
            <div class="product-ingestion-dialog">
              <div class="product-ingestion-modal-head"><span class="product-ingestion-icon"><i class="fa-solid fa-shield-halved"></i></span><div><small>بررسی داخلی فراست</small><h3 id="ingestion-modal-title">گزارش بررسی فایل</h3><p data-ingestion-filename></p></div><button type="button" data-ingestion-close aria-label="بستن پنجره">×</button></div>
              <div class="product-ingestion-selected" data-ingestion-selected aria-live="polite"></div>
              <div class="product-ingestion-timeline" data-ingestion-timeline>
                <div data-step="received" class="is-done"><i>✓</i><span>دریافت فایل</span></div>
                <div data-step="upload"><i>2</i><span>انتقال امن به قرنطینه</span></div>
                <div data-step="inspect"><i>3</i><span>بررسی ساختار و امنیت</span></div>
                <div data-step="review"><i>4</i><span>تأیید گزارش توسط شما</span></div>
                <div data-step="store"><i>5</i><span>ذخیره‌سازی هوشمند</span></div>
                <div data-step="study"><i>6</i><span>مطالعه و تحلیل محتوا</span></div>
                <div data-step="sample"><i>7</i><span>ساخت فایل نمونه</span></div>
                <div data-step="audio"><i>8</i><span>ساخت نسخه صوتی همگام</span></div>
              </div>
              <div class="product-ingestion-progress" data-ingestion-progress hidden>
                <div><span data-ingestion-progress-bar></span></div>
                <small data-ingestion-progress-label>آماده‌سازی فایل...</small>
              </div>
              <div class="product-ingestion-report" data-ingestion-report><p>در حال بررسی فایل در محیط سایت...</p></div>
              <p class="product-ingestion-security-note">این اسکنر داخلی فایل را اجرا نمی‌کند و سرویس ضدبدافزار ثالثی به کار نمی‌گیرد. نتیجه، بررسی ایستای ساختار و نشانه‌های خطر است و تضمین کشف همه بدافزارهای ناشناخته نیست.</p>
              <div class="product-ingestion-actions"><button type="button" class="store-outline-btn" data-ingestion-cancel>لغو انتخاب</button><button type="button" class="store-primary-btn" data-ingestion-confirm disabled>بررسی امن فایل</button></div>
            </div>
          </div>
        </section>
        <small class="product-help">فایل ابتدا در قرنطینه خصوصی بررسی می‌شود. فقط پس از مشاهده گزارش و تأیید شما به فهرست فایل‌های محصول منتقل خواهد شد.</small>
      </div>
      <div class="store-panel product-files-panel">
        <h2>پیش‌نمایش عمومی محصول</h2><p>تصاویر یا صفحات نمونه برای آشنایی خریدار؛ فایل‌ها پیش از ذخیره اسکن می‌شوند. برای همراهی صوتی، روی هر پیش‌نمایش فایل صوتی ازپیش‌ساخته و JSON زمان‌بندی کلمات همان بخش را ثبت کنید.</p>
        <div class="store-preview-grid">@forelse($product->previews as $preview)<div>@if($preview->kind==='pdf')<div class="store-preview-pdf">PDF · {{ $preview->page_number }}@if($preview->included_page_count) · نمونه {{ $preview->included_page_count }} از {{ $preview->source_page_count }} صفحه@endif</div>@else<img src="{{ route('store.preview',$preview) }}" alt="" loading="lazy">@endif
@if($preview->access_level === 'sample')
  <form method="post" action="{{ route('admin.store.ai-supervisor.previews.review',[$product,$preview]) }}" class="product-file-upload">@csrf<button type="submit" class="store-outline-btn" @disabled(!data_get($product->metadata,'ai_supervisor.enabled',false) || !config('services.product_supervisor.url') || !config('services.product_supervisor.token'))>تحلیل هوشمند نمونه</button></form>
  @if(!empty($assetReviews['preview:'.$preview->id]))
    @include('admin.store.partials.asset-review', ['assetReview' => $assetReviews['preview:'.$preview->id], 'label' => 'گزارش ناظر نمونه'])
  @endif
@endif
<form method="post" action="{{ route('admin.store.previews.delete',[$product,$preview]) }}">@csrf @method('DELETE')<button class="product-danger" type="submit">حذف</button></form><form method="post" action="{{ route('admin.store.previews.audio.upload',[$product,$preview]) }}" enctype="multipart/form-data" class="product-file-upload" style="margin-top:8px">@csrf<label>صوت همراهی (MP3/M4A/WAV/OGG)<input type="file" name="audio" accept=".mp3,.m4a,.wav,.ogg,.webm" required></label><label>فایل زمان‌بندی JSON<input type="file" name="timings" accept=".json,.txt,application/json" required></label><small class="product-help">{{ $preview->audio_path ? 'برای این بخش صوت ثبت شده است؛ بارگذاری مجدد جایگزین می‌کند.' : 'هر ردیف JSON شامل text، start، end و page اختیاری است.' }}</small><button type="submit" class="store-outline-btn">ثبت صوت و زمان‌بندی</button></form></div>@empty<div class="course-empty">هنوز پیش‌نمایشی اضافه نشده است.</div>@endforelse</div>
<form method="post" action="{{ route('admin.store.previews.upload',$product) }}" enctype="multipart/form-data" class="product-file-upload" data-upload-form>@csrf
          <input type="file" name="preview" accept=".jpg,.jpeg,.png,.webp,.gif,.pdf,.docx,.xlsx" required>
          <small class="product-selected-file" data-file-name>فایلی انتخاب نشده است.</small>
          <label>سطح دسترسی<select name="access_level"><option value="sample">نمونه محدود</option><option value="full">محتوای کامل (فقط خواندنی)</option></select></label>
          <input type="number" name="page_number" min="1" max="500" placeholder="شماره بخش">
          <button type="submit" class="store-outline-btn">آماده‌سازی و افزودن پیش‌نمایش</button>
          <small class="product-help">در حالت نمونه، PDF و Word هنگام بارگذاری به نسخه‌ای مستقل با حداکثر {{ max(1, min(50, (int) ($product->preview_pages ?: 3))) }} صفحه تبدیل می‌شوند؛ Excel فقط برگهٔ قابل‌مشاهدهٔ اول و ۵۰ ردیف نخست را نگه می‌دارد. برای دسترسی کامل، فایل اصلی را با سطح «محتوای کامل» ثبت کنید.</small>
        </form>
      </div>
    @endif

    <div class="store-panel product-category-panel"><h2>مدیریت سریع دسته‌بندی</h2><p class="product-inline-feedback" data-inline-feedback role="status" aria-live="polite"></p><form method="post" action="{{ route('admin.store.categories.store') }}" data-inline-create="category">@csrf<input name="name" required maxlength="160" placeholder="نام دسته جدید"><input name="slug" maxlength="180" placeholder="نشانی (اختیاری)"><button type="submit" class="store-outline-btn">افزودن دسته</button></form></div>
    <div class="store-panel product-category-panel product-tag-panel"><h2>مدیریت سریع برچسب‌ها</h2><p class="product-inline-feedback" data-inline-feedback role="status" aria-live="polite"></p><form method="post" action="{{ route('admin.store.tags.store') }}" data-inline-create="tag">@csrf<input name="name" required maxlength="100" placeholder="نام برچسب جدید"><input name="slug" maxlength="120" placeholder="نشانی (اختیاری)"><button type="submit" class="store-outline-btn">افزودن برچسب</button></form><small class="product-help">پس از ذخیره، برچسب در فهرست برچسب‌های قابل انتخاب محصول قرار می‌گیرد.</small></div>
  </div>
</section>
@endsection
@push('scripts')
<script src="{{ asset('js/product-ingestion.js') }}" defer data-product-editor-asset></script>
<script src="{{ asset('js/admin-store-product-wizard.js') }}" defer data-product-editor-asset></script>
@if($isEdit)<script src="{{ asset('js/admin-store-product-ai.js') }}" defer data-product-editor-asset></script>@endif
@endpush
@push('styles')
<style>
.product-ai-content{display:grid;gap:14px;padding:18px;border:1px solid #d7e4f4;border-radius:16px;background:linear-gradient(145deg,#f6faff,#fff)}
.product-ai-content-head{display:flex;align-items:center;justify-content:space-between;gap:16px}
.product-ai-content-head>div{min-width:0}.product-ai-content-head>div>span{font-size:.66rem;font-weight:900;color:#3474c7}.product-ai-content-head h3{margin:4px 0;font-size:.95rem;color:#263f5f}.product-ai-content-head p{margin:0;font-size:.7rem;line-height:1.8;color:#71839b}
.product-ai-content-status{padding:10px 12px;border-radius:10px;font-size:.7rem;line-height:1.8}.product-ai-content-status.is-ready{background:#edf8f1;color:#246b43}.product-ai-content-status.is-pending{background:#fff7e9;color:#875d1d}
.product-ai-content-options{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.product-ai-content-options .product-field-wide{grid-column:1/-1}
.product-ai-content-foot{font-size:.65rem;line-height:1.8;color:#74849a}
.product-ai-content-modal{position:fixed;inset:0;z-index:10001;display:grid;place-items:center;padding:16px;background:rgba(12,24,42,.62);backdrop-filter:blur(7px)}
.product-ai-content-modal[hidden]{display:none}.product-ai-content-dialog{width:min(900px,100%);max-height:90vh;overflow:auto;padding:20px;border:1px solid #dce7f4;border-radius:18px;background:#fff;box-shadow:0 24px 70px rgba(0,0,0,.25)}
.product-ai-content-dialog-head{display:flex;align-items:center;justify-content:space-between;gap:12px}.product-ai-content-dialog-head span{font-size:.65rem;color:#3474c7;font-weight:900}.product-ai-content-dialog-head h3{margin:3px 0;font-size:1rem}.product-ai-content-dialog-head button{width:34px;height:34px;border:0;border-radius:9px;background:#f1f4f8;font-size:1.3rem;cursor:pointer}
.product-ai-content-evidence{margin:12px 0;padding:10px 12px;border-radius:10px;background:#f2f7fd;color:#526b88;font-size:.68rem;line-height:1.8}
.product-ai-content-preview-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.product-ai-content-preview-grid .product-field-wide{grid-column:1/-1}
.product-ai-content-field-title{display:flex;align-items:center;gap:7px;font-size:.72rem;font-weight:800}.product-ai-content-field-title input,.product-ai-content-suggestions input[type=checkbox]{accent-color:#2868c8}
.product-ai-content-suggestions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-top:14px}.product-ai-content-suggestions>div{padding:12px;border:1px solid #e3eaf3;border-radius:11px}.product-ai-content-suggestions strong{font-size:.72rem;color:#405875}.product-ai-content-suggestions p,.product-ai-content-suggestions li{font-size:.68rem;line-height:1.8;color:#64758c}.product-ai-content-suggestions ul{margin:7px 0 0;padding-right:18px}
.product-ai-content-tag-list{display:flex;flex-wrap:wrap;gap:7px;margin-top:8px}.product-ai-content-tag-list label{display:flex;align-items:center;gap:5px;padding:6px 9px;border:1px solid #e3eaf3;border-radius:99px;font-size:.66rem;color:#4b607c}
.product-ai-content-overwrite{display:flex;align-items:center;gap:8px;margin:14px 0;font-size:.7rem;color:#4c617c}.product-ai-content-overwrite input{accent-color:#2868c8}
.product-ai-content-actions{display:flex;gap:9px;flex-wrap:wrap}.product-ai-content-actions button{font:inherit;font-size:.72rem}
@media(max-width:700px){.product-ai-content-head{align-items:stretch;flex-direction:column}.product-ai-content-head button{width:100%}.product-ai-content-options,.product-ai-content-preview-grid,.product-ai-content-suggestions{grid-template-columns:1fr}.product-ai-content-options .product-field-wide,.product-ai-content-preview-grid .product-field-wide{grid-column:auto}.product-ai-content-dialog{padding:14px}}

.product-ingestion{display:grid;gap:10px;margin-top:14px}
.product-ingestion-dropzone{min-height:178px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;padding:24px;border:2px dashed #9db7d8;border-radius:18px;background:linear-gradient(145deg,#f7faff,#fff);text-align:center;cursor:pointer;transition:border-color .2s,background .2s,transform .2s}
.product-ingestion-dropzone:hover,.product-ingestion-dropzone:focus-visible{border-color:#3476cf;background:#f0f6ff;outline:none}
.product-ingestion-dropzone.is-dragging{border-color:#2868c8;background:#eaf3ff;transform:scale(.995)}
.product-ingestion-icon{width:48px;height:48px;display:grid;place-items:center;border-radius:15px;background:#e8f1ff;color:#2868c8;font-size:1.25rem}
.product-ingestion-dropzone strong{font-size:.86rem;color:var(--st-ink)}
.product-ingestion-dropzone>span:not(.product-ingestion-icon){font-size:.72rem;color:var(--st-muted)}
.product-ingestion-dropzone small,.product-ingestion-primary{font-size:.66rem;color:var(--st-muted)}
.product-ingestion-primary{display:flex;align-items:center;gap:7px}
.product-ingestion-global-drop{position:fixed;inset:14px;z-index:9998;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:12px;border:3px dashed #3476cf;border-radius:24px;background:rgba(237,245,255,.96);color:#245da7;box-shadow:0 20px 80px rgba(17,48,91,.22);pointer-events:none;animation:ingestionFadeIn .16s ease-out}
.product-ingestion-global-drop[hidden],.product-ingestion-modal[hidden]{display:none}
.product-ingestion-global-drop>span{font-size:3rem}.product-ingestion-global-drop b{font-size:1.1rem}.product-ingestion-global-drop small{font-size:.78rem}
.product-ingestion-modal{position:fixed;inset:0;z-index:9999;display:grid;place-items:center;padding:18px;background:rgba(12,24,42,.58);backdrop-filter:blur(8px);animation:ingestionFadeIn .18s ease-out}
.product-ingestion-dialog{width:min(760px,100%);max-height:min(88vh,900px);overflow:auto;padding:22px;border:1px solid #dce7f4;border-radius:22px;background:#fff;box-shadow:0 28px 90px rgba(0,0,0,.25);animation:ingestionDialogIn .22s cubic-bezier(.2,.8,.2,1)}
.product-ingestion-modal-head{display:flex;align-items:center;gap:13px}.product-ingestion-modal-head>div{flex:1;min-width:0}.product-ingestion-modal-head small{color:#3474c7;font-size:.66rem;font-weight:900}.product-ingestion-modal-head h3{margin:3px 0;font-size:1rem}.product-ingestion-modal-head p{margin:0;color:var(--st-muted);font-size:.72rem;overflow-wrap:anywhere}.product-ingestion-modal-head>button{border:0;background:#f1f4f8;border-radius:10px;width:34px;height:34px;font-size:1.35rem;cursor:pointer}
.product-ingestion-timeline{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;margin:22px 0 16px}
.product-ingestion-timeline>div{display:flex;align-items:center;gap:7px;padding:10px 8px;border:1px solid #e5ebf2;border-radius:12px;color:#8995a4;font-size:.65rem;line-height:1.5;transition:border-color .2s,background .2s,transform .2s}
.product-ingestion-timeline i{width:24px;height:24px;flex:0 0 24px;display:grid;place-items:center;border-radius:50%;background:#edf1f5;font-style:normal;font-weight:900}
.product-ingestion-timeline .is-active{border-color:#8eb2e7;background:#f3f8ff;color:#245da7;transform:translateY(-2px)}.product-ingestion-timeline .is-active i{background:#dceaff;color:#245da7;animation:ingestionPulse 1s infinite}
.product-ingestion-timeline .is-done{border-color:#cde8d8;color:#287449}.product-ingestion-timeline .is-done i{background:#e5f6eb;color:#287449}
.product-ingestion-progress{display:grid;gap:7px;margin:12px 0}.product-ingestion-progress[hidden]{display:none}.product-ingestion-progress>div{height:8px;overflow:hidden;border-radius:99px;background:#e8eef7}.product-ingestion-progress>div span{display:block;width:0;height:100%;border-radius:99px;background:linear-gradient(90deg,#3478d0,#27a477);transition:width .18s}.product-ingestion-progress small{font-size:.66rem;color:var(--st-muted)}
@media(max-width:700px){.product-ingestion-timeline{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(prefers-reduced-motion:reduce){.product-ingestion-timeline .is-active i{animation:none}.product-ingestion-progress>div span{transition:none}}
.product-ingestion-report{padding:15px;border:1px solid #e5ebf2;border-radius:14px;background:#fbfcfe;font-size:.76rem;line-height:1.9}.product-ingestion-report h4{margin:0 0 10px;font-size:.8rem}.product-ingestion-report p{margin:5px 0}.product-ingestion-processing-result{margin-top:12px;padding:12px;border:1px solid #cde8d8;border-radius:12px;background:#f2fbf5;color:#287449}.product-ingestion-processing-result strong{font-size:.75rem}.product-ingestion-processing-result p{font-size:.68rem;color:#4e755e}.product-ingestion-report-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}.product-ingestion-report-grid>div{padding:9px;border-radius:10px;background:#fff;border:1px solid #e8edf3}.product-ingestion-report-grid small{display:block;color:var(--st-muted);font-size:.62rem}.product-ingestion-report-grid b{font-size:.76rem;overflow-wrap:anywhere}.product-ingestion-archive{max-height:170px;overflow:auto;margin:10px 0 0;padding:9px 28px 9px 9px;border:1px solid #e8edf3;border-radius:10px;background:#fff}.product-ingestion-archive li{font-size:.68rem;overflow-wrap:anywhere}.product-ingestion-warning{padding:9px 11px;margin-top:9px;border-radius:10px;background:#fff6e8;color:#8b5b16;font-size:.68rem}.product-ingestion-info{padding:9px 11px;margin-top:9px;border-radius:10px;background:#eef5fc;color:#496784;font-size:.68rem}
.product-ingestion-security-note{margin:12px 0;color:var(--st-muted);font-size:.64rem;line-height:1.9}.product-ingestion-actions{display:flex;justify-content:flex-end;gap:9px;padding-top:12px;border-top:1px solid #edf0f4}.product-ingestion-actions button{min-height:42px}.product-ingestion-queue{display:grid;gap:7px}.product-ingestion-queue:empty{display:none}.product-ingestion-queue>div{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:9px 12px;border:1px solid var(--st-line);border-radius:10px;font-size:.68rem}.product-ingestion-queue button{flex:0 0 auto;border:0;border-radius:8px;padding:6px 9px;background:#eef3fa;color:#405875;font:inherit;font-size:.63rem;cursor:pointer}.product-ingestion-queue button:hover{background:#e2ebf7}.product-ingestion-queue .product-ingestion-queue-error{border-color:#f0d6bd;background:#fffaf4;color:#8b5b16}
.product-ingestion-folder-action{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.product-ingestion-folder-action small{font-size:.66rem;color:var(--st-muted)}
.product-ingestion-selected{display:grid;gap:7px;margin:12px 0}.product-ingestion-selected:empty{display:none}.product-ingestion-selected>div{display:grid;grid-template-columns:1fr auto;gap:4px 12px;padding:10px 12px;border:1px solid #e5ebf2;border-radius:11px;background:#fff}.product-ingestion-selected strong{font-size:.72rem;overflow-wrap:anywhere}.product-ingestion-selected small{font-size:.64rem;color:var(--st-muted)}.product-ingestion-selected button{grid-column:2;grid-row:1/3;align-self:center;border:0;border-radius:8px;padding:7px 9px;background:#f1f4f8;color:#526780;font:inherit;font-size:.63rem}
.product-ingestion-archive-list{display:grid;gap:6px;max-height:260px;overflow:auto;margin-top:10px}.product-ingestion-archive-item{display:grid;grid-template-columns:minmax(0,1fr) auto auto;align-items:center;gap:8px;width:100%;padding:10px 12px;border:1px solid #e6edf5;border-radius:10px;background:#fff;text-align:right;color:var(--st-ink);font:inherit;cursor:pointer}.product-ingestion-archive-item:hover,.product-ingestion-archive-item[aria-expanded=true]{border-color:#9bb9e7;background:#f5f9ff}.product-ingestion-archive-item strong{font-size:.68rem;overflow-wrap:anywhere}.product-ingestion-archive-item small{font-size:.62rem;color:var(--st-muted)}.product-ingestion-archive-detail{padding:11px;border:1px solid #dce7f4;border-radius:10px;background:#f7faff;font-size:.67rem;line-height:1.9}.product-ingestion-archive-detail dl{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin:0}.product-ingestion-archive-detail dl div{padding:7px;background:#fff;border-radius:8px}.product-ingestion-archive-detail dt{font-size:.6rem;color:var(--st-muted)}.product-ingestion-archive-detail dd{margin:2px 0 0;font-weight:800;overflow-wrap:anywhere}
@keyframes ingestionFadeIn{from{opacity:0}to{opacity:1}}@keyframes ingestionDialogIn{from{opacity:0;transform:translateY(12px) scale(.985)}to{opacity:1;transform:translateY(0) scale(1)}}@keyframes ingestionPulse{50%{box-shadow:0 0 0 5px rgba(52,116,199,.12)}}
@media(max-width:680px){.product-ingestion-dialog{padding:15px;border-radius:17px}.product-ingestion-timeline{grid-template-columns:repeat(2,minmax(0,1fr))}.product-ingestion-report-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.product-ingestion-actions{flex-direction:column-reverse}.product-ingestion-actions button{width:100%}}

<link rel="stylesheet" href="/css/store.css?v=20261107product1">



.product-readiness{margin:0 0 16px;padding:18px}
.product-readiness-head{display:flex;align-items:center;justify-content:space-between;gap:12px}
.product-readiness-head span{font-size:.66rem;color:var(--st-blue);font-weight:900}
.product-readiness-head h2{font-size:.92rem;margin:4px 0 0}
.product-readiness-head>strong{padding:7px 11px;border-radius:99px;font-size:.68rem}
.product-readiness .is-ready{color:#18764a}.product-readiness .is-pending{color:#a45a12}
.product-readiness-head>strong.is-ready{background:#eaf7ef}.product-readiness-head>strong.is-pending{background:#fff4e7}
.product-readiness-list{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;margin-top:14px}
.product-readiness-list>div{display:grid;grid-template-columns:auto 1fr;align-items:center;gap:5px 8px;padding:10px;border:1px solid var(--st-line);border-radius:11px;background:#fbfcfe}
.product-readiness-list i{grid-row:span 2;font-size:.9rem}
.product-readiness-list span{font-size:.69rem;font-weight:800;color:var(--st-ink)}
.product-readiness-list small{font-size:.62rem;color:var(--st-muted)}
.product-readiness>p{margin:12px 0 0;color:var(--st-muted);font-size:.65rem}
@media(max-width:760px){.product-readiness-list{grid-template-columns:repeat(2,minmax(0,1fr))}.product-readiness{padding:14px}}

.product-workflow{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:10px;margin:0 0 16px}.product-workflow.has-media,.product-workflow.has-upload{grid-template-columns:repeat(6,minmax(0,1fr))}
.product-workflow a{display:grid;grid-template-columns:34px 1fr;grid-template-rows:auto auto;align-items:center;gap:2px 10px;padding:13px;border:1px solid var(--st-line);border-radius:14px;background:#fff;color:var(--st-ink);text-decoration:none;transition:border-color .18s,box-shadow .18s}
.product-workflow a:hover,.product-workflow a:focus-visible{border-color:#9bb9e7;box-shadow:0 5px 18px rgba(35,91,170,.08);outline:none}
.product-workflow a>span{grid-row:span 2;width:34px;height:34px;display:grid;place-items:center;border-radius:10px;background:#edf4ff;color:#2868c8;font-weight:900}
.product-workflow b{font-size:.75rem}.product-workflow small{font-size:.64rem;color:var(--st-muted)}
.product-editor-subhead{grid-column:1/-1;display:grid;gap:3px;padding:12px 14px;margin-top:4px;border:1px solid #e5edf7;border-radius:12px;background:linear-gradient(100deg,#f7faff,#fff)}
.product-editor-subhead span{color:var(--st-blue);font-size:.65rem;font-weight:900}
.product-editor-subhead strong{font-size:.83rem;color:var(--st-ink)}
.product-editor-subhead small{font-size:.66rem;color:var(--st-muted)}
.product-draft-note{display:flex;align-items:center;gap:11px;padding:12px;border:1px solid #dce9fa;border-radius:11px;background:#f5f9ff;color:#2868c8}
.product-draft-note>i{font-size:1.1rem}.product-draft-note span{display:grid;gap:4px}.product-draft-note b{font-size:.74rem}.product-draft-note small{font-size:.66rem;color:#637a99;line-height:1.8}
.product-price-preview{color:#2868c8!important;font-weight:800!important}
.product-selected-file{flex:1 1 100%;color:var(--st-muted);font-size:.67rem}
.product-editor-form input:focus-visible,.product-editor-form select:focus-visible,.product-editor-form textarea:focus-visible{outline:3px solid rgba(44,105,204,.14);border-color:#83a9e5}
.product-editor-form [aria-invalid=true]{border-color:#c84b4b!important;background:#fffafa!important}
.product-editor-actions{position:sticky;bottom:12px;z-index:5;padding:12px;border:1px solid #dfe8f4;border-radius:14px;background:rgba(255,255,255,.94);backdrop-filter:blur(12px);box-shadow:0 8px 28px rgba(15,35,70,.1)}
.product-editor-actions button{min-height:44px}
@media(max-width:760px){.product-workflow,.product-workflow.has-media{grid-template-columns:repeat(2,minmax(0,1fr));gap:7px}.product-workflow a{padding:10px}.product-editor-actions{bottom:6px}.product-editor-actions button{width:100%}}
@media(max-width:420px){.product-workflow a{grid-template-columns:29px 1fr;gap:2px 7px}.product-workflow a>span{width:29px;height:29px}}


.product-ai-supervisor{overflow:hidden;border:1px solid #d8e5f5;border-radius:17px;background:linear-gradient(145deg,#f8fbff,#fff);box-shadow:0 8px 24px rgba(25,64,118,.055)}
.product-ai-supervisor-head{display:flex;align-items:center;gap:13px;padding:18px;border-bottom:1px solid #e5edf7;background:linear-gradient(110deg,#edf5ff,#fbfdff)}
.product-ai-mark{width:44px;height:44px;flex:0 0 44px;display:grid;place-items:center;border-radius:14px;background:#e0edff;color:#2868c8;font-size:1.1rem}
.product-ai-supervisor-head>div:nth-child(2){flex:1;min-width:0}
.product-ai-supervisor-head>div:nth-child(2)>span{color:#3474c7;font-size:.66rem;font-weight:900}
.product-ai-supervisor-head h2{margin:3px 0;font-size:1rem;color:#213b5d}
.product-ai-supervisor-head p{margin:0;color:#71839b;font-size:.7rem;line-height:1.8}
.product-ai-switch{display:flex;align-items:center;gap:8px;white-space:nowrap;color:#38516f;font-size:.7rem;cursor:pointer}
.product-ai-switch input{width:18px;height:18px;accent-color:#2868c8}
.product-ai-supervisor-body{display:grid;gap:17px;padding:18px}
.product-ai-notice{display:flex;align-items:flex-start;gap:10px;padding:12px;border:1px solid #dce8f8;border-radius:12px;background:#f5f9ff;color:#3775c5}
.product-ai-notice>span{display:grid;gap:3px}
.product-ai-notice b{color:#355477;font-size:.72rem}
.product-ai-notice small{color:#7589a3;font-size:.66rem;line-height:1.8}
.product-ai-checks-title{display:grid;gap:4px}
.product-ai-checks-title strong{font-size:.78rem;color:#344c69}
.product-ai-checks-title small{font-size:.66rem;color:#8291a5}
.product-ai-checks{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:9px}
.product-ai-checks label{display:flex;align-items:center;gap:8px;padding:11px;border:1px solid #e3eaf3;border-radius:10px;background:#fff;color:#4b607c;font-size:.7rem;cursor:pointer}
.product-ai-checks input{width:16px;height:16px;flex:0 0 16px;accent-color:#2868c8}
.product-ai-footer{display:flex;align-items:center;gap:8px;color:#788ba3;font-size:.65rem}
.product-ai-runtime{display:grid;gap:12px;padding:14px;border:1px solid #d9e6f5;border-radius:13px;background:#fff}
.product-ai-runtime-head{display:flex;align-items:center;justify-content:space-between;gap:14px}
.product-ai-runtime-head>div{display:grid;gap:4px}
.product-ai-runtime-head>div>span{font-size:.64rem;color:#3474c7;font-weight:900}
.product-ai-runtime-head>div>strong{font-size:.82rem;color:#29435f}
.product-ai-runtime-head>div>small,.product-ai-result-meta{font-size:.64rem;line-height:1.8;color:#7b8ba0}
.product-ai-runtime-head form{margin:0;flex:0 0 auto}
.product-ai-runtime-head button{white-space:nowrap}
.product-ai-no-result{margin:0;color:#71839b;font-size:.69rem;line-height:1.9}
.product-ai-result{display:grid;gap:10px;padding-top:12px;border-top:1px solid #e7edf5}
.product-ai-result-top{display:flex;align-items:center;justify-content:space-between;gap:10px}
.product-ai-result-top strong{font-size:.72rem;padding:6px 10px;border-radius:8px;background:#f2f6fb}
.product-ai-result-top .verdict-approved{color:#18764a;background:#eaf7ef}
.product-ai-result-top .verdict-needs_changes{color:#9a5b0b;background:#fff4e7}
.product-ai-result-top .verdict-blocked{color:#a52d2d;background:#fff0f0}
.product-ai-result-top span{font-size:.68rem;color:#506782;font-weight:800}
.product-ai-result>p{margin:0;color:#405875;font-size:.72rem;line-height:1.9}
.product-ai-findings{display:grid;gap:8px}
.product-ai-findings article{padding:10px;border:1px solid #e5ebf3;border-radius:10px;background:#fcfdff}
.product-ai-findings article>div{display:flex;justify-content:space-between;gap:8px}
.product-ai-findings b{font-size:.7rem;color:#334b68}
.product-ai-findings article>div span{font-size:.62rem;color:#71839b}
.product-ai-findings p{margin:6px 0;color:#5b6f88;font-size:.67rem;line-height:1.8}
.product-ai-findings small{font-size:.65rem;color:#3474a6;line-height:1.8}
.product-ai-findings .severity-critical{border-color:#f0caca;background:#fffafa}
.product-ai-findings .severity-warning{border-color:#f0dfc2;background:#fffdf8}
@media(max-width:600px){.product-ai-runtime-head{align-items:stretch;flex-direction:column}.product-ai-runtime-head button{width:100%}.product-ai-result-top{align-items:flex-start;flex-direction:column}}

.product-ai-footer i{color:#4a83c9}
@media(max-width:760px){.product-ai-supervisor-head{align-items:flex-start;flex-wrap:wrap}.product-ai-switch{width:100%;padding-inline-start:57px}.product-ai-checks{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:480px){.product-ai-checks{grid-template-columns:1fr}.product-ai-supervisor-head,.product-ai-supervisor-body{padding:13px}}
.product-search-preview{grid-column:1/-1;display:grid;gap:6px;padding:15px 17px;border:1px solid #dfe7f1;border-radius:13px;background:#fff;box-shadow:0 3px 12px rgba(15,35,70,.04)}
.product-search-preview>span{font-size:.64rem;font-weight:900;color:#73849b}.product-search-preview strong{font-size:.9rem;line-height:1.6;color:#1a5bb8}.product-search-preview small{font-size:.65rem;color:#18804c;direction:ltr;text-align:right;overflow-wrap:anywhere}.product-search-preview p{margin:0;font-size:.72rem;line-height:1.8;color:#66768b}.product-inline-feedback{margin:0 0 8px;color:#18764a;font-size:.7rem}.product-inline-feedback:empty{display:none}
.product-gallery-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(145px,1fr));gap:10px;margin:14px 0}
.product-gallery-item{overflow:hidden;border:1px solid var(--st-line);border-radius:12px;background:#fff}
.product-gallery-item img{display:block;width:100%;aspect-ratio:4/3;object-fit:cover;background:#f4f6fa}
.product-gallery-item>div{display:flex;align-items:center;justify-content:space-between;gap:6px;padding:8px}
.product-gallery-item small{font-size:.62rem;color:var(--st-muted);overflow-wrap:anywhere}
.product-gallery-item form{margin:0}
.product-gallery-panel{margin-top:16px}.product-file-row{flex-wrap:wrap}.product-asset-review{grid-column:1/-1;flex-basis:100%;padding:9px;border-radius:9px;background:#f5f8fc;border:1px solid #e2eaf4}.product-asset-review b{font-size:.68rem}.product-asset-review p{font-size:.68rem;line-height:1.8;margin:5px 0}.product-asset-review small{font-size:.62rem;color:var(--st-muted)}.product-asset-review-list,.product-asset-review-warnings{margin:7px 0 0;padding-right:18px;font-size:.65rem;line-height:1.7}.product-asset-review-list li{margin:4px 0}.product-asset-review-list span,.product-asset-review-list small{display:block}.product-asset-review-warnings{color:#9b5b17}

.product-discovery-links{padding-top:4px}.product-discovery-links select{min-height:118px}.product-editor{max-width:1080px}.product-editor .store-section-head p{color:var(--st-muted);font-size:.8rem;margin:5px 0}.product-editor-form{padding:24px;display:grid;gap:18px}.product-editor-heading{display:flex;justify-content:space-between;align-items:center;gap:10px;border-bottom:1px solid var(--st-line);padding-bottom:14px}.product-editor-heading span:first-child{color:var(--st-blue);font-size:.7rem;font-weight:800}.product-editor-heading h2{font-size:1.02rem;margin:4px 0 0}.product-editor-step{font-size:.7rem;color:var(--st-muted);background:#f2f6fb;border-radius:99px;padding:7px 11px}.product-editor-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.product-field{display:grid;gap:7px;font-size:.78rem;font-weight:700;color:#40536d}.product-field input,.product-field select,.product-field textarea,.product-category-panel input,.product-file-upload input[type=text],.product-file-upload input[type=number]{width:100%;min-width:0;box-sizing:border-box;padding:11px 12px;border:1px solid var(--st-line);border-radius:10px;background:#fff;color:var(--st-ink);font:inherit;font-size:.8rem}.product-field small,.product-help{font-size:.67rem;color:var(--st-muted);font-weight:400}.product-field-wide{grid-column:1/-1}.product-field-check{display:flex;align-items:center;gap:9px}.product-editor-actions{display:flex;align-items:center;gap:12px;flex-wrap:wrap}.product-editor-actions span,.product-files-panel>p{font-size:.72rem;color:var(--st-muted)}.product-next-step{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-top:16px}.product-next-step strong{font-size:.88rem}.product-next-step p{margin:5px 0 0;color:var(--st-muted);font-size:.75rem}.product-files-panel{margin-top:16px}.product-files-panel>p{margin:10px 0 14px}.product-file-list{display:grid;gap:8px;margin-bottom:16px}.product-file-row{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px;border:1px solid var(--st-line);border-radius:10px}.product-file-row>span{display:grid;grid-template-columns:auto 1fr;gap:3px 9px;align-items:center}.product-file-row>span i{grid-row:span 2;color:var(--st-blue)}.product-file-row b{font-size:.75rem}.product-file-row small{font-size:.66rem;color:var(--st-muted)}.product-danger{border:0;background:#fff1f1;color:#b72e2e;padding:7px 11px;border-radius:8px;cursor:pointer;font:inherit;font-size:.7rem}.product-file-upload,.product-category-panel form{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.product-file-upload input[type=file]{max-width:100%;font-size:.72rem}.product-file-upload label{display:flex;align-items:center;gap:6px;font-size:.72rem}.product-help{display:block;margin-top:9px}.product-category-panel{margin-top:16px}.product-category-panel h2{font-size:.9rem}.product-category-panel input{width:auto;min-width:180px}.course-empty{padding:18px;border:1px dashed var(--st-line);border-radius:10px;text-align:center;color:var(--st-muted);font-size:.75rem}@media(max-width:700px){.product-editor-form{padding:15px}.product-editor-grid{grid-template-columns:1fr}.product-field-wide{grid-column:auto}.product-next-step{align-items:flex-start;flex-direction:column}.product-file-row{align-items:flex-start}}

.product-wizard-panel{display:grid;gap:18px;padding:18px;border:1px solid var(--st-line);border-radius:16px;background:#fff}
.product-wizard-panel[hidden]{display:none!important}
.product-wizard-panel{min-width:0;scroll-margin-top:24px}
.product-workflow a[aria-disabled=true]{opacity:.48;pointer-events:none;cursor:not-allowed}
.product-workflow a.is-complete>span{background:#e8f6ee;color:#18764a}
.product-wizard-count{font-size:.72rem;color:var(--st-muted);text-align:center}
.product-wizard-actions button:disabled{opacity:.45;cursor:not-allowed}
@media(max-width:600px){.product-wizard-actions{position:sticky;bottom:8px;z-index:4;background:#fff;padding:10px;border-radius:12px;box-shadow:0 4px 18px rgba(15,35,70,.12)}
}
.product-wizard-actions{display:flex;align-items:center;justify-content:space-between;gap:10px;padding-top:14px;border-top:1px solid var(--st-line)}
.product-wizard-actions button{border:0;border-radius:10px;padding:11px 18px;font:inherit;font-size:.76rem;font-weight:800;cursor:pointer}
.product-wizard-next{background:var(--st-blue);color:#fff}.product-wizard-back{background:#eef2f7;color:#43566f}
.product-workflow a[aria-current=step]{border-color:var(--st-blue);background:#edf5ff;color:var(--st-blue)}
.product-related-auto{padding:14px;border:1px solid var(--st-line);border-radius:12px;background:#fbfcfe}
.product-related-auto>strong{font-size:.78rem}.product-related-auto>small{display:block;margin-top:8px;color:var(--st-muted);font-size:.66rem;line-height:1.8}
.product-related-auto-list{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}.product-related-auto-list span{padding:7px 10px;border:1px solid #dce7f4;border-radius:99px;background:#fff;font-size:.68rem;color:#405875}.product-related-auto-list small{margin-right:5px;color:#73849b}
.product-upload-next-step{display:grid;gap:12px;margin-top:16px;padding:20px;border:1px solid #dce7f4;border-radius:16px;background:linear-gradient(145deg,#f7faff,#fff)}.product-upload-next-step p,.product-upload-next-step li{font-size:.74rem;line-height:1.9;color:#526780}.product-upload-next-step ul{margin:0;padding-right:20px}.product-upload-next-step button{justify-self:start;min-height:44px}
.product-wizard-progress{display:grid;gap:4px;padding:12px 15px;border:1px solid #dce7f4;border-radius:12px;background:#f6f9fd;color:#405875}
.product-wizard-progress strong{font-size:.76rem}.product-wizard-progress span{font-size:.66rem;color:var(--st-muted)}
@media(max-width:650px){.product-wizard-panel{padding:13px}.product-wizard-actions button{flex:1}.product-workflow{overflow-x:auto}}
</style>
@endpush

@push('scripts')
<script data-product-editor-script>
(() => {
  const form = document.getElementById('productEditorForm');
  if (!form) return;
  const typeSelect = form.querySelector('[data-product-type]');
  const deliveryPolicyField = form.querySelector('[data-download-policy-field]');
  const deliveryPolicySelect = form.querySelector('[data-download-policy]');
  const syncDeliveryPolicy = () => {
    if (!deliveryPolicyField || !deliveryPolicySelect) return;
    const isDigitalFile = typeSelect?.value === 'digital_file';
    deliveryPolicyField.hidden = !isDigitalFile;
    deliveryPolicySelect.disabled = !isDigitalFile;
  };
  const uploadStep = document.querySelector('[data-product-upload-step]');
  const uploadNav = document.querySelector('[data-product-upload-nav]');
  const syncUploadStep = () => {
    const isDigitalFile = typeSelect?.value === 'digital_file';
    if (uploadStep) uploadStep.hidden = !isDigitalFile;
    if (uploadNav) uploadNav.hidden = !isDigitalFile;
  };
  typeSelect?.addEventListener('change', syncDeliveryPolicy);
  typeSelect?.addEventListener('change', syncUploadStep);
  syncDeliveryPolicy();
  syncUploadStep();

  const price = form.querySelector('[name="price_rials"]');
  const pricePreview = form.querySelector('[data-price-preview]');
  const updatePrice = () => {
    if (!pricePreview || !price) return;
    const raw = Number(price.value || 0);
    const toman = Math.floor(raw / 10);
    const formatter = new Intl.NumberFormat('fa-IR');
    let label = 'معادل ' + formatter.format(toman) + ' تومان';
    const compare = Number(form.querySelector('[name="compare_at_price_rials"]')?.value || 0);
    if (compare > raw && raw >= 0) {
      const saving = Math.floor((compare - raw) / 10);
      const percent = Math.round(((compare - raw) / compare) * 100);
      label += ' · ' + formatter.format(percent) + '٪ تخفیف · ' + formatter.format(saving) + ' تومان صرفه‌جویی';
    }
    pricePreview.textContent = label;
  };
  price?.addEventListener('input', updatePrice);
  form.querySelector('[name="compare_at_price_rials"]')?.addEventListener('input', updatePrice);
  updatePrice();

  document.querySelectorAll('input[type="file"]').forEach(input => {
    input.addEventListener('change', () => {
      const output = input.closest('form')?.querySelector('[data-file-name]');
      if (!output) return;
      const file = input.files?.[0];
      output.textContent = file
        ? file.name + ' · ' + new Intl.NumberFormat('fa-IR').format(Math.ceil(file.size / 1024)) + ' کیلوبایت'
        : 'فایلی انتخاب نشده است.';
    });
  });

  const bindPreview = (selector, outputSelector, fallback) => {
    const input = form.querySelector(selector);
    const output = document.querySelector(outputSelector);
    if (!input || !output) return;
    const render = () => { output.textContent = input.value.trim() || fallback; };
    input.addEventListener('input', render);
    render();
  };
  const titleInput = form.querySelector('[data-product-title]');
  const seoTitleInput = form.querySelector('[data-seo-title]');
  const seoTitleOutput = document.querySelector('[data-seo-preview-title]');
  bindPreview('[data-seo-title]', '[data-seo-preview-title]', titleInput?.value || 'عنوان محصول شما');
  if (titleInput && seoTitleInput && seoTitleOutput) {
    titleInput.addEventListener('input', () => {
      if (!seoTitleInput.value.trim()) seoTitleOutput.textContent = titleInput.value.trim() || 'عنوان محصول شما';
    });
  }
  const shortDescriptionInput = form.querySelector('[data-product-short-description]');
  bindPreview('[data-seo-description]', '[data-seo-preview-description]', shortDescriptionInput?.value || 'توضیحات محصول شما در این قسمت نمایش داده می‌شود.');
  const slugInput = form.querySelector('[data-product-slug]');
  const slugOutput = document.querySelector('[data-seo-preview-url]');
  if (slugInput && slugOutput) {
    const renderSlug = () => { slugOutput.textContent = window.location.origin + '/store/product/' + (slugInput.value.trim() || 'product-url'); };
    slugInput.addEventListener('input', renderSlug);
    renderSlug();
  }
  const shortDescription = form.querySelector('[data-product-short-description]');
  const seoDescription = form.querySelector('[data-seo-description]');
  if (shortDescription && seoDescription) shortDescription.addEventListener('input', () => {
    if (!seoDescription.value.trim()) { const output = document.querySelector('[data-seo-preview-description]'); if (output) output.textContent = shortDescription.value.trim() || 'توضیحات محصول شما در این قسمت نمایش داده می‌شود.'; }
  });
  document.querySelectorAll('[data-inline-create]').forEach(inlineForm => {
    inlineForm.addEventListener('submit', async event => {
      event.preventDefault();
      const button = inlineForm.querySelector('button[type="submit"]');
      const feedback = inlineForm.closest('.product-category-panel')?.querySelector('[data-inline-feedback]');
      if (button?.disabled) return;
      if (button) { button.disabled = true; button.dataset.originalText = button.textContent; button.textContent = 'در حال ثبت…'; }
      if (feedback) feedback.textContent = '';
      try {
        const response = await fetch(inlineForm.action, {method:'POST',body:new FormData(inlineForm),headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}});
        const payload = await response.json();
        if (!response.ok) throw new Error(payload.message || Object.values(payload.errors || {}).flat()[0] || 'ثبت مورد جدید انجام نشد.');
        const kind = inlineForm.dataset.inlineCreate;
        const select = kind === 'category' ? form.querySelector('[name="category_id"]') : form.querySelector('[name="tag_ids[]"]');
        if (select) { const option = new Option(payload.name,payload.id,true,true); select.add(option); option.selected = true; }
        if (feedback) feedback.textContent = kind === 'category' ? 'دسته ساخته و برای همین محصول انتخاب شد.' : 'برچسب ساخته و به همین محصول اختصاص یافت.';
        inlineForm.reset();
      } catch (error) { if (feedback) feedback.textContent = error.message || 'خطا در ارتباط با سرور.'; }
      finally { if (button) { button.disabled = false; button.textContent = button.dataset.originalText || 'ثبت'; } }
    });
  });

  // Progressive product wizard: only one validated section is visible at a time.
  const editorRoot = form.closest('.product-editor');
  const workflow = editorRoot?.querySelector('.product-workflow');
  const markerIds = ['product-identity','product-pricing','product-content','product-upload-step','product-discovery','product-media','product-ai-supervisor'];
  const markers = markerIds.map(id => document.getElementById(id)).filter(node => node && form.contains(node));
  const orderedMarkers = markers.slice().sort((a,b) => a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1);
  const panels = [];
  orderedMarkers.forEach((marker,index) => {
    const panel = document.createElement('section');
    panel.className = 'product-wizard-panel';
    panel.dataset.wizardPanel = String(index);
    panel.setAttribute('aria-label', marker.textContent.trim().replace(/\\s+/g,' '));
    marker.parentNode.insertBefore(panel,marker);
    let node = marker;
    while (node) {
      const next = node.nextElementSibling;
      if (next && orderedMarkers.includes(next)) break;
      panel.appendChild(node);
      node = next;
    }
    panels.push(panel);
  });
  if (panels.length > 1) {
    const panelById = new Map(orderedMarkers.map((marker,index) => [marker.id,panels[index]]));
    const intendedOrder = ['product-identity','product-pricing','product-content',
      ...(panelById.has('product-upload-step') ? ['product-upload-step','product-discovery'] :
        panelById.has('product-media') ? ['product-media','product-discovery'] : ['product-discovery']),
      ...(panelById.has('product-upload-step') && panelById.has('product-media') ? ['product-media'] : []),
      'product-ai-supervisor'];
    const sequence = intendedOrder.map(id => panelById.get(id)).filter(Boolean);
    sequence.forEach(panel => form.appendChild(panel));
    const navItems = workflow ? Array.from(workflow.querySelectorAll('a')) : [];
    const sequenceIds = intendedOrder.filter(id => panelById.has(id));
    const seenNavTargets = new Set();
    navItems.forEach(link => {
      const target = (link.getAttribute('href') || '').slice(1);
      const stepIndex = sequenceIds.indexOf(target);
      if (stepIndex < 0 || seenNavTargets.has(target)) { link.hidden = true; return; }
      seenNavTargets.add(target);
      link.dataset.wizardStep = String(stepIndex);
      link.removeAttribute('href');
      link.setAttribute('role','tab');
      link.setAttribute('aria-controls',sequence[stepIndex].id || (sequence[stepIndex].id = 'product-wizard-panel-'+stepIndex));
      link.setAttribute('aria-selected','false');
      link.setAttribute('tabindex','-1');
    });
    let current = 0;
    const actions = document.createElement('div');
    actions.className = 'product-wizard-actions';
    actions.innerHTML = '<button type="button" class="product-wizard-back" data-wizard-back>مرحله قبل</button><span class="product-wizard-count" aria-live="polite"></span><button type="button" class="product-wizard-next" data-wizard-next>مرحله بعد</button>';
    sequence[sequence.length-1].appendChild(actions);
    const back = actions.querySelector('[data-wizard-back]');
    const next = actions.querySelector('[data-wizard-next]');
    const count = actions.querySelector('.product-wizard-count');
    const render = () => {
      sequence.forEach((panel,index) => {
        panel.hidden = index !== current;
        panel.setAttribute('aria-hidden',index === current ? 'false' : 'true');
      });
      navItems.forEach(link => {
        const index = Number(link.dataset.wizardStep);
        if (!Number.isInteger(index)) return;
        const active = index === current, complete = index < current;
        link.setAttribute('aria-current',active ? 'step' : 'false');
        link.setAttribute('aria-selected',active ? 'true' : 'false');
        link.setAttribute('aria-disabled',index > current ? 'true' : 'false');
        link.tabIndex = index <= current ? 0 : -1;
        link.classList.toggle('is-complete',complete);
        const badge = link.querySelector('span');
        if (badge) badge.textContent = complete ? '✓' : String(index+1);
      });
      back.disabled = current === 0;
      next.textContent = current === sequence.length-1 ? 'ذخیره محصول' : 'مرحله بعد';
      count.textContent = 'مرحله '+(current+1)+' از '+sequence.length;
    };
    const validateCurrent = () => {
      for (const field of sequence[current].querySelectorAll('input,select,textarea')) {
        if (field.disabled || !field.willValidate) continue;
        if (!field.checkValidity()) { field.reportValidity(); field.focus(); return false; }
      }
      return true;
    };
    back.addEventListener('click',() => {
      if (current > 0) { current--; render(); sequence[current].scrollIntoView({behavior:'smooth',block:'start'}); }
    });
    next.addEventListener('click',() => {
      if (!validateCurrent()) return;
      if (current < sequence.length-1) {
        current++; render(); sequence[current].scrollIntoView({behavior:'smooth',block:'start'});
        sequence[current].querySelector('input:not([type=hidden]),select,textarea,button')?.focus({preventScroll:true});
        return;
      }
      form.dataset.wizardReady = '1';
      sequence.forEach(panel => panel.hidden = false);
      form.requestSubmit();
    });
    navItems.forEach(link => link.addEventListener('click',event => {
      event.preventDefault();
      const target = Number(link.dataset.wizardStep);
      if (Number.isInteger(target) && target <= current) { current = target; render(); sequence[current].scrollIntoView({behavior:'smooth',block:'start'}); }
    }));
    render();
  }

  form.addEventListener('submit', event => {
    if (form.querySelector('.product-wizard-panel') && form.dataset.wizardReady !== '1') {
      event.preventDefault();
      return;
    }
    const button = document.getElementById('productSaveButton');
    if (button?.dataset.submitting === '1') {
      event.preventDefault();
      return;
    }
    if (form.dataset.wizardReady === '1') return;
    if (!form.reportValidity()) return;
    if (button) {
      button.dataset.submitting = '1';
      button.disabled = true;
      button.setAttribute('aria-busy', 'true');
      button.textContent = 'در حال ذخیره اطلاعات…';
    }
  });
})();
</script>

<script data-product-editor-script>
(() => {
  const root = document.querySelector('[data-product-marketing-details]');
  if (!root || root.dataset.initialized === '1') return;
  root.dataset.initialized = '1';
  const faqRows = root.querySelector('[data-faq-rows]');
  const audienceRows = root.querySelector('[data-audience-rows]');
  const nextIndex = container => Math.max(-1, ...Array.from(container.querySelectorAll('input[name],textarea[name]'))
    .map(field => Number((field.name.match(/\[(\d+)\]/) || [])[1] ?? -1))) + 1;
  const addRow = (container, kind) => {
    const index = nextIndex(container);
    const row = document.createElement('div');
    row.className = 'product-editor-grid';
    row.dataset.marketingRow = '';
    if (kind === 'faq') {
      row.innerHTML = '<label class="product-field">پرسش<input name="faqs[' + index + '][question]" maxlength="500" required></label>' +
        '<label class="product-field product-field-wide">پاسخ<textarea name="faqs[' + index + '][answer]" rows="2" maxlength="10000" required></textarea></label>' +
        '<input type="hidden" name="faqs[' + index + '][sort_order]" value="' + index + '">' +
        '<button type="button" class="store-outline-btn" data-remove-marketing-row>حذف این پرسش</button>';
    } else {
      row.innerHTML = '<label class="product-field">نام گروه مخاطب<input name="audiences[' + index + '][name]" maxlength="160" required></label>' +
        '<label class="product-field product-field-wide">توضیح<textarea name="audiences[' + index + '][description]" rows="2" maxlength="2000"></textarea></label>' +
        '<input type="hidden" name="audiences[' + index + '][sort_order]" value="' + index + '">' +
        '<button type="button" class="store-outline-btn" data-remove-marketing-row>حذف این مخاطب</button>';
    }
    container.appendChild(row);
  };
  root.querySelector('[data-add-faq]')?.addEventListener('click', () => addRow(faqRows, 'faq'));
  root.querySelector('[data-add-audience]')?.addEventListener('click', () => addRow(audienceRows, 'audience'));
  root.addEventListener('click', event => {
    const remove = event.target.closest('[data-remove-marketing-row]');
    if (remove) remove.closest('[data-marketing-row]')?.remove();
  });
})();
</script>
@endpush
