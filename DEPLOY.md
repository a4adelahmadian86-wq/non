# استقرار Production فراست

این راهنما برای استقرار برنامه اصلی Laravel است؛ سرویس گفتار آنلاین در مخزن مستقل Voice-typing مدیریت می‌شود و نباید با سرویس‌های کمکی همین مخزن یکی فرض شود.

## پیش‌نیازها

- PHP 8.2+ با افزونه‌های موردنیاز Composer و ZipArchive
- Composer
- Node.js 22 و npm روی Build Runner برای ساخت دارایی‌های PDF.js و runtimeهای مرورگری Python/SQLite (روی سرور Production لازم نیست، اگر پوشه‌های ساخته‌شده همراه Release منتشر شوند)
- MySQL یا PostgreSQL؛ SQLite فقط برای تست و محیط‌های سبک
- وب‌سرور با document root دقیقاً روی پوشه `public/`
- دسترسی نوشتن محدود برای `storage/` و `bootstrap/cache/`
- یک Secret Manager برای `APP_KEY`، رمز دیتابیس، کلید بکاپ و کلیدهای ارائه‌دهندگان
- Cron برای اجرای Scheduler لاراول
- Worker مدیریت‌شده یا اجرای Worker زمان‌بندی‌شده (یکی از این دو روش، نه هر دو)

## آماده‌سازی محیط

1. فایل `.env.example` را به `.env` کپی کنید.
2. همه placeholderها را در Secret Manager/Environment میزبان تکمیل کنید؛ فایل واقعی `.env` را در Git قرار ندهید.
3. `APP_ENV=production`، `APP_DEBUG=false` و `APP_URL=https://...` را بررسی کنید.
4. `APP_KEY` را فقط یک بار برای این محیط تولید کنید (مثلاً با `php artisan key:generate --show` در محیط امن)، در Secret Manager نگه دارید و هنگام Deployهای بعدی regenerate نکنید.
5. `FARAST_KNOWLEDGE_ENCRYPTION_KEY` کلید مستقل ۳۲ بایتی رمزنگاری authenticated بسته‌های دانش است و فقط در محیط Laravel می‌ماند، نه Git و نه DB. در محیط محلی پس از دریافت نسخه، `php artisan farast:configure-knowledge-encryption-key` آن را در `.env` تولید و ذخیره می‌کند و مقدارش را نمایش نمی‌دهد؛ در هاست از Secret Manager استفاده کنید. بدون این کلید انتشار بستهٔ دانش عمداً متوقف می‌شود.
   این کلید را در محل امن و مستقل از باکت آروان پشتیبان‌گیری کنید و هرگز آن را دوباره تولید نکنید؛ از دست‌رفتن کلید به معنی غیرقابل‌خواندن‌شدن بسته‌های رمزنگاری‌شده است.
6. `FARAST_BACKUP_ENCRYPTION_KEY` را جداگانه و تصادفی تولید کنید؛ آن را در همان محل یا همان حسابی که بکاپ‌ها ذخیره می‌شوند نگه ندارید.
7. `FARAST_VOICE_TOKEN` باید با مقدار متناظر در سرویس Voice-typing یکسان باشد. کلیدهای Gemini، Groq، Kavenegar و سرویس‌های کمکی نیز فقط در محیط سرور تنظیم شوند.
8. SMTP را با `MAIL_HOST`، `MAIL_PORT`، `MAIL_USERNAME`، `MAIL_PASSWORD` و `MAIL_ENCRYPTION` پیکربندی کنید؛ بدون این مقادیر ارسال ایمیل Production را تأییدشده تلقی نکنید.

### مسیر پشتیبان رایگان هوش مصنوعی

