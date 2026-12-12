<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\CustomerClubService;
use App\Services\GiftCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GiftCreditAndClubTest extends TestCase
{
    use RefreshDatabase;

    private function storeOrder(User $user, int $totalRials, string $status = 'pending'): Order
    {
        return Order::create([
            'user_id' => $user->id, 'document_id' => null,
            'subtotal_rials' => $totalRials, 'discount_rials' => 0, 'tax_rials' => 0, 'total_rials' => $totalRials,
            'status' => $status, 'pricing_snapshot' => ['kind' => 'store'], 'free_pages_applied' => 0, 'terms_accepted_at' => now(),
        ]);
    }

    public function test_mixed_payment_example_ten_thousand_toman_credit_on_twenty_thousand_toman_order(): void
    {
        $credit = app(GiftCreditService::class);
        $user = User::factory()->create(['role' => 'user']);
        $credit->grant($user->id, 100000, 'admin', 'seed-1'); // 10,000 تومان = 10 فراکوین
        $order = $this->storeOrder($user, 200000);          // 20,000 تومان

        $applied = $credit->applyToOrder($user, $order);

        $this->assertSame(100000, $applied);
        $this->assertSame(0, $credit->balance($user->id));
        $fresh = Order::find($order->id);
        $this->assertSame(100000, $fresh->payableRials()); // 10,000 تومان از بانک/کیف پول
        $this->assertSame(200000, (int) $fresh->total_rials);
    }

    public function test_removing_or_abandoning_returns_the_credit(): void
    {
        $credit = app(GiftCreditService::class);
        $user = User::factory()->create(['role' => 'user']);
        $credit->grant($user->id, 100000, 'admin', 'seed-2');
        $order = $this->storeOrder($user, 200000);

        $credit->applyToOrder($user, $order);
        $credit->removeFromOrder($user, $order);
        $this->assertSame(100000, $credit->balance($user->id));

        $credit->applyToOrder($user, $order);
        DB::table('orders')->where('id', $order->id)->update(['updated_at' => now()->subDays(3)]);
        $this->assertSame(1, $credit->releaseStale());
        $this->assertSame(100000, $credit->balance($user->id));
        $this->assertSame(0, (int) Order::find($order->id)->gift_credit_rials);
    }

    public function test_credit_never_exceeds_balance_and_leaves_gateway_minimum(): void
    {
        $credit = app(GiftCreditService::class);
        $user = User::factory()->create(['role' => 'user']);
        $credit->grant($user->id, 500000, 'admin', 'seed-3');
        $order = $this->storeOrder($user, 205000);

        $applied = $credit->applyToOrder($user, $order);

        $this->assertSame(195000, $applied); // 10,000 ریال حداقل برای درگاه باقی می‌ماند
        $this->assertSame(10000, Order::find($order->id)->payableRials());
    }

    public function test_grant_is_idempotent_and_wallet_money_is_untouched(): void
    {
        $credit = app(GiftCreditService::class);
        $user = User::factory()->create(['role' => 'user']);

        $this->assertTrue($credit->grant($user->id, 50000, 'club_mission', 'same-key'));
        $this->assertFalse($credit->grant($user->id, 50000, 'club_mission', 'same-key'));
        $this->assertSame(50000, $credit->balance($user->id));
        $this->assertDatabaseMissing('wallets', ['user_id' => $user->id]);
    }

    public function test_cannot_apply_credit_to_another_users_or_a_non_pending_order(): void
    {
        $credit = app(GiftCreditService::class);
        $owner = User::factory()->create(['role' => 'user']);
        $other = User::factory()->create(['role' => 'user']);
        $credit->grant($other->id, 100000, 'admin', 'seed-4');
        $order = $this->storeOrder($owner, 200000);

        $this->actingAs($other)->post(route('checkout.gift-credit.apply', $order))->assertNotFound();

        $paid = $this->storeOrder($other, 200000, 'gateway_pending');
        $this->expectException(ValidationException::class);
        $credit->applyToOrder($other, $paid);
    }

    public function test_cashback_and_referral_rewards_are_paid_once_after_first_cash_purchase(): void
    {
        $club = app(CustomerClubService::class);
        $credit = app(GiftCreditService::class);
        $referrer = User::factory()->create(['role' => 'user']);
        $friend = User::factory()->create(['role' => 'user']);
        $code = $club->profile($referrer)->referral_code;

        $this->assertTrue($club->attachReferral($friend, $code));
        $this->assertFalse($club->attachReferral($friend, $code));
        $this->assertFalse($club->attachReferral($referrer, $code)); // دعوت خود ممنوع

        $order = $this->storeOrder($friend, 1000000);
        DB::table('orders')->where('id', $order->id)->update(['status' => 'paid', 'paid_at' => now()]);
        $paid = Order::find($order->id);

        $club->handleOrderPaid($paid);
        $club->handleOrderPaid($paid); // تکرار بی‌اثر

        // برنزی 1٪ از 1,000,000 ریال = 10,000 ریال + 2 فراکوین هدیه خوش‌آمد
        $this->assertSame(10000 + 20000, $credit->balance($friend->id));
        $this->assertSame(30000, $credit->balance($referrer->id)); // 3 فراکوین
    }

    public function test_missions_require_real_conditions_and_pay_once(): void
    {
        $club = app(CustomerClubService::class);
        $credit = app(GiftCreditService::class);
        $user = User::factory()->create(['role' => 'user', 'name' => 'نمونه', 'email' => 'a@example.com']);

        $reward = $club->claim($user, 'complete_profile');
        $this->assertSame(10000, $reward);
        $this->assertSame(10000, $credit->balance($user->id));

        try {
            $club->claim($user, 'complete_profile');
            $this->fail('دریافت دوباره باید رد شود.');
        } catch (ValidationException) {
            $this->assertSame(10000, $credit->balance($user->id));
        }

        $this->expectException(ValidationException::class);
        $club->claim($user, 'tenth_purchase'); // شرط محقق نشده
    }

    public function test_club_page_and_checkout_render(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        app(GiftCreditService::class)->grant($user->id, 100000, 'admin', 'seed-5');
        $order = $this->storeOrder($user, 200000);

        $this->actingAs($user)->get(route('club.show'))->assertOk()->assertSee('باشگاه مشتریان');
        $this->actingAs($user)->get(route('checkout', $order))->assertOk()->assertSee('اعتبار هدیه');
    }
}
