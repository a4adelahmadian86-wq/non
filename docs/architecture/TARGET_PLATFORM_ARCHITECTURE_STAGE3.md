# مرحله سوم — معماری هدف یکپارچه و نقشه اتصال اجزای NON / FARAST

> وضعیت: پیشنهاد معماری مستندشده؛ بدون تغییر در کد، schema یا داده  
> خط مبنای کد: شاخه main، commit a142ef10ea1888b2018fecc7366a874215ea3844 (2026-12-12)  
> سند نیاز محصول: docs/NON_FARAST_REQUIREMENTS.md  
> ممیزی‌های مبنا: docs/architecture/ARCHITECTURE_SOURCE_OF_TRUTH_AUDIT.md، ARCHITECTURE_AUDIT_CURRENT_MAIN_DELTA.md و inventoryهای همان پوشه.

## 1. خلاصه تصمیم معماری

### 1.1 شکل معماری هدف

**یک Modular Monolith بر پایه Laravel و یک پایگاه داده عملیاتی مشترک**؛ با مرزهای دامنه‌ای روشن، مالکیت داده مشخص، سرویس‌های کاربردی قابل آزمون و اتصال کنترل‌شده به زیرساخت‌های بیرونی.

در وضعیت فعلی، تبدیل سامانه به microservice یا جداکردن پنل‌ها توجیه ندارد. مخزن یک برنامه Laravel 12/PHP 8.2+ با ماژول‌ها، Controllerها، Serviceها، Modelها، Jobها، Routeها و سرویس‌های جانبی است. معماری هدف باید ابتدا همین سرمایه را منظم و قابل اتکا کند. جداسازی یک سرویس فقط وقتی مطرح می‌شود که نیاز مستقل مقیاس، ایزوله‌سازی، دسترس‌پذیری یا چرخه انتشار اثبات شود و هزینه عملیاتی آن با محدودیت بودجه سازگار باشد.

### 1.2 اصول قطعی طراحی

1. **یک هویت کاربر:** همه دامنه‌ها به همان users.id متصل می‌شوند؛ ساخت جدول مشتری/کارمند موازی ممنوع است.
2. **یک پنل:** تجربه واحد، با منو و میزکار مشتق‌شده از مجوز واقعی، نقش/مسئولیت و تنظیمات مجاز.
3. **مجوز پیش از نمایش:** پنهان‌کردن UI کنترل امنیتی نیست؛ هر Query، Mutation، Job و دانلود باید مجوز و scope را سمت سرور بررسی کند.
4. **یک مالک برای هر داده و عملیات:** هر جدول/aggregate یک مالک دامنه‌ای و هر عملیات حساس یک Service مسئول دارد.
5. **حفظ تاریخچه:** پرداخت، دفترکل، ممیزی، سفارش پرداخت‌شده و نسخه سند بازنویسی/حذف نمی‌شوند؛ اصلاح با رویداد جبرانی و ممیزی انجام می‌شود.
6. **تراکنش + idempotency:** هر مرز خارجی یا قابل retry، شناسه درخواست/رخداد پایدار دارد.
7. **فایل از درگاه واحد:** فایل‌های برنامه از StorageManager و StorageManagedFile عبور می‌کنند؛ استفاده مستقیم و پراکنده از disk در دامنه‌ها مسیر موازی ایجاد می‌کند.
8. **رویداد، نه زنجیره فراخوانی شکننده:** عملیات دامنه‌ای قطعی در تراکنش ثبت می‌شود؛ اعلان، ایمیل، پیامک و کارهای پس‌زمینه پس از commit و با retry مستقل اجرا می‌شوند.
9. **سازگاری و بازگشت:** اصلاح schema افزایشی، قابل preflight و دارای مسیر rollback/forward recovery است.
10. **واقعیت جدا از طرح:** وجود کلاس یا Migration، سلامت runtime یا داده نصب‌شده را ثابت نمی‌کند.

### 1.3 خارج از دامنه این سند

بازنویسی Controllerها یا انتقال فایل‌ها؛ اجرای Migration یا تغییر داده؛ انتخاب هاست یا ارائه‌دهنده جدید؛ تصویب حقوقی retention، احراز هویت یا refund؛ فعال‌کردن سرویس پولی یا ایجاد هزینه؛ اعلام آمادگی Production. این‌ها در مراحل پیاده‌سازی و عملیات، با شواهد و مجوزهای مربوط بررسی می‌شوند.

## 2. نمای لایه‌ای پلتفرم

جریان اصلی درخواست:

کاربر/مدیر/کارشناس
→ تجربه واحد وب و میزکار
→ Route و Controllerهای Laravel
→ Use Caseها و Application Services
→ سرویس‌های دامنه‌ای
→ قابلیت‌های مشترک پلتفرم
→ پایگاه داده / Storage / Queue / Providerها

