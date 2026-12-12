@extends('layouts.app')
@section('content')
<section class="store-page" dir="rtl">
  <div class="store-container" style="max-width:760px">
    <article class="store-panel" style="text-align:center;display:grid;gap:14px">
      @if(!$certificate)
        <h1>استعلام گواهی</h1>
        <p>کد واردشده در سامانه گواهی‌های FARAST معتبر نیست.</p>
        <span class="course-pill">گواهی یافت نشد</span>
      @elseif($certificate->status === 'revoked')
        <h1>گواهی ابطال‌شده</h1>
        <p>این گواهی در حال حاضر اعتبار ندارد.</p>
        <strong>{{ $certificate->certificate_number }}</strong>
        <span class="course-pill">باطل‌شده</span>
      @elseif($certificate->status === 'issued')
        <span class="eyebrow">FARAST · CERTIFICATE VERIFICATION</span>
        <h1>گواهی معتبر است</h1>
        <p>صدور این گواهی توسط سامانه FARAST تأیید می‌شود.</p>
        <h2>{{ $certificate->issued_to_name }}</h2>
        <p>{{ $certificate->course_title }}</p>
        <p>شماره گواهی: <strong>{{ $certificate->certificate_number }}</strong></p>
        <p>تاریخ صدور: {{ $certificate->issued_at?->format('Y/m/d') }}</p>
        <p>صادرکننده: {{ $certificate->issuer_name }}</p>
        <span class="course-pill">معتبر</span>
      @else
        <h1>گواهی هنوز صادر نشده است</h1>
        <p>این درخواست در انتظار تأیید مدرس است و هنوز مدرک قابل استعلامی صادر نشده است.</p>
        <span class="course-pill">در انتظار تأیید</span>
      @endif
      <a class="store-outline-btn" href="{{ route('store.index') }}">بازگشت به فروشگاه</a>
    </article>
  </div>
</section>
@endsection
