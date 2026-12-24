<?php

namespace App\Services;

use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Textual map of the dashboard: every navigation page, its access gate,
 * whether it is built or still a placeholder, which existing page covers
 * the same capability, and the signed-in user's own effective access
 * architecture (legacy role, assignments, direct grants, scopes,
 * organization/teams and governance responsibilities).
 *
 * Nothing is deleted by this map: placeholders keep their entry and point
 * at the closest existing page; duplicate entries that share one route are
 * reported as merge candidates (one page, several anchored entries).
 */
class DashboardMapService
{
    /**
     * For each planned (not yet built) navigation key: the closest existing
     * page that already provides the capability, and what is still missing.
     *
     * @var array<string,array{route:?string,label:string,note:string}>
     */
    private const PLANNED_EQUIVALENTS = [
        'workspace.tasks' => ['route' => 'admin.crm.followups.index', 'label' => 'پیگیری‌های CRM', 'note' => 'وظیفه‌های CRM در کنسول مدیریت وجود دارد؛ صفحه «وظایف من» برای همه کاربران هنوز ساخته نشده است.'],
        'workspace.action' => ['route' => 'platform.notifications', 'label' => 'اعلان‌ها', 'note' => 'مرکز اقدام یکپارچه (تیکت، وظیفه، اعلان) هنوز وجود ندارد؛ نزدیک‌ترین صفحه اعلان‌هاست.'],
        'support.announcements' => ['route' => 'admin.announcements.index', 'label' => 'مدیریت اعلان‌ها', 'note' => 'همان قابلیت با نام «مدیریت اعلان‌ها» در دسترس است؛ این ورودی تکراری است و قابل ادغام.'],
        'documents.all' => ['route' => 'platform.documents', 'label' => 'اسناد من', 'note' => 'صفحه اسناد فقط اسناد خود کاربر را نشان می‌دهد؛ نمای سراسری «همه اسناد» برای مدیر هنوز ساخته نشده است.'],
        'documents.recent' => ['route' => 'platform.documents', 'label' => 'اسناد من', 'note' => 'همان صفحه اسناد، مرتب‌سازی‌شده بر اساس آخرین تغییر؛ ورودی تکراری قابل ادغام با «اسناد من».'],
        'documents.archive' => ['route' => 'platform.documents', 'label' => 'اسناد من', 'note' => 'وضعیت بایگانی در مدل سند وجود ندارد؛ فقط فعال و زباله (حذف‌شده‌ها) پشتیبانی می‌شود.'],
        'editor.recent' => ['route' => 'dashboard', 'label' => 'داشبورد', 'note' => 'بخش «اسناد اخیر» در خود داشبورد با لنگر editor-documents نمایش داده می‌شود؛ ورودی تکراری قابل ادغام.'],
        'editor.templates' => ['route' => 'projects.create', 'label' => 'پروژه جدید', 'note' => 'قالب‌ها هنگام ساخت پروژه انتخاب می‌شوند (TemplateRegistry)؛ صفحه مستقل فهرست قالب‌ها هنوز ساخته نشده است.'],
        'automation.processes' => ['route' => 'platform.workflows', 'label' => 'گردش‌کارها', 'note' => 'فرآیند همان گردش‌کار رویدادمحور است و در صفحه گردش‌کارها مدیریت می‌شود؛ صفحه جدا لازم نیست.'],
        'automation.rules' => ['route' => 'platform.workflows', 'label' => 'گردش‌کارها', 'note' => 'قاعده همان تریگر + گام‌های گردش‌کار است؛ در همان صفحه ساخته و مدیریت می‌شود.'],
        'automation.jobs' => ['route' => 'admin.observability.index', 'label' => 'سلامت و پایش', 'note' => 'شمارنده صف و خطاها در پایش نمایش داده می‌شود، اما فهرست جزئی jobها صفحه ندارد.'],
        'automation.history' => ['route' => 'platform.workflows', 'label' => 'گردش‌کارها، بخش تاریخچه اجرا', 'note' => 'اجراها در farast_workflow_runs ثبت می‌شوند و در انتهای صفحه گردش‌کارها نمایش داده می‌شوند.'],
        'ai.assistant' => ['route' => 'assistant.history', 'label' => 'تاریخچه دستیار', 'note' => 'دستیار هوشمند در همه صفحات به‌صورت ویجت سراسری فعال است؛ صفحه مستقل چت ندارد.'],
        'ai.usage' => ['route' => 'admin.analytics', 'label' => 'تحلیل‌ها', 'note' => 'جمع مصرف AI در تحلیل‌های کنسول دیده می‌شود؛ شمارنده‌های مصرف خود کاربر از مسیر ‎/workspace/usage‎ (JSON، نام platform.usage) قابل دریافت است؛ صفحه تفکیکی مصرف به‌ازای کاربر/سازمان همچنان ندارد (داده در ai_interactions و farast_usage_counters موجود است).'],
        'collaboration.roles' => ['route' => 'admin.access', 'label' => 'نقش‌ها و مجوزها', 'note' => 'همان صفحه «نقش‌ها و مجوزها» در بخش مدیریت دسترسی است؛ ورودی تکراری قابل ادغام.'],
        'collaboration.invites' => ['route' => null, 'label' => '—', 'note' => 'سامانه دعوت عضو (ایمیل/موبایل) در مسیرها و مدل‌ها وجود ندارد؛ این قابلیت هنوز ساخته نشده است.'],
        'reports.usage' => ['route' => 'admin.analytics', 'label' => 'تحلیل‌ها', 'note' => 'شاخص‌های مصرف در تحلیل‌ها و دفتر مصرف فضای ذخیره‌سازی در «فضای ذخیره‌سازی» هست؛ شمارنده‌های مصرف خود کاربر از مسیر ‎/workspace/usage‎ (JSON) قابل دریافت است؛ صفحه یکپارچه مصرف منابع وجود ندارد.'],
        'reports.exports' => ['route' => null, 'label' => '—', 'note' => 'خروجی اسناد مستقیم دانلود می‌شود؛ تاریخچه خروجی‌ها (چه کسی، چه فایلی، چه زمانی) ثبت یا نمایش داده نمی‌شود.'],
        'access.sessions' => ['route' => 'platform.security', 'label' => 'امنیت حساب', 'note' => 'نشست‌ها و دستگاه‌های حساب خود کاربر در امنیت حساب قابل مشاهده و لغو است؛ نمای سراسری نشست‌های همه کاربران وجود ندارد.'],
        'organization.billing' => ['route' => 'admin.finance', 'label' => 'مالی', 'note' => 'صورتحساب و کیف پول در صفحه مالی کنسول است؛ صورتحساب تفکیک‌شده به‌ازای سازمان صفحه جدا ندارد.'],
        'security.logs' => ['route' => 'admin.audit', 'label' => 'گزارش ممیزی', 'note' => 'لاگ ممیزی دسترسی‌ها و رویدادهای امنیتی در «گزارش ممیزی» و سلامت عملیاتی در پایش سامانه است.'],
        'security.alerts' => ['route' => 'admin.observability.index', 'label' => 'سلامت و پایش سامانه', 'note' => 'هشدارهای SLA و سلامت سامانه در صفحه پایش نمایش داده می‌شوند.'],
        'settings.account' => ['route' => 'platform.security', 'label' => 'امنیت حساب', 'note' => 'رمز عبور، ورود دومرحله‌ای، نشست‌ها و حذف حساب اینجاست؛ صفحه ویرایش پروفایل (نام/موبایل) جداگانه وجود ندارد.'],
        'settings.preferences' => ['route' => 'account.marketing-preferences.edit', 'label' => 'ترجیحات بازاریابی', 'note' => 'ترجیحات بازاریابی و شخصی‌سازی میزکار (داشبورد/میزکار من) پوشش می‌دهند؛ صفحه تنظیمات یکپارچه ترجیحات وجود ندارد.'],
        'settings.finance' => ['route' => 'admin.finance', 'label' => 'مالی', 'note' => 'همان صفحه مالی کنسول است؛ ورودی تکراری قابل ادغام.'],
    ];

    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly AdminConsoleService $console,
    ) {
    }

    public function forUser(User $user): array
    {
        $groups = $this->navigationMap();
        $summary = $this->accessSummary($user);

        $total = 0;
        $active = 0;
        $planned = 0;
        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $total++;
                $item['status'] === 'planned' ? $planned++ : $active++;
            }
        }

        return [
            'user' => $user,
            'summary' => $summary,
            'groups' => $groups,
            'counts' => ['total' => $total, 'active' => $active, 'planned' => $planned],
            'architecture' => $this->architectureNotes(),
            'gaps' => $this->gapNotes(),
        ];
    }

    private function navigationMap(): array
    {
        $config = (array) config('dashboard.navigation', []);

        // Merge candidates: active entries that share one route are one page
        // reached through several anchors/filters, not different features.
        $routeUse = [];
        foreach ($config as $group) {
            foreach ((array) ($group['items'] ?? []) as $item) {
                if (! empty($item['planned']) || empty($item['route'])) {
                    continue;
                }
                $routeUse[$item['route']][] = $item['key'] ?? '';
            }
        }

        $groups = [];
        foreach ($config as $group) {
            $items = [];
            foreach ((array) ($group['items'] ?? []) as $item) {
                $route = $item['route'] ?? null;
                $planned = (bool) ($item['planned'] ?? false);
                $routeExists = is_string($route) && Route::has($route);
                $name = is_string($route) ? $route : null;
                $uri = $routeExists ? '/'.ltrim(Route::getRoutes()->getByName($name)->uri(), '/') : null;

                if (! $planned && $routeExists && ($name !== null)) {
                    try {
                        $href = route($name, $item['query'] ?? []).($item['fragment'] ?? '');
                    } catch (\Throwable) {
                        $href = null;
                    }
                } else {
                    $href = null;
                }

                $equivalent = self::PLANNED_EQUIVALENTS[$item['key'] ?? ''] ?? null;
                $equivalentRouteExists = $equivalent && ! empty($equivalent['route']) && Route::has($equivalent['route']);

                $items[] = [
                    'key' => $item['key'] ?? '',
                    'label' => $item['label'] ?? ($item['key'] ?? ''),
                    'icon' => $item['icon'] ?? 'fa-circle',
                    'status' => $planned ? 'planned' : ($routeExists ? 'active' : 'missing-route'),
                    'route' => $name,
                    'uri' => $uri,
                    'href' => $href,
                    'gate' => $this->gateText($item),
                    'merge_group' => (! $planned && $name !== null && count($routeUse[$name] ?? []) > 1)
                        ? 'همان صفحه «'.$name.'» با ورودی‌های: '.implode('، ', $routeUse[$name])
                        : null,
                    'equivalent' => $equivalent ? [
                        'route' => $equivalent['route'],
                        'uri' => $equivalentRouteExists ? '/'.ltrim(Route::getRoutes()->getByName($equivalent['route'])->uri(), '/') : null,
                        'href' => $equivalentRouteExists ? route($equivalent['route']) : null,
                        'label' => $equivalent['label'],
                        'note' => $equivalent['note'],
                    ] : null,
                ];
            }

            $groups[] = [
                'key' => $group['key'] ?? '',
                'label' => $group['label'] ?? ($group['key'] ?? ''),
                'icon' => $group['icon'] ?? 'fa-circle',
                'items' => $items,
            ];
        }

        return $groups;
    }

    private function gateText(array $item): string
    {
        $parts = [];
        if (! empty($item['admin_section'])) {
            $section = (string) $item['admin_section'];
            $permission = (string) (config("farast_admin.sections.{$section}.permission") ?? '');
            $minScope = (string) (config("farast_admin.sections.{$section}.min_scope") ?? '');
            $parts[] = 'بخش کنسول «'.$section.'»'.($permission !== '' ? ' با مجوز '.$permission : '').($minScope !== '' ? ' و دامنه حداقل '.$minScope : '');
        }
        if (! empty($item['permission'])) {
            $parts[] = 'مجوز '.$item['permission'].(! empty($item['scope']) ? ' در دامنه '.$item['scope'] : '');
        }
        if (! empty($item['admin_only'])) {
            $parts[] = 'فقط مدیر';
        }
        if (! empty($item['exclude_admin'])) {
            $parts[] = 'بدون مدیر (نمای محدودشده کنسول)';
        }
        if ($parts === []) {
            $parts[] = 'هر کاربر واردشده';
        }

        return implode('؛ ', $parts);
    }

    private function accessSummary(User $user): array
    {
        $now = now();
        $activeWindow = function ($query) use ($now): void {
            $query->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
        };

        $assignments = collect();
        if (Schema::hasTable('role_assignments') && Schema::hasTable('roles')) {
            $assignments = DB::table('role_assignments')
                ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
                ->where('role_assignments.user_id', $user->id)
                ->where('roles.is_active', true)
                ->tap($activeWindow)
                ->orderBy('role_assignments.id')
                ->get(['roles.key as role_key', 'roles.name as role_name', 'role_assignments.scope', 'role_assignments.organization_id', 'role_assignments.team_id', 'role_assignments.starts_at', 'role_assignments.expires_at']);
        }

        $grants = collect();
        if (Schema::hasTable('user_permission_grants') && Schema::hasTable('permissions')) {
            $grants = DB::table('user_permission_grants')
                ->join('permissions', 'permissions.id', '=', 'user_permission_grants.permission_id')
                ->where('user_permission_grants.user_id', $user->id)
                ->tap($activeWindow)
                ->orderBy('user_permission_grants.id')
                ->get(['permissions.key as permission_key', 'user_permission_grants.effect', 'user_permission_grants.scope', 'user_permission_grants.organization_id', 'user_permission_grants.team_id', 'user_permission_grants.expires_at']);
        }

        $teams = $user->teams()->get()->map(fn ($team): array => [
            'name' => $team->name,
            'role' => $team->pivot->team_role,
            'managerial' => in_array($team->pivot->team_role, Team::MANAGERIAL_ROLES, true),
        ])->all();

        $supervised = Schema::hasTable('teams')
            ? Team::query()->where('supervisor_id', $user->id)->pluck('name')->all()
            : [];

        $responsibilities = collect();
        if (Schema::hasTable('user_responsibilities')) {
            $responsibilities = DB::table('user_responsibilities as r')
                ->leftJoin('departments as d', 'd.id', '=', 'r.department_id')
                ->where('r.user_id', $user->id)
                ->orderByDesc('r.kind')
                ->orderBy('r.id')
                ->get(['r.kind', 'r.title', 'r.senior_slot', 'd.name as department_name']);
        }

        $visibleUsers = $this->console->visibleUserIds($user);
        $visibleTeams = $this->console->visibleTeamIds($user);
        $visibleOrganizations = $this->console->visibleOrganizationIds($user);

        $allowedPermissions = [];
        foreach (AuthorizationService::PERMISSIONS as $permission) {
            if ($this->authorization->allows($user, $permission)) {
                $allowedPermissions[] = $permission;
            }
        }

        return [
            'legacy_role' => (string) $user->role,
            'access_control_managed' => (bool) $user->access_control_managed,
            'dashboard_role_keys' => $this->authorization->dashboardRoleKeys($user),
            'effective_scope' => $this->authorization->effectiveScope($user),
            'effective_organization_ids' => $user->isAdmin() ? $this->authorization->effectiveOrganizationIds($user) : ($user->organization_id ? [(int) $user->organization_id] : []),
            'effective_team_ids' => $this->authorization->effectiveTeamIds($user),
            'organization' => $user->organization ? ['name' => $user->organization->name, 'slug' => $user->organization->slug, 'status' => $user->organization->status] : null,
            'assignments' => $assignments,
            'grants' => $grants,
            'teams' => $teams,
            'supervised_teams' => $supervised,
            'responsibilities' => $responsibilities,
            'visible_users' => $visibleUsers === null ? 'همه کاربران (بدون محدودیت دامنه)' : count($visibleUsers),
            'visible_teams' => $visibleTeams === null ? 'همه تیم‌ها (بدون محدودیت دامنه)' : count($visibleTeams),
            'visible_organizations' => $visibleOrganizations === null ? 'همه سازمان‌ها (بدون محدودیت دامنه)' : count($visibleOrganizations),
            'allowed_permissions' => $allowedPermissions,
            'allowed_sections' => array_keys($this->console->allowedSections($user)),
        ];
    }

    /** @return string[] how the currently implemented access architecture works */
    private function architectureNotes(): array
    {
        return [
            'یک داشبورد واحد: منوی همه نقش‌ها از config/dashboard.php می‌آید و مجوز واقعی در سمت سرور با AuthorizationService و بخش‌بندی کنسول (AdminConsoleService) اعمال می‌شود؛ شخصی‌سازی میزکار (DashboardWorkbench) فقط نمایش را محدود می‌کند و هرگز مجوز نمی‌سازد.',
            'دو لایه نقش هم‌زمان وجود دارد: نقش قدیمی users.role (مدیر کل، مدیر سازمان، سرپرست تیم، کارمند، ناظر، مهمان/کاربر عادی) و نقش‌های سفارشی قابل ساخت با انتساب‌هایی که دامنه (global/organization/team/own)، سازمان یا تیم هدف و بازه زمانی شروع/انقضا دارند.',
            'ترتیب تصمیم مجوز: ردّ (deny) مستقیم ← اعطای مستقیم ← نقش‌های انتسابی فعال ← مجوزهای نقش قدیمی (role_permissions). اگر انتساب فعال وجود داشته باشد، محدوده از همان انتساب‌ها می‌آید و نقش قدیمی فقط وقتی استفاده می‌شود که حساب تحت مدیریت دسترسی (access_control_managed) نباشد.',
            'دامنه مؤثر محدودترین دامنه انتساب‌هاست؛ پس نقش گسترده‌ترِ اضافه، دامنه محدودتر موجود را باز نمی‌کند. دامنه از ResolveAdminScope می‌آید و یک override سراسری فقط می‌تواند آن را محدودتر کند، نه گسترده‌تر.',
            'بخش‌های کنسول در config/farast_admin.php تعریف می‌شوند (مجوز لازم + حداقل دامنه) و هم ناوبری و هم گارد سمت سرور هر صفحه از همین جدول استفاده می‌کنند.',
            'سازمان (Organization) و تیم (Team) ساختار عملیاتی‌اند: کاربر به یک سازمان تعلق دارد، عضو چند تیم می‌شود و سرپرستی از supervisor_id تیم یا نقش مدیریتی عضویت (manager/owner/supervisor) می‌آید.',
            'چارت حاکمیت جدا از ساختار عملیاتی است: دپارتمان‌های سلسله‌مراتبی با تأیید مدیر اصلی و مسئولیت اصلی/فرعی هر فرد در user_responsibilities ثبت می‌شود؛ مدیر ارشد (سازمان) در این لایه فقط پیشنهاد تغییر دسترسی ثبت می‌کند و تأیید نهایی با مدیر اصلی است.',
            'همه تغییرات دسترسی با ممیزی در access_audit_logs ثبت می‌شوند و توسط همان سرویس مرکزی اعمال می‌گردند.',
        ];
    }

    /** @return string[] known gaps between the implemented model and a unified professional model */
    private function gapNotes(): array
    {
        return [
            'چارت دپارتمان‌ها به سازمان/تیم و محاسبه دامنه دسترسی وصل نیست: «مدیر ارشد» بودن از users.role خوانده می‌شود، نه از senior_slot مسئولیت؛ پس تغییر چارت سازمانی، دسترسی را خودکار به‌روز نمی‌کند.',
            'دپارتمان‌ها سراسری‌اند و organization_id ندارند؛ برای چند سازمان مستقل، درخت دپارتمان مشترک است مگر اینکه مالک محصول عمداً همین را بخواهد.',
            'سازمان‌ها سلسله‌مراتب والد/شاخه ندارند (parent_id وجود ندارد)؛ سلسله‌مراتب فقط در دپارتمان‌هاست.',
            'نقش‌های سفارشیِ ساخته‌شده با انتساب در فهرست «نقش‌های قابل تنظیم میزکار» نیستند (آن فهرست از نقش‌های قدیمی داشبورد + کاربر عادی می‌آید)، گرچه پیش‌فرض نمایش آن‌ها هنگام محاسبه لحاظ می‌شود.',
            'ورودی‌های «برنامه‌ریزی‌شده» جدول پایین هنوز صفحه مستقل ندارند؛ برای هرکدام نزدیک‌ترین صفحه موجود و بخشِ ساخته‌نشده مشخص شده است.',
            'این صفحه «معماری فعلی پیاده‌سازی‌شده» را توصیف می‌کند و به‌هیچ‌وجه ادعا نمی‌کند که با مدل ذهنی موردنظر مالک محصول منطبق است؛ انطباق فقط با چارت و قواعد مصوب مالک قابل سنجش است.',
        ];
    }
}
