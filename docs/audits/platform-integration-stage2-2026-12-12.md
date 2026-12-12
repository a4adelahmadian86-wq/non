# مرحله دوم: نقشه اتصال اجزای NON و بررسی نسخه ZIP کلود در برابر main

- تاریخ: 2026-12-12
- مخزن: `a4adelahmadian86-wq/non`
- شاخه مرجع فعلی: `main`
- commit مبنای مقایسه ZIP: `a142ef10ea1888b2018fecc7366a874215ea3844`
- شاخه حاوی آرشیو: `review/non-main-updated-20261212-110951`
- commit بارگذاری آرشیو: `26b2d0a84a930aa4f359570750ab071ad43c7523`
- SHA فایل ZIP: `b30ef7305856027440cef75c0baf3bb356dbc378`
- اندازه ZIP: 7,828,034 بایت
- نوع بررسی: تحلیل ایستا و مقایسه snapshot؛ بدون اعمال ZIP روی main و بدون تغییر کد اجرایی.

## 1. پاسخ قطعی درباره فایل ZIP

شاخه review نسبت به main فقط **یک commit جلوتر** است و آن commit فقط فایل زیر را اضافه کرده است:

`new-destination-folder/non-main-updated(1).zip`

مقایسه GitHub تأیید می‌کند که هیچ فایل استخراج‌شده‌ای از ZIP در شاخه review commit نشده است. بنابراین ZIP هنوز روی main اعمال نشده و محتویات آن نباید به‌عنوان وضعیت فعلی برنامه فرض شوند.

آرشیو بررسی شد: 1,410 ورودی ZIP، شامل 1,287 فایل و پوشه‌های ریشه‌ای با پیشوند `non-main/` دارد. تطبیق فهرست و اندازه فایل‌ها با درخت main:

| شاخص | نتیجه |
|---|---:|
| فایل‌های داخل ZIP | 1,287 |
| فایل‌های main | 1,306 |
| فایل‌های موجود در ZIP و غایب در main | 16 |
| فایل‌های main که در ZIP نیستند | 35 |
| فایل‌های مشترک با اندازه متفاوت | 72 |

مقایسه اندازه صرفاً روش غربالگری است: فایل‌هایی با اندازه یکسان ممکن است محتوای متفاوت داشته باشند؛ بنابراین 72 مورد، حداقل فهرست نیازمند diff محتوایی است، نه فهرست کامل تفاوت‌ها.

**سند نیازمندی قدیمی نیز بررسی شد:** فایل `docs/NON_FARAST_REQUIREMENTS.md` در ZIP وجود دارد و CRC32 و اندازه آن با نسخه main هر دو یکسان است (41,691 بایت؛ CRC32 برابر `1654531561`). بنابراین محتوای این سند در ZIP با نسخه فعلی main یکسان است؛ سند، دو حوزه اصلی کسب‌وکار (محصولات دیجیتال/دوره‌ها و خدمات هوشمند)، پنل واحد و اصول حفظ قابلیت‌های موجود را صریحاً تعیین کرده است.

## 2. مهم‌ترین تفاوت‌های ZIP

### 2.1 موارد تازه در ZIP که در main نیستند

- `app/Services/DashboardOverviewService.php`
- `app/Services/EditorAccessService.php`
- `app/Services/ReaderAccessService.php`
- `app/Services/CustomerClubService.php`
- `app/Services/GiftCreditService.php`
- `app/Http/Controllers/ClubController.php`
- `config/club.php`
- `database/migrations/2026_12_10_000001_create_gift_credit_and_customer_club.php`
- `public/css/dashboard-unify.css`
- `resources/views/components/dashboard-topbar.blade.php`
- `resources/views/dashboard/partials/overview-cards.blade.php`
- تست‌های مربوط به داشبورد، باشگاه مشتریان و سطح دسترسی ویرایشگر/خوانشگر.

این‌ها قابلیت‌های جدید بالقوه‌اند؛ صرف حضور فایل، تکمیل و اتصال واقعی آن‌ها را ثابت نمی‌کند.

### 2.2 نمونه‌های مهم از فایل‌های مشترک با اندازه متفاوت

