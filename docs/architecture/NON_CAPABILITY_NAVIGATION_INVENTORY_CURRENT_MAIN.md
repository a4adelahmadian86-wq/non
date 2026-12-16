# فهرست اولیه قابلیت‌های ناوبری NON بر مبنای main

- Baseline: `7d736c9091d70ba0f92120747de0b251d11f377a`
- Source: `config/dashboard.php`
- روش: استخراج ایستا از تعریف کاتالوگ؛ این سند به‌تنهایی route runtime، مجوز مؤثر endpoint یا آماده‌بودن end-to-end را تأیید نمی‌کند.
- هدف: ایجاد inventory واحد برای تطبیق کاتالوگ با route/controller/view/service/model/permission/test و جلوگیری از ساخت منوها یا قابلیت‌های موازی.

## خلاصه کاتالوگ

- تعداد گروه‌ها: 13
- تعداد آیتم‌ها: 64
- آیتم‌های planned: 25
- آیتم‌های دارای route صریح در config: 39
- آیتم‌های دارای permission صریح: 47
- آیتم‌های admin_only: 24

## قرارداد وضعیت

- `planned`: کاتالوگ صراحتاً آن را از منوی زنده حذف می‌کند؛ قابلیت عملیاتی محسوب نشود.
- `route-defined`: فقط نام route در config درج شده؛ وجود route و کارکرد end-to-end باید جداگانه بررسی شود.
- `no-route`: route در config تعریف نشده و در سرویس فعلی از منوی زنده حذف می‌شود.
- `permission` و `scope`: مقادیر config هستند؛ تصمیم نهایی دسترسی باید در AuthorizationService و middleware/controller نیز تأیید شود.

## فهرست