- برای استفاده از Cloudflare Workers AI، مقدار `FARAST_AI_GATEWAY_FALLBACK_URL` را به شکل `https://api.cloudflare.com/client/v4/accounts/{ACCOUNT_ID}/ai` تنظیم کنید؛ شناسه حساب واقعی را جایگزین کنید.
- مقدار `FARAST_AI_GATEWAY_FALLBACK_MODEL` را `@cf/openai/gpt-oss-20b` و مقدار `FARAST_AI_GATEWAY_FALLBACK_GATEWAY_ID` را `default` قرار دهید.
- توکن Cloudflare باید فقط مجوزهای `AI Gateway Read`، `AI Gateway Edit` و `Workers AI Read` را داشته باشد. برای همه درخواست‌های مدل، برنامه شناسه Gateway را می‌فرستد و ثبت لاگ و محتوای درخواست را غیرفعال می‌کند. مجوز R2 لازم نیست. برای Laravel و سرویس Product Supervisor دو توکن جداگانه بسازید و آن‌ها را در محیط همان سرویس نگه دارید.
- در حالت `FARAST_VOICE_LOCAL_SPEECH_ENABLED=true` نشانی عمومی Cloudflare عمداً رد می‌شود تا حالت فقط-محلی به سرویس ابری نشت نکند.
- endpoint اصلی Product Supervisor همان سرویس موجود `farast-product-supervisor` در `render.yaml` است؛ آن را دوباره پیاده‌سازی نکنید. Render Free فقط میزبان stateless پردازش است: ۰٫۱ CPU و ۰٫۱ CPU و ۵۱۲ MiB RAM، سقف ۷۵۰ ساعت ماهانه، sleep پس از ۱۵ دقیقه بی‌درخواستی، بدون دیسک پایدار و بدون SLA. فایل، دانش و صف روی آن ذخیره نمی‌شوند.
- مقدارهای `FARAST_PRODUCT_SUPERVISOR_URL` و `FARAST_PRODUCT_SUPERVISOR_TOKEN` به URL HTTPS و توکن همین سرویس Render اشاره می‌کنند. مقدارهای `FARAST_PRODUCT_SUPERVISOR_FALLBACK_URL` و `FARAST_PRODUCT_SUPERVISOR_FALLBACK_TOKEN` به گرهٔ داخلی Runflare اشاره می‌کنند که باید با `SUPERVISOR_OFFLINE_MODE=true` اجرا شود؛ روی Runflare کلید Cloudflare/Gemini/Groq قرار ندهید.
- Back4App برای endpoint پایدار انتخاب نشده است: راهنمای رسمی Back4App می‌گوید URL رایگان Container پس از ۶۰ دقیقه منقضی می‌شود. Render و Runflare نیز تا زمان استقرار، health/readiness و آزمون end-to-end، در Production فعال محسوب نمی‌شوند.
- Product Supervisor برای بررسی نهایی متادیتای محصول از GPT-OSS 120B، برای متن حجیم فایل از GPT-OSS 20B، برای تصویر از Moondream و برای صوت از Whisper استفاده می‌کند. سهمیه Workers AI برابر ۱۰٬۰۰۰ Neurons در روز برای کل حساب است. در محدودیت یا قطع ارتباط، Laravel ابتدا از گرهٔ داخلی فقط برای استخراج/بررسی ساختاری استفاده می‌کند؛ سند با وضعیت ناقص باقی می‌ماند و فرمان زمان‌بندی‌شدهٔ `farast:retry-offline-product-documents` پس از آماده‌شدن provider اصلی همان job موجود را دوباره صف می‌کند.
- هیچ URL یا Token واقعی را در Git ثبت نکنید. توکن‌ها فقط در Environment میزبان مربوط به خودشان نگهداری شوند.

## ساخت و انتشار برنامه

برای هر Release از SHA مشخص و تأییدشده استفاده کنید:

