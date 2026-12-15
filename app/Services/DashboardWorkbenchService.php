<?php

namespace App\Services;

use App\Models\User;
use App\Support\WorkbenchState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * میزکار: پنل واحد، با نمایش متفاوت بر اساس نقش و ترجیح کاربر.
 *
 * قواعد (مطابق تصمیم‌های مالک محصول):
 *  - مجوز واقعی همیشه اول و در سمت سرور اعمال می‌شود؛ میزکار فقط «از میان موارد مجاز» انتخاب می‌کند.
 *    بنابراین لغو مجوز بلافاصله مورد را از منو و ویجت‌ها حذف می‌کند.
 *  - مدیر اصلی برای هر نقش موارد فعال و اجباری را تعیین می‌کند.
 *  - کاربرِ غیر از «مشتری عادی» می‌تواند از میان مجازهای خود اضافه/حذف کند، اما اجباری‌ها را نه.
 *  - ترتیب منو ثابت و از config خوانده می‌شود.
 *  - نقش admin هرگز با پیش‌فرض نقش محدود نمی‌شود (جلوگیری از قفل‌شدن مدیریت).
 */
class DashboardWorkbenchService
{
    public const TABLE = 'dashboard_workbench_profiles';

    private ?bool $tableReady = null;
    private array $roleCache = [];
    private array $userCache = [];

    /** نقش‌هایی که مدیر اصلی می‌تواند برایشان میزکار پیش‌فرض تعریف کند. */
    public function configurableRoles(): array
    {
        return array_values(array_unique(array_merge(
            array_diff(User::DASHBOARD_ROLES, [User::ROLE_ADMIN]),
            ['user']
        )));
    }

    public function roleLabel(string $role): string
    {
        return [
            'user' => 'مشتری عادی',
            User::ROLE_ORGANIZATION_MANAGER => 'مدیر ارشد / مدیر سازمان',
            User::ROLE_TEAM_SUPERVISOR => 'سرپرست تیم',
            User::ROLE_EMPLOYEE => 'نیروی اجرایی / کارشناس',
            User::ROLE_OBSERVER => 'ناظر',
            User::ROLE_GUEST => 'مهمان',
        ][$role] ?? $role;
    }

    /** کاربران غیر از مشتری عادی امکان شخصی‌سازی دارند. */
    public function canPersonalize(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return collect(app(AuthorizationService::class)->dashboardRoleKeys($user))
            ->contains(fn (string $role): bool => $role !== 'user');
    }

    /**
     * فهرست همه موارد قابل انتخاب (منو + ویجت) برای صفحه مدیریت.
     * فقط مواردی که واقعاً مسیر زنده دارند؛ placeholderها نمایش داده نمی‌شوند.
     */
    public function catalog(): array
    {
        $groups = [];
        foreach ((array) config('dashboard.navigation', []) as $group) {
            $items = [];
            foreach ($group['items'] ?? [] as $item) {
                $route = $item['route'] ?? null;
                if (($item['planned'] ?? false) || ! is_string($route) || ! Route::has($route) || empty($item['key'])) {
                    continue;
                }
                $items[] = ['key' => $item['key'], 'label' => $item['label'], 'icon' => $item['icon'] ?? 'fa-circle'];
            }
            if ($items !== []) {
                $groups[] = ['key' => $group['key'] ?? null, 'label' => $group['label'], 'icon' => $group['icon'] ?? 'fa-circle', 'items' => $items];
            }
        }

        $widgets = array_map(fn (array $w) => ['key' => $w['key'], 'label' => $w['label'], 'icon' => $w['icon'] ?? 'fa-circle'], (array) config('dashboard.widgets', []));
        if ($widgets !== []) {
            $groups[] = ['key' => 'widgets', 'label' => 'ویجت‌های صفحه میزکار', 'icon' => 'fa-table-cells-large', 'items' => $widgets];
        }

        return $groups;
    }

    public function catalogKeys(): array
    {
        return collect($this->catalog())->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->values()->all();
    }

    public function widgetKeys(): array
    {
        return array_values(array_map(fn (array $w) => $w['key'], (array) config('dashboard.widgets', [])));
    }