| لایه | مسئولیت | نباید انجام دهد |
|---|---|---|
| UI و میزکار | نمایش قابلیت‌های مجاز، دریافت ورودی و نمایش وضعیت واقعی | تصمیم‌گیری امنیتی یا مالی |
| Route/Controller | اعتبارسنجی HTTP، احراز هویت، تبدیل ورودی و پاسخ | مالکیت منطق تجاری، SQL پراکنده یا تصمیم مجوز مستقل |
| Application Service | اجرای یک Use Case و هماهنگی تراکنش/دامنه‌ها | نگهداری منبع حقیقت موازی |
| Domain Service/Model | قواعد و invariants همان دامنه | دورزدن مالک دامنه دیگر |
| Platform Kernel | مجوز، storage، audit، idempotency، outbox، notification و observability | تبدیل‌شدن به محل انباشتن منطق همه کسب‌وکار |
| Infrastructure Adapter | اتصال به DB، صف، درگاه، AI، storage و ایمیل/SMS | افشای credential یا وابستگی دامنه به provider خاص |

**قاعده کدنویسی:** Controller باید نازک باشد؛ هر عملیات تجاری از یک Application/Domain Service مشخص عبور کند. این قاعده به معنی جابه‌جایی فوری همه کدهای فعلی نیست؛ ابتدا call-siteهای پرخطر و پرتکرار با تست تثبیت می‌شوند.

## 3. نقشه دامنه‌ها و مالکیت canonical

| دامنه | مسئولیت اصلی | منبع حقیقت/دارایی موجود در main | درگاه عملیاتی اصلی | قرارداد اتصال |
|---|---|---|---|---|
| هویت و حساب | ثبت‌نام، ورود، OTP، نشست، وضعیت و چرخه عمر حساب | User و users؛ داده‌های امنیتی و lifecycle مرتبط | AuthController، AccountLifecycleService | همه دامنه‌ها با user ID واحد؛ ارتقا/تنزل داده تجاری را تغییر نمی‌دهد. |
| سازمان و مسئولیت | سازمان، تیم، مسئولیت اصلی/فرعی و عضویت | Organization، Team و انتساب‌های کاربر | سرویس‌های سازمان/مدیریت دسترسی | عضویت، عنوان مسئولیت و مجوز سه مفهوم جدا هستند. |
| دسترسی | کاتالوگ permission، role assignment، grant/deny و scope | AuthorizationService، Permission، RolePermission و ساختارهای انتساب موجود | EnsurePermission، EnsureResourcePermission و middlewareهای scope | تنها evaluator مجوز تصمیم نهایی را می‌گیرد؛ UI فقط خروجی آن را مصرف می‌کند. |
| داشبورد | منوی ثابت، میزکار نقش و ترجیح کاربر | config/dashboard.php، DashboardNavigationService، DashboardWorkbenchService و dashboard_workbench_profiles | DashboardWorkbenchController | ترجیح کاربر فقط زیرمجموعه مجوزهاست؛ مجوز اجباری/لغوشده را تغییر نمی‌دهد. |
| کاتالوگ و انتشار محصول | محصول، فایل/تصویر/پیش‌نمایش، انتشار و وضعیت فروش | StoreProduct و مدل‌های فایل/تصویر/پیش‌نمایش/دسته/برچسب/ingestion | کنترلرهای Store و Admin Store و سرویس‌های چرخه محصول | فایل منتشرشده باید نسخه و checksum مشخص داشته باشد؛ intake و publication یک state machine canonical می‌خواهند. |
| سبد و سفارش | انتخاب محصول و ثبت snapshot سفارش | StoreCart، Order، StoreOrderItem | StoreCartService و checkout | snapshot قیمت/محصول/فایل پس از ثبت سفارش مرجع تاریخی است. |
| پرداخت و مالی | verify درگاه، charge/refund، wallet و تطبیق | Payment، Wallet، WalletTransaction و ledgerهای تجاری FARAST | PaymentController، سرویس‌های commerce و wallet | callback فقط یک بار اثر می‌گذارد؛ دفترکل append-only و قابل reconciliation است. |
| Entitlement و اشتراک | حق دسترسی/مصرف ناشی از خرید یا طرح | FarastEntitlement و مدل‌های commercial plan/subscription؛ مسیرهای legacy نیز موجودند | CommerceAuthorizationService، ProfessionalCommerceService و سرویس‌های entitlement | تصمیم‌گیری quote/reserve/charge از بررسی حق دسترسی runtime تفکیک و precedence یکسان می‌شود. |
| خدمات هوشمند و ویرایشگر | پروژه، سند، تایپ، OCR، AI و خروجی | FarastProject، FarastDocument، TypingDocument و تعاملات AI | EditorDocumentService، AiOrchestrator، سرویس‌های OCR/Voice | FarastDocument و TypingDocument فعلاً دو aggregate مرتبط‌اند؛ ادغام فیزیکی بدون migration و انتقال history ممنوع. |
| فایل و Storage | ثبت، مالکیت، طبقه‌بندی، انتقال، download و backup | StorageManagedFile، StorageVolume، StorageBackupRun | StorageManager، adapterها و transfer service | هر فایل دارای owner/reference/checksum/visibility و policy retention است؛ منبع فایل محصول با دانش مشتق‌شده فرق دارد. |
| دوره و یادگیری | enrollment، دسترسی درس و پیشرفت | StoreCourse، StoreCourseEnrollment، StoreCourseLessonProgress | StoreCourseEnrollmentService، StoreCourseProgressService | enrollment از entitlement خرید همان محصول مشتق می‌شود؛ محاسبه progress فقط یک پیاده‌سازی دارد. |
| پروژه و کار | پروژه، task، اسناد و گردش کار | FarastProject، اسناد و مدل‌های وظیفه موجود | ProjectController و سرویس‌های پروژه | مالکیت و scope پروژه در تمام Query/Jobها بررسی می‌شود. |
| پشتیبانی | تیکت، پیام، SLA، ارجاع و پیوست | Ticket، TicketMessage و ledgerهای SLA | SupportTicketService، SupportSlaService | تغییر وضعیت/پاسخ یک رخداد هویت‌دار تولید می‌کند؛ مشاهده گسترده به معنی اختیار mutation نیست. |
| ارتباطات | پیام‌رسان داخلی و اعلان | Conversation، ConversationMessage، FarastNotification | MessengerAccessService، NotificationService | عضویت مکالمه و وضعیت اعلان مستقل از وضعیت سفارش/پرداخت است. |
| اتوماسیون | واکنش به رخداد، زمان‌بندی، retry و اجرای workflow | WorkflowEngine و ledgerهای اجرای رویداد موجود | Jobها و commandهای زمان‌بندی‌شده | side effect بیرونی پس از commit و با claim/lease/idempotency انجام می‌شود. |
| حاکمیت و ممیزی | درخواست مدیریتی، audit و ردپای تغییر | ledgerهای audit و سرویس‌های Governance | AuditEventService، AuditLogService و GovernanceService | ledgerهای متفاوت را ادغام نکنید؛ هرکدام قرارداد نگهداری و مصرف مستقل دارند. |
| عملیات و مشاهده‌پذیری | health، trace، incident، backup و release | FarastObservabilityService، FarastTraceContext، backup models | readiness/observability controllers و commands | health endpoint عمومی فقط حداقل readiness را نشان می‌دهد؛ داشبورد داخلی جزئیات مجاز را می‌بیند. |

