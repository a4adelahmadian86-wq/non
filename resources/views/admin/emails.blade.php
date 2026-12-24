@extends('layouts.admin')

@section('admin-content')
<div class="farast-control-page" dir="rtl">
<header>
    <div>
        <span class="eyebrow">EMAIL SYSTEM</span>
        <h1>سیستم ایمیل حرفه‌ای</h1>
        <p>هستهٔ ارسال و صف در خود FARAST است؛ فقط عامل محلی میزبان برای تحویل واقعی لازم است.</p>
    </div>
    <a href="{{ route('admin.index') }}">بازگشت به مرکز عملیات</a>
</header>

@if($errors->any())
<div class="control-success" role="alert" style="background:#fdecec;border-color:#f1b7b7;color:#8f1f1f">
    <i class="fa-solid fa-circle-exclamation"></i> {{ $errors->first() }}
</div>
@endif

<section class="control-card">
    <div class="provider-head">
        <strong><i class="fa-solid fa-server"></i> سرویس‌دهنده ایمیل</strong>
        <span class="{{ $providerConfigured ? 'ok' : 'warn' }}">{{ $providers[$mailer] ?? $mailer }} · {{ $providerConfigured ? 'آماده' : 'نیاز به تنظیم' }}</span>
    </div>
    <p>فقط سه حالت داخلی وجود دارد؛ هیچ API یا سرویس ارسال ثالثی در این سامانه فعال نیست.</p>

    <div class="control-metrics" style="margin:14px 0">
        <article><small>در صف</small><strong>{{ $emailStats['queued'] ?? 0 }}</strong></article>
        <article><small>پذیرفته‌شده محلی</small><strong>{{ $emailStats['accepted'] ?? 0 }}</strong></article>
        <article><small>ثبت داخلی</small><strong>{{ $emailStats['logged'] ?? 0 }}</strong></article>
        <article><small>ناموفق</small><strong>{{ $emailStats['failed'] ?? 0 }}</strong></article>
    </div>

    <form method="post" action="{{ route('admin.emails.settings') }}">
        @csrf
        <div class="control-grid">
            <label>روش ارسال داخلی
                <select name="mail_provider">
                    @foreach($providers as $key => $label)
                        <option value="{{ $key }}" @selected($mailer === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <small style="display:block;margin-top:6px;font-size:11px;color:#7c8a9e">«عامل محلی» به MTA نصب‌شده روی همان میزبان وصل می‌شود. «لاگ داخلی» فقط برای آزمایش است و ایمیل را به مقصد نمی‌رساند.</small>
            </label>
            <label>آدرس فرستنده
                <input type="email" name="mail_from_address" required value="{{ $mailFrom }}" placeholder="noreply@example.com">
            </label>
            <label>نام فرستنده
                <input name="mail_from_name" required value="{{ $mailFromName }}" placeholder="FARAST">
            </label>
        </div>

        <div class="control-status" style="display:grid;gap:6px;line-height:1.9">
            <b><i class="fa-solid fa-stethoscope"></i> وضعیت زیرساخت موجود</b>
            <span>روش انتخابی: {{ $diagnostics['label'] }}</span>
            <span>صف فعلی: {{ $diagnostics['queue'] }}</span>
            <span>عامل SMTP محلی 127.0.0.1:25: {{ $diagnostics['local_mta'] ? 'در دسترس' : 'در دسترس نیست' }}</span>
            <span>Sendmail محلی: {{ $diagnostics['sendmail'] ? 'موجود' : 'موجود نیست' }}</span>
            <span>دامنه فرستنده: {{ $diagnostics['sender_domain'] }}</span>
            <span>DNS MX: {{ $diagnostics['mx_ready'] ? 'ثبت شده' : 'یافت نشد' }} · SPF: {{ $diagnostics['spf_ready'] ? 'ثبت شده' : 'یافت نشد' }} · DMARC: {{ $diagnostics['dmarc_ready'] ? 'ثبت شده' : 'یافت نشد' }}</span>
            <span style="color:{{ $diagnostics['available'] ? '#197044' : '#8f1f1f' }}">{{ $diagnostics['available'] ? 'روش انتخابی از نظر محلی آماده است.' : 'روش انتخابی هنوز روی میزبان قابل استفاده نیست.' }}</span>
            <small style="color:#7c8a9e">{{ $diagnostics['meaning'] }}</small>
        </div>

        <div class="email-toggle-grid">
            @foreach($types as $key => $label)
                <label class="email-toggle">
                    <span><i class="fa-solid fa-envelope"></i> {{ $label }}</span>
                    <input type="hidden" name="email_{{ $key }}_enabled" value="0">
                    <input type="checkbox" name="email_{{ $key }}_enabled" value="1" {{ ($flags[$key] ?? true) ? 'checked' : '' }}>
                </label>
            @endforeach
            <label class="email-toggle">
                <span><i class="fa-solid fa-bolt"></i> ارسال همزمان (فقط در صورت نیاز؛ پیش‌فرض صف)</span>
                <input type="hidden" name="email_sync" value="0">
                <input type="checkbox" name="email_sync" value="1" {{ filter_var(\App\Models\SiteSetting::read('email_sync', false), FILTER_VALIDATE_BOOLEAN) ? 'checked' : '' }}>
            </label>
        </div>

        <div style="margin-top:16px">
            <button type="submit"><i class="fa-solid fa-floppy-disk"></i> ذخیره تنظیمات ایمیل</button>
        </div>
    </form>
</section>

<section class="control-card">
    <div class="provider-head">
        <strong><i class="fa-solid fa-paper-plane"></i> ارسال ایمیل آزمایشی</strong>
    </div>
    <p>بعد از ذخیره سرویس‌دهنده، اینجا تست کنید. در حالت لاگ داخلی فقط ثبت انجام می‌شود؛ برای تحویل واقعی باید عامل محلی فعال باشد.</p>
    <form method="post" action="{{ route('admin.emails.test') }}" class="inline-form">
        @csrf
        <label>آدرس ایمیل مقصد
            <input type="email" name="test_email" required placeholder="you@example.com" value="{{ old('test_email') }}">
        </label>
        <span></span>
        <button type="submit"><i class="fa-solid fa-flask"></i> ارسال تست</button>
    </form>
</section>

<section class="control-card">
    <div class="provider-head">
        <strong><i class="fa-solid fa-headset"></i> پاسخ سریع به تیکت‌ها</strong>
        <span>{{ $tickets->count() }} تیکت اخیر</span>
    </div>
    <p>پاسخ شما برای کاربر ایمیل می‌شود.</p>

    @forelse($tickets as $ticket)
        <div style="border:1px solid #e4e9f0;border-radius:12px;padding:14px;margin-top:12px">
            <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center">
                <div>
                    <b>#{{ $ticket->id }} — {{ $ticket->subject }}</b>
                    <small style="display:block;color:#7c8a9e">{{ $ticket->user?->name }} · {{ $ticket->user?->email ?: 'بدون ایمیل' }} · {{ $ticket->status }}</small>
                </div>
                <span class="control-status" style="margin:0">{{ $ticket->created_at?->format('Y/m/d H:i') }}</span>
            </div>
            <form method="post" action="{{ route('admin.tickets.reply', $ticket) }}" style="display:grid;gap:10px;margin-top:10px">
                @csrf
                <label>متن پاسخ مدیر
                    <textarea name="body" rows="3" required maxlength="5000" placeholder="متن پاسخ مدیر..." style="direction:rtl"></textarea>
                </label>
                <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                    <label style="margin:0">وضعیت تیکت
                        <select name="status">
                            <option value="answered">پاسخ‌داده‌شده</option>
                            <option value="open">باز</option>
                            <option value="closed">بسته</option>
                        </select>
                    </label>
                    <button type="submit"><i class="fa-solid fa-reply"></i> ارسال پاسخ + ایمیل</button>
                </div>
            </form>
        </div>
    @empty
        <div class="control-status">تیکتی ثبت نشده است.</div>
    @endforelse
</section>

<section class="control-card">
    <div class="provider-head">
        <strong><i class="fa-solid fa-clock-rotate-left"></i> لاگ ایمیل‌ها</strong>
        <span>{{ $logs->count() }} مورد</span>
    </div>
    <p>آخرین ارسال‌ها، وضعیت و خطاها.</p>

    <div class="table-wrap">
        <table>
            <thead><tr><th>موضوع</th><th>مقصد</th><th>نوع</th><th>سرویس‌دهنده</th><th>وضعیت</th><th>تلاش</th><th>زمان</th></tr></thead>
            <tbody>
            @forelse($logs as $log)
                <tr>
                    <td>
                        {{ $log->subject }}
                        @if($log->error)<small style="color:#8f1f1f">{{ \Illuminate\Support\Str::limit($log->error, 180) }}</small>@endif
                    </td>
                    <td dir="ltr">{{ $log->to_email }}</td>
                    <td>{{ $types[$log->type] ?? $log->type }}</td>
                    <td>{{ $log->meta['provider'] ?? '—' }}</td>
                    <td>
                        <span class="control-status" style="margin:0;{{ in_array($log->status, ['accepted', 'sent'], true) ? 'background:#e8f8ef;color:#197044' : ($log->status === 'failed' ? 'background:#fdecec;color:#8f1f1f' : '') }}">
                            {{ match($log->status) { 'accepted' => 'پذیرفته‌شده توسط عامل محلی', 'sent' => 'ارسال‌شده (قدیمی)', 'logged' => 'ثبت داخلی؛ ارسال نشده', 'queued' => 'در صف', 'failed' => 'ناموفق', default => $log->status } }}
                        </span>
                    </td>
                    <td>{{ $log->attempts ?? 0 }}</td>
                    <td>{{ $log->created_at?->format('Y/m/d H:i') }}</td>
                </tr>
            @empty
                <tr><td colspan="7">هنوز لاگی ثبت نشده است.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
</div>
@endsection

@push('styles')
<style>
.email-toggle-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px;margin-top:14px}
.email-toggle{display:flex!important;align-items:center;justify-content:space-between;gap:10px;margin:0!important;padding:10px 12px;border:1px solid #e0e6ef;border-radius:10px;background:#fafbfd;cursor:pointer}
.email-toggle input[type=checkbox]{display:inline-block!important;width:auto!important;margin:0!important;accent-color:#175fd1}
.farast-control-page textarea,.farast-control-page select{display:block;width:100%;box-sizing:border-box;margin-top:6px;padding:10px 11px;border:1px solid #d2dce8;border-radius:9px;background:#fff;font:inherit}
@media(max-width:600px){.email-toggle-grid{grid-template-columns:1fr}}
</style>
@endpush