- داشبورد و ناوبری: `config/dashboard.php`، `DashboardNavigationService.php`، `DashboardWorkbenchService.php`، `dashboard-navigation.blade.php`، `dashboard.blade.php` و `layouts/app.blade.php`.
- هویت/حاکمیت: `User.php`، `AuthorizationService.php`، `AccountLifecycleService.php`، `GovernanceService.php` و migration چرخه عمر حساب.
- فروش و پرداخت: `Order.php`، `PaymentController.php`، `PaysWithZarinpal.php`، `StoreController.php` و `StoreCourseEnrollmentService.php`.
- پروژه: `ProjectController.php` و `EditorController.php`.
- Storage: `StorageManager.php`، `S3CompatibleAdapter.php`، `StorageBackupService.php`، `StorageTransferService.php`، `AdminStorageController.php` و `ManagedStoragePublicController.php`.
- گردش کار: `WorkflowEngine.php`.
- آزمون‌ها: `StorageCoreTest.php`، `StorageBackupPreflightTest.php`، `StorageFreeTierGuardTest.php`، `GovernanceAndLifecycleTest.php`، `StoreReaderAccessTest.php` و `ProductContentGenerationTest.php`.

### 2.3 فایل‌های مهم main که در ZIP وجود ندارند

در میان 35 فایل غایب، موارد حساس زیر دیده می‌شوند:

- `app/Services/Storage/StorageOperationLedger.php`
- `app/Services/Storage/ArvanObjectStorageUsageReports.php`
- `app/Services/Storage/KnowledgeBundleCipher.php`
- `app/Services/Storage/KnowledgeBundleStorageBudget.php`
- `app/Services/ProductKnowledgeBundleReader.php`
- `app/Jobs/PublishProductKnowledgeBundle.php`
- `app/Services/Storage/StorageTransientRetry.php`
- `app/Services/Storage/KnowledgeBundleLocalCache.php`
- `database/migrations/2026_12_12_000001_create_storage_volume_usage_monthly_table.php`
- `database/migrations/2026_12_12_000002_add_reserved_download_bytes_to_storage_volume_usage_monthly.php`
- تست‌های ظرفیت، بودجه عملیات، گزارش مصرف و انتشار knowledge bundle.
- مستندات هزینه/مهاجرت Storage و محدودیت ظرفیت دانش.

**نتیجه ایمنی:** ZIP جایگزین امن main نیست. جایگزینی کامل درخت main با ZIP، چندین جزء جدید مدیریت ظرفیت، ledger عملیات، رمزنگاری/خواندن بسته‌های دانش، retry و تست‌های محافظتی Storage را از snapshot حذف می‌کند. این یک ریسک واقعی و مبتنی بر فهرست فایل‌هاست؛ پیش از هر انتقال باید diff دقیق و وابستگی‌ها بررسی شود.

## 3. شواهد محتوایی از قابلیت‌های جدید داشبورد در ZIP

فایل `DashboardOverviewService.php` در ZIP استخراج و خوانده شد. سرویس کارت‌های وضعیت را برای اعتبار هدیه، کیف پول، ویرایشگر، خوانشگر، سطح باشگاه، پیشنهادهای مدیریتی، تیکت‌های نیازمند پاسخ و محصولات پیش‌نویس تولید می‌کند.

اما:
- کارت‌ها به آمادگی جدول‌ها و سرویس‌های دیگر وابسته‌اند.
- هر کارت در `try/catch Throwable` جداگانه اجرا می‌شود و خطا فقط `report()` می‌شود؛ در نتیجه ممکن است کارت بدون توضیح به کاربر حذف شود.
- منبع داده هر کارت متفاوت است و بعضی کارت‌ها از سرویس دامنه، بعضی مستقیم از DB و بعضی از entitlement می‌خوانند. این لزوماً اشتباه نیست، ولی قرارداد مالکیت داده و خطایابی باید روشن باشد.
- داشبورد overview جدید به‌تنهایی یک گردش کار واحد نمی‌سازد؛ عمدتاً لایه خلاصه‌سازی چند دامنه است.

