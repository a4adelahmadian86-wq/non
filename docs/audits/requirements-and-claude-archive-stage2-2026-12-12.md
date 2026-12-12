# مرحله دوم: ردیابی نیازمندی‌ها و مقایسه آرشیو Claude با main

- تاریخ بررسی: 2026-12-12
- مخزن: `a4adelahmadian86-wq/non`
- خط مبنای main هنگام بررسی: `a142ef10ea1888b2018fecc7366a874215ea3844`
- شاخه آرشیو: `review/non-main-updated-20261212-110951`
- commit بارگذاری آرشیو: `26b2d0a84a930aa4f359570750ab071ad43c7523`
- ZIP: `new-destination-folder/non-main-updated(1).zip`
- Git blob آرشیو: `b30ef7305856027440cef75c0baf3bb356dbc378`
- اندازه: 7,828,034 بایت؛ 1,410 ورودی ZIP
- روش: خواندن نیازمندی‌های نسخه 2.0 از main، فهرست‌برداری آرشیو، استخراج و مقایسه واقعی محتوای فایل‌های منتخب داشبورد/مجوز/route با main. هیچ فایل اجرایی در main تغییر نکرد.

## 1. نتیجه قطعی مقایسه Git

شاخه بارگذاری آرشیو نسبت به main فقط یک commit جلوتر است و تنها فایل تغییرکرده در Git، خود ZIP است. هیچ‌یک از فایل‌های درون ZIP به‌عنوان تغییر کد در آن شاخه ثبت نشده‌اند؛ بنابراین چیزی از نسخه Claude در main اعمال نشده است.

## 2. مقایسه واقعی فایل‌های درون ZIP با main

### 2.1 فایل نیازمندی‌ها

فایل `docs/NON_FARAST_REQUIREMENTS.md` در آرشیو با فایل همین مسیر در main مقایسه شد و **محتوا دقیقاً یکسان است** (هر دو 24,822 نویسه). بنابراین آرشیو Claude سند نیازمندی متفاوت یا نسخه جدیدتری از این سند ارائه نمی‌کند؛ مرجع فعلی همان نسخه 2.0 موجود در main است.

### 2.2 فایل‌های یکسان

محتوای این فایل‌ها در ZIP و main دقیقاً یکسان بود:
- `app/Http/Controllers/DashboardWorkbenchController.php`
- `app/Http/Controllers/GovernanceController.php`
- `app/Services/AuthorizationService.php`

یعنی بخش‌هایی از میزکار، حاکمیت و سرویس مرکزی مجوز در آرشیو نسبت به main تغییر نکرده‌اند.

### 2.3 فایل‌های متفاوت در محدوده داشبورد و ناوبری

محتوای این فایل‌ها با main متفاوت است:
- `config/dashboard.php`
- `app/Services/DashboardWorkbenchService.php`
- `app/Services/DashboardNavigationService.php`
- `resources/views/dashboard.blade.php`
- `resources/views/layouts/app.blade.php`
- `routes/web_core_part1.php`
- `routes/web_core_part2.php`
- `app/Models/User.php`

یافته‌های دقیق از مقایسه:
1. ZIP یک ویجت جدید با کلید `widget.overview` و include مربوط به کارت‌های خلاصه داشبورد اضافه کرده است؛ در main این ویجت و partial متناظر در مسیر بررسی‌شده وجود ندارد.
2. ZIP در `DashboardWorkbenchService` هنگام شکست خواندن ترجیحات، `WorkbenchState([], true)` برمی‌گرداند؛ main به‌جای آن `WorkbenchState($this->widgetKeys(), true)` برمی‌گرداند تا خطای ترجیحات باعث ناپدیدشدن ویجت‌های مجاز پیش‌فرض نشود. بازگرداندن رفتار ZIP در این نقطه regression محسوب می‌شود.
3. پیاده‌سازی `DashboardNavigationService` در ZIP و main متفاوت است و ترتیب/ساختار بررسی مجوز و section در آن‌ها یکسان نیست. تا بازبینی کامل diff و تست منفی دسترسی، انتقال نسخه ZIP مجاز/ایمن تلقی نمی‌شود.
4. ZIP در layout و routeها مسیرهایی برای Club/Referral و اعتبار هدیه اضافه می‌کند: `club.referral`، `club.show`، claim مأموریت باشگاه و اعمال/حذف gift credit از checkout.
5. ZIP در `User` یک hook ساخت حساب برای اعمال کد معرفی ذخیره‌شده در session اضافه می‌کند.
6. آرشیو علاوه بر مسیرهای فوق، این اجزای جدید را نیز دارد: `CustomerClubService.php`، `DashboardOverviewService.php`، `GiftCreditService.php`، `ReleaseStaleGiftCredit.php`، `config/club.php`، `GiftCreditAndClubTest.php`، `DashboardNavigationStructureTest.php`، `resources/views/club.blade.php` و `resources/views/dashboard/partials/overview-cards.blade.php`. مسیرهای متناظر این اجزا در main وجود ندارند. در مقابل، `GovernanceService.php`، `resources/views/dashboard/governance.blade.php` و تست مرورگر `dashboard-visual-experience.spec.js` در main وجود دارند؛ پس همه فایل‌های آرشیو جدید نیستند.

