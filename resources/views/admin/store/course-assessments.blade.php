@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page" dir="rtl">
  <div class="store-container" style="max-width:1080px">
    <div class="store-section-head">
      <div><span class="eyebrow">مدیریت ارزیابی</span><h1>آزمون‌های دوره</h1><p>{{ $product->title }}</p></div>
      <div style="display:flex;gap:8px;flex-wrap:wrap"><a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.assessments.review',$product) }}">صف بررسی پاسخ‌های تشریحی</a><a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit',$product) }}">بازگشت به مدیریت دوره</a></div>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    <form method="post" action="{{ route($routePrefix.'.store.course.assessments.store',$product) }}" class="store-panel" style="display:grid;gap:12px">
      @csrf
      <h2>ایجاد آزمون</h2>
      <label>عنوان آزمون<input name="title" required maxlength="180"></label>
      <label>توضیحات<textarea name="description" rows="2" maxlength="4000"></textarea></label>
      <label>اتصال به درس (اختیاری)
        <select name="lesson_id"><option value="">آزمون مستقل دوره</option>
          @foreach($course->sections as $section)
            <optgroup label="{{ $section->title }}">
              @foreach($section->lessons as $lesson)<option value="{{ $lesson->id }}">{{ $lesson->title }}</option>@endforeach
            </optgroup>
          @endforeach
        </select>
      </label>
      <div class="course-assessment-grid">
        <label>حدنصاب قبولی (%)<input type="number" name="pass_percentage" min="1" max="100" value="70" required></label>
        <label>حداکثر دفعات شرکت<input type="number" name="max_attempts" min="1" max="100" placeholder="خالی = نامحدود"></label>
        <label>محدودیت زمان (دقیقه)<input type="number" name="time_limit_minutes" min="1" max="600" placeholder="بدون محدودیت"></label>
        <label>ترتیب<input type="number" name="sort_order" min="0" value="{{ $assessments->count() }}"></label>
      </div>
      <input type="hidden" name="is_required_for_certificate" value="0"><label><input type="checkbox" name="is_required_for_certificate" value="1" checked> قبولی در این آزمون برای دریافت گواهی الزامی باشد</label>
      <button class="store-primary-btn" type="submit">ایجاد آزمون</button>
    </form>
    @foreach($assessments as $assessment)
      <article class="store-panel" style="margin-top:14px;display:grid;gap:14px">
        <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
          <div><h2>{{ $assessment->title }}</h2><p>{{ $assessment->questions_count }} سؤال · حدنصاب {{ $assessment->pass_percentage }}٪ · {{ $assessment->is_required_for_certificate?'الزامی برای گواهی':'غیرالزامی برای گواهی' }} · {{ $assessment->is_published?'منتشرشده':'پیش‌نویس' }}</p></div>
          @if(!$assessment->is_published)
            <form method="post" action="{{ route($routePrefix.'.store.course.assessments.publish',[$product,$assessment]) }}">@csrf<button class="store-primary-btn" type="submit" @disabled($assessment->questions_count===0)>انتشار آزمون</button></form>
          @endif
        </div>
        <form method="post" action="{{ route($routePrefix.'.store.course.assessments.certificate-policy',[$product,$assessment]) }}" class="store-panel" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
          @csrf @method('PATCH')
          <input type="hidden" name="is_required_for_certificate" value="0">
          <label><input type="checkbox" name="is_required_for_certificate" value="1" @checked($assessment->is_required_for_certificate) @disabled($assessment->attempts_count>0)> قبولی در این آزمون برای گواهی الزامی باشد</label>
          <button class="store-outline-btn" type="submit" @disabled($assessment->attempts_count>0)>ذخیره سیاست گواهی</button>
          @if($assessment->attempts_count>0)<small>پس از شروع آزمون توسط فراگیران، این سیاست قفل می‌شود تا شرایط گواهی تغییر نکند.</small>@endif
        </form>
        <form method="post" action="{{ route($routePrefix.'.store.course.assessments.questions.store',[$product,$assessment]) }}" class="store-panel" data-course-question-form style="display:grid;gap:10px;background:#f8fafc">
          @csrf
          <strong>افزودن سؤال</strong>
          <label>متن سؤال<textarea name="prompt" required rows="2" maxlength="5000"></textarea></label>
          <label>نوع سؤال<select name="question_type" data-question-type><option value="single_choice">چهارگزینه‌ای / تک‌پاسخ</option><option value="multiple_choice">چندپاسخی</option><option value="short_answer">پاسخ تشریحی (بررسی دستی)</option><option value="practical_submission">تحویل پروژه عملی از محیط تمرین (نمره‌دهی مدرس)</option></select><small>برای سؤال تشریحی گزینه‌ها را خالی بگذارید. سؤال پروژه عملی به یک فعالیت محیط تمرین متصل می‌شود و مدرس همان ارسال ثبت‌شده را ارزیابی می‌کند.</small></label>
          <label data-lab-activity-field>فعالیت محیط تمرین مرتبط
            <select name="lab_activity_id">
              <option value="">انتخاب فعالیت (فقط برای سؤال پروژه عملی)</option>
              @foreach($labActivities as $activity)
                @php($activityVersion = $activity->versions->first())
                <option value="{{ $activity->id }}">{{ $activity->lesson?->title ?? 'درس بدون عنوان' }} — {{ $activityVersion?->title ?? 'فعالیت عملی' }}</option>
              @endforeach
            </select>
          </label>
          <div data-choice-fields>
            <div class="course-assessment-grid">
              @for($i=0;$i<4;$i++)
                <label>گزینه {{ $i+1 }}<input name="options[]" maxlength="500"></label>
              @endfor
            </div>
            <fieldset><legend>گزینه یا گزینه‌های صحیح را انتخاب کنید</legend>
              @for($i=0;$i<4;$i++)<label style="display:inline-flex;gap:6px;margin:6px"><input type="checkbox" name="correct_options[]" value="{{ $i }}"> گزینه {{ $i+1 }}</label>@endfor
            </fieldset>
          </div>
          <div class="course-assessment-grid"><label>امتیاز<input type="number" name="points" min="1" max="1000" value="1" required></label><label>ترتیب<input type="number" name="sort_order" min="0" value="{{ $assessment->questions_count }}"></label></div>
          <button class="store-outline-btn" type="submit" @disabled($assessment->is_published)>افزودن سؤال به آزمون</button>
        </form>
      </article>
    @endforeach
  </div>
</section>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261212assessments1">
<style>
.course-assessment-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.course-assessment-grid label,.store-container>form label{display:grid;gap:6px;font-size:.8rem}.course-assessment-grid input,.store-container>form input,.store-container>form textarea,.store-container>form select{width:100%;padding:10px;border:1px solid var(--st-line);border-radius:9px;font:inherit;box-sizing:border-box}.store-container h2{font-size:1rem;margin:0}.store-container p{font-size:.75rem;color:var(--st-muted)}@media(max-width:650px){.course-assessment-grid{grid-template-columns:1fr}}
</style>
@endpush

@push('scripts')
<script>
document.querySelectorAll('[data-course-question-form]').forEach(form => {
  const type = form.querySelector('[data-question-type]');
  const labField = form.querySelector('[data-lab-activity-field]');
  const labSelect = labField?.querySelector('select');
  const choiceFields = form.querySelector('[data-choice-fields]');
  const sync = () => {
    const practical = type.value === 'practical_submission';
    if (labField) labField.hidden = !practical;
    if (labSelect) labSelect.required = practical;
    if (choiceFields) choiceFields.hidden = ['short_answer', 'practical_submission'].includes(type.value);
  };
  type?.addEventListener('change', sync);
  sync();
});
</script>
@endpush
