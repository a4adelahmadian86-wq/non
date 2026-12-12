<?php

namespace Tests\Feature;

use App\Models\FarastEntitlement;
use App\Models\FarastProject;
use App\Models\Order;
use App\Models\User;
use App\Services\EditorAccessService;
use App\Services\ReaderAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EditorTrialAndReaderTierTest extends TestCase
{
    use RefreshDatabase;

    private function project(User $user, string $status = 'active'): FarastProject
    {
        return FarastProject::create([
            'user_id' => $user->id, 'name' => 'پروژه', 'project_type' => 'typing', 'status' => $status,
            'context' => [], 'billing_state' => [], 'output_state' => [],
        ]);
    }

    public function test_trial_is_granted_once_with_seven_days_and_three_exports(): void
    {
        $svc = app(EditorAccessService::class);
        $user = User::factory()->create(['role' => 'user']);

        $this->assertTrue($svc->grantTrialOnFirstEntry($user));
        $this->assertFalse($svc->grantTrialOnFirstEntry($user)); // فقط یک‌بار

        $export = FarastEntitlement::where('user_id', $user->id)->where('capability_code', 'export.final')->first();
        $this->assertSame(3, (int) $export->quantity);
        $this->assertSame('trial', $export->mode);
        $this->assertEqualsWithDelta(7, now()->diffInDays($export->ends_at, false), 1);
        $this->assertNull(FarastEntitlement::where('user_id', $user->id)->where('capability_code', 'document.editing')->value('quantity'));
        $this->assertTrue($svc->hasActiveSubscription($user));
    }

    public function test_trial_is_not_granted_to_admin_or_staff(): void
    {
        $svc = app(EditorAccessService::class);
        $this->assertFalse($svc->grantTrialOnFirstEntry(User::factory()->create(['role' => User::ROLE_ADMIN])));
        $this->assertFalse($svc->grantTrialOnFirstEntry(User::factory()->create(['role' => 'employee'])));
    }

    public function test_non_subscriber_has_one_open_project_and_three_page_limit(): void
    {
        $svc = app(EditorAccessService::class);
        $user = User::factory()->create(['role' => 'user']);

        $this->assertTrue($svc->projectGate($user, 3)['allowed']);
        $this->assertFalse($svc->projectGate($user, 4)['allowed']);

        $open = $this->project($user);
        $this->assertFalse($svc->projectGate($user, 1)['allowed'], 'پروژه باز دوم نباید ساخته شود');

        $open->update(['output_state' => ['status' => 'unlocked']]);
        $this->assertTrue($svc->projectGate($user, 1)['allowed'], 'بعد از پرداخت و باز شدن خروجی، پروژه بعدی مجاز است');
    }

    public function test_subscriber_and_trial_users_are_not_limited(): void
    {
        $svc = app(EditorAccessService::class);
        $user = User::factory()->create(['role' => 'user']);
        $this->project($user);
        $svc->grantTrialOnFirstEntry($user);

        $this->assertTrue($svc->projectGate($user, 50)['allowed']);
    }

    public function test_first_paid_store_order_activates_standard_reader_for_thirty_days_once(): void
    {
        $svc = app(ReaderAccessService::class);
        $user = User::factory()->create(['role' => 'user']);
        $this->assertSame('basic', $svc->tierFor($user));
        $this->assertSame('basic', $svc->tierFor(null));

        $order = Order::create([
            'user_id' => $user->id, 'document_id' => null, 'subtotal_rials' => 100000, 'discount_rials' => 0, 'tax_rials' => 0,
            'total_rials' => 100000, 'status' => 'paid', 'pricing_snapshot' => ['kind' => 'store'], 'free_pages_applied' => 0, 'terms_accepted_at' => now(),
        ]);

        $this->assertTrue($svc->onOrderPaid($order));
        $this->assertFalse($svc->onOrderPaid($order));
        $this->assertSame('standard', $svc->tierFor($user));
        $ends = FarastEntitlement::where('user_id', $user->id)->where('capability_code', 'reader.standard')->value('ends_at');
        $this->assertEqualsWithDelta(30, now()->diffInDays($ends, false), 1);
    }
}