```bash
# Stop immediately on any failure; a failed build must not reach the live release.
set -euo pipefail

# Build the exact self-hosted PDF.js runtime in the inactive release.
# This is mandatory: the reader checks these files before enabling its full PDF engine.
# Run this on the build runner if the production host does not provide Node.js/npm,
# then deploy the complete public/vendor/pdfjs directory with the same release.
node --version
npm --version
bash -n scripts/prepare-reader-assets.sh
bash scripts/prepare-reader-assets.sh
test "$(cat public/vendor/pdfjs/VERSION)" = "6.5.438"
test -s public/vendor/pdfjs/legacy/build/pdf.mjs
test -s public/vendor/pdfjs/legacy/build/pdf.worker.mjs
test -s public/vendor/pdfjs/cmaps/Adobe-GB1-UCS2.bcmap
test -s public/vendor/pdfjs/standard_fonts/LiberationSans-Regular.ttf
(cd public/vendor/pdfjs && sha256sum -c SHA256SUMS)

# Build pinned, self-hosted SQLite and Python WebAssembly runtimes.
# Runtime execution never fetches code or packages from a third-party CDN.
bash -n scripts/prepare-course-lab-runtime-assets.sh
bash scripts/prepare-course-lab-runtime-assets.sh
grep -Fxq 'sql.js=1.17.0' public/vendor/course-lab-runtime/VERSION
grep -Fxq 'pyodide=314.0.8' public/vendor/course-lab-runtime/VERSION
(cd public/vendor/course-lab-runtime && sha256sum -c SHA256SUMS)

# Build dependencies in a new, inactive release directory; do not mutate the live vendor tree.
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader

# After the release is staged and its shared storage/.env are wired.
php artisan down --render="errors::503" --retry=60

# PAUSE the host-managed scheduler/cron and all dedicated queue workers now.
# Wait for in-flight jobs (especially backup/restore jobs) to finish gracefully.
# If QUEUE_SCHEDULED_WORKER=true, pausing the scheduler prevents new scheduled workers.

php artisan migrate:status
php artisan migrate --force
php artisan config:cache
# Route caching is intentionally disabled: current route files still contain
# Closure-based routes. Clear any stale cache; enable route:cache only after
# those routes are converted to controller actions and the cache command is tested.
php artisan route:clear
php artisan view:cache
php artisan event:cache
php artisan queue:restart

# RESUME the host-managed queue workers and scheduler only after the new release,
# migrations and caches are ready. Keep the scheduler single-instance per environment.
php artisan up
```

- قبل از فعال‌سازی Release و اجرای Migration از دیتابیس و Storage بکاپ verifyشده بگیرید.
- وابستگی‌ها را در Release جدید بسازید؛ `composer install` را روی `vendor/` نسخه‌ای که ترافیک زنده می‌گیرد اجرا نکنید.
- فایل `.env` و مسیر `storage/` باید بین Releaseها به‌صورت کنترل‌شده و پایدار مشترک باشند.
- Migrationهای destructive باید جداگانه بررسی شوند؛ `migrate:rollback` کورکورانه روش Rollback تولید نیست.
- در استقرار Zero-Downtime، فعال‌سازی symlink/Release باید اتمیک باشد و فقط پس از بررسی سازگاری Schema انجام شود.
- در اولین راه‌اندازی فقط، بعد از تعیین `ADMIN_INITIAL_PASSWORD` و بررسی Seederها، seed اولیه را اجرا کنید. `db:seed` را در هر Release به‌صورت خودکار اجرا نکنید.
- وب‌سرور فقط باید به `public/` دسترسی مستقیم داشته باشد؛ `.env`، `storage/app/private`، فایل‌های بکاپ و کدهای داخلی نباید public باشند.

## Scheduler

Cron باید هر دقیقه Scheduler لاراول را اجرا کند؛ خود Scheduler زمان اجرای هر کار را از `routes/console.php` تعیین می‌کند:

```cron
* * * * * cd /path/to/farast && php artisan schedule:run >> /dev/null 2>&1
```

اجرای مستقیم `farast:purge-files` هر دقیقه جایگزین Scheduler نیست. بکاپ هفتگی فعلی یکشنبه ساعت 02:00 زمان‌بندی شده است؛ تا زمان تصویب RPO، این تناوب را برای سامانه پرتغییر کافی فرض نکنید.

## Worker