    public function roleProfile(string $role): array
    {
        if (isset($this->roleCache[$role])) {
            return $this->roleCache[$role];
        }

        $row = $this->ready() ? DB::table(self::TABLE)->where('scope_type', 'role')->where('scope_key', $role)->first() : null;

        return $this->roleCache[$role] = [
            'enabled' => $row && $row->enabled_items !== null ? $this->decode($row->enabled_items) : null,
            'mandatory' => $row ? ($this->decode($row->mandatory_items) ?? []) : [],
        ];
    }

    /**
     * Combine defaults from every active role assignment.
     * An unconfigured role retains the system default (all authorized items),
     * while mandatory items from every assigned role are unioned.
     */
    public function profileForUser(User $user): array
    {
        if ($user->isAdmin()) {
            return ['enabled' => null, 'mandatory' => []];
        }

        $roles = app(AuthorizationService::class)->dashboardRoleKeys($user);
        if ($roles === []) {
            // Direct grants may still authorize features for a managed account
            // with no active role assignment; do not hide those items by default.
            return ['enabled' => null, 'mandatory' => []];
        }

        $profiles = array_map(fn (string $role) => $this->roleProfile($role), $roles);
        $enabled = [];
        $hasUnrestrictedRole = false;
        $mandatory = [];

        foreach ($profiles as $profile) {
            if ($profile['enabled'] === null) {
                $hasUnrestrictedRole = true;
            } else {
                $enabled = array_merge($enabled, $profile['enabled']);
            }
            $mandatory = array_merge($mandatory, $profile['mandatory']);
        }

        return [
            'enabled' => $hasUnrestrictedRole ? null : array_values(array_unique($enabled)),
            'mandatory' => array_values(array_unique($mandatory)),
        ];
    }

    public function userProfile(User $user): array
    {
        if (isset($this->userCache[$user->id])) {
            return $this->userCache[$user->id];
        }

        $row = $this->ready() ? DB::table(self::TABLE)->where('scope_type', 'user')->where('scope_key', (string) $user->id)->first() : null;

        return $this->userCache[$user->id] = [
            'extra' => $row ? ($this->decode($row->extra_items) ?? []) : [],
            'hidden' => $row ? ($this->decode($row->hidden_items) ?? []) : [],
        ];
    }

    /**
     * @param  array<int,string> $authorizedKeys موارد مجاز (به ترتیب ثابت)
     * @return array<int,string>
     */
    public function visibleKeys(User $user, array $authorizedKeys): array
    {
        if (! $this->ready()) {
            return $authorizedKeys;
        }

        $roleProfile = $this->profileForUser($user);

        $base = $roleProfile['enabled'] === null
            ? $authorizedKeys
            : array_values(array_intersect($authorizedKeys, $roleProfile['enabled']));
        $mandatory = array_values(array_intersect($authorizedKeys, $roleProfile['mandatory']));

        if ($this->canPersonalize($user)) {
            $prefs = $this->userProfile($user);
            $extra = array_values(array_intersect($authorizedKeys, $prefs['extra']));
            $hidden = array_diff($prefs['hidden'], $mandatory);
            $base = array_values(array_diff(array_unique(array_merge($base, $extra)), $hidden));
        }

        $visible = array_unique(array_merge($base, $mandatory));

        // ترتیب ثابت: همان ترتیب فهرست مجاز.
        return array_values(array_filter($authorizedKeys, fn ($key) => in_array($key, $visible, true)));
    }

    /** وضعیت ویجت‌ها برای صفحه میزکار. */
    public function state(User $user): WorkbenchState
    {
        try {
            return new WorkbenchState($this->visibleKeys($user, $this->widgetKeys()));
        } catch (\Throwable) {
            return new WorkbenchState($this->widgetKeys(), true); // خطای ترجیحات نباید ویجت‌های مجاز پیش‌فرض را پنهان کند.
        }
    }

    /** اعمال میزکار روی منوی از پیش مجاز‌شده. */
    public function filterNavigation(User $user, array $navigation): array
    {
        try {
            $authorized = collect($navigation)->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->filter()->values()->all();
            $visible = $this->visibleKeys($user, $authorized);
        } catch (\Throwable) {
            return $navigation;
        }

        return collect($navigation)
            ->map(function (array $group) use ($visible) {
                $group['items'] = collect($group['items'])
                    ->filter(fn ($item) => empty($item['key']) || in_array($item['key'], $visible, true))
                    ->values()->all();
                return $group['items'] === [] ? null : $group;
            })
            ->filter()->values()->all();
    }

