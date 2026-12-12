@extends('layouts.admin')
@section('admin-content')
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head"><div><span class="eyebrow">تنظیم آزمایشگاه مرورگری</span><h1>{{ $lesson->title }}</h1><p>{{ $product->title }} · {{ $course->title }}</p></div><a class="store-outline-btn" href="{{ route('admin.store.course.labs.index', $product) }}">فهرست آزمایشگاه‌ها</a></div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <form method="post" action="{{ route('admin.store.course.labs.update', [$product, $lesson]) }}" class="store-card" style="padding:18px;display:grid;gap:14px">
      @csrf @method('PUT')
      <div class="course-inline-fields">
        <label>نوع محیط<select name="runtime" required>@foreach(['html'=>'HTML / CSS / JavaScript ایزوله','python'=>'Python در WebAssembly','sql'=>'SQLite در WebAssembly','simulation'=>'شبیه‌سازی تعاملی'] as $value=>$label)<option value="{{ $value }}" @selected(old('runtime',$lab->runtime)===$value)>{{ $label }}</option>@endforeach</select></label>
        <label>حالت اجرا<select name="mode" required><option value="practice" @selected(old('mode',$lab->mode)==='practice')>تمرین</option><option value="exam" @selected(old('mode',$lab->mode)==='exam')>آزمون با ارزیابی مدرس</option></select></label>
      </div>
      <label>راهنمای فراگیر<textarea name="instructions" rows="4" maxlength="12000">{{ old('instructions',$lab->instructions) }}</textarea></label>
      <label>کد آغازین<textarea name="starter_code" rows="10" maxlength="100000" dir="ltr" style="font-family:monospace;text-align:left">{{ old('starter_code',$lab->starter_code) }}</textarea></label>
      <label>پیکربندی JSON<textarea name="config_json" rows="10" maxlength="100000" dir="ltr" style="font-family:monospace;text-align:left">{{ old('config_json',json_encode($lab->config ?? [],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) }}</textarea><small>برای SQL از کلید setup_sql و برای شبیه‌سازی از آرایه steps استفاده کنید.</small></label>
      <div class="course-inline-fields">
        <label>محدودیت زمان (ثانیه)<input type="number" min="30" max="14400" name="time_limit_seconds" value="{{ old('time_limit_seconds',$lab->time_limit_seconds) }}"></label>
        <label>حداکثر دفعات<input type="number" min="1" max="100" name="max_attempts" value="{{ old('max_attempts',$lab->max_attempts) }}"></label>
        <label>حد نصاب قبولی (%)<input type="number" min="0" max="100" name="pass_percentage" value="{{ old('pass_percentage',$lab->pass_percentage ?? 70) }}" required></label>
      </div>
      <label><input type="checkbox" name="is_required_for_completion" value="1" @checked(old('is_required_for_completion',$lab->is_required_for_completion ?? true))> تکمیل این آزمایشگاه برای تکمیل جلسه الزامی باشد</label>
      <label><input type="checkbox" name="is_enabled" value="1" @checked(old('is_enabled',$lab->is_enabled ?? false))> آزمایشگاه برای فراگیران فعال باشد</label>
      <button class="store-primary-btn" type="submit">ذخیره تنظیمات آزمایشگاه</button>
    </form>

    <div class="store-card" style="padding:18px;margin-top:18px">
      <h2>پاسخ‌های ثبت‌شده</h2>
      <p class="muted">خروجی اجرای مرورگر قابل جعل است؛ نمره رسمی فقط پس از بررسی مدرس ثبت می‌شود.</p>
      @forelse($attempts as $attempt)
        <article style="border-top:1px solid #e5e7eb;padding:14px 0">
          <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap"><strong>{{ $attempt->user?->name }} · نوبت {{ $attempt->attempt_number }}</strong><span>{{ $attempt->status }} · {{ $attempt->submitted_at?->format('Y-m-d H:i') }}</span></div>
          <h3>کد / پاسخ</h3><pre dir="ltr" style="white-space:pre-wrap;overflow:auto;background:#111827;color:#e5e7eb;padding:12px;border-radius:8px">{{ json_encode($attempt->source_snapshot,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre>
          <h3>خروجی ثبت‌شده</h3><pre dir="ltr" style="white-space:pre-wrap;overflow:auto;background:#111827;color:#e5e7eb;padding:12px;border-radius:8px">{{ $attempt->output_snapshot }}</pre>
          @if(in_array($attempt->status,['submitted','pending_review'],true))
            <form method="post" action="{{ route('admin.store.course.labs.grade',[$product,$lesson,$attempt]) }}" style="display:grid;gap:8px;max-width:560px">
              @csrf
              <label>نمره (درصد)<input type="number" name="score_percentage" min="0" max="100" required value="{{ old('score_percentage',$attempt->score_percentage ?? '') }}"></label>
              <label>بازخورد مدرس<textarea name="feedback" rows="3" maxlength="20000">{{ old('feedback',$attempt->feedback) }}</textarea></label>
              <button class="store-outline-btn" type="submit">ثبت ارزیابی</button>
            </form>
          @else
            <p>نمره: {{ $attempt->score_percentage ?? '—' }} · نتیجه: {{ $attempt->passed === null ? 'در انتظار' : ($attempt->passed ? 'قبول' : 'نیازمند تلاش مجدد') }}</p>
            @if($attempt->feedback)<p>{{ $attempt->feedback }}</p>@endif
          @endif
        </article>
      @empty
        <p>هنوز پاسخی برای این آزمایشگاه ثبت نشده است.</p>
      @endforelse
    </div>
  </div>
</section>
@endsection
