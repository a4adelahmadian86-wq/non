<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DashboardNavigationService;
use App\Services\DashboardOverviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardNavigationStructureTest extends TestCase
{
    use RefreshDatabase;

    private function keys(User $user): array
    {
        return collect(app(DashboardNavigationService::class)->forUser($user))
            ->flatMap(fn ($g) => collect($g['items'])->pluck('key'))->all();
    }

    private function groups(User $user): array
    {
        return collect(app(DashboardNavigationService::class)->forUser($user))->pluck('key')->all();
    }

    public function test_customer_sees_shop_and_smart_service_groups_but_no_admin_groups(): void
    {
        $customer = User::factory()->create(['role' => 'user']);
        $groups = $this->groups($customer);

        foreach (['workspace', 'shop', 'notifications'] as $expected) {
            $this->assertContains($expected, $groups);
        }
        foreach (['store_admin', 'crm', 'finance', 'access', 'security', 'settings'] as $adminOnly) {
            $this->assertNotContains($adminOnly, $groups, "گروه مدیریتی {$adminOnly} نباید به مشتری نمایش داده شود");
        }

        $keys = $this->keys($customer);
        foreach (['shop.browse', 'shop.cart', 'shop.wallet', 'documents.files', 'club.home', 'workspace.workbench'] as $k) {
            $this->assertContains($k, $keys);
        }
        $this->assertNotContains('store.create', $keys);
        $this->assertNotContains('access.governance', $keys);
    }

    public function test_admin_sees_store_management_with_add_product_and_governance(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $keys = $this->keys($admin);

        foreach (['store.products', 'store.create', 'store.operations', 'store.coupons', 'crm.customers', 'reports.finance', 'access.governance', 'security.health', 'security.storage'] as $k) {
            $this->assertContains($k, $keys);
        }
    }

    public function test_senior_manager_sees_governance_but_not_store_admin(): void
    {
        $senior = User::factory()->create(['role' => 'organization_manager']);
        $keys = $this->keys($senior);

        $this->assertContains('access.governance', $keys);
        $this->assertNotContains('store.create', $keys);
    }

    public function test_no_group_is_empty_and_no_duplicate_keys_are_rendered(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $groups = app(DashboardNavigationService::class)->forUser($admin);

        foreach ($groups as $group) {
            $this->assertNotEmpty($group['items'], 'گروه خالی نباید نمایش داده شود: '.$group['key']);
        }
        $keys = collect($groups)->flatMap(fn ($g) => collect($g['items'])->pluck('key'));
        $this->assertSame($keys->count(), $keys->unique()->count());
    }

    public function test_dashboard_and_admin_store_pages_render_in_the_unified_shell(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee('dashboard-shell-body', false)->assertSee('dash-card', false);
        $this->actingAs($admin)->get(route('admin.store.create'))->assertOk()->assertSee('dashboard-unify.css', false);
        $this->actingAs($admin)->get(route('admin.store.index'))->assertOk();
    }

    public function test_overview_cards_are_role_aware(): void
    {
        $customer = User::factory()->create(['role' => 'user']);
        $labels = collect(app(DashboardOverviewService::class)->cardsFor($customer))->pluck('label')->all();
        $this->assertContains('اعتبار هدیه', $labels);
        $this->assertContains('کیف پول', $labels);
        $this->assertNotContains('پیشنهادهای در انتظار', $labels);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $adminLabels = collect(app(DashboardOverviewService::class)->cardsFor($admin))->pluck('label')->all();
        $this->assertContains('پیشنهادهای در انتظار', $adminLabels);
    }

    public function test_account_pages_and_admin_pages_share_the_same_shell(): void
    {
        $customer = User::factory()->create(['role' => 'user']);
        foreach (['wallet', 'platform.billing', 'platform.documents', 'platform.workflows', 'announcements', 'library'] as $name) {
            $this->actingAs($customer)->get(route($name))->assertOk()
                ->assertSee('data-dashboard-nav', false)->assertSee('data-dashboard-topbar', false);
        }

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get(route('admin.users'))->assertOk()
            ->assertSee('data-dashboard-nav', false)->assertSee('data-dashboard-topbar', false);
    }

    public function test_guests_and_public_storefront_keep_the_public_layout(): void
    {
        $this->get(route('store'))->assertOk()->assertDontSee('data-dashboard-nav', false);
        $this->get(route('cart'))->assertOk()->assertDontSee('data-dashboard-nav', false);
    }
}