### 2.4 تصمیم درباره آرشیو

این ZIP را نباید یک نسخه آماده جایگزینی یا merge تلقی کرد:
- چند فایل با main متفاوت‌اند و حداقل یک تفاوت مشخص، fallback مقاوم‌تر main را از بین می‌برد.
- بخشی از قابلیت Club/Gift Credit و Dashboard Overview در main حاضر نیست و برای بررسی کامل باید service/controller، migration، model، view، test، scheduler/command، مجوز، اثر مالی و مسیرهای بازگشت آن با هم بررسی شوند.
- وجود یک قابلیت جدید در ZIP به‌تنهایی دلیل کافی برای واردکردن آن نیست.
- هیچ‌یک از فایل‌های ZIP در main جایگزین یا merge نشدند.

## 3. ردیابی نیازمندی‌های مالک محصول به شواهد main

وضعیت‌ها:
- **پیاده‌سازی جزئی:** شواهد کد وجود دارد، اما کل معیار پذیرش اثبات نشده است.
- **نیازمند آزمون:** کد/route/test مرتبط هست؛ رفتار end-to-end یا runtime تأیید نشده است.
- **شکاف ساختاری:** مدل یا تجربه موجود با تصمیم صریح مالک محصول کاملاً منطبق نیست.
- **نامعلوم/خارج از محیط:** برای نتیجه‌گیری به runtime، تنظیمات واقعی یا تصمیم بیرونی نیاز است.

| شناسه | نیاز/تصمیم | شاهد موجود در main | وضعیت فعلی و شکاف |
|---|---|---|---|
| REQ-BIZ-01 | فقط دو حوزه اصلی: فروش محصولات/دوره و خدمات هوشمند | کاتالوگ فروشگاه، دوره، ویرایشگر، AI و زیرساخت‌های پشتیبان | پیاده‌سازی جزئی؛ هر قابلیت تازه مثل Club باید پشتیبان بماند، نه حوزه کسب‌وکار سوم |
| REQ-PANEL-01 | یک پنل واحد با تجربه مبتنی بر نقش | داشبورد و ناوبری کاربر، layout و پوسته مدیریتی مجزا | شکاف ساختاری تجربه/ناوبری؛ مجوزها باید تفکیک شوند اما هسته تجربه باید واحد شود |
| REQ-DASH-01 | پیش‌فرض نقش + override فردی؛ ترتیب ثابت منو | `config/dashboard.php`, `DashboardWorkbenchService`, `DashboardWorkbenchController` و تست میزکار | پیاده‌سازی جزئی؛ ترکیب چند مسئولیت، وضعیت بخش‌های اجباری و همه حالت‌های revoke باید آزموده شوند |
| REQ-AUTH-01 | مجوز سمت سرور و scope مالکیت/سازمان/تیم/کل سامانه | `AuthorizationService`, middlewareها و route inventory | زیرساخت موجود؛ پوشش منفی route/action برای همه نقش‌ها و scopeها کامل/اثبات‌شده نیست |
| REQ-GOV-01 | مدیر اصلی مرجع نهایی؛ مدیر ارشد فقط در محدوده تفویض‌شده | `GovernanceController`, governance routes و AuthorizationService | پیاده‌سازی جزئی؛ تست صریح منع اعطای/لغو نهایی مجوز توسط مدیر ارشد باید تکمیل شود |
| REQ-ROLE-01 | دقیقاً یک مسئولیت اصلی و چند مسئولیت فرعی | نقش‌های RBAC و routeهای governance | شکاف ساختاری/نامعلوم؛ مفهوم یکتای مسئولیت اصلی باید در مدل و constraint داده اثبات شود |
| REQ-DEPT-01 | دپارتمان سلسله‌مراتبی و جدایی عضویت از مسئولیت | organizations/teams و scopeهای سازمانی | پیاده‌سازی جزئی؛ تطبیق ساختار team با مدل دپارتمان مصوب و مرز داده بین دپارتمان‌ها لازم است |
| REQ-ACCOUNT-01 | ارتقا/تنزل بدون از دست‌رفتن داده؛ تعلیق، حذف و بازیابی | migrationهای account lifecycle، GovernanceController و سوابق مالی | نیازمند آزمون؛ چرخه کامل حساب و رفتار داده/طلب/بدهی باید سناریومحور اثبات شود |
| REQ-COMMERCE-01 | محصول دیجیتال و دوره از انتشار تا خرید، پرداخت، entitlement و تحویل | StoreCartService، Order/Payment، entitlement، دوره و reader؛ CI commerce | پیاده‌سازی جزئی و نیازمند E2E؛ تنظیم درگاه و خرید واقعی محلی/تولیدی تأیید نشده |
| REQ-AI-01 | خدمات هوشمند قابل استفاده و خروجی قابل اعتماد | routeهای assistant/editor، tool registry، orchestrator و سرویس‌های پردازش | پیاده‌سازی جزئی؛ providerهای واقعی، خطای سرویس، سهمیه، خروجی و تجربه کاربر باید سرتاسری آزموده شوند |
| REQ-LOCAL-01 | پردازش تا حد امکان روی دستگاه؛ انتقال بیرونی با رضایت | تنظیمات و مسیرهای provider/voice و privacy controls | نیازمند آزمون و تصمیم موردی؛ ادعای پردازش کاملاً محلی برای همه قابلیت‌ها مجاز نیست |
| REQ-PRIV-01 | حداقل‌گرایی داده، رضایت، retention و حذف قابل دفاع | audit services، account lifecycle و storage services | پیاده‌سازی جزئی؛ دوره‌های نگهداری و سیاست حقوقی هنوز نیازمند تأیید وکیل‌اند |
| REQ-AUDIT-01 | ردپای محافظت‌شده و غیرقابل حذف/ویرایش | AuditEventService، AuditIntegrityService و observability | پیاده‌سازی جزئی؛ استقلال از DB/root، WORM و backup مستقل اثبات نشده |
| REQ-NOTIF-01 | اعلان سایت/ایمیل و SMS مهم با مجوز | NotificationService، EmailService، SmsService و routeها | پیاده‌سازی جزئی؛ همه producerها، مجوز ارسال و تنظیمات provider نیازمند تست‌اند |
| REQ-BACKUP-01 | بکاپ مستقل رمزنگاری‌شده و restore آزموده‌شده | StorageBackupService، DurabilityService و storage inventory | کد موجود؛ مقصد خارجی و restore واقعی تأیید نشده‌اند |
| REQ-OPS-01 | اولویت هاست اشتراکی ارزان و انتشار کم‌اختلال | DEPLOY.md و workflows | نامعلوم/خارج از محیط؛ میزبان انتخاب نشده و runtime محلی قابل دسترسی از این ممیزی نیست |