## 4. قراردادهای بین‌دامنه‌ای

### 4.1 هویت، مسئولیت، مجوز و میزکار

نقشه اتصال:
User / users
→ انتساب مسئولیت و عضویت سازمان/تیم
→ evaluator مجوز با grant/deny/scope
→ کاتالوگ قابلیت‌های مجاز
→ پیش‌فرض نقش + ترجیح شخصی
→ منوی ثابت و ویجت‌ها

قواعد:

- مسئولیت اصلی دقیقاً یکی است؛ مسئولیت‌های فرعی می‌توانند چندگانه باشند. نقش سیستمی، عضویت دپارتمان و permission جایگزین این مفهوم‌ها نیستند.
- مدیر اصلی می‌تواند نقش/مسئولیت و مجوز پیش‌فرض را تنظیم کند؛ مدیر ارشد فقط در scope تفویض‌شده عمل می‌کند و خارج از آن درخواست ثبت می‌کند.
- تصمیم نهایی مجوز شامل actor، action، resource، scope، وضعیت حساب و محدودیت‌های صریح است.
- چند نقش یا عضویت نباید scope محدودکننده را با union ناخواسته بازتر کند؛ deny و محدودیت صریح precedence مشخص و آزمون‌شده دارند.
- ترتیب منو از کاتالوگ ثابت پلتفرم می‌آید؛ کاربر فقط انتخاب می‌کند کدام مورد مجاز و غیر اجباری در میزکارش فعال باشد.
- لغو permission باید در درخواست بعدی، دانلود، API، Job و UI اثر کند؛ cache مجوز پس از mutation باطل شود.

**ملاحظه وضعیت فعلی:** DashboardNavigationService ابتدا مجوز را اعمال و سپس DashboardWorkbenchService ترجیح میزکار را فیلتر می‌کند؛ این الگو با تصمیم محصول هم‌راستاست. AuthorizationService و ساختارهای role/grant موجود باید منبع واحد evaluator باقی بمانند، اما تطبیق «مسئولیت اصلی یکتا» با نقش‌ها و انتساب‌های فعلی نیازمند mapping و آزمون داده است؛ نباید آن را با تغییر نام role حل‌شده فرض کرد.

### 4.2 خرید محصول تا تحویل و یادگیری

جریان مرجع:
انتخاب محصول منتشرشده
→ checkout با idempotency key
→ Order + StoreOrderItem snapshot
→ ایجاد تلاش پرداخت
→ verify سمت سرور و تطبیق مبلغ/شناسه
→ ثبت قطعی یک‌باره پرداخت
→ صدور entitlement/library
→ دانلود فایل pin شده یا enrollment دوره
→ دسترسی درس و ثبت progress

