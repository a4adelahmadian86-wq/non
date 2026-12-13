@extends('layouts.admin')
@section('admin-content')
<div class="farast-control-page" dir="rtl">
<header><div><span class="eyebrow">INTEGRATIONS / API</span><h1>یکپارچه‌سازی سرویس‌های جانبی</h1><p>مدیریت سرویس‌های جانبی مانند Canva. تمام کلیدها و حساب‌های هوش مصنوعی فقط در مرکز یکپارچه AI مدیریت می‌شوند.</p></div><a href="{{ route('admin.index') }}">بازگشت به مرکز عملیات</a></header>
@if(session('status'))<div class="control-success">{{ session('status') }}</div>@endif
<section class="control-card" style="margin-bottom:18px">
    <h2>مرکز مدیریت هوش مصنوعی</h2>
    <p>کلیدها و حساب‌های Gemini، Groq، Cloudflare، سرویس‌های فایل و سرویس‌های صوتی از یک صفحه مدیریت می‌شوند.</p>
    <a class="control-link" href="{{ route('admin.ai-providers.index') }}">ورود به مرکز یکپارچه مدیریت هوش مصنوعی</a>
</section>
<section class="control-grid">
<article class="control-card"><div class="provider-head"><strong>Canva Connect</strong><span class="{{ $canvaConfigured?'ok':'warn' }}">{{ $canvaConfigured?'تنظیم شده':'NOT CONFIGURED' }}</span></div>
<p>اتصال رسمی OAuth 2.0 + PKCE برای دسترسی کاربر به طراحی‌ها و جریان‌های Canva. پس از اتصال، مسیرهای server-side برای فهرست طراحی‌ها، ایجاد طراحی، import فایل و export job در دسترس‌اند.</p>
<form method="post" action="{{ route('admin.integrations.canva.save') }}">@csrf
<label>Client ID<input name="canva_client_id" placeholder="Client ID"></label>
<label>Client Secret<input type="password" name="canva_client_secret" placeholder="{{ $canvaConfigured?'Secret تنظیم شده؛ برای جایگزینی وارد کنید':'Client Secret' }}" autocomplete="new-password"></label>
<label>Redirect URI<input name="canva_redirect_uri" type="url" placeholder="https://example.com/integrations/canva/callback"></label>
<label>Scopes<input name="canva_scopes" value="design:meta:read design:content:read design:content:write asset:read asset:write"></label>
<button type="submit">ذخیره تنظیمات Canva</button></form>
<div class="control-status">{{ $canvaConnected?'اتصال کاربر فعلی برقرار است.':'اتصال کاربر فعلی برقرار نیست.' }}</div>
@if($canvaConfigured)<a class="control-link" href="{{ route('canva.connect') }}">اتصال / ورود به Canva</a>@endif
</article>
</section>
</div>
@endsection