| گروه | کلید یکتا | عنوان | Route تعریف‌شده | Permission | Scope | وضعیت کاتالوگ | فقط مدیر اصلی |
|---|---|---|---|---|---|---|---|
| workspace | `workspace.overview` | نمای کلی | `dashboard` | — | — | route-defined | خیر |
| workspace | `workspace.recent` | اسناد اخیر | `dashboard` | — | — | route-defined | خیر |
| workspace | `workspace.tasks` | وظایف من | — | — | — | planned | خیر |
| workspace | `workspace.action` | موارد نیازمند اقدام | — | — | — | planned | خیر |
| workspace | `workspace.shortcuts` | میانبرهای سریع | `dashboard` | — | — | route-defined | خیر |
| workspace | `workspace.billing` | پلن و سهمیه | `platform.billing` | `billing.view` | own | route-defined | خیر |
| workspace | `workspace.status` | وضعیت سیستم | `admin.index` | — | — | route-defined | بله |
| support_desk | `support.my` | گفتگوهای من | `support` | `support.use` | own | route-defined | خیر |
| support_desk | `support.new` | تیکت جدید | `support.create.form` | `support.use` | own | route-defined | خیر |
| support_desk | `support.manage` | میز پشتیبانی (تیکت‌ها) | `admin.support.management` | — | — | route-defined | بله |
| support_desk | `support.report` | گزارش پشتیبانی / SLA | `admin.support.report` | — | — | route-defined | بله |
| support_desk | `support.sms` | تنظیمات پیامک پشتیبانی | `admin.support.sms` | — | — | route-defined | بله |
| support_desk | `support.announcements` | اعلانات داشبورد | — | — | — | planned | بله |
| documents | `documents.all` | همه اسناد | — | `documents.view` | global | planned | بله |
| documents | `documents.mine` | اسناد من | `platform.documents` | `documents.view` | own | route-defined | خیر |
| documents | `documents.recent` | اسناد اخیر | — | `documents.view` | own | planned | خیر |
| documents | `documents.files` | فایل‌ها | `library` | `documents.view` | own | route-defined | خیر |
| documents | `documents.folders` | پوشه‌ها | `platform.documents` | `documents.view` | own | route-defined | خیر |
| documents | `documents.shared` | اشتراک‌گذاری‌ها | `platform.documents` | `documents.share` | own | route-defined | خیر |
| documents | `documents.deleted` | موارد حذف‌شده | `platform.documents` | `documents.delete` | own | route-defined | خیر |
| documents | `documents.archive` | بایگانی | — | `documents.view` | own | planned | خیر |
| editor | `editor.start` | ویرایشگر | `editor` | `documents.create` | own | route-defined | خیر |
| editor | `editor.recent` | اسناد اخیر | — | `documents.view` | own | planned | خیر |
| editor | `editor.templates` | قالب‌ها | — | — | — | planned | خیر |
| editor | `editor.drafts` | پیش‌نویس‌ها | `dashboard` | `documents.view` | own | route-defined | خیر |
| editor | `editor.favorites` | موارد مورد علاقه | `platform.documents` | `documents.view` | own | route-defined | خیر |
| automation | `automation.workflows` | گردش‌های کار | `platform.workflows` | `workflows.view` | team | route-defined | خیر |
| automation | `automation.processes` | فرآیندها | — | `workflows.manage` | organization | planned | خیر |
| automation | `automation.rules` | قواعد خودکار | — | `workflows.manage` | organization | planned | خیر |
| automation | `automation.jobs` | صف کارها | — | `workflows.view` | organization | planned | خیر |
| automation | `automation.history` | تاریخچه اجرا | — | `workflows.view` | organization | planned | خیر |
| ai | `ai.assistant` | دستیار هوشمند | — | `ai.use` | own | planned | خیر |
| ai | `ai.history` | تاریخچه گفتگوها | `assistant.history` | `ai.use` | own | route-defined | خیر |
| ai | `ai.models` | مدل‌ها و تنظیمات | `admin.index` | `ai.manage` | global | route-defined | بله |
| ai | `ai.usage` | مصرف هوش مصنوعی | — | `reports.team` | organization | planned | خیر |
| collaboration | `collaboration.messenger` | پیام‌رسان داخلی | `messenger.index` | `messenger.use` | — | route-defined | خیر |
| collaboration | `collaboration.teams` | تیم‌ها و سازمان‌ها | `admin.organizations` | `organization.manage` | organization | route-defined | خیر |
| collaboration | `collaboration.members` | اعضای سازمان | `admin.users` | `users.view` | organization | route-defined | خیر |
| collaboration | `collaboration.roles` | نقش‌ها | — | `access.manage` | global | planned | بله |
| collaboration | `collaboration.invites` | دعوت‌ها | — | `team.manage` | organization | planned | خیر |
| reports | `reports.overview` | نمای گزارش‌ها | `admin.analytics` | `reports.team` | team | route-defined | خیر |
| reports | `reports.usage` | مصرف منابع | — | `reports.team` | team | planned | خیر |
| reports | `reports.finance` | گزارش مالی | `admin.finance` | `finance.view` | organization | route-defined | بله |
| reports | `reports.exports` | خروجی‌ها | — | `reports.team` | team | planned | خیر |
| notifications | `notifications.center` | مرکز ارتباطات | `platform.communications` | — | — | route-defined | خیر |
| notifications | `notifications.inbox` | صندوق اعلان‌ها | `platform.notifications` | — | — | route-defined | خیر |
| notifications | `notifications.alerts` | اعلانات سرویس | `announcements` | — | — | route-defined | خیر |
| notifications | `notifications.manage` | مدیریت اعلان‌ها | `admin.announcements.index` | — | — | route-defined | بله |
| access | `access.users` | کاربران | `admin.users` | `users.view` | organization | route-defined | بله |
| access | `access.roles` | نقش‌ها و مجوزها | `admin.access` | `access.manage` | global | route-defined | بله |
| access | `access.sessions` | نشست‌های فعال | — | `audit.view` | global | planned | بله |
| organization | `organization.profile` | مدیریت سازمان‌ها | `admin.organizations` | `organization.manage` | organization | route-defined | بله |
| organization | `organization.billing` | صورتحساب سازمان | — | `finance.view` | organization | planned | بله |
| organization | `organization.plans` | پلن‌ها | `admin.plans` | `billing.manage` | global | route-defined | بله |
| security | `security.audit` | گزارش ممیزی | `admin.audit` | `audit.view` | global | route-defined | بله |
| security | `security.logs` | لاگ‌ها | — | `audit.view` | global | planned | بله |
| security | `security.alerts` | هشدارهای امنیتی | — | `audit.view` | global | planned | بله |
| settings | `settings.account` | تنظیمات حساب | — | — | — | planned | خیر |
| settings | `settings.preferences` | ترجیحات | — | — | — | planned | خیر |
| settings | `settings.finance` | مالی | — | `finance.view` | organization | planned | بله |
| settings | `settings.email` | ایمیل | `admin.emails` | `settings.manage` | global | route-defined | بله |
| settings | `settings.integrations` | یکپارچه‌سازی‌ها | `admin.integrations` | `integrations.manage` | global | route-defined | بله |
| settings | `settings.providers` | ارائه‌دهندگان | `admin.index` | `ai.manage` | global | route-defined | بله |
| settings | `settings.cms` | مدیریت محتوا | `admin.cms` | `settings.manage` | global | route-defined | بله |

