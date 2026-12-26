@extends('layouts.app')
@section('content')
<section class="store-page" dir="rtl">
  <div class="store-container" style="max-width:900px">
    <div class="store-section-head"><div><span class="eyebrow">{{ $product->title }}</span><h1>{{ $assessment->title }}</h1><p>{{ $assessment->description }}</p></div><a class="store-outline-btn" href="{{ route('store.course.learn',$product) }}">بازگشت به دوره</a></div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    @if($activeAttempt)
      <form method="post" action="{{ route('store.course.assessment.submit',[$product,$assessment]) }}" class="store-panel" style="display:grid;gap:18px">
        @csrf
        <p>تلاش شماره {{ $activeAttempt->attempt_number }} · حدنصاب قبولی {{ $assessment->pass_percentage }}٪ @if($assessment->time_limit_minutes) · زمان {{ $assessment->time_limit_minutes }} دقیقه @endif</p>
        @foreach($assessment->questions as $question)
          <fieldset class="course-question">
            <legend>{{ $loop->iteration }}. {{ $question->prompt }} <small>({{ $question->points }} امتیاز)</small></legend>
            @if($question->question_type === 'short_answer')
              <label><textarea name="answers[{{ $question->id }}]" rows="5" maxlength="10000" required placeholder="پاسخ تشریحی خود را بنویسید..."></textarea></label>
            @elseif($question->question_type === 'practical_submission')
              @php($labSubmission = $latestLabSubmissions->get((int) $question->lab_activity_id))
              <div class="store-panel" style="display:grid;gap:8px">
                <p>برای پاسخ این سؤال، ابتدا کد و فایل‌های خود را در محیط تمرین ثبت نهایی کنید.</p>
                @if($labSubmission)
                  <input type="hidden" name="answers[{{ $question->id }}]" value="{{ $labSubmission->id }}">
                  <strong>آخرین ارسال آماده ارزیابی: نسخه {{ $labSubmission->revision }}</strong>
                  <small>این ارسال به همین ثبت‌نام و نسخه فعالیت متصل است و همراه تلاش آزمون برای مدرس ارسال می‌شود.</small>
                @else
                  <strong>هنوز ارسال معتبری برای این فعالیت ثبت نشده است.</strong>
                @endif
                <a class="store-outline-btn" href="{{ route('store.course.lesson', [$product, $question->labActivity->lesson]) }}">رفتن به محیط تمرین این سؤال</a>
              </div>
            @else
              @foreach($question->options as $option)
                <label><input type="{{ $question->question_type==='multiple_choice'?'checkbox':'radio' }}" name="answers[{{ $question->id }}]{{ $question->question_type==='multiple_choice'?'[]':'' }}" value="{{ $option['id'] }}"> {{ $option['text'] }}</label>
              @endforeach
            @endif
          </fieldset>
        @endforeach
        @if($missingPracticalSubmission)
          <p class="store-alert error" role="alert">برای ارسال این آزمون، ابتدا باید برای همه فعالیت‌های عملیِ مرتبط، یک ارسال معتبر در محیط تمرین ثبت کنید.</p>
        @endif
        <button class="store-primary-btn" type="submit" @disabled($missingPracticalSubmission) onclick="return confirm('پس از ثبت نهایی امکان تغییر پاسخ‌ها وجود ندارد. ادامه می‌دهید؟')">ثبت نهایی پاسخ‌ها</button>
      </form>
    @elseif($latestAttempt && $latestAttempt->review_status === 'pending_review')
      <div class="store-panel" style="display:grid;gap:10px">
        <h2>پاسخ‌ها ثبت شده‌اند</h2>
        <p>پاسخ تشریحی شما در انتظار بررسی تیم آموزشی است. پس از تکمیل ارزیابی، نمره و وضعیت قبولی در همین صفحه نمایش داده می‌شود.</p>
      </div>
    @elseif($latestAttempt && $latestAttempt->submitted_at)
      <div class="store-panel" style="display:grid;gap:10px">
        <h2>نتیجه آخرین تلاش</h2>
        <strong style="font-size:2rem;color:{{ $latestAttempt->passed?'#15956b':'#bd4545' }}">{{ $latestAttempt->score_percentage }}٪</strong>
        <p>{{ $latestAttempt->earned_points }} از {{ $latestAttempt->total_points }} امتیاز · {{ $latestAttempt->passed?'قبول شده‌اید':'حدنصاب قبولی کسب نشده است' }}</p>
        @if($latestAttempt->review_feedback)<p>{{ $latestAttempt->review_feedback }}</p>@endif
        @if($assessment->max_attempts && $attempts->count() >= $assessment->max_attempts)
          <p>تعداد دفعات مجاز شرکت در آزمون به پایان رسیده است.</p>
        @else
          <form method="post" action="{{ route('store.course.assessment.start',[$product,$assessment]) }}">@csrf<button class="store-primary-btn" type="submit">شرکت مجدد در آزمون</button></form>
        @endif
      </div>
    @else
      <div class="store-panel" style="display:grid;gap:12px">
        <p>{{ $assessment->questions->count() }} سؤال · حدنصاب {{ $assessment->pass_percentage }}٪ · {{ $assessment->max_attempts ? 'حداکثر '.$assessment->max_attempts.' تلاش' : 'تعداد تلاش نامحدود' }}</p>
        @if($assessment->time_limit_minutes)<p>محدودیت زمان: {{ $assessment->time_limit_minutes }} دقیقه</p>@endif
        @foreach($assessment->questions->where('question_type','practical_submission') as $question)
          @php($labSubmission = $latestLabSubmissions->get((int) $question->lab_activity_id))
          <div class="store-panel" style="display:grid;gap:8px">
            <strong>{{ $question->prompt }}</strong>
            <a class="store-outline-btn" href="{{ route('store.course.lesson', [$product, $question->labActivity->lesson]) }}">رفتن به محیط تمرین: {{ $question->labActivity->lesson->title }}</a>
            @if($labSubmission)
              <small>ارسال معتبر نسخه {{ $labSubmission->revision }} آماده ارزیابی است.</small>
            @else
              <small>پیش از شروع آزمون، تمرین مرتبط را تکمیل و ثبت نهایی کنید.</small>
            @endif
          </div>
        @endforeach
        @if($missingPracticalSubmission)
          <p class="store-alert error" role="alert">برای شروع آزمون باید همه پروژه‌های عملی مرتبط را از محیط تمرین ارسال کنید. تا آن زمان زمان آزمون آغاز نمی‌شود.</p>
        @endif
        <form method="post" action="{{ route('store.course.assessment.start',[$product,$assessment]) }}">@csrf<button class="store-primary-btn" type="submit" @disabled($missingPracticalSubmission)>شروع آزمون</button></form>
      </div>
    @endif
  </div>
</section>
@endsection
@push('styles')
<link rel="stylesheet" href="/css/store.css?v=20261212assessment1">
<style>
.course-question{border:1px solid var(--st-line);border-radius:12px;padding:14px;display:grid;gap:10px}.course-question legend{font-weight:800;font-size:.86rem;padding:0 6px}.course-question legend small{font-weight:400;color:var(--st-muted)}.course-question label{display:flex;align-items:center;gap:8px;font-size:.82rem;padding:7px}
</style>
@endpush
