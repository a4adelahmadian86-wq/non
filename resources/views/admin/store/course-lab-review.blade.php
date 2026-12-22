@extends('layouts.admin')
@section('admin-content')
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">ارزیابی تمرین‌های عملی</span><h1>{{ $product->title }}</h1><p>ارسال‌های بررسی‌نشده فراگیران</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit', $product) }}">بازگشت به مدیریت دوره</a>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    @forelse($submissions as $submission)
      <article class="store-panel" style="margin:14px 0;display:grid;gap:12px">
        <header><strong>{{ $submission->activity->lesson->title ?? 'جلسه حذف‌شده' }}</strong><p class="course-muted">{{ $submission->user->name ?? 'فراگیر' }} · ارسال {{ $submission->revision }} · نسخه تمرین {{ $submission->activity_version }} · {{ $submission->submitted_at->format('Y/m/d H:i') }}</p></header>
        <details><summary>مشاهده فایل‌های ارسالی ({{ count($submission->source_files ?: ['index.html' => $submission->source_html]) }} فایل)</summary>
          @foreach(($submission->source_files ?: ['index.html' => $submission->source_html]) as $fileName => $fileContent)
            <div style="margin-top:10px"><strong dir="ltr" style="display:block;text-align:left;font-family:monospace">{{ $fileName }}</strong><pre dir="ltr" style="white-space:pre-wrap;overflow:auto;max-height:420px;background:#f7f9fc;padding:14px;border-radius:8px;text-align:left">{{ $fileContent }}</pre></div>
          @endforeach
        </details>
        <form method="post" action="{{ route($routePrefix.'.store.course.labs.review.submit', [$product, $submission]) }}" style="display:grid;gap:10px">
          @csrf
          <label>نتیجه بررسی
            <select name="decision" required>
              <option value="accepted">پذیرفته شد</option>
              <option value="changes_requested">نیازمند اصلاح</option>
            </select>
          </label>
          <label>بازخورد برای فراگیر<textarea name="feedback" rows="4" maxlength="5000" placeholder="در صورت نیاز به اصلاح، دقیقاً توضیح دهید چه چیزی باید تغییر کند."></textarea></label>
          <button type="submit" class="store-primary-btn">ثبت نتیجه بررسی</button>
        </form>
      </article>
    @empty
      <div class="store-panel"><p>در حال حاضر ارسال بررسی‌نشده‌ای برای این دوره وجود ندارد.</p></div>
    @endforelse
    {{ $submissions->links() }}
  </div>
</section>
@endsection