قراردادها:

1. checkout فقط محصول منتشرشده و قابل خرید را می‌پذیرد.
2. StoreOrderItem snapshot عنوان، SKU، قیمت، مالیات/تخفیف و شناسه فایل/نسخه و checksum همان زمان خرید را نگه می‌دارد.
3. callback درگاه با attempt/idempotency مشخص می‌شود؛ بازگشت مرورگر، پیام UI یا callback تکراری منبع حقیقت پرداخت نیست.
4. صدور entitlement/library/enrollment فقط پس از verify موفق و به‌صورت idempotent انجام می‌شود.
5. دانلود entitlement، مالکیت، وضعیت refund/revocation و همان فایل pin شده را بررسی می‌کند؛ جایگزین‌شدن فایل محصول نباید خرید تاریخی را بی‌صدا تغییر دهد.
6. دوره یک محصول با enrollment و progress مستقل است؛ الگوریتم پیشرفت فقط در StoreCourseProgressService می‌ماند.
7. بازپرداخت/لغو باید سیاستی روشن برای entitlement و سابقه مصرف داشته باشد؛ رفتار فعلی پیش از هر تغییر با تست و داده بررسی می‌شود.

### 4.3 خدمات هوشمند تا خروجی

درخواست کاربر
→ هویت + permission + entitlement
→ quote / quota / reservation
→ upload یا ارجاع سند
→ StorageManager
→ Project / FarastDocument / TypingDocument
→ OCR / AI / Voice / Editor pipeline
→ خروجی نسخه‌بندی‌شده
→ export مجاز
→ audit + usage + charge settlement
→ تحویل به کاربر

قواعد:

- دسترسی فنی به یک ابزار با حق تجاری مصرف آن یکی نیست؛ هر دو باید بررسی شوند.
- quote، reserve، مصرف واقعی و settle چهار وضعیت متمایزند؛ شکست پردازش نباید مصرف موفق یا هزینه نهایی جعلی بسازد.
- فایل ورودی، فایل خروجی، متن استخراج‌شده و بسته دانش مشتق‌شده کلاس داده یکسان نیستند.
- پردازش روی دستگاه فقط وقتی انتخاب می‌شود که مرورگر/حافظه/امنیت و کیفیت آن برای همان عملیات آزموده شده باشد.
- FarastDocument و TypingDocument فعلاً به‌عنوان aggregateهای مرتبط حفظ می‌شوند؛ رابطه، نسخه‌ها، مالکیت و مسیر export باید صریح باشد.

### 4.4 فایل و ذخیره‌سازی

تمام دامنه‌ها برای ذخیره، بازیابی، stream، انتقال و حذف منطقی از StorageManager استفاده می‌کنند. رکورد managed file باید حداقل هویت فایل، checksum، حجم، volume، مسیر داخلی، visibility، classification، منبع/مالک و وضعیت انتقال را قابل ردیابی کند.

مرزبندی داده:

- فایل اصلی محصول، فایل دوره، تصویر، cover، preview، PDF و صوت تحویلی محصول: دارایی محصول؛ از مسیر Storage محصول و مقصد مصوب خودش.
- فایل خصوصی کاربر، سند و پیوست تیکت: داده خصوصی؛ با مالکیت و مجوز دسترسی محدود.
- بسته دانش مشتق‌شده و پاک‌سازی‌شده برای AI: داده مشتق‌شده با چرخه انتشار/اعتبار مستقل؛ مقصد iran_primary/Arvan فقط در قرارداد فعلی بسته دانش، نه برای باینری اصلی محصول.
- backup: نسخه پشتیبان رمزنگاری‌شده با manifest و کلید مستقل؛ مقصد آن با storage عملیاتی یکسان فرض نمی‌شود.

هیچ انتقال یا پاک‌سازی دسته‌ای بدون inventory، checksum، backup قابل بازیابی، dry-run و گزارش reconcile انجام نمی‌شود.

### 4.5 رویداد، workflow و اعلان

- رویداد دامنه‌ای فقط پس از تحقق تغییر واقعی تولید می‌شود و دارای event_id پایدار، aggregate identity، actor، timestamp و correlation ID است.
- ثبت رخداد و outbox در همان تراکنش mutation انجام می‌شود؛ تحویل به queue/provider بعد از commit است.
- Worker با lease/fencing token claim می‌کند؛ Worker قدیمی حق ثبت نتیجه پس از انقضای lease را ندارد.
- retry همان event باید همان اثر منطقی را داشته باشد؛ event جدید باید identity جدید بگیرد.
- NotificationService فقط اعلان داخل پنل را مالک است؛ EmailService و SmsService وضعیت تحویل کانال خود را دارند؛ هماهنگ‌کننده رویداد شناسه مشترک را منتقل می‌کند.
- اعلان هرگز منبع حقیقت پرداخت، سفارش، enrollment یا تیکت نیست.