یکی از دو مدل زیر را انتخاب کنید:

### مدل A — Cron-only / هاست اشتراکی

`QUEUE_SCHEDULED_WORKER=true` باقی بماند. Scheduler، Workerهای کوتاه‌عمر `--stop-when-empty` را برای صف‌های اسناد، پیش‌فرض و بکاپ هر دقیقه اجرا می‌کند. این مدل نیازمند Cron سالم و قفل مشترک Cache/Database است.

### مدل B — Worker دائمی تحت Supervisor یا systemd

دو Worker مستقل را تحت Process Manager اجرا و restart کنید:

```bash
php artisan queue:work database --queue=documents,documents-audio,default --sleep=3 --tries=3 --timeout=900
php artisan queue:work backups --queue=backups --sleep=3 --tries=1 --timeout=14400
```

در این مدل `QUEUE_SCHEDULED_WORKER=false` قرار دهید تا Scheduler Workerهای زمان‌بندی‌شده را هم‌زمان اجرا نکند. برای هر Worker، `autorestart`، توقف graceful، کاربر غیر root و لاگ مستقل تنظیم کنید. زمان `retry_after` صف بکاپ باید از `--timeout` آن بیشتر باشد؛ در تنظیم فعلی 15000 در برابر 14400 ثانیه است.

## سلامت و بررسی پس از انتشار

- `GET /up`: Liveness لاراول.
- `GET /ready`: Readiness دیتابیس اصلی با `SELECT 1` و Schema ثبت تکرارنشدنی تیکت/پیام (ستون‌ها و ایندکس‌های یکتا)؛ در صورت ناقص بودن Migration پاسخ 503 می‌دهد و هیچ Migrationی را اجرا نمی‌کند.
- `php artisan farast:health-check` را اجرا کنید؛ این فرمان اتصال DB، Private Storage، جدول‌های Queue/Cache/Session، Schema ثبت تکرارنشدنی تیکت/پیام، تنظیمات Production و وجود کلید/صف/مقصد بکاپ را بررسی می‌کند. بررسی Schema با endpoint `/ready` از یک سرویس مشترک استفاده می‌کند.
- `php artisan storage:check-volumes --limit=100` را اجرا کنید تا اتصال واقعی Volumeها نیز آزموده شود؛ `farast:health-check` به‌تنهایی دسترسی شبکه‌ای به مقصد خارجی را اثبات نمی‌کند.
- پس از تنظیم FARAST_KNOWLEDGE_ENCRYPTION_KEY و تأیید سلامت volume پایگاه دانش، ابتدا `php artisan farast:republish-product-knowledge-bundles --dry-run` را اجرا کنید؛ سپس در صورت وجود سند تأییدشده، همان فرمان را بدون `--dry-run` اجرا کنید تا بسته‌های رمزنگاری‌شده در صف documents منتشر شوند. این فرمان دادهٔ قدیمی را حذف نمی‌کند.
- پس از Deploy، HTTP، ورود، مسیرهای اصلی، DB، صف‌های pending/failed، Scheduler، Storage و لاگ‌های 5xx بررسی شوند.
- `php artisan schedule:list` را برای اطمینان از بارگذاری زمان‌بندی‌ها اجرا کنید.
- `php artisan queue:failed` و `php artisan migrate:status` را بررسی کنید.
- آزمون بیرونی پس از Deploy: `FARAST_BASE_URL=https://your-domain.example bash scripts/ops/health-check.sh`؛ این اسکریپت HTTPS، `/up`، پاسخ JSON `/ready` و نسخه/یکپارچگی/checksum دارایی‌های PDF.js و runtimeهای SQLite/Python را کنترل می‌کند. برای محیط توسعه فقط loopbackهای `localhost`، `127.0.0.1` و `::1` می‌توانند HTTP باشند.
- در Windows CMD، انتساب متغیر به‌شکل Bash (`FARAST_BASE_URL=... command`) معتبر نیست. برای محیط محلی، از `scripts\\ops\\health-check-local.cmd` استفاده کنید؛ برای اجرای دستی در CMD: `set "FARAST_BASE_URL=http://127.0.0.1:8001" && bash scripts/ops/health-check.sh` (نیازمند Git Bash).
- موفقیت `/ready` به‌تنهایی سلامت Redis، Storage خارجی، سرویس صوت یا ارائه‌دهندگان AI را تضمین نمی‌کند.