    /** مدیر اصلی: ذخیره میزکار پیش‌فرض یک نقش. */
    public function saveRoleDefaults(User $actor, string $role, array $enabled, array $mandatory): void
    {
        if (! $actor->isAdmin()) {
            abort(403);
        }
        if (! in_array($role, $this->configurableRoles(), true)) {
            abort(422, 'نقش نامعتبر است.');
        }

        $valid = $this->catalogKeys();
        $enabled = array_values(array_intersect($valid, $enabled));
        // مورد اجباری باید حتماً فعال هم باشد.
        $mandatory = array_values(array_intersect($enabled, $mandatory));

        $this->upsert('role', $role, [
            'enabled_items' => json_encode($enabled),
            'mandatory_items' => json_encode($mandatory),
            'updated_by' => $actor->id,
        ]);
        unset($this->roleCache[$role]);

        $this->audit('dashboard.workbench.role_defaults_updated', $actor, 'role:'.$role, [
            'role' => $role, 'enabled_count' => count($enabled), 'mandatory_count' => count($mandatory),
        ]);
    }

    public function resetRoleDefaults(User $actor, string $role): void
    {
        if (! $actor->isAdmin()) {
            abort(403);
        }
        if ($this->ready()) {
            DB::table(self::TABLE)->where('scope_type', 'role')->where('scope_key', $role)->delete();
        }
        unset($this->roleCache[$role]);
        $this->audit('dashboard.workbench.role_defaults_reset', $actor, 'role:'.$role, ['role' => $role]);
    }

    /**
     * ذخیره ترجیح کاربر. فقط از میان مجازهای واقعی خودش؛ اجباری‌ها قابل حذف نیستند.
     *
     * @param array<int,string> $selected کلیدهایی که کاربر می‌خواهد نمایش داده شوند
     */
    public function saveUserPreferences(User $user, array $authorizedKeys, array $selected): void
    {
        if (! $this->canPersonalize($user)) {
            abort(403);
        }

        $roleProfile = $this->profileForUser($user);
        $mandatory = array_values(array_intersect($authorizedKeys, $roleProfile['mandatory']));
        $selected = array_values(array_intersect($authorizedKeys, $selected));

        $roleBase = $roleProfile['enabled'] === null ? $authorizedKeys : array_values(array_intersect($authorizedKeys, $roleProfile['enabled']));

        $hidden = array_values(array_diff($roleBase, $selected, $mandatory));
        $extra = array_values(array_diff($selected, $roleBase));

        $this->upsert('user', (string) $user->id, [
            'extra_items' => json_encode($extra),
            'hidden_items' => json_encode($hidden),
            'updated_by' => $user->id,
        ]);
        unset($this->userCache[$user->id]);
    }

    public function resetUserPreferences(User $user): void
    {
        if (! $this->canPersonalize($user)) {
            abort(403);
        }

        if ($this->ready()) {
            DB::table(self::TABLE)->where('scope_type', 'user')->where('scope_key', (string) $user->id)->delete();
        }
        unset($this->userCache[$user->id]);
    }

    private function upsert(string $type, string $key, array $values): void
    {
        if (! $this->ready()) {
            abort(503, 'جدول میزکار ایجاد نشده است؛ migration را اجرا کنید.');
        }

        $now = now();
        $exists = DB::table(self::TABLE)->where('scope_type', $type)->where('scope_key', $key)->exists();
        if ($exists) {
            DB::table(self::TABLE)->where('scope_type', $type)->where('scope_key', $key)->update($values + ['updated_at' => $now]);
        } else {
            DB::table(self::TABLE)->insert($values + ['scope_type' => $type, 'scope_key' => $key, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function audit(string $event, User $actor, string $target, array $meta): void
    {
        try {
            app(AuditEventService::class)->record($event, $actor->id, null, 'dashboard_workbench', null, $meta + ['target' => $target]);
        } catch (\Throwable $e) {
            report($e); // ثبت ممیزی نباید ذخیره را مختل کند، اما خطا گزارش می‌شود.
        }
    }

    private function ready(): bool
    {
        return $this->tableReady ??= Schema::hasTable(self::TABLE);
    }

    private function decode(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $decoded = is_array($value) ? $value : json_decode((string) $value, true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : null;
    }
}
