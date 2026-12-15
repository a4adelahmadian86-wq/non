# اتصال Files.ir به فضای ذخیره‌سازی مرکزی

این اتصال یک درایور مقصد برای `StorageManager` است؛ هیچ مسیر مستقیمی از کنترلر محصول به API فایلز اضافه نمی‌کند.

## قرارداد API

مبنای پیاده‌سازی، فایل Swagger عمومی پروژه [Files.ir WordPress Backup](https://github.com/SaeedFard/Files.ir-Wordpress-Backup/blob/main/swagger.yaml) است. این یک نسخه عمومی از قرارداد است و جایگزین تأیید عملی با حساب واقعی Files.ir نیست.

- API root پیش‌فرض: `https://my.files.ir/api/v1` (قابل تنظیم با `FILES_IR_API_ENDPOINT`)
- احراز هویت: `Authorization: Bearer <token>`
- بارگذاری: `POST /uploads` با multipart/form-data؛ فیلدهای `file` و `relativePath` و در صورت نیاز `workspaceId` و `parentId`
- سهمیه: `GET /user/space-usage`؛ اندازه‌ها برحسب بایت
- فهرست: `GET /drive/file-entries`
- دریافت: `GET /file-entries/{entryId}`
- حذف: انتقال به زباله‌دان با `POST /file-entries/delete` و سپس حذف دائمی همان شناسه. retry حذف، فایل منتقل‌شده به زباله‌دان را دوباره پیدا می‌کند.

## افزودن اتصال در پنل فضای ذخیره‌سازی

در پنل مدیریت، درایو `foreign_primary` یا `foreign_backup` را انتخاب و JSON زیر را با مقادیر حساب خود تکمیل کنید:

```json
{
  "driver": "files_ir",
  "endpoint": "https://my.files.ir/api/v1",
  "workspace_id": 0,
  "parent_id": 0,
  "credentials": {
    "token": "FILES_IR_TOKEN",
    "workspace_id": 0,
    "parent_id": 0
  }
}
```

شناسه فضای کاری صفر به معنی فضای شخصی است. اگر workspace دارید، شناسه عددی آن را جایگزین کنید. هر workspace فقط یک‌بار در سامانه ثبت می‌شود؛ parent_id نیز بخشی از محدودهٔ اتصال است، اما سهمیه در سطح workspace مشترک است و نباید با چند Volume دوباره شمرده شود. توکن فقط در فرم امن پنل وارد می‌شود و در ستون رمزنگاری‌شده credentials همان StorageVolume ذخیره می‌شود. توکن را در Git، Issue، PR، گزارش یا گفتگو قرار ندهید.

## کنترل‌های ایمنی و محدودیت‌های تأییدشده

- فقط HTTPS و دامنه `files.ir` یا زیردامنه آن پذیرفته می‌شود؛ redirect دنبال نمی‌شود و TLS verification فعال است.
- توکن در پیام خطا یا log قرار نمی‌گیرد.
- پیش از استفاده، آزمون بارگذاری، دریافت، SHA-256 و حذف واقعی انجام می‌شود.
- اندازه upload با پاسخ `fileEntry.file_size` و اندازه دریافت‌شده کنترل می‌شود؛ انتقال مدیریت‌شده پس از upload مجدداً دریافت و checksum آن تطبیق داده می‌شود.
- سهمیه از endpoint خود Files.ir خوانده می‌شود؛ فهرست اشیا اگر از سقف صفحه‌بندی عبور کند به‌عنوان inventory کامل یا قابلیت list علامت نمی‌خورد.
- اتصال Files.ir فقط به درایوهای خارج از ایران قابل ثبت است؛ سیاست فایل‌های حیاتی ایران و بکاپ مستقل تغییر نمی‌کند.
- در Swagger بررسی‌شده، TUS یا پروتکل resumable رسمی مستند نیست. این درایور ادعای resumable/chunked ندارد و upload فعلی multipart است.
- API عمومی بررسی‌شده دربارهٔ checksum قابل اتکای مستقل یا byte-range download تضمین نداده است؛ به همین دلیل checksum مقصد با دریافت مجدد فایل بررسی می‌شود و `streamRange` از دریافت کامل فایل به فایل موقت استفاده می‌کند.
- آزمون end-to-end با توکن واقعی، workspace واقعی، محدودیت حجم حساب و رفتار حذف دائمی باید پیش از فعال‌سازی تولید اجرا شود. تا آن زمان Volume را در وضعیت غیرفعال نگه دارید.

## معیار پذیرش

1. ثبت اتصال فقط پس از موفقیت آزمون read/write/delete و دریافت سهمیه سالم شود.
2. upload، exists، size، download، streamRange، delete و transfer از مسیر StorageManager کار کنند.
3. انتقال از quarantine خصوصی پس از بازرسی انجام شود و checksum فایل مقصد تأیید شود.
4. خطای 401/403/422، timeout، پاسخ ناقص، حذف ناقص و فهرست ناقص هیچ‌گاه به وضعیت تأییدشده جعلی تبدیل نشوند.
5. رفتار واقعی uploadهای بزرگ با حساب Files.ir سنجیده شود؛ قابلیت ادامه از نقطه قطع تا زمان اثبات مستند و آزمایش‌شده فعال یا تبلیغ نشود.