## 5. مرزهای داده و قواعد مالکیت

| داده/aggregate | مالک canonical | مصرف‌کنندگان مجاز | ممنوع |
|---|---|---|---|
| هویت و وضعیت حساب | Identity/Account | همه دامنه‌ها از User ID | customer table موازی یا کپی مشخصات هویتی |
| Role/Permission/Scope | Access Control | داشبورد، Route، API، Job، admin use case | چک مستقیم نقش در هر Controller به‌عنوان evaluator موازی |
| محصول و نسخه فایل | Catalog/Product | cart، order snapshot، library، reader، support | کپی کاتالوگ در CRM یا دوره |
| سفارش | Commerce Order | payment، wallet، entitlement، CRM read model | سفارش دوم مستقل برای همان خرید |
| Payment attempt/verification | Payment | Order، refund، reconciliation | اعتماد به redirect یا تغییر وضعیت از UI |
| Wallet ledger | Wallet/Finance | checkout، top-up، refund، reports | update/delete رکورد دفترکل |
| Commercial charge/invoice/refund | FARAST Commerce | usage، finance، CRM reports | مخلوط‌کردن آن با اعلان یا wallet balance cache |
| Entitlement | Access-to-product/usage | download، course، smart services | استنتاج دسترسی صرفاً از وجود پرداخت یا نقش |
| Document/version | Document domain | editor، project، export، support با scope | ادغام بی‌برنامه دو مدل سند یا حذف history |
| Managed file | Storage | تمام ماژول‌ها از reference | ذخیره مسیر disk مستقیم در منطق دامنه |
| Ticket/message | Support | CRM و notification به‌صورت read/command قراردادشده | تغییر مستقیم status در Controllerهای نامرتبط |
| Notification | Notification | پنل و badge | استفاده از read_at به‌عنوان وضعیت تراکنش اصلی |
| Audit ledger | Governance/Audit | مدیران مجاز، security/incident | حذف، بازنویسی یا استفاده به‌عنوان log عمومی قابل تغییر |

### 5.1 مرزهای نیازمند حل قبل از تغییر schema

این‌ها تصمیم‌های طراحی/ریسک‌اند، نه مجوز ادغام یا حذف:

1. **دو خانواده اشتراک/طرح:** مدل تجاری جدید FarastCommercialPlan و مسیرهای legacy مانند farast_plans/farast_subscriptions و مصرف legacy در کد وجود داشته‌اند. mapping plan ID/code، entitlement و usage باید با داده نصب‌شده reconcile شود. هیچ migration اشتراک یا حذف مسیر قدیمی قبل از preflight و clone واقعی مجاز نیست.
2. **دو نوع سفارش:** Order برای سفارش فروشگاه و سفارش خدمات سند مصرف می‌شود؛ فروشگاه StoreOrderItem و snapshot خود را دارد و سفارش خدمات با document_id و pricing_snapshot.kind شناخته می‌شود. قرارداد نوع سفارش و invariantهای هر نوع باید در تست تثبیت شوند؛ اضافه‌کردن discriminator یا جدول جدید فقط پس از تحلیل داده و upgrade test.
3. **دو مدل سند:** FarastDocument و TypingDocument پیوند صریح دارند. یکی‌کردن آن‌ها نیازمند انتقال version، file reference، مالکیت و ارتباط پروژه است؛ فعلاً حفظ شوند.
4. **چند ledger ممیزی:** farast_audit_events، audit_logs و ledgerهای امنیتی/تحویل هرکدام مسئولیت متفاوت دارند. ادغام صرفاً برای کاهش تعداد جدول ممنوع است.
5. **RBAC و مسئولیت سازمانی:** نقش سیستمی، انتساب مسئولیت اصلی/فرعی، عضویت تیم/دپارتمان و scope permission باید mapping جداگانه داشته باشند. نام role فعلی به‌تنهایی مسئولیت اصلی کسب‌وکار را ثابت نمی‌کند.
6. **Backup manifest legacy:** هر جدول قدیمی فاقد مصرف‌کننده آشکار، فقط candidate بررسی است؛ بدون داده واقعی و نسخه‌های نصب‌شده حذف نمی‌شود.

## 6. قواعد طراحی API و قرارداد ماژول‌ها

هر ماژول از طریق Application Service یا قرارداد روشن با ماژول دیگر تعامل می‌کند. دسترسی مستقیم یک دامنه به جدول داخلی دامنه دیگر فقط برای read modelهای مشخص و مستند مجاز است.

### الگوی فرمان

ورودی: actor، resource، payload معتبر، idempotency key و correlation ID.
گام‌ها: authorize → validate invariants → begin transaction → mutate aggregate → append audit/domain event/outbox → commit.
پس از commit: dispatch outbox → external side effect → persist delivery result.
پاسخ: شناسه منبع، وضعیت قطعی، وضعیت pending واقعی و امکان پیگیری.

### الگوی Query