## Backup و Restore

- `storage:backup-weekly` یک درخواست را در صف اختصاصی `backups` قرار می‌دهد؛ تولید آرشیو توسط `RunStorageBackupJob` و Worker صف `backups` انجام می‌شود، نه در فرایند Cron. درخواست‌های `queued/running` در `storage_backup_runs` قابل پایش‌اند.
- درخواست زمان‌بندی‌شده فقط وقتی قابل اجراست که `FARAST_BACKUP_ENCRYPTION_KEY` و حداقل یک Volume سالم با `drive_key=foreign_backup` پیکربندی شده باشد.
- بکاپ با AES-256 رمزنگاری می‌شود؛ SHA-256 پس از انتقال مقایسه می‌شود و خوانایی Manifest و جریان دیتابیس رمزگشایی‌شده نیز قبل از موفق علامت‌گذاری شدن بررسی می‌شود.
- پوشش فایل فعلی شامل `storage/app/private`، `storage/app/public`، `storage/app/remote-archive` و فایل‌های مدیریت‌شده روی Volumeهای ثبت‌شده است؛ این بکاپ جایگزین نسخه کد، `vendor/`، فایل `.env`، `APP_KEY` یا تنظیمات میزبان نیست.
- قفل اجرای بکاپ در Cache مشترک، اجرای هم‌زمان Snapshotها را متوقف می‌کند. فرمان `storage:recover-stale-backup-runs` هر ۱۵ دقیقه اجرا می‌شود: اجرای running قدیمی‌تر از ۵ ساعت (شامل snapshot lock و رکورد مقصد) و درخواست queued قدیمی‌تر از ۲۴ ساعت را failed می‌کند. `storage:backup-weekly` نیز پیش از dispatch همین پاک‌سازی را اجرا می‌کند؛ این پاک‌سازی جایگزین پایش پیوسته Worker و صف نیست.
- بررسی دستی: `php artisan storage:verify-backup {runId}`.
- Restore مخرب است و دیتابیس و فایل‌ها را جایگزین می‌کند: `php artisan storage:restore-backup {runId} --confirm`. فقط در محیط بازیابی جداگانه یا پنجره رخداد کنترل‌شده اجرا شود. پس از Restore برنامه عمداً در Maintenance Mode باقی می‌ماند؛ پس از اعتبارسنجی داده‌ها، Storage و Workerها، اپراتور باید `php artisan up` را اجرا کند.
- Restore با `runId` روی دیتابیس فعلی انجام می‌شود؛ Dump برای اشیایی که در Snapshot وجود داشته‌اند DROP دارد، اما اشیای Schema که بعد از Snapshot ایجاد شده و در Dump نیستند الزاماً حذف نمی‌شوند. برای بازیابی دقیق به وضعیت Snapshot، از دیتابیس خالی و مسیر Bootstrap با `--archive` استفاده کنید.
- آزمون Restore باید از دیتابیس و Storage جداگانه استفاده کند؛ هرگز برای تمرین روی Production اجرا نشود.
- **بازیابی از نابودی کامل دیتابیس:** پس از ساخت یک دیتابیس خالی با همان درایور، بازیابی `APP_KEY` اصلی و `FARAST_BACKUP_ENCRYPTION_KEY` از Secret Manager و دریافت فایل ZIP از مقصد خارجی، بدون نیاز به رکوردهای `storage_backup_runs` اجرا کنید: `php artisan storage:restore-backup --archive=/secure/path/backup.zip --confirm`. این مسیر Manifest رمزنگاری‌شده و HMAC موجودی فایل‌ها را بررسی می‌کند، دیتابیس و فایل‌ها را بازمی‌گرداند و رکورد `bootstrap_restore` می‌سازد. پس از Restore، `php artisan storage:check-volumes --limit=100` را اجرا کنید، سلامت سرویس را با `FARAST_BASE_URL=https://your-domain.example bash scripts/ops/health-check.sh` بسنجید و مقصدها را بررسی کنید؛ برنامه تا اجرای صریح `php artisan up` در Maintenance می‌ماند.
- کلید رمزنگاری بکاپ، `APP_KEY`، اطلاعات دسترسی مقصدهای خارجی و شناسه/مسیر آرشیوها باید خارج از همان محیط/حساب نگهداری بکاپ قابل بازیابی باشند.
- Retention فعلی عملاً `keep_all` است و حذف خودکار بکاپ‌های قدیمی پیاده‌سازی نشده؛ ظرفیت مقصد را پایش کنید و تا تصویب RPO/RTO حذف خودکار را فعال نکنید.

