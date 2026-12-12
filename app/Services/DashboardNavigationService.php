<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;

class DashboardNavigationService
{
    public function __construct(private readonly CapabilityService $capabilities, private readonly AuthorizationService $authorization)
    {
    }

    /** منوی نهایی: ابتدا مجوز واقعی، سپس میزکار نقش و ترجیح کاربر. */
    public function forUser(?User $user): array
    {
        $authorized = $this->authorizedFor($user);

        return $user ? app(DashboardWorkbenchService::class)->filterNavigation($user, $authorized) : $authorized;
    }

    /** همه موارد مجاز کاربر، بدون اعمال میزکار (مبنای صفحه شخصی‌سازی). */
    public function authorizedFor(?User $user): array
    {
        // Navigation is a security boundary: do not render links from a stale
        // per-request decision cache after a grant/revocation in the same request.
        if ($user) {
            $this->authorization->invalidateUserDecisions((int) $user->id);
        }

        return collect(config('dashboard.navigation', []))
            ->map(fn (array $group) => $this->filterGroup($group, $user))
            ->filter()
            ->values()
            ->all();
    }

    private function filterGroup(array $group, ?User $user): ?array
    {
        if (! $this->authorized($group, $user)) {
            return null;
        }

        $items = collect($group['items'] ?? [])
            ->map(fn (array $item) => $this->filterItem($item, $user))
            ->filter()
            ->values()
            ->all();

        return $items === [] ? null : [
            'key' => $group['key'] ?? null,
            'label' => $group['label'],
            'icon' => $group['icon'],
            'items' => $items,
        ];
    }

    private function filterItem(array $item, ?User $user): ?array
    {
        if (! $this->authorized($item, $user)) {
            return null;
        }

        // Incomplete placeholders are intentionally omitted from the live menu.
        $routeName = $item['route'] ?? null;
        if (($item['planned'] ?? false) || ! is_string($routeName) || ! Route::has($routeName)) {
            return null;
        }

        $query = is_array($item['query'] ?? null) ? $item['query'] : [];
        $href = route($routeName);
        if ($query !== []) {
            $href .= '?'.http_build_query($query);
        }
        $fragment = (string) ($item['fragment'] ?? '');
        $href .= $fragment;

        $active = request()->routeIs($routeName) && $fragment === '';
        if ($active && $query !== []) {
            foreach ($query as $key => $value) {
                if ((string) request()->query($key, '') !== (string) $value) {
                    $active = false;
                    break;
                }
            }
        }
        if ($active) {
            foreach ((array) ($item['active_unless_query'] ?? []) as $key) {
                if (request()->query($key) !== null) {
                    $active = false;
                    break;
                }
            }
        }
        if (! $active && request()->routeIs($routeName)) {
            foreach ((array) ($item['active_when_query'] ?? []) as $key) {
                if (request()->query($key) !== null) {
                    $active = true;
                    break;
                }
            }
        }

        $badge = $this->itemBadge($item['key'] ?? null, $user);

        return [
            'key' => $item['key'] ?? null,
            'label' => $item['label'],
            'icon' => $item['icon'],
            'href' => $href,
            'active' => $active,
            'disabled' => false,
            'planned' => false,
            'permission' => $item['permission'] ?? null,
            'scope' => $item['scope'] ?? null,
            'badge' => $badge,
        ];
    }

    private function authorized(array $definition, ?User $user): bool
    {
        if (! $user || $user->is_blocked) {
            return false;
        }

        if (($definition['admin_only'] ?? false) && ! $user->isAdmin()) {
            return false;
        }
        if (($definition['exclude_admin'] ?? false) && $user->isAdmin()) {
            return false;
        }

        $adminSection = $definition['admin_section'] ?? null;
        if (is_string($adminSection) && $adminSection !== '') {
            return app(AdminConsoleService::class)->sectionAllowed($user, $adminSection);
        }

        $permission = $definition['permission'] ?? null;
        if ($permission !== null && ! $this->allows($user, $permission, $definition['scope'] ?? 'own')) {
            return false;
        }

        return true;
    }


    /**
     * نشان عددی عملیاتی برای آیتم‌های پشتیبانی.
     */
    private function itemBadge(?string $key, ?User $user): ?int
    {
        if (! $user || ! in_array($key, ['support.my', 'support.manage'], true)) {
            return null;
        }

        try {
            if (! Schema::hasTable('tickets')) {
                return null;
            }

            return match ($key) {
                'support.my' => $this->customerUnreadCount($user),
                'support.manage' => $user->isAdmin() ? Ticket::needsReply()->count() : null,
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }
    }

    private function customerUnreadCount(User $user): int
    {
        $q = Ticket::query()
            ->where('user_id', $user->id)
            ->where('status', 'answered');

        // اگر ستون seen موجود باشد: فقط پاسخ‌های ندیده
        if (Schema::hasColumn('tickets', 'customer_last_seen_at') && Schema::hasColumn('tickets', 'last_reply_at')) {
            $q->where(function ($w) {
                $w->whereNull('customer_last_seen_at')
                    ->orWhereColumn('last_reply_at', '>', 'customer_last_seen_at');
            });
        }

        return (int) $q->count();
    }

    private function allows(User $user, string $permission, string $scope): bool
    {
        // Document sub-actions never expose navigation without the parent view grant.
        // A deny on documents.view must also hide share/delete links that reuse the
        // same workspace document endpoint.
        if (in_array($permission, ['documents.share', 'documents.delete', 'documents.edit'], true)
            && ! $this->authorization->allowsWithinEffectiveScope($user, 'documents.view', $scope)) {
            return false;
        }

        if (in_array($permission, AuthorizationService::PERMISSIONS, true)) {
            // Menu visibility must respect the same effective scope as the target
            // section; a narrow grant must not expose an organization/global link.
            return $this->authorization->allowsWithinEffectiveScope($user, $permission, $scope);
        }

        $capability = match ($permission) {
            'documents.view' => null,
            'editor.use' => 'can_type',
            'ai.use' => 'can_ai',
            'support.use' => 'can_support',
            default => null,
        };

        if ($permission === 'messenger.use') {
            return app(MessengerAccessService::class)->canUse($user);
        }

        if ($capability === null) return false;
        return $this->capabilities->allowed($user, $capability);
    }
}