## ویجت‌های داشبورد

| کلید | عنوان | وضعیت اولیه |
|---|---|---|
| `widget.metrics` | خلاصه فضای کاری | تعریف‌شده؛ نیازمند تطبیق داده/تست |
| `widget.documents` | اسناد اخیر ویرایشگر | تعریف‌شده؛ نیازمند تطبیق داده/تست |
| `widget.account` | وضعیت حساب و میانبرها | تعریف‌شده؛ نیازمند تطبیق داده/تست |
| `widget.library` | اسناد کتابخانه | تعریف‌شده؛ نیازمند تطبیق داده/تست |
| `widget.projects` | پروژه‌های اخیر | تعریف‌شده؛ نیازمند تطبیق داده/تست |

## شکاف‌های فوری برای تکمیل Registry

1. routeهای نام‌برده با route:list روی همان commit تطبیق داده شوند؛ در این محیط runtime محلی در دسترس نیست.
2. برای هر route، middleware، controller action، policy، بررسی داخل متد و query scope ثبت شود.
3. برای هر capability، مالک canonical داده و سرویس read/write مشخص شود.
4. تمام آیتم‌های بدون route یا planned با تصمیم محصول تعیین تکلیف شوند؛ نه اینکه صرفاً حذف یا فعال شوند.
5. آیتم‌هایی که به یک route اشاره می‌کنند باید به‌عنوان entrypoint/alias یک قابلیت canonical شناخته شوند؛ تفاوت query/fragment و permission آن‌ها باید تست شود.
6. وضعیت فعال بودن capability از provider readiness، entitlement، پیکربندی و سلامت وابستگی‌ها مشتق شود؛ وجود route به معنی آماده بودن قابلیت نیست.

## قواعد جلوگیری از موازی‌کاری

- کلید capability یکتا و پایدار باشد؛ عنوان منو شناسه قابلیت نیست.
- یک capability فقط یک مالک داده و یک قرارداد عملیات canonical داشته باشد.
- چند UI entrypoint فقط وقتی مجاز است که به همان capability canonical وصل باشند و سیاست مجوز یکسان/مستند داشته باشند.
- منو حق اعطای مجوز ندارد؛ فقط نتیجه مجوز سمت سرور را بازتاب می‌دهد.
- قابلیت‌های پشتیبان محصول (مالی، اعلان، پشتیبانی، storage، audit، workflow) به‌عنوان زیرساخت مشترک ثبت شوند، نه جزیره محصولی مستقل.
- هر تغییر کاتالوگ باید تست ساختاری یکتایی کلید، route target، permission و scope داشته باشد.

## وضعیت

این فایل inventory اولیه کاتالوگ است، نه Registry نهایی. تکمیل آن مستلزم تطبیق route، controller، service، model، event/job، permission و test در main جاری است. هیچ کد اجرایی یا داده‌ای تغییر نکرده است.