## وضعیت میزبان و سرویس‌های جانبی

- وضعیت واقعی تأییدشده در ۲۰۲۶-۱۲-۰۵: برنامه اصلی Laravel فقط روی سیستم محلی مالک پروژه اجرا می‌شود و هنوز هیچ هاست Production، دامنهٔ Production، دیتابیس زنده یا مسیر استقرار میزبانی‌شده‌ای برای آن انتخاب یا راه‌اندازی نشده است. بنابراین اشاره‌های قدیمی به هاست اشتراکی یا Update Bot نباید به‌عنوان وضعیت فعلی تلقی شوند.
- تا زمان انتخاب و بررسی یک میزبان سازگار با Laravel 12 و PHP 8.2+، هیچ Deploy یا Migration تولیدی انجام نمی‌شود. پس از انتخاب میزبان، باید روش انتشار از GitHub، اجرای کنترل‌شدهٔ Migration، `config:cache`، `queue:restart`، `farast:health-check`، `storage:check-volumes --limit=100`، Scheduler/Worker و Smoke Check بیرونی مستند و راستی‌آزمایی شود. اجرای موفق CI در GitHub به‌تنهایی به معنی Deploy شدن سایت نیست.
- این مخزن هیچ Blueprint یا Dockerfile برای برنامه اصلی Laravel ندارد؛ `render.yaml` فقط دو سرویس کمکی Python را تعریف می‌کند. Workspace متصل‌شده Render نیز در ممیزی، سرویس Laravel یا دیتابیس Production نشان نداد.
- `DEPLOY.md` و فایل‌های مخزن به‌تنهایی نام میزبان واقعی Laravel، دامنه Production یا دیتابیس زنده را تعیین نمی‌کنند. تا زمان شناسایی آن‌ها، هیچ Migration یا Deploy تولیدی نباید اجرا شود.
- سرویس Voice-typing مخزن مستقل `a4adelahmadian86-wq/Voice-typing` است. Blueprint آن Docker، پلن پولی 2 CPU / 8 GB و دیسک پایدار 10 GB در Frankfurt تعریف می‌کند؛ راهنمای همان مخزن می‌گوید پلن Free برای اجرای مدل‌های صوتی مناسب نیست. در مستندات این مخزن، وضعیت پنل زنده با Blueprint اختلاف دارد. قبل از Sync یا تغییر پلن/منطقه باید قیمت و تغییرات دقیق در Render بررسی و تأیید شوند.

## نکته امنیتی مهم

جلوگیری مطلق از کپی متن در مرورگر ممکن نیست؛ کاربر دارای کنترل کامل روی دستگاه خود می‌تواند DevTools یا ابزارهای ضبط صفحه استفاده کند. این پروژه کپی عادی، cut، context menu و میانبرهای رایج را در ویرایشگر می‌بندد و متن خام را از API عمومی ارائه نمی‌کند. امنیت واقعی باید با کنترل دسترسی سمت سرور و محدود کردن export پیاده شود.

