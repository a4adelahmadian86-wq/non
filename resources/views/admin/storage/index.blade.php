@extends('layouts.admin')

@section('admin-content')
<style>
.storage-page{display:grid;gap:22px;color:var(--admin-text,#172033)}.storage-hero{padding:26px;border-radius:22px;background:linear-gradient(120deg,#111c35,#243e68);color:#fff;display:flex;justify-content:space-between;gap:20px;align-items:center}.storage-hero h1{font-size:25px;margin:0 0 8px}.storage-hero p{margin:0;color:#d3def0}.storage-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.storage-drive{background:var(--admin-card,#fff);border:1px solid var(--admin-border,#e5e9f0);border-radius:18px;padding:20px;display:grid;gap:14px}.storage-drive-head{display:flex;align-items:center;justify-content:space-between}.storage-drive h2{font-size:17px;margin:0}.storage-drive small,.storage-muted{color:#7b8798}.storage-metrics{display:grid;grid-template-columns:repeat(4,1fr);gap:10px}.storage-metric{padding:12px;border-radius:12px;background:var(--admin-soft,#f5f7fb)}.storage-metric b{display:block;font-size:18px}.storage-progress{height:9px;background:#e9edf4;border-radius:20px;overflow:hidden}.storage-progress span{display:block;height:100%;background:#3485d8;border-radius:20px}.storage-volumes{display:grid;gap:8px}.storage-volume{display:flex;align-items:center;justify-content:space-between;gap:10px;padding:12px;border:1px solid var(--admin-border,#e5e9f0);border-radius:12px;text-decoration:none;color:inherit}.storage-volume:hover{border-color:#6b9fe3}.storage-status{font-size:12px;border-radius:30px;padding:4px 9px;background:#f1f3f6;color:#596579}.storage-status.healthy{background:#e8f7ee;color:#167447}.storage-add{background:var(--admin-card,#fff);border:1px solid var(--admin-border,#e5e9f0);border-radius:18px;padding:22px}.storage-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.storage-form label{display:grid;gap:7px;font-size:13px}.storage-form input,.storage-form select,.storage-form textarea{width:100%;padding:11px;border:1px solid #dce2eb;border-radius:10px;background:var(--admin-input,#fff);color:inherit}.storage-form .wide{grid-column:1/-1}.storage-btn{border:0;border-radius:10px;padding:11px 16px;background:#245b9d;color:#fff;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:7px}.storage-actions{display:flex;gap:8px;flex-wrap:wrap}.storage-alert{padding:12px 15px;border-radius:12px;background:#fff5df;color:#805500}.storage-success{padding:12px 15px;border-radius:12px;background:#e9f8ef;color:#176b40}@media(max-width:850px){.storage-grid{grid-template-columns:1fr}.storage-form{grid-template-columns:1fr}.storage-metrics{grid-template-columns:repeat(3,1fr)}.storage-hero{display:block}}
</style>
<div class="storage-page">
    <section class="storage-hero">
        <div><h1>مرکز مدیریت فضای ذخیره‌سازی</h1><p>مدیریت اتصال‌های واقعی S3 و Files.ir با نمایش منبع داده و وضعیت هر میزبان</p></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><span class="storage-status">{{ $drives->sum(fn($drive) => $drive['volumes']->count()) }} اتصال ثبت‌شده</span><a class="storage-btn" href="{{ route('admin.storage.backups') }}">تاریخچه بکاپ‌ها</a></div>
    </section>
    @if(session('status'))<div class="storage-success">{{ session('status') }}</div>@endif
    @if(session('warning'))<div class="storage-alert">{{ session('warning') }}</div>@endif
    @if($errors->any())<div class="storage-alert">{{ $errors->first() }}</div>@endif

    @if($drives->isEmpty())<div class="storage-muted">هنوز هیچ میزبان ذخیره‌سازی ثبت نشده است؛ فضای staging محلی به‌عنوان میزبان دوردست نمایش داده نمی‌شود.</div>@endif
    <section class="storage-grid">
        @foreach($drives as $drive)
            @php($effectiveUsed = $drive['used'] !== null ? $drive['used'] + $drive['reserved_bytes'] : null)
            @php($percent = $drive['internal_cap'] !== null && $effectiveUsed !== null && $drive['internal_cap'] > 0 ? min(100, round($effectiveUsed / $drive['internal_cap'] * 100)) : null)
            <article class="storage-drive">
                <div class="storage-drive-head"><div><h2>{{ $drive['title'] }}</h2><small>{{ $drive['region'] }} · {{ $drive['kind'] === 'backup' ? 'پشتیبان‌گیری' : ($drive['kind'] === 'knowledge' ? 'پایگاه دانش هوش مصنوعی' : 'ذخیره‌سازی عملیاتی') }}</small></div><span class="storage-status">{{ $drive['healthy'] }} از {{ $drive['volumes']->count() }} سالم</span></div>
                <div class="storage-muted">{{ $drive['purpose'] }}</div>
                <div class="storage-metrics">
                    <div class="storage-metric"><small>سقف داخلی اختیاری</small><b>{{ $drive['internal_cap'] !== null ? \Illuminate\Support\Number::fileSize($drive['internal_cap']) : 'تنظیم نشده' }}</b></div>
                    <div class="storage-metric"><small>{{ $drive['usage_label'] }}</small><b>{{ $drive['used'] !== null ? \Illuminate\Support\Number::fileSize($drive['used']) : 'دریافت نشده' }}</b></div>
                    <div class="storage-metric"><small>{{ $drive['objects_label'] }}</small><b>{{ $drive['objects'] !== null ? number_format($drive['objects']) : 'دریافت نشده' }}</b></div>
                    <div class="storage-metric"><small>در انتظار انتقال</small><b>{{ number_format($drive['pending']) }}</b></div>
                </div>
                @if($percent !== null)<div class="storage-progress"><span style="width:{{ $percent }}%"></span></div>@else<div class="storage-muted">درصد ظرفیت نمایش داده نمی‌شود؛ سهمیه کل S3 از API قابل دریافت نیست یا موجودی هنوز خوانده نشده است.</div>@endif
                <div class="storage-muted">رزروهای فعال یا در حال پاک‌سازی: {{ \Illuminate\Support\Number::fileSize($drive['reserved_bytes']) }} · {{ number_format($drive['reserved_objects']) }} شیء · موارد نیازمند پاک‌سازی: {{ number_format($drive['cleanup_pending']) }}</div>
                <div class="storage-muted">باقی‌مانده سقف داخلی با احتساب رزروها: {{ $drive['internal_cap'] !== null && $drive['used'] !== null ? \Illuminate\Support\Number::fileSize(max(0, $drive['internal_cap'] - $drive['used'] - $drive['reserved_bytes'])) : 'قابل محاسبه نیست' }} · این مقدار سهمیه آروان نیست.</div>
                @if($drive['monthly_usage']['available'])
                    <div class="storage-muted">عملیات S3 ثبت‌شده در این ماه (آمار محلی، نه صورتحساب سرویس‌دهنده): {{ number_format($drive['monthly_usage']['requests']) }} درخواست · HEAD {{ number_format($drive['monthly_usage']['head']) }} · GET {{ number_format($drive['monthly_usage']['get']) }} · فهرست {{ number_format($drive['monthly_usage']['list']) }} · PUT {{ number_format($drive['monthly_usage']['put']) }} · POST {{ number_format($drive['monthly_usage']['post']) }} · DELETE {{ number_format($drive['monthly_usage']['delete']) }} · سایر {{ number_format($drive['monthly_usage']['other']) }} · چندبخشی {{ number_format($drive['monthly_usage']['multipart']) }}</div>
                    <div class="storage-muted">ترافیک ثبت‌شدهٔ این ماه: ارسال {{ \Illuminate\Support\Number::fileSize($drive['monthly_usage']['upload_bytes']) }} · دریافت {{ \Illuminate\Support\Number::fileSize($drive['monthly_usage']['download_bytes']) }} · رزرو دریافت‌های در حال انجام یا بررسی‌نشده {{ \Illuminate\Support\Number::fileSize($drive['monthly_usage']['reserved_download_bytes']) }} · درخواست‌های ناموفق {{ number_format($drive['monthly_usage']['failed']) }} · دریافت‌های بدون اندازهٔ پاسخ {{ number_format($drive['monthly_usage']['unknown_downloads']) }}</div>
                @else
                    <div class="storage-muted">دفتر ثبت محلی عملیات S3 نصب نشده است؛ پس از اجرای مهاجرت‌ها، شمارندهٔ درخواست‌ها و ترافیک در این صفحه نمایش داده می‌شود.</div>
                @endif

                <div class="storage-volumes">
                    @forelse($drive['volumes'] as $volume)
                        <div style="display:grid;gap:7px;padding:10px;border:1px solid var(--admin-border,#e5e9f0);border-radius:12px">
                            <a class="storage-volume" style="border:0;padding:0" href="{{ route('admin.storage.volume', $volume) }}">
                                <span><strong>{{ $volume->name }}</strong><br><small>{{ $volume->provider ?: $volume->driver }} · {{ $volume->driver === 'filesir' ? 'Workspace' : 'باکت' }}: {{ $volume->bucket ?: 'نامشخص' }} · {{ filled(data_get($volume->metadata, 'inventory_checked_at')) && ! filled(data_get($volume->metadata, 'inventory_error')) ? number_format($volume->object_count) . ' شیء واقعی · ' . (data_get($volume->metadata, 'inventory_source') === 'arvan_bucket_metrics' ? 'آمار خود آروان' : (data_get($volume->metadata, 'inventory_source') === 'filesir_account_usage_managed_index' ? 'نمایه فایل‌های FARAST' : 'فهرست اشیای فعلی')) . ' · دریافت ' . \Illuminate\Support\Carbon::parse(data_get($volume->metadata, 'inventory_checked_at'))->format('Y-m-d H:i') : 'موجودی دریافت نشده' }}</small></span>
                                <span class="storage-status {{ $volume->status === 'healthy' ? 'healthy' : '' }}">{{ $volume->status === 'healthy' ? 'سالم' : ($volume->status === 'error' ? 'خطا' : 'بررسی‌نشده') }}</span>
                            </a>
                            @if(data_get($volume->monthly_usage, 'available'))
                                <div class="storage-muted">مصرف همین باکت در ماه جاری: {{ number_format(data_get($volume->monthly_usage, 'requests', 0)) }} درخواست · ارسال {{ \Illuminate\Support\Number::fileSize(data_get($volume->monthly_usage, 'upload_bytes', 0)) }} · دریافت {{ \Illuminate\Support\Number::fileSize(data_get($volume->monthly_usage, 'download_bytes', 0)) }} · رزرو دریافت {{ \Illuminate\Support\Number::fileSize(data_get($volume->monthly_usage, 'reserved_download_bytes', 0)) }} · ناموفق {{ number_format(data_get($volume->monthly_usage, 'failed', 0)) }} · سایر {{ number_format(data_get($volume->monthly_usage, 'other', 0)) }}@if(data_get($volume->monthly_usage, 'unknown_downloads', 0) > 0) · دریافت با اندازه نامشخص {{ number_format(data_get($volume->monthly_usage, 'unknown_downloads', 0)) }}@endif</div>
                            @endif
                            @if($volume->provider === 'arvan' && $volume->drive_key === 'iran_primary')
                                @if(
                                    ! filled(data_get($volume->metadata, 'inventory_checked_at'))
                                    || ! is_numeric(data_get($volume->metadata, 'inventory_snapshot_used_bytes'))
                                    || ! is_numeric(data_get($volume->metadata, 'inventory_snapshot_object_count'))
                                    || ! in_array(data_get($volume->metadata, 'inventory_source'), ['arvan_bucket_metrics', 's3_list_objects_v2'], true)
                                    || filled(data_get($volume->metadata, 'inventory_error'))
                                )
                                    <div class="storage-alert">موجودی اولیه این باکت هنوز تأیید نشده است؛ تا ثبت موجودی معتبر، نوشتن بسته دانش جدید روی آروان متوقف می‌ماند.</div>
                                @endif
                                @php($usageReports = (array) data_get($volume->metadata, 'arvan_usage_reports', []))
                                @if(!empty($usageReports['checked_at']))
                                    <div class="storage-muted">
                                        گزارش رسمی مصرف حساب آروان:
                                        {{ !empty($usageReports['complete']) ? 'کامل' : 'ناقص' }}
                                        · {{ \Illuminate\Support\Carbon::parse($usageReports['checked_at'])->format('Y-m-d H:i') }}
                                        @if(!empty($usageReports['errors']))
                                            · خطاها: {{ implode('، ', array_keys((array) $usageReports['errors'])) }}
                                        @endif
                                        @if(!empty($usageReports['reports']))
                                            <details style="display:inline">
                                                <summary style="display:inline;cursor:pointer">مشاهده داده خام گزارش‌ها</summary>
                                                <pre style="white-space:pre-wrap;direction:ltr;text-align:left;max-height:260px;overflow:auto">{{ json_encode($usageReports['reports'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                                            </details>
                                        @endif
                                    </div>
                                @elseif(config('storage_management.arvan.management_api_key'))
                                    <div class="storage-muted">کلید مدیریتی تنظیم شده است؛ گزارش رسمی هنوز دریافت نشده است.</div>
                                @else
                                    <div class="storage-muted">گزارش رسمی مصرف حساب: کلید Machine User فقط‌خواندنی تنظیم نشده است؛ عددی حدس زده نمی‌شود.</div>
                                @endif
                            @endif
                        </div>
                    @empty
                        <div class="storage-muted">هنوز هاستی به این درایو اضافه نشده است.</div>
                    @endforelse
                </div>
            </article>
        @endforeach
    </section>

    <section class="storage-add">
        <h2>افزودن فضای ذخیره‌سازی</h2>
        <p class="storage-muted">برای اتصال S3-compatible یا Files.ir، اطلاعات دسترسی را به‌صورت JSON وارد کنید. کلیدها در پایگاه داده رمزنگاری می‌شوند و در صفحه نمایش داده نخواهند شد.</p>
        <form method="post" action="{{ route('admin.storage.store') }}" class="storage-form">
            @csrf
            <label>درایو مقصد<select name="drive_key" required>@foreach($driveOptions as $drive)<option value="{{ $drive['key'] }}">{{ $drive['title'] }} — {{ $drive['purpose'] }}</option>@endforeach</select></label>
            <label class="wide">اطلاعات اتصال API / سرویس‌دهنده<textarea name="connection_json" rows="8" required spellcheck="false" placeholder='S3: {"driver":"s3","provider":"arvan","region":"ir-central1","endpoint":"https://s3.ir-central1.arvanstorage.ir","bucket":"farast-knowledge-ir","health_check_interval_minutes":1440,"credentials":{"key":"ACCESS_KEY","secret":"SECRET_KEY","use_path_style_endpoint":true}}&#10;Files.ir: {"driver":"filesir","provider":"files.ir","endpoint":"https://my.files.ir/api/v1","workspace_id":123,"credentials":{"api_key":"FILES_IR_API_KEY"}}'></textarea></label>
            <div class="wide storage-muted">برای آروان فقط مقادیر نمونهٔ همین فرم را استفاده کنید و ACCESS_KEY و SECRET_KEY را با کلیدهای همان باکت جایگزین کنید. برای Files.ir درایو «مخزن عملیاتی محصولات ایران» را انتخاب کنید و از driver=filesir، endpoint=https://my.files.ir/api/v1، workspace_id و credentials.api_key استفاده کنید؛ API Key در فیلد credentials رمزنگاری‌شده ذخیره می‌شود. در حال حاضر از API مستند /uploads استفاده می‌شود و به قابلیت تکه‌ای یا Range که در مستند منتشرشده تضمین نشده متکی نیستیم. ظرفیت یا سهمیه کل آروان از API استاندارد S3 قابل دریافت نیست؛ عدد ساختگی نمایش داده نمی‌شود. هنگام ثبت اتصال، فقط مجوزهای نوشتن، خواندن و حذف با یک فایل آزمایشی بررسی و سپس پاک‌سازی می‌شوند؛ موجودی کامل باکت در این مرحله فهرست‌برداری نمی‌شود. برای دریافت آمار مصرف و تعداد اشیا، از بررسی دستی اتصال استفاده کنید؛ اگر سرویس‌دهنده آمار معتبر ارائه نکند، فهرست کامل S3 جداگانه خوانده می‌شود. بررسی خودکار روزانه فقط HEAD می‌زند تا عملیات غیرضروری و هزینه‌زا ایجاد نشود. کلیدهای محرمانه رمزنگاری‌شده ذخیره می‌شوند.</div>
            <div class="wide"><button class="storage-btn" type="submit"><i class="fa-solid fa-plug"></i> بررسی اتصال و افزودن هاست</button></div>
        </form>
    </section>
</div>
@endsection