در ZIP، `EditorAccessService` قواعد trial هفت‌روزه و سقف خروجی و محدودیت پروژه را تعریف می‌کند و `ReaderAccessService` tierهای reader را از entitlement می‌خواند و در پرداخت فروشگاه دسترسی استاندارد 30 روزه می‌دهد. این دو سرویس در main حاضر نیستند. پیش از پذیرش باید با entitlement و checkout فعلی تطبیق داده شوند؛ به‌خصوص اتمیک بودن اعطای trial، تکرار callback سفارش و سیاست بازپرداخت/لغو.

## 4. نقشه منبع حقیقت و جریان‌های اصلی در main

این نقشه بر اساس کد و inventoryهای معماری موجود در main تهیه شده است. این نقشه «اتصال منطقی مشاهده‌شده» را نشان می‌دهد، نه تأیید runtime.

### 4.1 هویت، نقش و داشبورد

`User` و وضعیت حساب، نقطه هویت مشترک‌اند. ورود/نشست در Auth و middlewareها انجام می‌شود. نقش/مجوز از `AuthorizationService` و `CapabilityService` و در بعضی دامنه‌ها از سرویس‌های تخصصی استفاده می‌کند. داشبورد از همین هویت و سرویس‌های میزکار، تنظیمات نقش، ترجیحات شخصی و ویجت‌ها استفاده می‌کند.

ریسک اتصال: مدل role/permission، capability، entitlement، مسئولیت سازمانی و scope داده مفاهیم متفاوتی‌اند؛ اگر هرکدام در یک صفحه/endpoint جداگانه و بدون قرارداد واحد ارزیابی شوند، نمایش منو و اجازه واقعی عملیات ممکن است از هم جدا شوند. منو نباید منبع امنیت باشد؛ هر mutation و query باید در backend scope را enforce کند.

### 4.2 محصولات دیجیتال و دوره‌ها

`StoreProduct` منبع کاتالوگ است. فایل‌ها/تصاویر/پیش‌نمایش و course به محصول متصل‌اند. `StoreCartService` و `StoreCartController` سبد را مدیریت می‌کنند. checkout محصول را دوباره از کاتالوگ بررسی و `Order` و `StoreOrderItem` با snapshot می‌سازد. `Payment` به سفارش متصل است. پس از پرداخت، کتابخانه/entitlement فایل یا `StoreCourseEnrollment` باید همان محصول و همان سفارش را بازتاب دهند. دانلود/درس باید مالکیت و entitlement را دوباره کنترل کند.

گسست‌های نیازمند آزمون:
- snapshot محصول/فایل در زمان سفارش در تمام مسیرها حفظ شود؛
- callback و retry پرداخت، تحویل/entitlement را تکرار نکنند؛
- بازپرداخت/لغو، دسترسی فایل و دوره را طبق سیاست مشخص تغییر دهد؛
- پیشرفت دوره از enrollment همان محصول مشتق شود، نه رکورد موازی.

### 4.3 خدمات هوشمند، پروژه و اسناد

`FarastProject` پروژه کاربر را نگه می‌دارد. `FarastDocument` و `FarastDocumentVersion` سند مرجع و تاریخچه را نگه می‌دارند. `TypingDocument` aggregate قدیمی/تخصصی است که با `farast_document_id` به سند مرجع پیوند دارد. `EditorDocumentService` سازگارسازی و ذخیره را انجام می‌دهد. AI از `AiOrchestrator`، provider registry، tool registry، quota/entitlement و handlerها عبور می‌کند. pricing و billing پروژه/خروجی باید با همان پروژه، سفارش و دفتر مالی سازگار باشند.

گسست‌های نیازمند آزمون:
- تمام مسیرهای save، autosave، AI edit، restore version و export هر دو مدل سند را همگام نگه دارند؛
- مالکیت پروژه/سند در endpoint و job حفظ شود؛
- هزینه و entitlement قبل از اجرای ابزار/تولید خروجی کنترل و مصرف به‌صورت اتمیک ثبت شود؛
- شکست provider یا صف، وضعیت پروژه را موفق جلوه ندهد و امکان retry امن داشته باشد.

### 4.4 کیف پول، سفارش و دفتر مالی

در مدل فعلی، `Order` و `Payment` جریان تجاری فروشگاه و برخی خدمات را پوشش می‌دهند؛ `Wallet` و `WalletTransaction` موجودی/تراکنش کاربر را نمایش می‌دهند؛ لایه FARAST شامل charge، invoice، usage event/reservation و wallet reservation نیز هست.