### گزارش مصرف آروان (اختیاری و فقط‌خواندنی)

- `FARAST_ARVAN_MANAGEMENT_API_KEY` باید کلید Machine User آروان با مجوز فقط‌خواندنی گزارش‌ها باشد؛ این کلید با Access Key و Secret Key مربوط به S3 متفاوت است.
- مقدار کلید را فقط در Environment/Secret Manager میزبان تنظیم کنید؛ آن را در Git، پایگاه داده، metadata یا لاگ قرار ندهید.
- گزارش‌های ذخیره‌سازی، ترافیک، عملیات و نرخ مصرف روزانه از API مدیریتی آروان دریافت می‌شوند. گزارش کامل تا ۲۰ ساعت cache می‌شود و خطای ناقص تا ۶ ساعت دوباره درخواست نمی‌شود.
- برای تازه‌سازی فوری: `php artisan storage:refresh-arvan-usage-reports --force`.
- این گزارش‌ها مصرف واقعی گزارش‌شده را نشان می‌دهند؛ آن‌ها موجودی کیف پول، سقف طرح یا تضمین رایگان‌بودن مصرف نیستند. در صورت نبود کلید یا خطای API، دادهٔ قبلی حفظ می‌شود و مقدار صفر ساختگی ثبت نمی‌شود.
- صفحه‌های مدیریت و ثبت اولیهٔ اتصال، باکت را به‌طور خودکار فهرست نمی‌کنند؛ بررسی زمان‌بندی‌شدهٔ سلامت نیز از inventory صرف‌نظر می‌کند. موجودی کامل فقط با بررسی صریح مدیر خوانده می‌شود تا درخواست‌های پرهزینهٔ ListObjects بی‌دلیل تکرار نشوند.

### رزرو اتمیک ظرفیت ذخیره‌سازی

- Migration جدول `storage_volume_reservations` باید همراه سایر migrationها اجرا شود. تا زمانی که جدول نصب نشده باشد، هیچ آپلود مستقیمی بدون رزرو ظرفیت به فضای remote ارسال نمی‌شود؛ فایل در staging خصوصی می‌ماند.
- پیش از PUT، حجم بایت و تعداد شیء زیر قفل ردیف volume رزرو می‌شود. ثبت فایل، انتقال از staging و ثبت بکاپ، رزرو را در همان تراکنش مصرف و شمارنده‌های `used_bytes` و `object_count` را به‌روزرسانی می‌کنند.
- پاک‌سازی رزروهای منقضی یا نامطمئن هر ۱۵ دقیقه اجرا می‌شود: `php artisan storage:cleanup-upload-reservations --limit=100`.
- رزروهای `cleanup_pending` و `cleaning` تا زمان تأیید حذف شیء remote همچنان ظرفیت را اشغال‌شده حساب می‌کنند. آن‌ها را دستی از پایگاه داده حذف نکنید.
- تغییر endpoint، bucket یا کلیدهای اتصال و نیز حذف volume تا تعیین تکلیف رزروهای آن مسدود است. اگر هویت اتصال در میانهٔ کار تغییر کند، پاک‌سازی خودکار از اتصال جدید برای حذف شیء قدیمی استفاده نمی‌کند؛ ابتدا اتصال قبلی را بازگردانید یا شیء قدیمی را به‌صورت کنترل‌شده بررسی کنید.
- بکاپ رمزنگاری‌شده ابتدا در فضای محلی ساخته و رمزگشایی/موجودی آن همان‌جا بررسی می‌شود؛ پس از آپلود، مقصد S3 با یک درخواست metadata-only `HEAD` و checksum/size تأیید می‌شود. برای صرفاً تأیید آپلود، آرشیو کامل دوباره از مقصد دانلود نمی‌شود.

## MIME types for browser runtimes

Serve `.wasm` as `application/wasm`, `.mjs` as JavaScript, and `.zip` as `application/zip`. `public/.htaccess` configures these for Apache; Nginx deployments must use a current `mime.types` mapping.