- Query فقط داده لازم و مجاز را برمی‌گرداند.
- scope در query اعمال می‌شود، نه بعد از بارگذاری کل داده.
- CRM و داشبورد مدیریتی read model هستند؛ مالکیت mutation در دامنه اصلی باقی می‌ماند.
- داده گزارش با منبع اصلی reconcile می‌شود و cache به‌عنوان منبع حقیقت معرفی نمی‌شود.

### قرارداد خطا

| نوع | رفتار مورد انتظار |
|---|---|
| عدم مجوز یا خارج از scope | رد قطعی؛ بدون افشای وجود داده غیرمجاز |
| ورودی نامعتبر | خطای اعتبارسنجی؛ بدون side effect |
| idempotency replay با payload یکسان | بازگرداندن نتیجه قبلی |
| idempotency key با payload متفاوت | رد conflict و ثبت رخداد امنیتی متناسب |
| provider timeout/5xx | وضعیت pending/retry؛ نه موفقیت کاذب و نه charge تکراری |
| خطای پس از commit در اعلان | عملیات اصلی موفق می‌ماند؛ تحویل کانال جداگانه retry می‌شود |
| فایل مفقود/checksum نامعتبر | fail closed؛ عدم ارائه فایل جایگزین یا لینک حدسی |
| شکست Job با lease منقضی | Worker قدیمی حق تغییر وضعیت ندارد |

## 7. سناریوهای مرجع سرتاسری

| شناسه | سناریو | مسیر دامنه‌ای | معیار معماری |
|---|---|---|---|
| E2E-01 | مشتری جدید ثبت‌نام و تأیید موبایل | Identity → OTP → User → Dashboard | user واحد، OTP محدود و ثبت audit |
| E2E-02 | ارتقا به کارشناس و سپس تنزل | Governance → Responsibility → Access → Workbench | داده قبلی حفظ؛ مجوز و میزکار مطابق وضعیت جدید |
| E2E-03 | مدیر ارشد با scope محدود | Identity → Access → Organization → Admin use case | درخواست خارج از scope اجرا نشود |
| E2E-04 | خرید فایل دیجیتال | Catalog → Cart → Order → Payment → Entitlement → Storage Download | verify، snapshot، idempotency و فایل دقیق |
| E2E-05 | خرید دوره | Catalog → Order → Payment → Enrollment → Lesson → Progress | enrollment از همان order/product؛ progress یکتا |
| E2E-06 | اجرای خدمت هوشمند | Identity → Entitlement/Quote → Storage/Document → AI → Export → Charge | quota/reservation/settlement و خروجی مجاز |
| E2E-07 | تکرار callback یا retry | Payment/Order/Wallet/Outbox | یک اثر مالی و یک entitlement منطقی |
| E2E-08 | تیکت و پاسخ کارشناس | Support → Storage → Audit/Event → Notification/Email/SMS | دسترسی scopeدار، پیوست مجاز، اعلان بدون تکرار |
| E2E-09 | تعلیق/بازیابی حساب | Account Lifecycle → Access → Sessions → Audit | توقف دسترسی، حفظ سوابق، بازیابی کنترل‌شده |
| E2E-10 | درخواست حذف و بدهی/طلب | Account Lifecycle → Finance → Retention/Governance | hold قانونی/مالی و عدم امحای زودهنگام |
| E2E-11 | backup و restore ایزوله | Storage/Backup → Manifest → Verify → Restore | تطبیق DB و فایل؛ بدون overwrite تولید |
| E2E-12 | رخداد و worker هم‌زمان | Domain Event → Outbox → Lease Worker → Channel | fencing token، retry و dedupe پایدار |

## 8. نقشه وابستگی و ترتیب ساخت

ترتیب وابستگی معماری:

خط مبنا، نسخه و داده واقعی
→ هویت و چرخه حساب
→ سازمان، مسئولیت، RBAC و scope
→ پنل واحد و میزکار
→ مالکیت داده، Storage، audit و outbox
→ کاتالوگ و انتشار محصول
→ Order / Payment / Wallet
→ Entitlement / Library / Course
→ Document / Smart Service
→ Support / CRM / Notification
→ E2E / Security / Recovery Acceptance

### ترتیب اجرایی پیشنهادی

1. ثبت خط مبنا: تطبیق HEAD، environment محلی و وضعیت migration نصب‌شده؛ backup و restore proof پیش از هر تغییر داده.
2. تثبیت Access Contract: mapping مسئولیت اصلی/فرعی به role assignment و scope موجود؛ آزمون مثبت/منفی Route، API، resource و Job.
3. تثبیت Dashboard Contract: منوی ثابت، role defaults، user overrides، mandatory items و revoke فوری.
4. تثبیت Platform Kernel: Storage reference، audit event identity، outbox/lease، idempotency و trace context.
5. تثبیت Catalog/Publication: انتخاب یک state machine محصول/ingestion/publication و حل تعارض branchها؛ نه افزودن intake موازی.
6. تثبیت Commerce: قرارداد سفارش دو نوع، payment attempt، wallet/commerce ledger، refund و reconciliation.
7. تثبیت Entitlement: یک resolver/contract روشن برای خرید، دوره و خدمت هوشمند؛ reconcile مسیر اشتراک legacy.
8. تثبیت Document/Smart Services: ownership اسناد، versioning، file references، quota/quote/reservation/settlement و export.
9. اتصال Support/CRM/Communication: CRM read model؛ Ticket و Notification مالکیت مستقل؛ اعلان‌های چندکاناله با event identity.
10. آزمون و پذیرش: E2Eهای بخش 7، security isolation، concurrency، retries، backup/restore و سناریوهای منفی.