این‌ها الزاماً چند سیستم مستقل نیستند؛ اما چند دفتر/مدل مالی بالقوه و مسیرهای legacy وجود دارند. مرجع مبلغ، ارز، واحد ریال/تومان، بدهکار/بستانکار، وضعیت پرداخت و idempotency باید به‌صورت قرارداد واحد تعریف شود. هیچ گزارش داشبورد نباید از جمع ساده چند منبع، موجودی قابل خرج را حدس بزند.

### 4.5 پشتیبانی، پیام‌رسان و اعلان

`Ticket` و `TicketMessage` منبع حقیقت پشتیبانی‌اند و `SupportTicketService` تغییر وضعیت، ارجاع، پیام و SLA را مدیریت می‌کند. `Conversation` و `ConversationMessage` پیام‌رسان داخلی جداگانه‌اند و `MessengerAccessService` عضویت/scope را کنترل می‌کند. `NotificationService` projection/اعلان شخصی است؛ `Announcement` اطلاعیه عمومی است؛ `EmailLog` و `SmsLog` تحویل کانال‌ها را ثبت می‌کنند.

گسست‌های نیازمند آزمون:
- تیکت و مکالمه نباید به منبع حقیقت تکراری برای یک مورد پشتیبانی تبدیل شوند؛
- اعلان نباید وضعیت مرجع سفارش/تیکت را تعیین کند؛
- هر رویداد جدید هویت یکتا برای dedupe داشته باشد؛
- پیوست‌ها از StorageManager و کنترل مالکیت عبور کنند؛
- شکست ارسال اعلان نباید نتیجه عملیات اصلی را مبهم کند.

### 4.6 Storage و فایل‌ها

`StorageManager` لایه مرکزی فایل، volume، managed file، transfer و backup است. ماژول‌های محصول، دوره، سند، تیکت، پیام‌رسان و خروجی AI باید به‌جای نگهداری مسیر مستقل یا دسترسی مستقیم، مرجع فایل را از همین هسته دریافت کنند. در main جدید، ledger عملیات، budget/capacity reservation، گزارش مصرف و knowledge bundle encryption/read path افزوده شده‌اند؛ ZIP این اجزا و تست‌های مربوط را ندارد.

### 4.7 Workflow، رویداد و Audit

`WorkflowEngine` رویدادهای دامنه‌ای را به workflow و اعلان/وظیفه وصل می‌کند. `AuditEventService` و `AuditLogService` ثبت عملیات مهم را انجام می‌دهند. `FarastTraceContext` هم‌بستگی درخواست/job را فراهم می‌کند و جایگزین audit نیست.

گسست‌های نیازمند آزمون:
- رویداد دامنه‌ای باید پس از commit موفق منبع حقیقت تولید شود؛
- retry و dispatch نباید عملیات مالی/تحویل را تکرار کنند؛
- وضعیت job و workflow باید قابل مشاهده باشد؛
- correlation id با actor/resource/event ثبت ممیزی را جایگزین نکند.

## 5. ماتریس گسست‌های اولویت‌دار

