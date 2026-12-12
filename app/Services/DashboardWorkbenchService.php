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
        $roles = array_merge(
            array_diff(User::DASHBOARD_ROLES, [User::ROLE_ADMIN]),
            ['user']
        );

        if (Schema::hasTable('roles') && Schema::hasColumn('roles', 'key') && Schema::hasColumn('roles', 'is_active')) {
            $roles = array_merge(
                $roles,
                DB::table('roles')->where('is_active', true)->whereNotIn('key', [User::ROLE_ADMIN, 'responsibility', 'unassigned'])
                    ->orderBy('name')->pluck('key')->all()
            );
        }

        return array_values(array_unique(array_filter($roles, fn ($role) => is_string($role) && $role !== '')));
    }

    public function roleLabel(string $role): string
    {
        $label = [
            'user' => 'مشتری عادی',
            User::ROLE_ORGANIZATION_MANAGER => 'مدیر ارشد / مدیر سازمان',
            User::ROLE_TEAM_SUPERVISOR => 'سرپرست تیم',
            User::ROLE_EMPLOYEE => 'نیروی اجرایی / کارشناس',
            User::ROLE_OBSERVER => 'ناظر',
            User::ROLE_GUEST => 'مهمان',
        ][$role] ?? null;

        if ($label !== null) {
            return $label;
        }

        if (Schema::hasTable('roles')) {
            $name = DB::table('roles')->where('key', $role)->value('name');
            if (is_string($name) && trim($name) !== '') {
                return $name;
            }
        }

        return $role;
    }

    /** کاربران غیر از مشتری عادی امکان شخصی‌سازی دارند. */
    public function canPersonalize(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return collect($this->roleKeysFor($user))->contains(fn (string $role): bool => $role !== 'user');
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

    /**
     * Widget visibility is permission-filtered before preferences are applied.
     * Document and library widgets must never bypass the documents.view gate.
     *
     * @return array<int,string>
     */
    public function widgetKeysFor(User $user): array
    {
        $keys = $this->widgetKeys();
        try {
            $canViewDocuments = app(AuthorizationService::class)->allows($user, 'documents.view');
        } catch (\Throwable $exception) {
            report($exception);
            $canViewDocuments = false;
        }

        if (! $canViewDocuments) {
            $keys = array_values(array_diff($keys, ['widget.documents', 'widget.library']));
        }

        return $keys;
    }

    public function roleProfile(string $role): array
    {
        if (isset($this->roleCache[$role])) {
            return $this->roleCache[$role];
        }

        $row = $this->ready() ? DB::table(self::TABLE)->where('scope_type', 'role')->where('scope_key', $this->roleProfileScopeKey($role))->first() : null;

        return $this->roleCache[$role] = [
            'configured' => $row !== null,
            'enabled' => $row && $row->enabled_items !== null ? $this->decode($row->enabled_items) : null,
            'mandatory' => $row ? ($this->decode($row->mandatory_items) ?? []) : [],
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
     * Active assigned roles replace the legacy single role for dashboard defaults,
     * matching AuthorizationService's role-assignment precedence.
     *
     * @return array<int,string>
     */
    public function roleKeysFor(User $user): array
    {
        if (app(AuthorizationService::class)->isOrdinaryCustomer($user)) {
            return [User::ROLE_USER];
        }

        if (Schema::hasTable('role_assignments') && Schema::hasTable('roles')) {
            $assignments = DB::table('role_assignments as assignments')
                ->join('roles', 'roles.id', '=', 'assignments.role_id')
                ->where('assignments.user_id', $user->id)
                ->whereNull('assignments.ended_at')
                ->where('roles.is_active', true)
                ->whereNotIn('roles.key', ['responsibility', 'unassigned'])
                ->where(fn ($query) => $query->whereNull('assignments.starts_at')->orWhere('assignments.starts_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('assignments.expires_at')->orWhere('assignments.expires_at', '>', now()))
                ->orderBy('roles.key')
                ->get(['roles.key', 'assignments.is_primary']);

            $assigned = $assignments->pluck('key')
                ->filter(fn ($role) => is_string($role) && $role !== '')
                ->unique()
                ->values()
                ->all();

            if ($assigned !== []) {
                return $assigned;
            }
        }

        // Managed accounts with no active assignment must not fall back to stale legacy roles.
        if ((bool) $user->access_control_managed) {
            return [];
        }

        return [(string) ($user->role ?: 'user')];
    }

    /**
     * Combine role defaults as a permission-filtered union. Mandatory items from
     * every active role remain mandatory; an unconfigured role preserves the
     * existing default of showing all items already authorized for the user.
     *
     * @param array<int,string> $authorizedKeys
     * @return array{enabled:?array,mandatory:array,roles:array}
     */
    public function combinedRoleProfile(User $user, array $authorizedKeys): array
    {
        if ($user->isAdmin()) {
            return ['enabled' => null, 'mandatory' => [], 'roles' => []];
        }

        $roles = $this->roleKeysFor($user);
        if ($roles === []) {
            return ['enabled' => [], 'mandatory' => [], 'roles' => []];
        }

        $enabled = [];
        $mandatory = [];
        $hasConfiguredProfile = false;
        $hasExplicitUnrestrictedProfile = false;

        foreach ($roles as $role) {
            $profile = $this->roleProfile($role);
            if ($profile['configured']) {
                $hasConfiguredProfile = true;
                if ($profile['enabled'] === null) {
                    $hasExplicitUnrestrictedProfile = true;
                } else {
                    $enabled = array_merge($enabled, $profile['enabled']);
                }
                $mandatory = array_merge($mandatory, $profile['mandatory']);
            }
        }

        // Preserve the legacy "show all authorized" default when no role has
        // been configured. Once any role is configured, unconfigured secondary
        // roles must not widen the combined menu.
        $showAllAuthorized = ! $hasConfiguredProfile || $hasExplicitUnrestrictedProfile;

        return [
            'enabled' => $showAllAuthorized
                ? array_values($authorizedKeys)
                : array_values(array_intersect($authorizedKeys, array_unique($enabled))),
            'mandatory' => array_values(array_intersect($authorizedKeys, array_unique($mandatory))),
            'roles' => $roles,
        ];
    }

    /**
     * @param  array<int,string> $authorizedKeys موارد مجاز (به ترتیب ثابت)
     * @return array<int,string>
     */
    public function visibleKeys(User $user, array $authorizedKeys): array
    {
        // The main administrator's console is the complete inventory of every
        // destination they are actually authorized to use. Personal hide/show
        // preferences must never make administrative capabilities disappear.
        // Authorization has already been applied before this method is called.
        if ($user->isAdmin()) {
            return $authorizedKeys;
        }

        if (! $this->ready()) {
            return $authorizedKeys;
        }

        $roleProfile = $this->combinedRoleProfile($user, $authorizedKeys);

        $base = $roleProfile['enabled'] === null
            ? $authorizedKeys
            : array_values(array_intersect($authorizedKeys, $roleProfile['enabled']));
        $mandatory = array_values(array_intersect($authorizedKeys, $roleProfile['mandatory']));

        if (app(\\App\\Services\\GovernanceService::class)->canAccessPanel($user)
            && in_array('collaboration.proposals', $authorizedKeys, true)) {
            $mandatory[] = 'collaboration.proposals';
        }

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
        $authorizedKeys = $this->widgetKeysFor($user);

        try {
            return new WorkbenchState($this->visibleKeys($user, $authorizedKeys));
        } catch (\Throwable) {
            return new WorkbenchState($authorizedKeys, true); // خطای ترجیحات نباید ویجت‌های مجاز پیش‌فرض را پنهان کند.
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

        $this->upsert('role', $this->roleProfileScopeKey($role), [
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
        if (! in_array($role, $this->configurableRoles(), true)) {
            abort(422, 'نقش نامعتبر است.');
        }
        if ($this->ready()) {
            DB::table(self::TABLE)->where('scope_type', 'role')->where('scope_key', $this->roleProfileScopeKey($role))->delete();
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

        $roleProfile = $this->combinedRoleProfile($user, $authorizedKeys);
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
        // Reset is a personalization operation just like save; ordinary customers cannot bypass the rule.
        if (! $this->canPersonalize($user)) {
            abort(403);
        }

        if ($this->ready()) {
            DB::table(self::TABLE)->where('scope_type', 'user')->where('scope_key', (string) $user->id)->delete();
        }
        unset($this->userCache[$user->id]);
    }

    /**
     * The workbench profile key is limited to 64 characters while custom RBAC
     * role keys may be longer. Preserve short legacy keys and hash longer ones.
     */
    private function roleProfileScopeKey(string $role): string
    {
        return strlen($role) <= 64 ? $role : hash('sha256', $role);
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