این ترتیب وابستگی است؛ برنامه زمان‌بندی یا تخمین نفر-روز نیست.

## 9. سیاست مهاجرت و حفظ امکانات

هیچ‌یک از مراحل زیر به معنی حذف فوری نیست:

1. Inventory: جدول/مدل/route/service/job و مصرف‌کنندگان ثبت شوند.
2. Classify: canonical، adapter، legacy-in-use، orphan-candidate یا duplicate-suspected.
3. Observe: usage واقعی، query، route، log و داده نصب‌شده بررسی شود.
4. Contract: منبع حقیقت و مالک عملیات مشخص شود.
5. Compatibility: adapter یا dual-read موقت فقط با معیار خروج و telemetry ساخته شود؛ dual-write دائمی ممنوع.
6. Reconcile: شمار رکورد، مالکیت، checksum، جمع مالی و روابط قبل/بعد تطبیق شود.
7. Switch: خواندن/نوشتن به‌صورت کنترل‌شده تغییر کند.
8. Retire: فقط پس از دوره مشاهده، نبود مصرف‌کننده و تأیید داده؛ با migration قابل بازگشت یا برنامه forward recovery.

برای Migrationهای حساس: fresh install، upgrade از snapshot واقعی، MySQL و موتور DB پشتیبانی‌شده، duplicate/orphan preflight، backup قابل بازیابی و rollback/forward plan لازم است. وضعیت migrate:status محیط محلی/Production از Git قابل استنتاج نیست.

## 10. امنیت و حریم خصوصی در معماری هدف

- تمام endpointها، Jobها، downloadها و workflowها actor و resource را دوباره authorize می‌کنند؛ مجوز هنگام enqueue جای بررسی هنگام اجرا را نمی‌گیرد.
- scope سازمان/تیم/مالکیت در Query اعمال می‌شود؛ IDOR و افشای metadata نیز آزمون می‌شوند.
- دسترسی پشتیبانی مشاهده‌ای و mutation جداست؛ تغییر داده حساس با مسیر تأیید مصوب انجام می‌شود.
- account lifecycle با تعلیق/درخواست حذف/حذف از محیط آنلاین/بازیابی، مستقل از امحای قانونی داده است.
- retention و حذف نهایی بر اساس طبقه داده، مبنای قانونی و نظر وکیل تعیین می‌شود؛ رضایت عمومی به معنی نگهداری نامحدود نیست.
- audit ledgerهای محافظت‌شده append-only هستند؛ داده شخصی غیرضروری در audit payload کپی نمی‌شود.
- secrets فقط در environment/secret manager؛ در log، trace و exception نباید ثبت شوند.
- فایل خصوصی با URL کوتاه‌مدت امضاشده یا endpoint مجاز ارائه می‌شود؛ مسیر داخلی storage افشا نمی‌شود.

## 11. تصمیم‌های باز و معیار بستن آن‌ها

| موضوع | آنچه اکنون می‌دانیم | تصمیم/شاهد لازم برای بستن |
|---|---|---|
| مسئولیت اصلی یکتا | نیاز محصول قطعی است؛ role و team موجودند | mapping صریح مسئولیت به assignment، قید یکتایی و migration سازگار با داده |
| precedence مجوز | evaluator مرکزی و ساختارهای legacy/new در مخزن هستند | ماتریس allow/deny/scope/expiry و آزمون cache invalidation |
| مدل اشتراک | مسیر commercial و legacy در کد/مستندات وجود دارد | reconcile داده واقعی plan/usage/entitlement و انتخاب مرجع |
| نوع سفارش | Order خدمات سند و فروشگاه را پشتیبانی می‌کند | invariant و discriminator قابل اثبات بدون شکستن orderهای تاریخی |
| intake محصول | branchها/PRهای پیشین قراردادهای رقیب داشته‌اند | انتخاب یک state machine بر مبنای main و تست کامل upload→review→publish |
| فایل‌های تاریخی | StorageManager و مدل managed file موجودند | inventory فایل‌های خارج از abstraction و برنامه adopt/repair |
| workflow | engine و event/outbox وجود دارد | تعیین رفتار sync/async روی driverهای پشتیبانی‌شده و تضمین lease |
| ledgerهای ممیزی | چند ledger با مسئولیت متفاوت موجودند | ماتریس event coverage، retention، tamper evidence و concurrency |
| حذف و retention | account lifecycle وجود دارد؛ سیاست حقوقی کامل نیست | تأیید وکیل و جدول retention به تفکیک نوع داده |
| هاست | هاست انتخاب نشده؛ shared hosting ارزان اولویت است | ماتریس سازگاری runtime/queue/cron/storage/backup و هزینه واقعی |
| RPO/RTO | عدد مصوب وجود ندارد | تعیین بر اساس ارزش داده و توان عملیاتی پس از آزمون restore |

