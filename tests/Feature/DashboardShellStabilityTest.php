<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\StoreCategory;
use App\Models\StoreCourse;
use App\Models\StoreCourseAssessment;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseSection;
use App\Models\StoreLibraryItem;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Services\StoreCourseEnrollmentService;
use App\Models\User;
use App\Models\Organization;
use App\Models\Team;
use App\Services\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardShellStabilityTest extends TestCase
{
    use RefreshDatabase;

    private function assertSingleSharedNavigation(string $html): void
    {
        $this->assertSame(1, substr_count($html, '<aside class="farast-dashboard-nav"'));
        $this->assertGreaterThan(0, substr_count($html, 'name="farast-dashboard-navigation"'));
        $this->assertStringContainsString('data-dashboard-nav-group', $html);
    }

    public function test_guest_storefront_keeps_public_chrome_instead_of_workspace_shell(): void
    {
        $response = $this->get('/store')
            ->assertOk()
            ->assertSee('premium-header')
            ->assertSee('farastGlobalSearchForm')
            ->assertSee('/css/farast-public-chrome.css', false)
            ->assertSee('/css/farast-search.css', false)
            ->assertDontSee('farast-dashboard-nav');

        $this->assertStringNotContainsString('dashboard-shell', $response->getContent());
    }

    public function test_admin_navigation_items_remain_stable_between_admin_pages(): void
    {
        $admin = User::factory()->create([
            'name' => 'Shell QA Admin',
            'email' => 'shell-admin@example.test',
            'mobile' => config('farast_admin.master_admin_mobile', '09120000000'),
            'role' => User::ROLE_ADMIN,
        ]);

        $overview = $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('مرکز عملیات')
            ->assertSee('دامنه: global')
            ->assertSee('Shell QA Admin')
            ->assertDontSee('/css/finance.css', false);
        $this->assertSingleSharedNavigation($overview->getContent());

        $users = $this->actingAs($admin)
            ->get('/admin/users')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('مرکز عملیات')
            ->assertDontSee('/css/finance.css', false);
        $this->assertSingleSharedNavigation($users->getContent());

        $finance = $this->actingAs($admin)
            ->get('/admin/finance')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('/css/finance.css', false);
        $this->assertSingleSharedNavigation($finance->getContent());

        $this->assertSame(
            $this->navigationLinks($overview->getContent()),
            $this->navigationLinks($users->getContent())
        );
        $social = $this->actingAs($admin)
            ->get('/admin/social')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('/css/finance.css', false);
        $this->assertSingleSharedNavigation($social->getContent());

        $emails = $this->actingAs($admin)
            ->get(route('admin.emails'))
            ->assertOk()
            ->assertSee('farast-dashboard-nav');
        $this->assertSingleSharedNavigation($emails->getContent());

        $supportReport = $this->actingAs($admin)
            ->get(route('admin.support.report'))
            ->assertOk()
            ->assertSee('farast-dashboard-nav');
        $this->assertSingleSharedNavigation($supportReport->getContent());

        $supportSms = $this->actingAs($admin)
            ->get(route('admin.support.sms'))
            ->assertOk()
            ->assertSee('farast-dashboard-nav');
        $this->assertSingleSharedNavigation($supportSms->getContent());

        $this->assertSame(
            $this->navigationLinks($overview->getContent()),
            $this->navigationLinks($finance->getContent())
        );
        $this->assertSame(
            $this->navigationLinks($overview->getContent()),
            $this->navigationLinks($social->getContent())
        );
        $this->assertSame(
            $this->navigationLinks($overview->getContent()),
            $this->navigationLinks($emails->getContent())
        );
        $this->assertSame(
            $this->navigationLinks($overview->getContent()),
            $this->navigationLinks($supportReport->getContent())
        );
        $this->assertSame(
            $this->navigationLinks($overview->getContent()),
            $this->navigationLinks($supportSms->getContent())
        );
    }

    public function test_team_scoped_user_directory_is_read_only_without_users_edit_and_cannot_suspend(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Shell Team Scope Test',
            'slug' => 'shell-team-scope-test',
            'status' => 'active',
        ]);
        $supervisor = User::factory()->create([
            'role' => User::ROLE_TEAM_SUPERVISOR,
            'organization_id' => $organization->id,
        ]);
        $member = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'organization_id' => $organization->id,
        ]);
        $outsideMember = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'organization_id' => $organization->id,
        ]);
        $team = Team::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Shell Scoped Team',
            'slug' => 'shell-scoped-team',
            'supervisor_id' => $supervisor->id,
        ]);
        $otherTeam = Team::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Shell Other Team',
            'slug' => 'shell-other-team',
        ]);
        $team->members()->attach($member->id, ['team_role' => 'member']);
        $otherTeam->members()->attach($outsideMember->id, ['team_role' => 'member']);

        app(AuthorizationService::class)->syncDefaults();

        $response = $this->actingAs($supervisor)
            ->get(route('admin.users'))
            ->assertOk()
            ->assertSee($member->name)
            ->assertDontSee($outsideMember->name);
        $response->assertDontSee('user-modern-controls', false);
        $response->assertDontSee('مسدود کردن');

        $this->actingAs($supervisor)
            ->post(route('admin.user.capabilities', $member), ['can_ai' => '1'])
            ->assertForbidden();
        $this->actingAs($supervisor)
            ->post(route('admin.user.toggle', $member))
            ->assertForbidden();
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
            ->assertSee('Shell QA Customer')
            ->assertDontSee('/css/finance.css', false);
        $this->assertSingleSharedNavigation($dashboard->getContent());

        $wallet = $this->actingAs($customer)
            ->get('/wallet')
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('کیف پول فراست')
            ->assertSee('/css/finance.css', false);
        $this->assertSingleSharedNavigation($wallet->getContent());

        $this->assertSame(
            $this->navigationLinks($dashboard->getContent()),
            $this->navigationLinks($wallet->getContent())
        );
    }


    public function test_customer_navigation_items_remain_stable_inside_course_learning_workspace(): void
    {
        $customer = new User();
        $customer->name = 'Shell QA Course Customer';
        $customer->email = 'shell-course-customer@example.test';
        $customer->mobile = '09123456782';
        $customer->password = 'secret';
        $customer->role = 'user';
        $customer->save();

        $category = StoreCategory::create([
            'name' => 'دوره آزمایشی',
            'slug' => 'shell-course-category',
            'is_active' => true,
        ]);
        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'دوره آزمایشی',
            'slug' => 'shell-course-product',
            'sku' => 'SHELLCOURSE001',
            'type' => 'course',
            'price_rials' => 12000,
            'status' => 'published',
            'published_at' => now()->subMinute(),
        ]);
        $course = StoreCourse::create([
            'product_id' => $product->id,
            'level' => 'beginner',
            'language' => 'fa',
            'drip_enabled' => false,
        ]);
        $section = StoreCourseSection::create([
            'course_id' => $course->id,
            'title' => 'فصل اول',
            'sort_order' => 1,
        ]);
        $lesson = StoreCourseLesson::create([
            'section_id' => $section->id,
            'title' => 'جلسه اول',
            'slug' => 'shell-course-lesson',
            'lesson_type' => 'article',
            'content' => 'محتوای آموزشی آزمایشی',
            'is_published' => true,
            'is_preview' => false,
            'sort_order' => 1,
        ]);

        $order = Order::create([
            'user_id' => $customer->id,
            'document_id' => null,
            'subtotal_rials' => 12000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 12000,
            'status' => 'paid',
            'pricing_snapshot' => ['kind' => 'store'],
            'paid_at' => now(),
        ]);
        $orderItem = StoreOrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'title_snapshot' => $product->title,
            'sku_snapshot' => $product->sku,
            'quantity' => 1,
            'unit_price_rials' => 12000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 12000,
            'product_snapshot' => ['title' => $product->title, 'sku' => $product->sku],
        ]);
        Payment::create([
            'order_id' => $order->id,
            'gateway' => 'test',
            'amount_rials' => 12000,
            'status' => 'paid',
            'transaction_id' => 'SHELL-COURSE-PAYMENT-1',
            'idempotency_key' => 'shell-course-payment-1',
            'paid_at' => now(),
        ]);
        $libraryItem = StoreLibraryItem::create([
            'user_id' => $customer->id,
            'product_id' => $product->id,
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'product_file_id' => null,
            'granted_at' => now(),
        ]);
        app(StoreCourseEnrollmentService::class)->grant($libraryItem, $product);
        $assessment = StoreCourseAssessment::create([
            'course_id' => $course->id,
            'title' => 'ارزیابی آزمایشی',
            'is_published' => true,
        ]);

        $dashboard = $this->actingAs($customer)
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('farast-dashboard-nav');

        $courseHome = $this->actingAs($customer)
            ->get(route('store.course.learn', $product))
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('دوره آزمایشی');

        $lessonPage = $this->actingAs($customer)
            ->get(route('store.course.lesson', [$product, $lesson]))
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('جلسه اول');

        $assessmentPage = $this->actingAs($customer)
            ->get(route('store.course.assessment.show', [$product, $assessment]))
            ->assertOk()
            ->assertSee('farast-dashboard-nav')
            ->assertSee('ارزیابی آزمایشی');

        $checkoutPage = $this->actingAs($customer)
            ->get(route('checkout', $order))
            ->assertOk()
            ->assertSee('farast-dashboard-nav');

        $this->assertSame(
            $this->navigationLinks($dashboard->getContent()),
            $this->navigationLinks($courseHome->getContent())
        );
        $this->assertSame(
            $this->navigationLinks($dashboard->getContent()),
            $this->navigationLinks($lessonPage->getContent())
        );
        $this->assertSame(
            $this->navigationLinks($dashboard->getContent()),
            $this->navigationLinks($assessmentPage->getContent())
        );
        $this->assertSame(
            $this->navigationLinks($dashboard->getContent()),
            $this->navigationLinks($checkoutPage->getContent())
        );
    }

    private function navigationLinks(string $html): array
    {
        $this->assertStringNotContainsString('<header class="farast-admin-topbar"', $html, 'Admin pages must use the shared workspace chrome.');
        $this->assertStringNotContainsString('<aside class="farast-admin-nav"', $html, 'The legacy admin sidebar must not be rendered beside shared navigation.');
        $this->assertStringNotContainsString('class="master-admin"', $html, 'Legacy email admin shell must not be rendered.');
        $this->assertStringNotContainsString('class="admin-sidebar"', $html, 'Legacy email sidebar must not be rendered.');
        $this->assertStringNotContainsString('class="admin-header"', $html, 'Legacy email profile header must not be rendered.');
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