## 4. سناریوهای حیاتی که هنوز باید از ابتدا تا انتها اثبات شوند

1. ثبت‌نام مشتری → تأیید شماره → ورود با رمز → مشاهده فقط امکانات مجاز.
2. ارتقای مشتری به کارمند → تعیین مسئولیت اصلی/فرعی → ترکیب میزکار → لغو مجوز → قطع فوری UI و endpoint.
3. مدیر ارشد در محدوده تفویض‌شده اقدام می‌کند؛ خارج از محدوده فقط پیشنهاد می‌دهد؛ مدیر اصلی تصمیم می‌گیرد.
4. ساخت محصول/دوره → انتشار → سبد → قیمت server-side → پرداخت و verify → entitlement → دانلود/خواندن/پیشرفت دوره → اعلان.
5. درخواست خدمت هوشمند → احراز entitlement و سهمیه → پردازش/خطای provider → ذخیره خروجی → دریافت امن و صورتحساب.
6. حذف/تعلیق حساب → حفظ تراکنش و شواهد → بازیابی حساب → کنترل دسترسی پس از بازگشت.
7. backup مستقل → اعتبارسنجی manifest/hash → restore در محیط ایزوله → تطبیق فایل و DB.
8. تغییر نقش/مجوز و هم‌زمانی چند نشست، بدون قفل‌کردن سایر بخش‌های workspace.

## 5. محدودیت و ادامه لازم برای تکمیل مرحله دوم

- مقایسه محتوای فایل‌های منتخب ZIP با main انجام شد؛ تمام 1,410 ورودی هنوز به‌صورت تک‌به‌تک diff نشده‌اند.
- CI روی main و کد محلی کاربر جایگزین اجرای تست روی کد استخراج‌شده از ZIP نیست.
- سایت محلی کاربر روی پورت 8001 از محیط این بررسی قابل دسترسی نبود.
- برای بستن کامل مقایسه آرشیو، باید باقی فایل‌های اجرایی، migrationها، تست‌ها و تنظیمات ZIP به همین روش استخراج و با main diff شوند؛ سپس فقط تغییرات مستقل، امن و سازگار به بسته‌های کوچک تقسیم شوند.
- تا آن زمان، ZIP فقط یک منبع بررسی است و نه منبع جایگزین main.

## 6. تصمیم اجرایی

**هیچ merge یا جایگزینی از ZIP انجام نشود.** ابتدا diff کامل و آزمون regression برای تغییرات داشبورد/مجوز، سپس بررسی کامل قابلیت Club و gift credit در صورت ارتباط با نیازمندی‌های مصوب. هر تغییری باید کوچک، مستقل، قابل بازگشت و همراه با تست‌های نقش/مالکیت/side effect باشد.