| اولویت | گسست/ریسک | دلیل | معیار پذیرش بعدی |
|---|---|---|---|
| بحرانی | ZIP با main یکسان نیست و Storage hardening را کم دارد | 35 فایل main در ZIP غایب‌اند؛ چند مورد حیاتی Storage/knowledge/backup | هیچ انتقالی تا diff محتوا، تست و اثبات عدم حذف capability انجام نشود |
| بحرانی | منبع حقیقت مالی چندلایه | Order/Payment/Wallet و FARAST charge/reservation/ledger | هر پرداخت و تغییر موجودی با ledger واحد و idempotency قابل تطبیق باشد |
| بالا | دو aggregate سند | FarastDocument و TypingDocument با adapter متصل‌اند | همه مسیرهای نوشتن/نسخه/خروجی و گزارش بدون واگرایی و دوباره‌شماری |
| بالا | چند مدل دسترسی | role/permission/capability/entitlement/org scope | یک ماتریس تصمیم واحد برای UI، route، query، job و file |
| بالا | داشبورد summary با کارت‌های ناهمگن | داده از سرویس‌ها/جدول‌های مختلف و خطای کارت ممکن است پنهان شود | هر کارت مالک داده، وضعیت loading/empty/error و لینک اقدام روشن داشته باشد |
| بالا | دو سطح ارتباط | Ticket و Conversation جدا هستند | قرارداد مرز پشتیبانی در برابر پیام‌رسان و لینک مرجع واحد |
| بالا | رویداد و اعلان | Workflow، notification، email/SMS کانال‌های مجزا | stable event identity، outbox/retry و dedupe در همه producerها |
| بالا | Storage چندنسخه‌ای بین ZIP و main | ZIP بخش‌های مهم عملیات/بودجه/رمزنگاری را ندارد | فقط main فعلی به‌عنوان baseline؛ هر backport با آزمون و مهاجرت مستقل |
| متوسط | پنل مدیر/کاربر و ناوبری | پوسته‌های متفاوت با مدل میزکار متفاوت | یک تجربه/پوسته مشترک با policy و محتوای مبتنی بر نقش، نه الزاماً دسترسی برابر |
| متوسط | باشگاه مشتریان/اعتبار هدیه در ZIP | قابلیت جدید، خارج از دو حوزه اصلی مصوب و احتمالاً ابزار وفاداری | تصمیم محصول، مالک ledger، اتصال سفارش/بازپرداخت و سیاست انقضا پیش از پذیرش |

## 6. تصمیمات فنی برای مرحله طراحی

1. `main` مرجع baseline است؛ ZIP فقط منبع تغییرات پیشنهادی و نه نسخه جایگزین.
2. هیچ فایلی از ZIP به main کپی نشود تا فهرست تغییرات محتوایی، dependency graph و migration impact بررسی شود.
3. هیچ جدول مالی/اعتبار هدیه موازی بدون تعیین منبع حقیقت و تطبیق دفترکل اضافه نشود.
4. مدل‌های موجود فقط با قرارداد و migration سازگار تکامل یابند؛ حذف یا rename ممنوع تا بررسی مصرف‌کنندگان و داده.
5. هر capability در یک Registry/ماتریس باید owner، source-of-truth، read/write services، permissions، routes، UI entrypoint، events، tests و failure state داشته باشد.
6. پنل واحد به معنی حذف تفکیک admin/customer نیست؛ هسته هویت، layout/navigation contracts و دسترسی باید یکپارچه شود، اما policyهای نقش و scope باقی بمانند.
7. مرحله بعدی طراحی باید از دو جریان کسب‌وکار مصوب شروع کند: «محصول دیجیتال/دوره» و «خدمت هوشمند»، و سپس زیرساخت‌های پشتیبان را به آن‌ها متصل کند.

## 7. محدودیت‌ها و موارد باز

- مقایسه ZIP در سطح فهرست مسیرها، تعداد، اندازه و استخراج محتوای چند فایل جدید انجام شد. برای 72 فایل مشترک با اندازه متفاوت، diff کامل محتوایی هنوز لازم است؛ فایل‌های هم‌اندازه نیز ممکن است تغییر محتوایی داشته باشند.
- اجرای Laravel، route:list، migration status، SQL schema، PHPUnit و مرورگر روی ZIP یا محیط محلی کاربر انجام نشده است.
- CI main به معنی صحت ZIP نیست؛ ZIP در شاخه خودش workflow اجرا نشده است.
- اجرای زنده پرداخت، AI provider، Storage remote، email/SMS و queue انجام نشده است.
- این سند مرحله دوم تحلیل و نقشه اتصال است، نه اجازه merge یا تغییر production.

## 8. منابع داخلی بررسی

- `docs/NON_FARAST_REQUIREMENTS.md`
- `docs/architecture/ARCHITECTURE_SOURCE_OF_TRUTH_AUDIT.md`
- `docs/architecture/ARCHITECTURE_AUDIT_CURRENT_MAIN_DELTA.md`
- `docs/architecture/CAPABILITY_TRACEABILITY_MATRIX.md`
- `docs/architecture/ROUTE_OWNERSHIP_INVENTORY.md`
- `docs/architecture/MODEL_OWNERSHIP_INVENTORY.md`
- `docs/architecture/SERVICE_DEPENDENCY_INVENTORY.md`
- `docs/architecture/business-module-integration-phase7.md`
