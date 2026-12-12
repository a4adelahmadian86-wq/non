<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardShellStabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_navigation_items_remain_stable_between_admin_pages(): void
    {
        $admin = new User();
        $admin->name = 'Shell QA Admin';
        $admin->email = 'shell-admin@example.test';
        $admin->mobile = '09123456780';
        $admin->password = 'secret';
        $admin->role = User::ROLE_ADMIN;
        $admin->save();

        $overview = $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('مرکز عملیات')
            ->assertDontSee('/css/finance.css', false);

        $users = $this->actingAs($admin)
            ->get('/admin/users')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('مرکز عملیات')
            ->assertDontSee('/css/finance.css', false);

        $finance = $this->actingAs($admin)
            ->get('/admin/finance')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('/css/finance.css', false);

        $this->assertSame(
            $this->navigationLinks($overview->getContent()),
            $this->navigationLinks($users->getContent())
        );
        $social = $this->actingAs($admin)
            ->get('/admin/social')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('/css/finance.css', false);

        $this->assertSame(
            $this->navigationLinks($overview->getContent()),
            $this->navigationLinks($finance->getContent())
        );
        $this->assertSame(
            $this->navigationLinks($overview->getContent()),
            $this->navigationLinks($social->getContent())
        );
    }

    public function test_customer_navigation_items_remain_stable_between_dashboard_and_wallet(): void
    {
        $this->get('/pricing')
            ->assertOk()
            ->assertSee('/css/finance.css', false);

        $customer = new User();
        $customer->name = 'Shell QA Customer';
        $customer->email = 'shell-customer@example.test';
        $customer->mobile = '09123456781';
        $customer->password = 'secret';
        $customer->role = 'user';
        $customer->save();

        $dashboard = $this->actingAs($customer)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('فضای کاری')
            ->assertDontSee('/css/finance.css', false);

        $wallet = $this->actingAs($customer)
            ->get('/wallet')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('کیف پول فراست')
            ->assertSee('/css/finance.css', false);

        $this->assertSame(
            $this->navigationLinks($dashboard->getContent()),
            $this->navigationLinks($wallet->getContent())
        );
    }

    private function navigationLinks(string $html): array
    {
        $this->assertMatchesRegularExpression(
            '/<aside class="farast-dashboard-nav"[\s\S]*?<\/aside>/',
            $html
        );

        preg_match('/<aside class="farast-dashboard-nav"[\s\S]*?<\/aside>/', $html, $navigation);
        preg_match_all(
            '/<a href="([^"]+)" class="[^"]*" aria-label="([^"]+)"/',
            $navigation[0],
            $matches,
            PREG_SET_ORDER
        );
        $this->assertNotEmpty($matches, 'The role dashboard must render authorized navigation links.');

        return array_map(
            static fn (array $match): array => [$match[1], html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')],
            $matches
        );
    }
}
