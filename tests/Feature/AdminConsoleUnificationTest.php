<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DashboardNavigationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminConsoleUnificationTest extends TestCase
{
    use RefreshDatabase;

    /** مسیرهای صفحه‌ای کنسول مدیریت (GET، بدون پارامتر). */
    private function adminPages(): array
    {
        return [
            'admin', 'admin/access', 'admin/ai-providers', 'admin/analytics', 'admin/announcements', 'admin/audit',
            'admin/cms', 'admin/communications', 'admin/crm/customers', 'admin/crm/follow-ups', 'admin/crm/projects',
            'admin/crm/marketing', 'admin/discussion-reports', 'admin/discussions', 'admin/emails', 'admin/finance',
            'admin/integrations', 'admin/observability', 'admin/organizations', 'admin/plans', 'admin/social',
            'admin/storage', 'admin/store', 'admin/store-coupons', 'admin/store/operations', 'admin/support-report',
            'admin/support-sms', 'admin/support-management', 'admin/users',
        ];
    }

    public function test_every_admin_page_uses_the_single_unified_shell_and_navigation(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        foreach ($this->adminPages() as $uri) {
            $response = $this->actingAs($admin)->get($uri);
            $response->assertOk();

            $html = (string) $response->getContent();

            // همهٔ صفحات کنسول در پوستهٔ واحد مدیریتی و یک ناوبری مشترک رندر می‌شوند.
            $this->assertStringContainsString('farast-admin-workspace', $html, "پوستهٔ واحد در {$uri} یافت نشد.");
            $this->assertSame(1, substr_count($html, '<aside class="farast-dashboard-nav"'), "ناوبری مشترک در {$uri} باید دقیقاً یک بار رندر شود.");

            // هیچ‌یک از پوسته‌ها و منوهای قدیمی موازی نباید باقی بمانند.
            $this->assertStringNotContainsString('farast-admin-nav', $html, "منوی قدیمی مدیریت در {$uri} باقی مانده است.");
            $this->assertStringNotContainsString('admin-sidebar', $html, "سایدبار قدیمی در {$uri} باقی مانده است.");
            $this->assertStringNotContainsString('master-admin', $html, "پوستهٔ قدیمی master-admin در {$uri} باقی مانده است.");
        }
    }

    public function test_admin_views_all_extend_the_unified_admin_layout(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/admin'))
        );

        $checked = 0;
        foreach ($files as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            if (str_contains($file->getPathname(), DIRECTORY_SEPARATOR.'partials'.DIRECTORY_SEPARATOR)) {
                continue;
            }

            $firstLine = strtok((string) file_get_contents($file->getPathname()), "\n");
            $this->assertStringContainsString(
                'layouts.admin',
                (string) $firstLine,
                $file->getPathname().' باید از layouts.admin ارث ببرد.'
            );
            $checked++;
        }

        $this->assertGreaterThan(30, $checked);
    }

    public function test_every_admin_destination_in_the_navigation_renders_without_server_errors(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $destinations = [];
        foreach (app(DashboardNavigationService::class)->forUser($admin) as $group) {
            foreach ($group['items'] as $item) {
                $path = parse_url($item['href'], PHP_URL_PATH) ?: '';
                if (str_starts_with($path, '/admin')) {
                    $destinations[$path] = true;
                }
            }
        }

        $this->assertGreaterThan(10, count($destinations));

        foreach (array_keys($destinations) as $path) {
            $response = $this->actingAs($admin)->get($path);
            $this->assertSame(200, $response->getStatusCode(), "مسیر ناوبری {$path} خطای سرور داد.");
            $this->assertStringContainsString('farast-admin-workspace', (string) $response->getContent(), "مسیر {$path} در پوستهٔ واحد مدیریت رندر نشد.");
        }
    }

    public function test_admin_creates_an_announcement_from_the_dashboard_and_sees_it_persisted(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->from(route('admin.index'))
            ->post(route('admin.announcements.store'), [
                'title' => 'اعلان آزمون یکپارچگی کنسول',
                'body' => 'این اعلان از فرم داشبورد مدیریت ثبت می‌شود.',
                'type' => 'info',
                'is_active' => '1',
            ])
            ->assertRedirect(route('admin.index'))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('announcements', [
            'title' => 'اعلان آزمون یکپارچگی کنسول',
            'is_active' => 1,
        ]);

        // بازنمایی داده در داشبورد مدیریت و صفحهٔ مدیریت اعلان‌ها
        $this->actingAs($admin)->get(route('admin.index'))
            ->assertOk()
            ->assertSee('اعلان آزمون یکپارچگی کنسول');

        $this->actingAs($admin)->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertSee('اعلان آزمون یکپارچگی کنسول');
    }

    public function test_crm_customer_page_saves_an_internal_note_and_shows_it_again(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $customer = User::factory()->create(['role' => User::ROLE_GUEST, 'name' => 'مشتری آزمون']);

        $this->actingAs($admin)->get(route('admin.crm.customers.show', $customer))
            ->assertOk()
            ->assertSee('مشتری آزمون');

        $this->actingAs($admin)
            ->from(route('admin.crm.customers.show', $customer))
            ->post(route('admin.crm.customers.notes.store', $customer), [
                'note' => 'یادداشت داخلی آزمون یکپارچگی',
            ])
            ->assertRedirect(route('admin.crm.customers.show', $customer))
            ->assertSessionHas('status');

        $this->assertDatabaseHas('crm_customer_notes', [
            'user_id' => $customer->id,
            'note' => 'یادداشت داخلی آزمون یکپارچگی',
        ]);

        $this->actingAs($admin)->get(route('admin.crm.customers.show', $customer))
            ->assertOk()
            ->assertSee('یادداشت داخلی آزمون یکپارچگی');
    }

    public function test_user_without_admin_access_cannot_read_or_write_admin_console(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $customer = User::factory()->create(['role' => User::ROLE_GUEST]);

        // کارمند فقط نمای دامنه‌مند خود را می‌بیند، اما بخش‌های مدیریتی برای او مسدود است.
        $this->actingAs($employee)->get(route('admin.index'))->assertOk();
        $this->actingAs($employee)->get(route('admin.users'))->assertForbidden();
        $this->actingAs($employee)->get(route('admin.crm.customers.index'))->assertForbidden();
        $this->actingAs($employee)->get(route('admin.crm.followups.index'))->assertForbidden();

        $this->actingAs($employee)
            ->post(route('admin.announcements.store'), [
                'title' => 'اعلان بدون مجوز',
                'body' => 'نباید ثبت شود',
                'type' => 'info',
            ])
            ->assertForbidden();
        $this->assertDatabaseMissing('announcements', ['title' => 'اعلان بدون مجوز']);

        $this->actingAs($employee)
            ->post(route('admin.crm.customers.notes.store', $customer), ['note' => 'یادداشت بدون مجوز'])
            ->assertForbidden();
        $this->assertDatabaseMissing('crm_customer_notes', ['note' => 'یادداشت بدون مجوز']);
    }
}
