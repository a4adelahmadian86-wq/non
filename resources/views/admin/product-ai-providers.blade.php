@extends('layouts.admin')
@section('admin-content')
<style>
.farast-control-page{max-width:1500px;margin:0 auto;padding:24px;color:var(--text-primary,#172033)}
.farast-control-page header{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:24px}
.farast-control-page h1{margin:6px 0 8px;font-size:1.55rem}
.farast-control-page h2{font-size:1.15rem;margin:0 0 12px}
.farast-control-page p,.farast-control-page small{color:var(--text-secondary,#64748b);line-height:1.8}
.farast-control-page .eyebrow{font-size:.72rem;letter-spacing:.08em;color:#64748b}
.farast-control-page .provider-summary-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:18px 0}
.farast-control-page .provider-summary-card{display:flex;flex-direction:column;gap:4px;padding:16px;border:1px solid var(--border,#dbe2ea);border-radius:12px;background:var(--surface,#fff);color:inherit;text-decoration:none}
.farast-control-page .provider-summary-card.is-active{border-color:var(--primary,#2563eb);box-shadow:0 0 0 1px var(--primary,#2563eb)}
.farast-control-page .provider-summary-card strong{font-size:1.6rem;color:var(--text-primary,#172033)}
.farast-control-page .provider-summary-card span{font-size:.8rem;color:var(--text-secondary,#64748b)}
.farast-control-page .control-card{background:var(--surface,#fff);border:1px solid var(--border,#dbe2ea);border-radius:14px;padding:20px;margin:18px 0}
.farast-control-page .control-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}
.farast-control-page label{display:flex;flex-direction:column;gap:6px;font-size:.9rem}
.farast-control-page input,.farast-control-page select{width:100%;min-width:0;border:1px solid var(--border,#cbd5e1);border-radius:8px;padding:10px;background:var(--surface,#fff);color:inherit}
.farast-control-page fieldset{border:1px solid var(--border,#cbd5e1);border-radius:10px;padding:12px;display:flex;flex-wrap:wrap;gap:14px}
.farast-control-page fieldset label,.farast-control-page .inline-check{display:flex;flex-direction:row;align-items:center;gap:7px}
.farast-control-page fieldset input,.farast-control-page .inline-check input{width:auto}
.farast-control-page button{border:0;border-radius:8px;padding:9px 14px;background:#1d4ed8;color:#fff;cursor:pointer}
.farast-control-page button.danger{background:#b91c1c}
.farast-control-page .control-success,.farast-control-page .control-error{padding:12px 16px;border-radius:9px;margin:12px 0}
.farast-control-page .control-success{background:#ecfdf5;color:#065f46}
.farast-control-page .control-error{background:#fef2f2;color:#991b1b}
.farast-control-page .table-wrap{overflow:auto}
.farast-control-page table{width:100%;border-collapse:collapse;min-width:950px}
.farast-control-page th,.farast-control-page td{padding:12px;border-bottom:1px solid var(--border,#e2e8f0);text-align:right;vertical-align:top}
.farast-control-page td form{display:inline-block;margin:3px}
.farast-control-page details{min-width:180px}
.farast-control-page details form{display:grid;grid-template-columns:repeat(2,minmax(130px,1fr));gap:10px;padding:12px 0}
.farast-control-page .wide{grid-column:1/-1}
@media(max-width:700px){.farast-control-page header{display:block}.farast-control-page{padding:12px}}
</style>
<div class="farast-control-page" dir="rtl">
<header>
    <div><span class="eyebrow">FARAST / AI CONTROL CENTER</span><h1>مرکز یکپارچه مدیریت هوش مصنوعی فراست</h1>
    <p>تمام کلیدها، حساب‌ها، مدل‌ها، سهمیه‌ها و سرویس‌های متنی، فایل، ناظر محصول و صوت از همین صفحه مدیریت می‌شوند.</p><p><small>توکن‌های داخلی ارتباط بین سرویس‌های خود فراست، API Key موتورهای هوش مصنوعی نیستند و فقط در Secret Manager محیط استقرار نگهداری می‌شوند.</small></p></div>
    <a href="{{ route('admin.index') }}">بازگشت به مرکز عملیات</a>
</header>
@if(session('status'))<div class="control-success">{{ session('status') }}</div>@endif
@if($errors->any())<div class="control-error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif


<section class="control-card">
    <h2>اعتبارنامه‌های عمومی و مسیرهای قدیمی AI</h2>
    <p>برای جلوگیری از شکستن قابلیت‌های موجود، ذخیره‌سازی اصلی این اعتبارنامه‌ها فعلاً حفظ شده؛ اما ورود و مدیریت آن‌ها فقط از همین مرکز انجام می‌شود. کلید ذخیره‌شده هرگز نمایش داده نمی‌شود.</p>
    <p><strong>نکتهٔ سهمیه:</strong> این کلیدهای قدیمی و حساب‌های pool محصول در دو مسیر مصرف جدا هستند؛ مصرف یکی در شمارندهٔ دیگری دیده نمی‌شود. یک کلید Gemini یا Groq را در هر دو بخش ثبت نکن، مگر اینکه مصرف مشترک آن را بیرون از فراست هم کنترل کنی. حساب‌های pool پایین برای بررسی فایل‌ها و ناظر محصولات‌اند.</p>
    <div class="control-grid">
        <form method="post" action="{{ route('admin.providers.ai.update') }}">@csrf
            <h3>Google Gemini — مسیر عمومی</h3>
            <label>API Key<input type="password" name="gemini_api_key" autocomplete="new-password" placeholder="{{ $legacyCredentialStatus['gemini'] ? 'کلید ذخیره شده؛ برای جایگزینی وارد کنید' : 'کلید Gemini' }}"></label>
            <label>مدل<input name="gemini_model" value="{{ $legacyModels['gemini'] }}" maxlength="120"></label>
            <button type="submit">ذخیره Gemini</button>
            <button type="button" onclick="farastProbe('{{ route('admin.providers.ai.test') }}','legacyGeminiStatus')">تست اتصال</button>
            <span id="legacyGeminiStatus" role="status"></span>
        </form>
        <form method="post" action="{{ route('admin.providers.groq.update') }}">@csrf
            <h3>Groq — دستیار و مسیرهای عمومی</h3>
            <label>API Key<input type="password" name="voice_groq_key" autocomplete="new-password" placeholder="{{ $legacyCredentialStatus['groq'] ? 'کلید ذخیره شده؛ برای جایگزینی وارد کنید' : 'کلید Groq' }}"></label>
            <label>مدل گفت‌وگو<input name="assistant_groq_model" value="{{ $legacyModels['groq'] }}" maxlength="120" required></label>
            <button type="submit">ذخیره Groq</button>
            <button type="button" onclick="farastProbe('{{ route('admin.providers.groq.test') }}','legacyGroqStatus')">تست اتصال</button>
            <span id="legacyGroqStatus" role="status"></span>
        </form>
        @if($canManageSettings)
        <form method="post" action="{{ route('admin.settings.update') }}">@csrf
            <h3>Files — مسیر پردازش فایل قدیمی</h3>
            <label>API Key<input type="password" name="files_api_key" autocomplete="new-password" placeholder="{{ $legacyCredentialStatus['files'] ? 'کلید ذخیره شده؛ برای جایگزینی وارد کنید' : 'کلید Files' }}"></label>
            <p><small>این اعتبارنامه در تنظیمات قدیمی سایت نگهداری می‌شود؛ تست مستقل آن در این نسخه موجود نیست.</small></p>
            <button type="submit">ذخیره کلید Files</button>
        </form>
        @endif
    </div>
</section>
@if($canManageVoice)
<section class="control-card">
    <h2>حساب‌های سرویس صوتی و گفتار</h2>
    <p>کلیدها و حساب‌های صوتی نیز در همین مرکز مدیریت می‌شوند. با خالی گذاشتن فیلد کلید، مقدار قبلی حفظ می‌شود.</p>
    <form method="post" action="{{ route('admin.voice.providers.update') }}" class="control-grid">@csrf
        <div>
            <h3>Gladia — تایپ زنده</h3>
            <label>API Key<input name="gladia_api_key" type="password" autocomplete="new-password" placeholder="{{ filled($gladia->credentials_array['api_key'] ?? null) ? 'کلید ثبت شده؛ برای تغییر وارد کنید' : 'Gladia API Key' }}"></label>
            <label class="inline-check"><input type="checkbox" name="gladia_enabled" value="1" @checked($gladia->enabled)> فعال باشد</label>
            <label>سقف ثانیه ماهانه<input type="number" name="gladia_quota_limit_seconds" min="0" value="{{ $gladia->quota_limit_seconds ?? 36000 }}"></label>
        </div>
        <div>
            <h3>Azure Speech — موتور پشتیبان</h3>
            <label>Subscription Key<input name="azure_subscription_key" type="password" autocomplete="new-password" placeholder="{{ filled($azure->credentials_array['subscription_key'] ?? null) ? 'کلید ثبت شده؛ برای تغییر وارد کنید' : 'Azure Speech key' }}"></label>
            <label>Region<input name="azure_region" value="{{ $azure->credentials_array['region'] ?? '' }}" placeholder="مثلاً eastus"></label>
            <label class="inline-check"><input type="checkbox" name="azure_enabled" value="1" @checked($azure->enabled)> فعال باشد</label>
            <label>سقف ثانیه ماهانه<input type="number" name="azure_quota_limit_seconds" min="0" value="{{ $azure->quota_limit_seconds ?? 0 }}"></label>
        </div>
        <div>
            <h3>Google Cloud Speech — موتور پشتیبان</h3>
            <label>Project ID<input name="google_project_id" value="{{ $google->credentials_array['project_id'] ?? '' }}"></label>
            <label>Service Account Email<input name="google_client_email" value="{{ $google->credentials_array['client_email'] ?? '' }}"></label>
            <label>Private Key<textarea name="google_private_key" rows="4" autocomplete="off" placeholder="{{ filled($google->credentials_array['private_key'] ?? null) ? 'کلید ثبت شده؛ برای تغییر وارد کنید' : '-----BEGIN PRIVATE KEY-----' }}"></textarea></label>
            <label>Region<input name="google_region" value="{{ $google->metadata['region'] ?? 'us' }}"></label>
            <label class="inline-check"><input type="checkbox" name="google_enabled" value="1" @checked($google->enabled)> فعال باشد</label>
            <label>سقف ثانیه ماهانه<input type="number" name="google_quota_limit_seconds" min="0" value="{{ $google->quota_limit_seconds ?? 0 }}"></label>
        </div>
        <div class="wide"><button type="submit">ذخیره حساب‌های صوتی</button></div>
    </form>
</section>
@endif
<script>
async function farastProbe(url, targetId) {
    const target = document.getElementById(targetId);
    target.textContent = 'در حال بررسی…';
    try {
        const response = await fetch(url, {headers:{'Accept':'application/json'}, credentials:'same-origin'});
        const result = await response.json();
        target.textContent = result.message || (response.ok ? 'اتصال پاسخ داد.' : 'تست ناموفق بود.');
    } catch (_) {
        target.textContent = 'خطای ارتباط با سرور.';
    }
}
</script>

<section class="control-card">
    <h2>افزودن حساب و کلید جدید</h2>
    <p>برای هر کلید یک رکورد مستقل بساز. چند کلید از یک سازمان فقط برای مدیریت امن کلیدها و دسترس‌پذیری‌اند و سهمیه را افزایش نمی‌دهند. برای هر ارائه‌دهنده فقط یک حساب/گروه سهمیه مجاز است؛ می‌توانی کلیدهای متعدد همان حساب را برای پایداری ثبت کنی. Cloudflare به‌صورت خودکار بر اساس شناسه حساب گروه‌بندی می‌شود؛ برای Groq و Gemini گروه سهمیه سازمان/پروژه اجباری است. ساخت یا چرخاندن حساب‌های جداگانه برای افزایش مصنوعی سهمیه رایگان انجام نمی‌شود. سقف‌های دستی فقط می‌توانند محدودیت را کمتر کنند.</p>
    <div class="provider-summary-grid">
        <a href="{{ route('admin.ai-providers.index') }}" class="provider-summary-card {{ $selectedProvider === null ? 'is-active' : '' }}">
            <small>همه موتورهای هوش مصنوعی</small>
            <strong>{{ (int) $providerCounts->sum() }}</strong>
            <span>کلید ثبت‌شده</span>
        </a>
        @foreach(['cloudflare'=>'Cloudflare Workers AI','groq'=>'Groq','gemini'=>'Gemini'] as $provider=>$label)
            <a href="{{ route('admin.ai-providers.index', ['provider' => $provider]) }}" class="provider-summary-card {{ $selectedProvider === $provider ? 'is-active' : '' }}">
                <small>{{ $label }}</small>
                <strong>{{ (int) ($providerCounts[$provider] ?? 0) }}</strong>
                <span>کلید ثبت‌شده</span>
            </a>
        @endforeach
    </div>
    <form method="post" action="{{ route('admin.product-ai-providers.store') }}" class="control-grid">@csrf
        <label>ارائه‌دهنده
            <select name="provider" required><option value="cloudflare" @selected(old('provider', $selectedProvider ?? 'cloudflare') === 'cloudflare')>Cloudflare Workers AI</option><option value="groq" @selected(old('provider', $selectedProvider ?? 'cloudflare') === 'groq')>Groq</option><option value="gemini" @selected(old('provider', $selectedProvider ?? 'cloudflare') === 'gemini') @disabled(! $geminiFreeAllowed)>Google Gemini (فقط توسعه محلی در پلن رایگان)</option></select>
        </label>
        <label>نام نمایشی حساب<input name="account_label" maxlength="120" required placeholder="مثلاً Cloudflare اصلی"></label>
        <label>گروه سهمیه مشترک<input name="quota_group" maxlength="120" pattern="[A-Za-z0-9._:-]+" placeholder="برای Groq/Gemini الزامی؛ برای Cloudflare خودکار"><small>گروه Cloudflare همیشه از شناسه حساب ساخته می‌شود؛ برای Groq/Gemini کلیدهای یک سازمان/پروژه را با گروه یکسان ثبت کن. مقدار دستی برای Cloudflare نادیده گرفته می‌شود.</small></label>
        <label>شناسه حساب / Account ID (برای Cloudflare الزامی)<input name="account_identifier" maxlength="180" placeholder="Cloudflare Account ID؛ برای بقیه اختیاری"></label>
        <label>API Key<input name="api_key" type="password" maxlength="5000" autocomplete="new-password" required></label>
        <label>مدل تحلیل متن (اختیاری)<input name="text_model" maxlength="180" placeholder="خالی = مدل پیش‌فرض معتبر"></label>
        <label>مدل تحلیل تصویر (اختیاری)<input name="vision_model" maxlength="180" placeholder="خالی = مدل پیش‌فرض معتبر"></label>
        <label>مدل پردازش صوت (اختیاری)<input name="audio_model" maxlength="180" placeholder="خالی = مدل پیش‌فرض معتبر"></label>
        <fieldset><legend>قابلیت‌های مجاز</legend>
            <label><input type="checkbox" name="capabilities[]" value="text" checked> تحلیل متن</label>
            <label><input type="checkbox" name="capabilities[]" value="vision"> تحلیل تصویر</label>
            <label><input type="checkbox" name="capabilities[]" value="audio"> پردازش صوت</label>
        </fieldset>
        <label>درخواست در دقیقه<input type="number" name="requests_per_minute" min="1"></label>
        <label>درخواست در روز<input type="number" name="requests_per_day" min="1"></label>
        <label>درخواست در ماه<input type="number" name="requests_per_month" min="1"></label>
        <label>توکن در دقیقه<input type="number" name="tokens_per_minute" min="1"></label>
        <label>توکن در روز<input type="number" name="tokens_per_day" min="1"></label>
        <label>توکن در ماه<input type="number" name="tokens_per_month" min="1"></label>
        <label>حداکثر درخواست هم‌زمان<input type="number" name="max_concurrency" min="1" max="1000" value="1" required></label>
        <small>برای Groq Free، سقف‌های محافظه‌کارانهٔ مشترک گروه: حداکثر ۲۵ درخواست/دقیقه برای متن و ۲۰ درخواست/دقیقه در صورت فعال‌بودن صوت (محدودیت سخت‌گیرانه‌تر Whisper)، ۸٬۰۰۰ توکن/دقیقه، ۹۰۰ درخواست/روز و ۱۸۰٬۰۰۰ توکن/روز. مقادیر دستی فقط کمتر می‌شوند؛ هیچ مقدار بالاتری پذیرفته نمی‌شود.</small>
        <label>اولویت (عدد کمتر = اولویت بیشتر)<input type="number" name="priority" min="1" value="100" required></label>
        <fieldset class="control-wide"><legend>تأییدهای الزامی</legend>
            <label><input type="checkbox" name="free_tier_confirmed" value="1" required> این حساب روی پلن رایگان است؛ ارتقای پولی، پرداخت به‌ازای مصرف یا مسیر صورتحساب پولی فعال نیست.</label>
            <small>Cloudflare Workers Free روزانه ۱۰٬۰۰۰ Neurons برای کل حساب دارد؛ مصرف سرویس‌های دیگر هم از همین سهمیه کم می‌کند و شمارندهٔ فراست فقط درخواست‌های همین broker را می‌بیند. برای جلوگیری از هزینه، فقط حساب Workers Free اختصاصی و بدون صورتحساب پولی ثبت کن. Workers Paid و Groq Developer می‌توانند هزینه ایجاد کنند.</small>
            <label><input type="checkbox" name="provider_terms_confirmed" value="1" required> این کلید متعلق به سازمان/پروژهٔ واقعی است؛ کلیدهای همان سازمان در یک گروه سهمیه مشترک ثبت می‌شوند و از حساب‌های جداگانه برای دورزدن سقف رایگان استفاده نمی‌کنم.</label>
            <label><input type="checkbox" name="privacy_confirmed" value="1" required> شرایط پردازش داده و حریم خصوصی این ارائه‌دهنده را بررسی کرده‌ام.</label>
            <label><input type="checkbox" name="content_training_confirmed" value="1"> برای Gemini Free در توسعهٔ محلی می‌پذیرم که ورودی/خروجی برای بهبود محصولات Google استفاده و توسط بازبین انسانی بررسی شود؛ هیچ داده حساس، محرمانه، شخصی، فایل یا خلاصه مشتق‌شده از فایل ارسال نمی‌کنم.</label>
            <small>Gemini Free به‌صورت پیش‌فرض در همه محیط‌ها غیرفعال است. فقط پس از بررسی شرایط سنی/منطقه‌ای Google و برای آزمایش خصوصی محلی می‌توان با متغیر PRODUCT_AI_GEMINI_FREE_LOCAL_TESTING=true آن را موقتاً مجاز کرد. اگر API Client برای کاربران EEA، سوئیس یا بریتانیا در دسترس باشد، Paid Services با Cloud Billing فعال الزامی است؛ این پروژه مسیر پولی را پشتیبانی نمی‌کند.</small>
            <label><input type="checkbox" name="zdr_confirmed" value="1"> برای حساب Groq، فعال‌بودن Zero Data Retention را در خود حساب بررسی و تأیید کرده‌ام.</label>
            <label><input type="checkbox" name="vision_privacy_confirmed" value="1"> ارسال محتوای خام تصویر به این ارائه‌دهنده را جداگانه تأیید می‌کنم.</label>
            <label><input type="checkbox" name="audio_privacy_confirmed" value="1"> ارسال بایت‌های صوتی به این ارائه‌دهنده را جداگانه تأیید می‌کنم.</label>
        </fieldset>
        <div class="control-wide"><button type="submit">ذخیره حساب به‌صورت غیرفعال</button></div>
    </form>
</section>

<section class="control-card" style="margin-top:18px">
    <h2>حساب‌های ثبت‌شده</h2>
    <p>کلیدها فقط به‌صورت رمزنگاری‌شده در پایگاه داده نگهداری می‌شوند؛ مقدار اصلی هیچ‌گاه در صفحه نمایش داده نمی‌شود. حساب جدید پس از ثبت باید جداگانه تست و فعال شود.</p>
    <div style="overflow:auto"><table style="width:100%;border-collapse:collapse">
        <thead><tr><th>ارائه‌دهنده / حساب</th><th>مدل و قابلیت‌ها</th><th>گروه سهمیه</th><th>وضعیت</th><th>مصرف امروز</th><th>عملیات</th></tr></thead>
        <tbody>
        @forelse($accounts as $account)
            <tr>
                <td><strong>{{ strtoupper($account->provider) }}</strong><br>{{ $account->account_label }}</td>
                <td>
                    @foreach(($account->models ?? []) as $capability=>$model)
                        <small>{{ $capability }}: {{ $model }}</small><br>
                    @endforeach
                    <small>{{ implode(', ', $account->capabilities ?? []) }}</small>
                </td>
                <td>{{ $account->quota_group }}</td>
                <td>
                    @if($account->provider === 'gemini' && ! $geminiFreeAllowed)
                        <strong>مسدود با تنظیمات فعلی</strong><br><small>Gemini Free پیش‌فرض خاموش است؛ فقط با تأیید سیاست‌ها و تنظیم صریح برای تست محلی قابل فعال‌سازی است.</small>
                    @else
                        {{ $account->enabled ? 'فعال' : 'غیرفعال' }}<br><small>{{ $account->cooldown_until?->isFuture() ? 'در انتظار پایان محدودیت' : ($account->last_success_at ? 'آخرین موفقیت: '.$account->last_success_at->format('Y-m-d H:i') : 'هنوز تست موفق ندارد') }}</small>
                    @endif
                </td>
                <td>{{ (int) ($usage[$account->provider.'|'.$account->quota_group]->requests ?? 0) }} درخواست<br>{{ number_format((int) ($usage[$account->provider.'|'.$account->quota_group]->tokens ?? 0)) }} توکن
                    <br><small>سقف روزانه: {{ $account->requests_per_day ?? 'اعلام‌نشده' }} درخواست</small>
                    @if($account->provider === 'cloudflare')
                        <br><small>Neurons امروز: {{ number_format((int) ($usage[$account->provider.'|'.$account->quota_group]->provider_units ?? 0)) }} / {{ number_format(min(10000, (int) ($account->daily_provider_units_limit ?? 10000))) }} (سقف رایگان سخت)</small>
                    @endif
                    @if(data_get($account->metadata, 'last_rate_limits'))
                        <br><small>باقی‌مانده اعلامی API: {{ data_get($account->metadata, 'last_rate_limits.requests_remaining', 'ناموجود') }} درخواست / {{ data_get($account->metadata, 'last_rate_limits.tokens_remaining', 'ناموجود') }} توکن</small>
                    @endif
                </td>
                <td>
                    <details><summary>تنظیمات حساب</summary>
                    <form method="post" action="{{ route('admin.product-ai-providers.update', $account) }}">@csrf @method('PUT')
                        <input type="hidden" name="provider" value="{{ $account->provider }}">
                        <label>نام حساب<input name="account_label" value="{{ $account->account_label }}" required></label>
                        <label>شناسه حساب<input name="account_identifier" value="{{ $account->account_identifier }}"></label>
                        <label>گروه سهمیه<input name="quota_group" value="{{ $account->quota_group }}" required></label>
                        <label>کلید جدید (خالی = بدون تغییر)<input type="password" name="api_key" autocomplete="new-password"></label>
                        <label>مدل متن<input name="text_model" value="{{ data_get($account->models, 'text') }}"></label>
                        <label>مدل تصویر<input name="vision_model" value="{{ data_get($account->models, 'vision') }}"></label>
                        <label>مدل صوت<input name="audio_model" value="{{ data_get($account->models, 'audio') }}"></label>
                        <fieldset><legend>قابلیت‌ها</legend>
                            @foreach(['text'=>'متن','vision'=>'تصویر','audio'=>'صوت'] as $cap=>$label)
                                <label><input type="checkbox" name="capabilities[]" value="{{ $cap }}" @checked(in_array($cap, $account->capabilities ?? [], true))>{{ $label }}</label>
                            @endforeach
                        </fieldset>
                        <label>درخواست/دقیقه<input type="number" name="requests_per_minute" value="{{ $account->requests_per_minute }}"></label>
                        <label>درخواست/روز<input type="number" name="requests_per_day" value="{{ $account->requests_per_day }}"></label>
                        <label>درخواست/ماه<input type="number" name="requests_per_month" value="{{ $account->requests_per_month }}"></label>
                        <label>توکن/دقیقه<input type="number" name="tokens_per_minute" value="{{ $account->tokens_per_minute }}"></label>
                        <label>توکن/روز<input type="number" name="tokens_per_day" value="{{ $account->tokens_per_day }}"></label>
                        <label>توکن/ماه<input type="number" name="tokens_per_month" value="{{ $account->tokens_per_month }}"></label>
                        <label>هم‌زمان<input type="number" name="max_concurrency" min="1" value="{{ $account->max_concurrency }}" required></label>
                        <label>اولویت<input type="number" name="priority" min="1" value="{{ $account->priority }}" required></label>
                        <input type="hidden" name="free_tier_confirmed" value="0">
                        <label><input type="checkbox" name="free_tier_confirmed" value="1" @checked($account->free_tier_confirmed)> طرح رایگان تأیید شده</label>
                        <input type="hidden" name="provider_terms_confirmed" value="0">
                        <label><input type="checkbox" name="provider_terms_confirmed" value="1" @checked($account->provider_terms_confirmed)> شرایط استفاده تأیید شده</label>
                        <input type="hidden" name="privacy_confirmed" value="0">
                        <label><input type="checkbox" name="privacy_confirmed" value="1" @checked($account->privacy_confirmed)> حریم خصوصی تأیید شده</label>
                        <input type="hidden" name="content_training_confirmed" value="0">
                        <label><input type="checkbox" name="content_training_confirmed" value="1" @checked($account->content_training_confirmed)> استفاده از داده برای بهبود محصولات Google (Gemini Free)</label>
                        <input type="hidden" name="vision_privacy_confirmed" value="0">
                        <label><input type="checkbox" name="vision_privacy_confirmed" value="1" @checked($account->vision_privacy_confirmed)> ارسال تصویر مجاز</label>
                        <input type="hidden" name="audio_privacy_confirmed" value="0">
                        <label><input type="checkbox" name="audio_privacy_confirmed" value="1" @checked($account->audio_privacy_confirmed)> ارسال صوت مجاز</label>
                        <input type="hidden" name="zdr_confirmed" value="0">
                        <label><input type="checkbox" name="zdr_confirmed" value="1" @checked($account->zdr_confirmed)> ZDR حساب Groq تأیید شده</label>
                        <button type="submit">ذخیره تنظیمات (حساب غیرفعال می‌شود تا دوباره تست شود)</button>
                    </form></details>
                    <form method="post" action="{{ route('admin.product-ai-providers.test', $account) }}">@csrf
                        <button type="submit">تست کلید و مدل</button>
                    </form>
                    <form method="post" action="{{ route('admin.product-ai-providers.toggle', $account) }}">@csrf @method('PATCH')
                        <button type="submit">{{ $account->enabled ? 'غیرفعال‌سازی' : 'فعال‌سازی' }}</button>
                    </form>
                    <form method="post" action="{{ route('admin.product-ai-providers.destroy', $account) }}" onsubmit="return confirm('حذف این حساب و کلید آن؟')">@csrf @method('DELETE')
                        <button type="submit">حذف</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="6">هنوز حسابی برای سرویس بررسی فایل‌ها ثبت نشده است.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    <div>{{ $accounts->links() }}</div>
</section>

<section class="control-card" style="margin-top:18px">
    <h2>آمادگی واقعی سرویس بررسی فایل و ناظر</h2>
    <p>این شاخص‌ها مستقیماً از broker عملیاتی خوانده می‌شوند؛ صرف ثبت کلید یا پاسخ‌گویی API به معنی آماده‌بودن موتور نیست.</p>
    <div class="provider-summary-grid">
        <div class="provider-summary-card">
            <small>حساب‌های ثبت‌شده</small>
            <strong>{{ number_format((int) ($productAiReadiness['account_count'] ?? 0)) }}</strong>
            <span>حساب دارای اعتبارنامه</span>
        </div>
        <div class="provider-summary-card">
            <small>حساب‌های فعال</small>
            <strong>{{ number_format((int) ($productAiReadiness['enabled_account_count'] ?? 0)) }}</strong>
            <span>پس از تست موفق و فعال‌سازی</span>
        </div>
        <div class="provider-summary-card">
            <small>تحلیل متن فایل</small>
            <strong>{{ ($productAiReadiness['ready_for_file_text'] ?? false) ? 'آماده' : 'آماده نیست' }}</strong>
            <span>مدل دارای ظرفیت و سهمیه</span>
        </div>
        <div class="provider-summary-card">
            <small>تحلیل تصویر</small>
            <strong>{{ ($productAiReadiness['ready_for_vision'] ?? false) ? 'آماده' : 'آماده نیست' }}</strong>
            <span>مدل بینایی با تأیید حریم خصوصی</span>
        </div>
        <div class="provider-summary-card">
            <small>بازبینی مشخصات محصول</small>
            <strong>{{ ($productAiReadiness['ready_for_product_metadata'] ?? false) ? 'آماده' : 'آماده نیست' }}</strong>
            <span>ظرفیت مجاز برای بازبینی محصول</span>
        </div>
        <div class="provider-summary-card">
            <small>پردازش صوتِ فایل</small>
            <strong>{{ ($productAiReadiness['ready_for_audio'] ?? false) ? 'آماده' : 'آماده نیست' }}</strong>
            <span>مجزا از دستیار صوتی</span>
        </div>
    </div>
    <p><strong>وضعیت کلی بررسی فایل:</strong>
        @if(($productAiReadiness['ready_for_file_text'] ?? false) && ($productAiReadiness['ready_for_vision'] ?? false))
            متن و تصویر هر دو ظرفیت عملیاتی دارند.
        @else
            هنوز کامل نیست؛ برای راه‌اندازی کامل، هم تحلیل متن فایل و هم تحلیل تصویر باید از حساب‌های تأییدشده ظرفیت داشته باشند.
        @endif
    </p>
</section>


<section class="control-card" style="margin-top:18px">
    <h2>وضعیت یکپارچه اتصال و سلامت ارائه‌دهندگان</h2>
    <p>وضعیت پیکربندی، دسترسی API، تأیید اتصال و آمادگی مدل از کاتالوگ عملیاتی موجود خوانده می‌شود.</p>
    <div style="overflow:auto">
        <table style="width:100%;border-collapse:collapse;min-width:1000px">
            <thead><tr><th>ارائه‌دهنده</th><th>نوع</th><th>مدل</th><th>قابلیت‌ها</th><th>وضعیت</th><th>دسترسی API</th><th>تأیید اتصال</th><th>آمادگی مدل</th><th>آمادگی قابلیت‌ها</th><th>آخرین موفقیت</th><th>آخرین خطا</th><th>علت آخرین خطا</th><th>اولویت</th><th>سهمیه</th><th>جزئیات</th></tr></thead>
            <tbody>
            @forelse($providers as $provider)
                <tr>
                    <td>{{ $provider['name'] }}</td>
                    <td>{{ strtoupper($provider['type']) }}</td>
                    <td>{{ $provider['model'] ?: '—' }}</td>
                    <td>{{ implode(', ', $provider['capabilities']) }}</td>
                    <td>{{ match($provider['status']) { 'healthy' => 'اتصال تأییدشده و آماده', 'unverified' => 'پیکربندی شده · تأییدنشده', 'configured' => 'اعتبارنامه ثبت شده · نیازمند تست', 'unavailable' => 'اعتبارنامه موجود نیست', 'degraded' => 'نیازمند بررسی؛ API یا مدل ناقص', 'stale' => 'آخرین بررسی منقضی شده؛ تست مجدد لازم است', 'unconfigured' => 'اعتبارنامه ناقص', 'disabled' => 'غیرفعال', default => $provider['status'] } }}</td>
                    <td>{{ ($provider['api_reachable'] ?? false) ? 'در دسترس' : 'تأییدنشده / قطع' }}</td>
                    <td>{{ ($provider['connection_verified'] ?? false) ? 'تأییدشده' : 'تأییدنشده' }}</td>
                    <td>{{ ($provider['ready'] ?? false) ? 'آماده' : 'آماده نیست' }}</td>
                    <td>@if(!empty($provider['capability_readiness']))@foreach($provider['capability_readiness'] as $capability => $ready)<span>{{ $capability }}: {{ $ready ? 'آماده' : 'ناموجود' }}</span>@if(!$loop->last) · @endif @endforeach @else—@endif</td>
                    <td>{{ $provider['last_success_at'] ?? 'هنوز ثبت نشده' }}</td>
                    <td>{{ $provider['last_failure_at'] ?? '—' }}</td>
                    <td>{{ $provider['last_failure_code'] ?? '—' }}</td>
                    <td>{{ $provider['priority'] }}</td>
                    <td>{{ $provider['quota'] ? number_format($provider['quota']['used']) . ' / ' . ($provider['quota']['limit'] === null ? '∞' : number_format($provider['quota']['limit'])) : '—' }}</td>
                    <td>@if($provider['type'] === 'voice')<a href="{{ route('admin.providers.voice.test', $provider['provider']) }}" target="_blank" rel="noopener noreferrer">آخرین وضعیت ثبت‌شده</a>@else—@endif</td>
                </tr>
            @empty
                <tr><td colspan="15">هنوز اطلاعاتی از کاتالوگ عملیاتی ارائه‌دهندگان ثبت نشده است.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
</div>
@endsection
