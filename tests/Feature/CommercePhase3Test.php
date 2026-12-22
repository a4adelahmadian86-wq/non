<?php

namespace Tests\Feature;

use App\Models\FarastEntitlement;
use App\Models\FarastCoupon;
use App\Models\FarastPricingPolicyVersion;
use App\Models\User;
use App\Models\Wallet;
use App\Services\CommerceAuthorizationService;
use App\Services\PricingEngine;
use App\Services\ProfessionalCommerceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CommercePhase3Test extends TestCase
{
    use RefreshDatabase;

    private function policy(string $code='ai.assistance', int $price=10000, int $taxBp=1000): FarastPricingPolicyVersion
    {
        return FarastPricingPolicyVersion::create([
            'policy_code'=>$code,'version'=>1,'capability_code'=>$code,'unit'=>'request','currency'=>'IRR',
            'unit_price'=>$price,'additional_unit_price'=>$price,'fee_amount'=>500,'discount_basis_points'=>500,
            'tax_basis_points'=>$taxBp,'payg_multiplier_basis_points'=>10000,'included_quantity'=>0,
            'effective_from'=>now()->subMinute(),'checksum'=>hash('sha256',$code.'|1|'.$price),
        ]);
    }

    public function test_same_reservation_idempotency_key_returns_one_hold_for_repeated_requests(): void
    {
        $this->policy('reserve.repeat', 10000, 0);
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'balance_rials' => 30000]);
        $commerce = app(CommerceAuthorizationService::class);
        $context = ['policy_code' => 'reserve.repeat', 'unit' => 'request', 'idempotency_key' => 'reserve-repeat-key'];

        $first = $commerce->reserve($user, 'reserve.repeat', 1, [], $context);
        $second = $commerce->reserve($user, 'reserve.repeat', 1, [], $context);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, DB::table('farast_usage_reservations')->where('idempotency_key', 'reserve-repeat-key')->count());
        $this->assertSame(1, DB::table('farast_wallet_reservations')->where('idempotency_key', 'reserve-repeat-key')->count());
    }

    public function test_same_quote_idempotency_key_returns_the_existing_quote_for_same_request(): void
    {
        $this->policy('quote.repeat', 10000, 0);
        $user = User::factory()->create();
        $quotes = app(ProfessionalCommerceService::class);
        $context = [
            'policy_code' => 'quote.repeat',
            'scope' => ['project_id' => 77],
            'idempotency_key' => 'quote-repeat-key',
        ];

        $first = $quotes->quote($user, 'quote.repeat', 1, $context);
        $second = $quotes->quote($user, 'quote.repeat', 1, $context);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, DB::table('farast_price_quotes')->where('idempotency_key', 'quote-repeat-key')->count());
    }

    public function test_reservation_idempotency_key_is_bound_to_actor_and_request_payload(): void
    {
        $this->policy('reserve.first', 10000, 0);
        $this->policy('reserve.second', 10000, 0);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Wallet::create(['user_id' => $owner->id, 'balance_rials' => 50000]);
        Wallet::create(['user_id' => $other->id, 'balance_rials' => 50000]);
        $commerce = app(CommerceAuthorizationService::class);

        $commerce->reserve($owner, 'reserve.first', 1, [], [
            'policy_code' => 'reserve.first',
            'idempotency_key' => 'bound-reservation-key',
        ]);

        foreach ([
            [$other, 'reserve.first', 1, 'reserve.first'],
            [$owner, 'reserve.second', 1, 'reserve.second'],
            [$owner, 'reserve.first', 2, 'reserve.first'],
        ] as [$actor, $capability, $quantity, $policy]) {
            try {
                $commerce->reserve($actor, $capability, $quantity, [], [
                    'policy_code' => $policy,
                    'idempotency_key' => 'bound-reservation-key',
                ]);
                $this->fail('A reused idempotency key with a different request must be rejected.');
            } catch (\RuntimeException $exception) {
                $this->assertSame('idempotency_key_conflict', $exception->getMessage());
            }
        }

        $this->assertSame(1, DB::table('farast_usage_reservations')->where('idempotency_key', 'bound-reservation-key')->count());
        $this->assertSame(1, DB::table('farast_wallet_reservations')->where('idempotency_key', 'bound-reservation-key')->count());
    }

    public function test_price_quote_idempotency_key_cannot_be_reused_by_another_actor_or_scope(): void
    {
        $this->policy('quote.bound', 12000, 0);
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Wallet::create(['user_id' => $owner->id, 'balance_rials' => 50000]);
        Wallet::create(['user_id' => $other->id, 'balance_rials' => 50000]);
        $quotes = app(ProfessionalCommerceService::class);

        $quotes->quote($owner, 'quote.bound', 1, [
            'policy_code' => 'quote.bound',
            'scope' => ['project_id' => 101],
            'idempotency_key' => 'bound-quote-key',
        ]);

        try {
            $quotes->quote($other, 'quote.bound', 1, [
                'policy_code' => 'quote.bound',
                'scope' => ['project_id' => 101],
                'idempotency_key' => 'bound-quote-key',
            ]);
            $this->fail('A quote key must not expose another actor\'s quote.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('idempotency_key_conflict', $exception->getMessage());
        }

        try {
            $quotes->quote($owner, 'quote.bound', 1, [
                'policy_code' => 'quote.bound',
                'scope' => ['project_id' => 202],
                'idempotency_key' => 'bound-quote-key',
            ]);
            $this->fail('A quote key must not be reused for a different scope.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('idempotency_key_conflict', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('farast_price_quotes')->where('idempotency_key', 'bound-quote-key')->count());
    }

    public function test_pricing_is_deterministic_and_preserves_policy_version(): void
    {
        $this->policy('deterministic',10000,1000);
        $quote=app(PricingEngine::class)->quote('deterministic',2);

        $this->assertTrue($quote['available']);
        $this->assertSame(1,$quote['policy_version']);
        $this->assertSame(20000,$quote['subtotal']);
        $this->assertSame(1000,$quote['discount']);
        $this->assertSame(500,$quote['fee']);
        $this->assertSame(1950,$quote['tax']);
        $this->assertSame(21450,$quote['total']);
    }

    public function test_subscription_entitlement_reservation_commit_and_charge_debit_once(): void
    {
        $this->policy();
        $user=User::factory()->create();
        Wallet::create(['user_id'=>$user->id,'balance_rials'=>50000]);
        $ent=FarastEntitlement::create([
            'user_id'=>$user->id,'capability_code'=>'ai.assistance','mode'=>'subscription','status'=>'active',
            'quantity'=>2,'used_quantity'=>0,'unit'=>'request','priority'=>100,'starts_at'=>now()->subMinute(),
        ]);

        $commerce=app(CommerceAuthorizationService::class);
        $decision=$commerce->authorize($user,'ai.assistance',[],1,['policy_code'=>'ai.assistance','unit'=>'request']);
        $this->assertTrue($decision->allowed);
        $this->assertSame('subscription',$decision->mode);

        $reservation=$commerce->reserve($user,'ai.assistance',1,[],['policy_code'=>'ai.assistance','unit'=>'request','idempotency_key'=>'test-ai-1']);
        $event=$commerce->commit($reservation,['metadata'=>['test'=>true]]);

        $this->assertDatabaseHas('farast_usage_events',['id'=>$event->id,'idempotency_key'=>'test-ai-1']);
        $this->assertDatabaseHas('farast_charges',['idempotency_key'=>'test-ai-1','total'=>0]);
        $this->assertSame(1,(int)$ent->fresh()->used_quantity);

        $again=$commerce->reserve($user,'ai.assistance',1,[],['policy_code'=>'ai.assistance','unit'=>'request','idempotency_key'=>'test-ai-1']);
        $this->assertSame($reservation->id,$again->id);
        $eventAgain=$commerce->commit($again);
        $this->assertSame($event->id,$eventAgain->id);
        $this->assertSame(1,DB::table('farast_usage_events')->where('idempotency_key','test-ai-1')->count());
    }

    public function test_payg_reservation_holds_and_commit_debits_wallet(): void
    {
        $this->policy('paid.tool',10000,0);
        $user=User::factory()->create();
        Wallet::create(['user_id'=>$user->id,'balance_rials'=>25000]);
        $commerce=app(CommerceAuthorizationService::class);

        $reservation=$commerce->reserve($user,'paid.tool',1,[],['policy_code'=>'paid.tool','unit'=>'request','idempotency_key'=>'payg-1']);
        $this->assertDatabaseHas('farast_wallet_reservations',['idempotency_key'=>'payg-1','status'=>'reserved']);

        $commerce->commit($reservation);
        $this->assertSame(15000,(int)$user->fresh()->wallet->balance_rials);
        $this->assertDatabaseHas('wallet_transactions',['type'=>'debit','amount_rials'=>10000]);
    }

    public function test_failed_execution_releases_reservation_without_charge(): void
    {
        $this->policy('failed.tool',10000,0);
        $user=User::factory()->create();
        Wallet::create(['user_id'=>$user->id,'balance_rials'=>20000]);
        $commerce=app(CommerceAuthorizationService::class);

        $reservation=$commerce->reserve($user,'failed.tool',1,[],['policy_code'=>'failed.tool','unit'=>'request','idempotency_key'=>'failed-1']);
        $commerce->release($reservation);

        $this->assertDatabaseHas('farast_usage_reservations',['idempotency_key'=>'failed-1','status'=>'released']);
        $this->assertDatabaseHas('farast_wallet_reservations',['idempotency_key'=>'failed-1','status'=>'released']);
        $this->assertDatabaseMissing('farast_usage_events',['idempotency_key'=>'failed-1']);
        $this->assertSame(20000,(int)$user->fresh()->wallet->balance_rials);
    }

    public function test_insufficient_credit_is_denied_and_refund_is_idempotent(): void
    {
        $this->policy('expensive',50000,0);
        $user=User::factory()->create();
        Wallet::create(['user_id'=>$user->id,'balance_rials'=>1000]);
        $commerce=app(CommerceAuthorizationService::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('insufficient_credit');
        $commerce->reserve($user,'expensive',1,[],['policy_code'=>'expensive','unit'=>'request','idempotency_key'=>'no-money']);
    }

    public function test_refund_returns_credit_without_mutating_historical_charge_snapshot(): void
    {
        $this->policy('refundable',10000,0);
        $user=User::factory()->create();
        Wallet::create(['user_id'=>$user->id,'balance_rials'=>20000]);
        $commerce=app(CommerceAuthorizationService::class);

        $reservation=$commerce->reserve($user,'refundable',1,[],['policy_code'=>'refundable','unit'=>'request','idempotency_key'=>'refund-1']);
        $commerce->commit($reservation);
        $charge=\App\Models\FarastCharge::where('idempotency_key','refund-1')->firstOrFail();
        $refund=$commerce->refund($charge,10000,'customer_request','refund-key-1');

        $this->assertSame('completed',$refund->status);
        $this->assertSame(20000,(int)$user->fresh()->wallet->balance_rials);
        $again=$commerce->refund($charge,10000,'customer_request','refund-key-1');
        $this->assertSame($refund->id,$again->id);
        $this->assertSame(10000,(int)$charge->fresh()->total);
        $this->assertSame('refunded',$charge->fresh()->status);
    }

    public function test_fixed_coupon_adjustment_is_applied_before_wallet_hold_and_ledger_redemption(): void
    {
        $this->policy('coupon.wallet', 10000, 0);
        $user = User::factory()->create();
        $wallet = Wallet::create([
            'user_id' => $user->id,
            'balance_rials' => 8000,
        ]);
        FarastCoupon::create([
            'code' => 'WALLET-FIXED-2500',
            'discount_type' => 'fixed',
            'discount_value' => 2500,
            'usage_limit' => 1,
            'per_actor_limit' => 1,
            'active' => true,
            'starts_at' => now()->subMinute(),
            'ends_at' => now()->addDay(),
        ]);

        $commerce = app(CommerceAuthorizationService::class);
        $reservation = $commerce->reserve($user, 'coupon.wallet', 1, [], [
            'policy_code' => 'coupon.wallet',
            'unit' => 'request',
            'coupon_code' => 'WALLET-FIXED-2500',
            'idempotency_key' => 'wallet-fixed-coupon-2500',
        ]);

        $this->assertDatabaseHas('farast_wallet_reservations', [
            'idempotency_key' => 'wallet-fixed-coupon-2500',
            'amount' => 7500,
            'status' => 'reserved',
        ]);

        $commerce->commit($reservation, ['metadata' => ['fixed_coupon_test' => true]]);

        $charge = DB::table('farast_charges')
            ->where('idempotency_key', 'wallet-fixed-coupon-2500')
            ->first();
        $this->assertNotNull($charge);
        $this->assertSame(10000, (int) $charge->subtotal);
        $this->assertSame(3000, (int) $charge->discount);
        $this->assertSame(500, (int) $charge->fee);
        $this->assertSame(7500, (int) $charge->total);
        $this->assertSame(500, (int) $wallet->fresh()->balance_rials);

        $this->assertDatabaseHas('farast_coupon_redemptions', [
            'coupon_code' => 'WALLET-FIXED-2500',
            'actor_id' => $user->id,
            'discount_amount' => 2500,
            'idempotency_key' => 'charge-wallet-fixed-coupon-2500',
        ]);
    }


    public function test_subscription_quota_counts_pending_reservations_and_committed_usage(): void
    {
        $this->policy('quota.exhaustion', 10000, 0);
        $user = User::factory()->create();
        $entitlement = FarastEntitlement::create([
            'user_id' => $user->id,
            'capability_code' => 'quota.exhaustion',
            'mode' => 'subscription',
            'status' => 'active',
            'quantity' => 1,
            'used_quantity' => 0,
            'unit' => 'request',
            'priority' => 100,
            'starts_at' => now()->subMinute(),
        ]);
        $commerce = app(CommerceAuthorizationService::class);
        $context = [
            'policy_code' => 'quota.exhaustion',
            'unit' => 'request',
            'allow_payg' => false,
        ];

        $reservation = $commerce->reserve($user, 'quota.exhaustion', 1, [], $context + [
            'idempotency_key' => 'quota-exhaustion-first',
        ]);

        try {
            $commerce->reserve($user, 'quota.exhaustion', 1, [], $context + [
                'idempotency_key' => 'quota-exhaustion-pending-replay',
            ]);
            $this->fail('A pending subscription reservation must consume the available quota.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('quota_exhausted', $exception->getMessage());
        }

        $commerce->commit($reservation, ['metadata' => ['quota_test' => true]]);
        $this->assertSame(1, (int) $entitlement->fresh()->used_quantity);

        try {
            $commerce->reserve($user, 'quota.exhaustion', 1, [], $context + [
                'idempotency_key' => 'quota-exhaustion-after-commit',
            ]);
            $this->fail('Committed subscription usage must keep the quota exhausted.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('quota_exhausted', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('farast_usage_reservations')
            ->where('idempotency_key', 'quota-exhaustion-first')
            ->count());
        $this->assertSame(1, DB::table('farast_usage_events')
            ->where('idempotency_key', 'quota-exhaustion-first')
            ->count());
    }

    public function test_released_reservation_key_can_be_reserved_again_and_committed_once(): void
    {
        $this->policy('reserve.retry', 10000, 0);
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'balance_rials' => 30000]);
        $commerce = app(CommerceAuthorizationService::class);
        $context = ['policy_code' => 'reserve.retry', 'unit' => 'request', 'idempotency_key' => 'reserve-retry-key'];

        $first = $commerce->reserve($user, 'reserve.retry', 1, [], $context);
        $commerce->release($first);

        // A retry (e.g. re-running OCR after a provider failure released the first
        // reservation) must mint a fresh, committable reservation rather than
        // being handed the released row, which commit() would reject.
        $retry = $commerce->reserve($user, 'reserve.retry', 1, [], $context);
        $this->assertNotSame($first->id, $retry->id);
        $this->assertSame('reserved', $retry->status);

        $commerce->commit($retry);
        $this->assertSame(20000, (int) $user->fresh()->wallet->balance_rials);
        $this->assertSame(1, DB::table('farast_usage_events')->count());
        $this->assertDatabaseHas('farast_usage_reservations', ['id' => $first->id, 'status' => 'released']);
        $this->assertDatabaseHas('farast_usage_reservations', ['id' => $retry->id, 'status' => 'committed']);
    }

    public function test_expired_reservation_key_can_be_reserved_again_and_releases_stale_hold(): void
    {
        $this->policy('reserve.expired', 10000, 0);
        $user = User::factory()->create();
        Wallet::create(['user_id' => $user->id, 'balance_rials' => 30000]);
        $commerce = app(CommerceAuthorizationService::class);
        $context = ['policy_code' => 'reserve.expired', 'unit' => 'request', 'idempotency_key' => 'reserve-expired-key'];

        $first = $commerce->reserve($user, 'reserve.expired', 1, [], $context);
        DB::table('farast_usage_reservations')->where('id', $first->id)->update(['expires_at' => now()->subMinute()]);

        $retry = $commerce->reserve($user, 'reserve.expired', 1, [], $context);
        $this->assertNotSame($first->id, $retry->id);
        $this->assertDatabaseHas('farast_usage_reservations', ['id' => $first->id, 'status' => 'released']);
        $this->assertDatabaseHas('farast_wallet_reservations', ['idempotency_key' => 'reserve-expired-key', 'status' => 'released']);
        $this->assertSame(1, (int) DB::table('farast_wallet_reservations')->where('status', 'reserved')->count());

        $commerce->commit($retry);
        $this->assertSame(20000, (int) $user->fresh()->wallet->balance_rials);
    }
}
