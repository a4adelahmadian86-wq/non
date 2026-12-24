@extends('layouts.admin')
@section('admin-content')
@php($routePrefix = $routePrefix ?? (request()->routeIs('instructor.*') ? 'instructor' : 'admin'))
<section class="store-page" dir="rtl">
  <div class="store-container">
    <div class="store-section-head">
      <div><span class="eyebrow">تأیید آموزشی</span><h1>گواهی‌های در انتظار تأیید مدرس</h1><p>{{ $product->title }} · {{ $certificates->total() }} مورد در صف بررسی</p></div>
      <a class="store-outline-btn" href="{{ route($routePrefix.'.store.course.edit', $product) }}">بازگشت به مدیریت دوره</a>
    </div>
    @if(session('status'))<div class="store-alert success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="store-alert error" role="alert">{{ $errors->first() }}</div>@endif
    @forelse($certificates as $certificate)
      <article class="store-panel" style="display:grid;gap:12px;margin-bottom:14px">
        <div><strong>{{ $certificate->issued_to_name }}</strong><small> · {{ $certificate->user?->mobile ?? 'شماره همراه در دسترس نیست' }}</small></div>
        <p>درخواست: {{ $certificate->created_at?->format('Y/m/d H:i') ?? '—' }} · تکمیل جلسات: {{ $certificate->completion_percent }}٪ · حضور: {{ $certificate->attendance_percent === null ? 'اعمال نشده' : $certificate->attendance_percent.'٪' }}</p>
        @if($certificate->assessment_snapshot)
          <details><summary>نتایج آزمون‌های الزامی</summary><ul>@foreach($certificate->assessment_snapshot as $assessment)<li>{{ $assessment['title'] ?? 'آزمون' }} — {{ $assessment['score_percentage'] ?? '—' }}٪</li>@endforeach</ul></details>
        @endif
        <p>با تأیید، گواهی با شماره و کد استعلام یکتا صادر می‌شود. سوابق گواهی پس از صدور قابل حذف یا ویرایش نیستند.</p>
        <form method="post" action="{{ route($routePrefix.'.store.course.certificates.approve', [$product, $certificate]) }}" onsubmit="return confirm('پس از بررسی سوابق آموزشی، صدور این گواهی را تأیید می‌کنید؟')">
          @csrf
          <button type="submit" class="store-primary-btn">تأیید و صدور گواهی</button>
        </form>
      </article>
    @empty
      <div class="store-panel"><p>در حال حاضر گواهی‌ای در انتظار تأیید مدرس نیست.</p></div>
    @endforelse
    {{ $certificates->links() }}

    @if($issuedCertificates->isNotEmpty())
      <div class="store-section-head" style="margin-top:30px">
        <div><span class="eyebrow">مدیریت اعتبار</span><h2>گواهی‌های صادرشده و معتبر</h2><p>{{ $issuedCertificates->total() }} گواهی فعال</p></div>
      </div>
      @foreach($issuedCertificates as $issuedCertificate)
        <article class="store-panel" style="display:grid;gap:12px;margin-bottom:14px">
          <div><strong>{{ $issuedCertificate->issued_to_name }}</strong><small> · {{ $issuedCertificate->user?->mobile ?? 'شماره همراه در دسترس نیست' }}</small></div>
          <p>شماره گواهی: <strong dir="ltr">{{ $issuedCertificate->certificate_number }}</strong> · تاریخ صدور: {{ $issuedCertificate->issued_at?->format('Y/m/d H:i') ?? '—' }}</p>
          <p><a href="{{ route('store.course.certificate.verify', $issuedCertificate->verification_code) }}" target="_blank" rel="noopener noreferrer">مشاهده نتیجه استعلام عمومی</a></p>
          <form method="post" action="{{ route('admin.store.course.certificates.revoke', [$product, $issuedCertificate]) }}" style="display:grid;gap:8px" onsubmit="return confirm('ابطال گواهی غیرقابل بازگشت است. دلیل را بررسی کرده‌اید و از ابطال مطمئن هستید؟')">
            @csrf
            <label for="certificate-revoke-reason-{{ $issuedCertificate->id }}">دلیل ابطال (در سابقه مدیریتی ثبت می‌شود)</label>
            <textarea id="certificate-revoke-reason-{{ $issuedCertificate->id }}" name="reason" rows="2" maxlength="500" required placeholder="دلیل مستند ابطال را بنویسید..."></textarea>
            <button type="submit" class="store-outline-btn">ابطال گواهی</button>
          </form>
        </article>
      @endforeach
      {{ $issuedCertificates->links() }}
    @endif

    @if($revokedCertificates->isNotEmpty())
      <div class="store-section-head" style="margin-top:30px">
        <div><span class="eyebrow">سوابق غیرقابل بازگشت</span><h2>گواهی‌های ابطال‌شده</h2><p>{{ $revokedCertificates->total() }} سابقه ابطال</p></div>
      </div>
      @foreach($revokedCertificates as $revokedCertificate)
        <article class="store-panel" style="display:grid;gap:8px;margin-bottom:14px">
          <div><strong>{{ $revokedCertificate->issued_to_name }}</strong><small> · {{ $revokedCertificate->user?->mobile ?? 'شماره همراه در دسترس نیست' }}</small></div>
          <p>شماره گواهی: <strong dir="ltr">{{ $revokedCertificate->certificate_number }}</strong> · تاریخ ابطال: {{ $revokedCertificate->revoked_at?->format('Y/m/d H:i') ?? '—' }}</p>
          <p>ابطال‌کننده: {{ $revokedCertificate->revoker?->name ?? 'حساب مدیریتی حذف‌شده' }}</p>
          <p>دلیل ثبت‌شده: {{ $revokedCertificate->revocation_reason }}</p>
          <p><a href="{{ route('store.course.certificate.verify', $revokedCertificate->verification_code) }}" target="_blank" rel="noopener noreferrer">مشاهده نتیجه استعلام عمومی</a></p>
          <span class="course-pill">باطل‌شده · غیرقابل بازگردانی</span>
        </article>
      @endforeach
      {{ $revokedCertificates->links() }}
    @endif
  </div>
</section>
@endsection