موارد بالا مانع تکمیل طراحی نیستند؛ اما پیش از تغییر schema یا انتقال داده در همان حوزه، gate لازم‌اند.

## 12. معیار پذیرش مرحله سوم

- [x] سبک معماری و مرز لایه‌ها مشخص است.
- [x] دامنه‌ها، مالک داده و درگاه‌های موجود نقشه‌برداری شده‌اند.
- [x] مسیرهای هویت/مجوز/داشبورد، خرید/پرداخت/تحویل، خدمت هوشمند/خروجی و فایل تعریف شده‌اند.
- [x] قواعد تراکنش، idempotency، event/outbox، storage و audit مشخص شده‌اند.
- [x] مرزهای ناسازگار و legacy به‌جای پنهان‌شدن صریح ثبت شده‌اند.
- [x] ترتیب وابستگی پیاده‌سازی و سیاست مهاجرت بدون تخریب تعیین شده است.
- [x] سناریوهای E2E و معیارهای پذیرش مرحله بعد تعریف شده‌اند.
- [x] طراحی با خط مبنای main و آرشیو کلود به‌صورت ایستا تطبیق داده شد؛ نتیجه در [گزارش نهایی مرحله سوم](STAGE3_COMPLETION_AND_CLAUDE_ZIP_REVIEW.md) ثبت شده است.
- [x] تصمیم عدم جایگزینی/ادغام کامل ZIP و حفظ main ثبت شده است.

### Gateهای خارج از مرحله سوم

موارد زیر عمداً در مرحله طراحی معماری انجام‌شده تلقی نمی‌شوند و باید در مراحل اجرایی/عملیاتی بعدی با شواهد بسته شوند:

- اجرای تست runtime روی محیط محلی کاربر و دیتابیس نصب‌شده.
- تطبیق Migrationها با داده واقعی نصب‌شده و اثبات backup/restore.
- تصمیم حقوقی retention، حذف نهایی، احراز هویت و نگهداری مدارک.
- انتخاب میزبان، هزینه و محدودیت queue/cron/storage و Providerها.
- تعیین RPO/RTO و آزمون بازیابی ایزوله.

این سند و پیوست [ماتریس ردیابی و نقشه مهاجرت](STAGE3_TRACEABILITY_AND_SAFE_MIGRATION_MAP.md) خروجی طراحی مرحله سوم‌اند؛ هیچ‌کدام به‌تنهایی گواه سلامت runtime یا آمادگی Production نیستند.

## 13. شواهد و محدودیت

این طراحی بر پایه کد شاخه main در commit a142ef10ea1888b2018fecc7366a874215ea3844، درخت فایل مخزن و اسناد نیاز/ممیزی موجود تدوین شده است. در این مرحله:

- کد برنامه، Migration، داده و تنظیمات deployment تغییر نکرده‌اند.
- تست PHP، MySQL، Playwright یا E2E روی محیط محلی اجرا نشده است.
- وضعیت دیتابیس نصب‌شده، backup واقعی، providerها و هزینه سرویس‌ها قابل مشاهده نبوده است.
- inventoryهای تاریخی موجود در پوشه architecture بعضاً snapshotهای نوامبر هستند؛ برای هر تغییر اجرایی باید call-site و فایل‌های واقعی روی HEAD همان روز دوباره بررسی شوند.
- این سند معماری هدف و قرارداد اتصال است؛ گواه سلامت همه قابلیت‌های فعلی یا مجوز انتشار نیست.

### منابع مستقیم مخزن

- docs/NON_FARAST_REQUIREMENTS.md
- docs/architecture/ARCHITECTURE_SOURCE_OF_TRUTH_AUDIT.md
- docs/architecture/ARCHITECTURE_AUDIT_CURRENT_MAIN_DELTA.md
- docs/architecture/SERVICE_DEPENDENCY_INVENTORY.md
- docs/architecture/MODEL_OWNERSHIP_INVENTORY.md
- docs/architecture/ROUTE_OWNERSHIP_INVENTORY.md
- docs/architecture/MIGRATION_SCHEMA_INVENTORY.md
- app/Services/AuthorizationService.php
- app/Services/DashboardNavigationService.php
- app/Services/DashboardWorkbenchService.php
- app/Services/AccountLifecycleService.php
- app/Services/Storage/StorageManager.php
- app/Services/ProfessionalCommerceService.php
- app/Services/EntitlementService.php
- app/Services/WorkflowEngine.php
- app/Models/User.php، Order.php، Payment.php، Wallet.php و WalletTransaction.php
