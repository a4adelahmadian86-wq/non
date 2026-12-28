<?php

namespace Tests\Feature;

use App\Mail\StoreReceiptMail;
use App\Models\Order;
use App\Models\SiteSetting;
use App\Models\Payment;
use App\Models\StoreCategory;
use App\Models\StoreDownload;
use App\Models\StoreLibraryItem;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Models\User;
use App\Models\Wallet;
use App\Services\EmailService;
use App\Services\StoreGatewaySettlement;
use App\Services\Storage\StorageManager;
use Illuminate\Support\Facades\Mail;
use App\Services\ZarinpalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Mockery;
use Tests\TestCase;

class StoreDownloadEntitlementIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $mobile = '09123456789'): User
    {
        return User::create([
            'name' => 'Store QA',
            'mobile' => $mobile,
            'password' => 'secret',
        ]);
    }

    /**
     * @return array{0: StoreProduct, 1: StoreProductFile}
     */
    private function makeProduct(string $slug = 'snapshot-product'): array
    {
        $category = StoreCategory::create([
            'name' => 'آزمایشی',
            'slug' => $slug.'-category',
            'is_active' => true,
        ]);

        $product = StoreProduct::create([
            'category_id' => $category->id,
            'title' => 'محصول آزمایشی',
            'slug' => $slug,
            'sku' => strtoupper(str_replace('-', '', $slug)),
            'type' => 'digital_file',
            'price_rials' => 50000,
            'status' => 'published',
            'published_at' => now()->subMinute(),
            'version' => '1.0',
        ]);

        Storage::disk('private')->put('products/'.$slug.'-v1.pdf', 'version-one');

        $file = StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'scan_status' => 'clean',
            'version' => '1.0',
            'disk' => 'private',
            'path' => 'products/'.$slug.'-v1.pdf',
            'original_name' => 'product-v1.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 11,
            'sha256' => hash('sha256', 'version-one'),
            'is_primary' => true,
            'is_active' => true,
        ]);

        return [$product, $file];
    }

    /**
     * @return array{0: StoreLibraryItem, 1: StoreDownload, 2: string}
     */
    private function makeDownload(User $user, StoreProduct $product, StoreProductFile $file, int $count = 0): array
    {
        $order = Order::create([
            'user_id' => $user->id,
            'document_id' => null,
            'subtotal_rials' => 50000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 50000,
            'status' => 'paid',
            'pricing_snapshot' => ['kind' => 'store'],
            'paid_at' => now(),
        ]);

        $libraryItem = StoreLibraryItem::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'order_id' => $order->id,
            'product_file_id' => $file->id,
            'granted_at' => now(),
        ]);

        $token = str_repeat('a', 64);
        $download = StoreDownload::create([
            'library_item_id' => $libraryItem->id,
            'user_id' => $user->id,
            'product_file_id' => $file->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(10),
            'download_count' => $count,
        ]);

        return [$libraryItem, $download, $token];
    }

    private function createStoreOrder(User $buyer, string $key): array
    {
        [$product, $file] = $this->makeProduct($key);
        $this->actingAs($buyer)->postJson('/cart/products/'.$product->id, ['quantity' => 1])->assertOk();
        $this->post('/cart/checkout', ['accept_terms' => '1'])->assertRedirect();
        $order = Order::query()->where('user_id', $buyer->id)->latest('id')->firstOrFail();
        return [$order, $file];
    }

    private function startStorePayment(User $buyer, string $key): array
    {
        [$order, $file] = $this->createStoreOrder($buyer, $key);
        $order->update(['status' => 'gateway_pending']);
        $payment = $order->payments()->create([
            'gateway' => 'zarinpal',
            'authority' => 'AUTH-'.$key,
            'transaction_id' => 'AUTH-'.$key,
            'amount_rials' => $order->total_rials,
            'status' => 'pending',
        ]);

        return [$order, $payment, $file];
    }

    public function test_a_reviewed_tax_inclusive_cart_creates_one_order_even_on_form_replay(): void
    {
        Storage::fake('private');
        SiteSetting::write('tax_rate_percent', '7.5');
        [$product] = $this->makeProduct('price-confirmation');
        $this->actingAs($this->makeUser());
        $cart = $this->postJson(route('cart.add', $product))->assertOk()->assertJsonPath('tax_rials', 3750)
            ->assertJsonPath('total_rials', 53750)->json();
        $form = [
            'accept_terms' => '1',
            'idempotency_key' => 'cart-test-1',
            'checkout_fingerprint' => $cart['checkout_fingerprint'],
        ];
        $this->post(route('cart.checkout'), $form)->assertRedirect();
        $order = Order::sole();
        $this->assertSame($cart['total_rials'], $order->total_rials);
        $this->assertSame($cart['tax_rials'], $order->storeItems()->sole()->tax_rials);
        $this->post(route('cart.checkout'), $form)->assertRedirect(route('checkout', $order));
        $this->postJson(route('cart.add', $product), ['quantity' => 2])->assertOk();
        $this->post(route('cart.checkout'), $form)->assertConflict();
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('store_order_items', 1);
        $this->assertDatabaseHas('store_cart_items', ['product_id' => $product->id, 'quantity' => 2]);
    }

    public function test_expired_quote_or_unavailable_file_preserves_cart_and_requires_a_fresh_confirmation(): void
    {
        Storage::fake('private');
        [$product, $file] = $this->makeProduct('quote');
        $cart = $this->actingAs($this->makeUser())->postJson(route('cart.add', $product))->assertOk()->json();
        SiteSetting::write('tax_enabled', '0');
        $this->postJson(route('cart.checkout'), [
            'accept_terms' => '1',
            'checkout_fingerprint' => $cart['checkout_fingerprint'],
        ])->assertUnprocessable()->assertJsonValidationErrors('cart');
        $file->update(['scan_status' => 'quarantined']);
        $this->from(route('cart'))->post(route('cart.checkout'), ['accept_terms' => '1'])
            ->assertRedirect(route('cart'))->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('store_cart_items', 1);
    }

    public function test_scheduled_delivery_backs_off_blocked_files_and_emails_the_correct_receipt_once(): void
    {
        Storage::fake('private');
        Mail::fake();
        SiteSetting::write('mail_provider', 'log');
        $user = $this->makeUser();
        $user->forceFill(['email' => 'buyer@example.test'])->save();
        [$first, $blocked, $file] = $this->startStorePayment($user, 'offline');
        [$second, $ready] = $this->startStorePayment($user, 'ready');
        $file->update(['scan_status' => 'quarantined']);
        $settlement = app(StoreGatewaySettlement::class);
        $settlement->capture($first, $blocked, $blocked->authority, ['code' => 100, 'ref_id' => '601']);
        $settlement->capture($second, $ready, $ready->authority, ['code' => 101, 'ref_id' => '602']);
        $this->mock(ZarinpalService::class)->shouldNotReceive('verify');
        $this->travel(2)->minutes();
        $this->artisan('store:recover-payments --limit=1')->assertSuccessful();
        $this->assertTrue($blocked->fresh()->store_recovery_at->isFuture());
        $this->assertDatabaseCount('store_library_items', 0);
        Mail::assertNothingSent();

        $this->artisan('store:recover-payments --limit=1')->assertSuccessful();
        $this->assertDatabaseHas('store_library_items', ['order_id' => $second->id]);
        $this->assertNull($ready->fresh()->store_recovery_at);
        app(EmailService::class)->sendOrderPaid($user, $second->fresh());
        Mail::assertSent(StoreReceiptMail::class, 1);
        Mail::assertSent(StoreReceiptMail::class, function ($mail) use ($second, $user) {
            $this->assertSame($second->total_rials, $mail->amountRials);
            $this->assertSame($second->id, $mail->orderId);
            $html = $mail->render();
            $this->assertStringContainsString(route('library'), $html);
            $this->assertStringContainsString(number_format($second->total_rials / 10), $html);
            $this->assertStringNotContainsString('AUTH-ready', $html);

            return $mail->hasTo($user->email);
        });
        $this->assertDatabaseHas('email_logs', ['status' => 'logged', 'idempotency_key' => 'order-paid:'.$second->id.':user:'.$user->id]);
        StoreLibraryItem::sole()->update(['revoked_at' => now()]);
        $file->update(['scan_status' => 'clean']);
        SiteSetting::write('email_order_paid_enabled', '0');
        $this->travel(6)->minutes();
        $this->artisan('store:recover-payments')->assertSuccessful();
        $this->artisan('store:recover-payments')->assertSuccessful();
        $this->assertDatabaseCount('store_library_items', 2);
        $this->assertNotNull(StoreLibraryItem::where('order_id', $second->id)->firstOrFail()->revoked_at);
        $this->assertSame('delivered', data_get($blocked->fresh()->gateway_response, 'store_delivery.status'));
        Mail::assertSent(StoreReceiptMail::class, 1);
    }

    public function test_only_an_abandoned_attempt_without_an_issued_authority_can_be_released_by_the_scheduler(): void
    {
        Storage::fake('private');
        $buyer = $this->makeUser();
        [$order, $stale] = $this->startStorePayment($buyer, 'abandoned');
        $stale->update(['status' => 'initiating', 'authority' => null, 'transaction_id' => null, 'store_recovery_at' => now()->addMinutes(5)]);
        [$other, $issued] = $this->startStorePayment($buyer, 'issued');
        $issued->update(['store_recovery_at' => now()]);
        $this->artisan('store:recover-payments')->assertSuccessful();
        $this->assertSame('initiating', $stale->fresh()->status);
        $this->travel(6)->minutes();
        $this->artisan('store:recover-payments')->assertSuccessful();
        $this->assertSame('failed', $stale->fresh()->status);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame('pending', $issued->fresh()->status);
        $this->assertSame('gateway_pending', $other->fresh()->status);
        $this->assertDatabaseCount('store_library_items', 0);
    }

    public function test_legacy_authority_is_preserved_and_an_active_attempt_blocks_a_second_payment(): void
    {
        Storage::fake('private');
        [$order, $attempt] = $this->startStorePayment($this->makeUser(), 'legacy');
        $attempt->update(['authority' => null]);
        $order->update(['status' => 'pending']);
        $gateway = $this->mock(ZarinpalService::class);
        $gateway->shouldReceive('enabled')->andReturn(true);
        $gateway->shouldNotReceive('request');
        $gateway->shouldReceive('verify')->once()->andReturn(['code' => 101, 'ref_id' => '700']);
        $this->post(route('checkout.zarinpal', $order), ['accept_terms' => '1'])->assertSessionHasErrors('payment');
        $this->post(route('checkout.wallet', $order), ['accept_terms' => '1'])->assertSessionHasErrors('payment');
        $this->get('/checkout/zarinpal/callback?Authority=AUTH-legacy&Status=OK')->assertRedirect(route('library'));
        $this->assertSame('AUTH-legacy', $attempt->fresh()->authority);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('store_library_items', 1);
    }

    public function test_missing_free_file_preserves_the_cart_and_retry_grants_only_once(): void
    {
        Storage::fake('private');
        $buyer = $this->makeUser();
        [$product, $file] = $this->makeProduct('free-storage');
        $product->update(['price_rials' => 0]);
        $this->actingAs($buyer)->postJson(route('cart.add', $product))->assertOk();
        $form = ['accept_terms' => '1', 'idempotency_key' => 'free-storage'];
        Storage::disk('private')->delete($file->path);
        $this->postJson(route('cart.checkout'), $form)->assertUnprocessable()->assertJsonValidationErrors('cart');
        $this->assertDatabaseCount('store_cart_items', 1);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('store_library_items', 0);

        Storage::disk('private')->put($file->path, 'version-one');
        $this->post(route('cart.checkout'), $form)->assertRedirect(route('library'));
        Storage::disk('private')->delete($file->path);
        $this->post(route('cart.checkout'), $form)->assertRedirect(route('library'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('store_library_items', 1);
    }

    public function test_missing_or_changed_bytes_prevent_both_charge_paths_and_preserve_the_balance(): void
    {
        Storage::fake('private');
        $buyer = $this->makeUser();
        $wallet = Wallet::create(['user_id' => $buyer->id, 'balance_rials' => 100000]);
        [$order, $file] = $this->createStoreOrder($buyer, 'damaged-file');
        $gateway = $this->mock(ZarinpalService::class);
        $gateway->shouldReceive('enabled')->andReturnTrue();
        $gateway->shouldNotReceive('request');

        foreach ([null, 'version-two', 'short'] as $bytes) {
            if ($bytes === null) {
                Storage::disk('private')->delete($file->path);
            } else {
                Storage::disk('private')->put($file->path, $bytes);
            }
            $this->post(route('checkout.wallet', $order), ['accept_terms' => '1'])->assertSessionHasErrors('payment');
            $this->post(route('checkout.zarinpal', $order), ['accept_terms' => '1'])->assertSessionHasErrors('payment');
            $this->assertSame('pending', $order->fresh()->status);
            $this->assertSame(100000, $wallet->fresh()->balance_rials);
            $this->assertDatabaseCount('wallet_transactions', 0);
            $this->assertDatabaseCount('payments', 0);
            $this->assertDatabaseCount('store_library_items', 0);
        }
    }

    public function test_remote_availability_is_checked_outside_locks_and_file_replacement_aborts_the_debit(): void
    {
        Storage::fake('private');
        $buyer = $this->makeUser();
        $wallet = Wallet::create(['user_id' => $buyer->id, 'balance_rials' => 100000]);
        [$order, $file] = $this->createStoreOrder($buyer, 'storage-race');
        $file->update(['disk' => 'storage_volume:41']);
        $level = DB::transactionLevel();
        $storage = $this->mock(StorageManager::class);
        $storage->shouldReceive('exists')->once()->with($file->disk, $file->path)
            ->andReturnUsing(function () use ($file, $level) {
                $this->assertSame($level, DB::transactionLevel());
                $file->update(['path' => 'products/replacement.pdf']);

                return true;
            });
        $storage->shouldReceive('size')->with($file->disk, $file->path)->andReturn(11);
        $this->post(route('checkout.wallet', $order), ['accept_terms' => '1'])->assertSessionHasErrors('payment');
        $this->assertSame(100000, $wallet->fresh()->balance_rials);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('store_library_items', 0);
    }

    public function test_captured_order_waits_for_physical_restoration_and_recovers_without_charging_again(): void
    {
        Storage::fake('private');
        $buyer = $this->makeUser();
        [$order, $payment, $file] = $this->startStorePayment($buyer, 'lost-file');
        Storage::disk('private')->delete($file->path);
        $this->mock(ZarinpalService::class)->shouldReceive('verify')->once()
            ->andReturn(['code' => 100, 'ref_id' => '401']);
        $this->mock(EmailService::class)->shouldReceive('sendOrderPaid')->once();
        $this->get('/checkout/zarinpal/callback?Authority=AUTH-lost-file&Status=OK')
            ->assertRedirect(route('checkout', $order))->assertSessionHasErrors('payment');
        $this->assertTrue($order->fresh()->isPaid());
        $this->assertSame('pending', data_get($payment->fresh()->gateway_response, 'store_delivery.status'));
        $this->assertDatabaseCount('store_library_items', 0);
        Storage::disk('private')->put($file->path, 'version-one');
        $this->travel(2)->minutes();
        $this->artisan('store:recover-payments')->assertSuccessful();
        $this->assertSame('delivered', data_get($payment->fresh()->gateway_response, 'store_delivery.status'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame($file->id, StoreLibraryItem::sole()->product_file_id);
    }

    public function test_unavailable_goods_cannot_start_a_new_gateway_charge(): void
    {
        Storage::fake('private');
        [$order, $file] = $this->createStoreOrder($this->makeUser(), 'offline-before-payment');
        $file->update(['scan_status' => 'quarantined']);
        $gateway = $this->mock(ZarinpalService::class);
        $gateway->shouldReceive('enabled')->andReturn(true);
        $gateway->shouldNotReceive('request');
        $this->post(route('checkout.zarinpal', $order), ['accept_terms' => '1'])->assertSessionHasErrors('payment');
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_store_callback_resolves_the_buyers_exact_authority_even_after_another_tab_or_new_login(): void
    {
        Storage::fake('private');
        $buyer = $this->makeUser();
        [$first, $payment] = $this->startStorePayment($buyer, 'first');
        [$second, $other] = $this->startStorePayment($buyer, 'second');
        $gateway = $this->mock(ZarinpalService::class);
        $gateway->shouldReceive('verify')->once()->with($payment->authority, $first->total_rials)
            ->andReturn(['code' => 100, 'ref_id' => '301']);
        $gateway->shouldReceive('verify')->once()->with($other->authority, $second->total_rials)
            ->andReturn(['code' => 101, 'ref_id' => '302']);
        $this->mock(EmailService::class)->shouldReceive('sendOrderPaid')->twice();

        $this->withSession(['zarinpal_order_id' => $second->id, 'zarinpal_authority' => $other->authority])
            ->get('/checkout/zarinpal/callback?Authority=AUTH-first&Status=OK')
            ->assertRedirect(route('library'));
        $this->assertTrue($first->fresh()->isPaid());
        $this->assertSame('gateway_pending', $second->fresh()->status);

        $this->flushSession();
        $this->actingAs($buyer)->get('/checkout/zarinpal/callback?Authority=AUTH-second&Status=OK')
            ->assertRedirect(route('library'));
        $this->get('/checkout/zarinpal/callback?Authority=AUTH-first&Status=OK')->assertRedirect(route('library'));
        $this->assertTrue($second->fresh()->isPaid());
        $this->assertDatabaseCount('store_library_items', 2);
    }

    public function test_store_callback_requires_an_explicit_authority_owned_by_the_current_buyer_and_store_order(): void
    {
        Storage::fake('private');
        $buyer = $this->makeUser();
        [$order, $payment] = $this->startStorePayment($buyer, 'owner');
        $this->mock(ZarinpalService::class)->shouldNotReceive('verify');
        $this->withSession(['zarinpal_order_id' => $order->id, 'zarinpal_authority' => $payment->authority])
            ->get('/checkout/zarinpal/callback?Status=OK')->assertSessionHasErrors('payment');
        $this->actingAs($this->makeUser('09123456787'))
            ->get('/checkout/zarinpal/callback?Authority=AUTH-owner&Status=OK')->assertSessionHasErrors('payment');
        $this->post('/checkout/'.$order->id.'/zarinpal/recheck')->assertNotFound();

        $order->update(['pricing_snapshot' => ['kind' => 'wallet_topup']]);
        $this->actingAs($buyer)->get('/checkout/zarinpal/callback?Authority=AUTH-owner&Status=OK')
            ->assertSessionHasErrors('payment');
        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertDatabaseCount('store_library_items', 0);
    }

    public function test_unconfirmed_gateway_return_offers_recheck_without_second_charge_or_unverified_release(): void
    {
        Storage::fake('private');
        $buyer = $this->makeUser();
        [$order, $payment] = $this->startStorePayment($buyer, 'retry');
        $gateway = $this->mock(ZarinpalService::class);
        $gateway->shouldReceive('verify')->twice()->with($payment->authority, $order->total_rials)
            ->andReturn(['code' => 0, 'ref_id' => null], ['code' => 101, 'ref_id' => '310']);
        $gateway->shouldNotReceive('request');
        $this->mock(EmailService::class)->shouldReceive('sendOrderPaid')->once();
        $this->get('/checkout/zarinpal/callback?Authority=AUTH-retry&Status=NOK')->assertSessionHasErrors('payment');
        $recheck = '/checkout/'.$order->id.'/zarinpal/recheck';
        $this->get(route('checkout', $order))->assertOk()->assertSee($recheck, false)
            ->assertDontSee(route('checkout.wallet', $order), false);
        $this->post($recheck)->assertSessionHasErrors('payment');
        $this->assertSame('gateway_pending', $order->fresh()->status);
        $this->assertSame('pending', $payment->fresh()->status);
        $this->post($recheck)->assertRedirect(route('library'));
        $this->get(route('checkout', $order))->assertOk()->assertDontSee(route('checkout.wallet', $order), false);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('store_library_items', 1);
    }

    public function test_captured_payment_survives_unavailable_delivery_and_can_be_fulfilled_exactly_once_after_recovery(): void
    {
        Storage::fake('private');
        $buyer = $this->makeUser();
        [$order, $payment, $file] = $this->startStorePayment($buyer, 'recovery');
        $file->update(['scan_status' => 'quarantined']);
        $this->mock(ZarinpalService::class)->shouldReceive('verify')->once()
            ->with($payment->authority, $order->total_rials)->andReturn(['code' => 100, 'ref_id' => '308']);
        $this->mock(EmailService::class)->shouldReceive('sendOrderPaid')->once();
        $this->get('/checkout/zarinpal/callback?Authority=AUTH-recovery&Status=OK')->assertRedirect(route('checkout', $order));
        $this->assertTrue($order->fresh()->isPaid());
        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame('pending', data_get($payment->fresh()->gateway_response, 'store_delivery.status'));
        $this->assertDatabaseCount('store_library_items', 0);
        $this->get(route('checkout', $order))->assertOk()->assertSee('پیگیری تحویل')->assertDontSee('پرداخت با کیف پول');
        $this->get(route('library'))->assertOk()->assertSee(route('checkout', $order), false);

        $file->update(['scan_status' => 'clean']);
        $this->post('/checkout/'.$order->id.'/zarinpal/recheck')->assertRedirect(route('library'));
        $this->get('/checkout/zarinpal/callback?Authority=AUTH-recovery&Status=OK')->assertRedirect(route('library'));
        $this->assertSame('delivered', data_get($payment->fresh()->gateway_response, 'store_delivery.status'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('store_library_items', 1);
        $this->assertSame($file->id, StoreLibraryItem::sole()->product_file_id);
    }

    public function test_zarinpal_callback_grants_the_exact_file_selected_at_checkout(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        [$product, $purchasedFile] = $this->makeProduct();

        DB::table('farast_workflows')->insert([
            'user_id' => $user->id,
            'name' => 'پیگیری خرید فایل دیجیتال',
            'enabled' => true,
            'trigger_type' => 'order.paid',
            'steps' => json_encode([
                ['action' => 'create_follow_up', 'title' => 'پیگیری خرید فایل', 'priority' => 'normal'],
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson('/cart/products/'.$product->id, ['quantity' => 1])
            ->assertOk();

        $this->post('/cart/checkout', ['accept_terms' => '1'])->assertRedirect();

        $order = Order::query()->latest('id')->firstOrFail();
        $item = StoreOrderItem::query()->where('order_id', $order->id)->firstOrFail();

        $this->assertSame($purchasedFile->id, (int) ($item->product_snapshot['file_id'] ?? 0));
        $this->assertSame($purchasedFile->sha256, $item->product_snapshot['file_sha256'] ?? null);

        $purchasedFile->update(['is_primary' => false]);
        Storage::disk('private')->put('products/'.$product->slug.'-v2.pdf', 'version-two');
        StoreProductFile::create([
            'product_id' => $product->id,
            'version' => '2.0',
            'disk' => 'private',
            'path' => 'products/'.$product->slug.'-v2.pdf',
            'original_name' => 'product-v2.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 11,
            'sha256' => hash('sha256', 'version-two'),
            'is_primary' => true,
            'is_active' => true,
        ]);

        Payment::create([
            'order_id' => $order->id,
            'gateway' => 'zarinpal',
            'authority' => 'AUTH-SNAPSHOT',
            'transaction_id' => 'AUTH-SNAPSHOT',
            'amount_rials' => $order->total_rials,
            'status' => 'pending',
        ]);

        $gateway = Mockery::mock(ZarinpalService::class);
        $gateway->shouldReceive('verify')
            ->once()
            ->with('AUTH-SNAPSHOT', (int) $order->total_rials)
            ->andReturn(['code' => 100, 'ref_id' => '123456']);
        app()->instance(ZarinpalService::class, $gateway);

        $email = Mockery::mock(EmailService::class);
        $email->shouldReceive('sendOrderPaid')->once()->andReturnNull();
        app()->instance(EmailService::class, $email);

        $this->withSession([
            'zarinpal_order_id' => $order->id,
            'zarinpal_authority' => 'AUTH-SNAPSHOT',
        ])->get('/checkout/zarinpal/callback?Authority=AUTH-SNAPSHOT&Status=OK')
            ->assertRedirect(route('library'));

        $libraryItem = StoreLibraryItem::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame($purchasedFile->id, $libraryItem->product_file_id);

        $eventKey = 'order:'.$order->id.':order.paid';
        $this->assertDatabaseHas('farast_workflow_events', [
            'event_type' => 'order.paid',
            'idempotency_key' => $eventKey,
            'user_id' => $user->id,
            'status' => 'pending',
        ]);
        $this->assertSame(1, app(\App\Services\WorkflowEngine::class)->retryFailedEvents());
        $this->assertDatabaseHas('crm_follow_up_tasks', [
            'customer_id' => $user->id,
            'created_by' => $user->id,
            'title' => 'پیگیری خرید فایل',
        ]);

        // A repeated gateway callback must be idempotent and must not send a second receipt.
        $this->withSession([
            'zarinpal_order_id' => $order->id,
            'zarinpal_authority' => 'AUTH-SNAPSHOT',
        ])->get('/checkout/zarinpal/callback?Authority=AUTH-SNAPSHOT&Status=OK')
            ->assertRedirect(route('library'));

        $this->assertSame(1, DB::table('farast_workflow_events')->where('idempotency_key', $eventKey)->count());
        $this->assertSame(1, DB::table('crm_follow_up_tasks')
            ->where('customer_id', $user->id)
            ->where('title', 'پیگیری خرید فایل')
            ->count());
    }


    public function test_wallet_payment_uses_the_exact_checkout_price_and_file_snapshot(): void
    {
        Storage::fake('private');
        $user = $this->makeUser('09123456788');
        [$product, $purchasedFile] = $this->makeProduct('wallet-price-snapshot');

        $this->actingAs($user)
            ->postJson('/cart/products/'.$product->id, ['quantity' => 1])
            ->assertOk();

        $this->post('/cart/checkout', ['accept_terms' => '1'])->assertRedirect();
        $order = Order::query()->latest('id')->firstOrFail();
        $originalTotal = (int) $order->total_rials;
        $item = StoreOrderItem::query()->where('order_id', $order->id)->firstOrFail();

        // Catalog changes after checkout must not silently change the confirmed order price.
        $product->update(['price_rials' => 250000]);
        $purchasedFile->update(['is_primary' => false]);
        Storage::disk('private')->put('products/wallet-price-snapshot-v2.pdf', 'version-two');
        StoreProductFile::create([
            'product_id' => $product->id,
            'purpose' => 'product_download',
            'scan_status' => 'clean',
            'version' => '2.0',
            'disk' => 'private',
            'path' => 'products/wallet-price-snapshot-v2.pdf',
            'original_name' => 'product-v2.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 11,
            'sha256' => hash('sha256', 'version-two'),
            'is_primary' => true,
            'is_active' => true,
        ]);
        Wallet::create(['user_id' => $user->id, 'balance_rials' => $originalTotal]);

        $email = Mockery::mock(EmailService::class);
        $email->shouldReceive('sendOrderPaid')->once()->andReturnNull();
        app()->instance(EmailService::class, $email);

        $this->post(route('checkout.wallet', $order), ['accept_terms' => '1'])
            ->assertRedirect(route('store'));

        // Replaying the same wallet request must not debit or dispatch a second receipt.
        $this->post(route('checkout.wallet', $order), ['accept_terms' => '1'])
            ->assertRedirect(route('store'));

        $this->assertSame(1, Payment::query()->where('order_id', $order->id)->where('gateway', 'wallet')->count());
        $this->assertDatabaseHas('wallets', [
            'user_id' => $user->id,
            'balance_rials' => 0,
        ]);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'gateway' => 'wallet',
            'amount_rials' => $originalTotal,
            'status' => 'paid',
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'reference_type' => 'store_order',
            'reference_id' => $order->id,
            'amount_rials' => $originalTotal,
        ]);

        $paidOrder = $order->fresh();
        $this->assertSame($originalTotal, (int) $paidOrder->total_rials);
        $this->assertSame((int) $item->unit_price_rials, (int) $item->fresh()->unit_price_rials);
        $libraryItem = StoreLibraryItem::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame($purchasedFile->id, (int) $libraryItem->product_file_id);
    }

    public function test_zarinpal_callback_rejects_an_authority_not_bound_to_the_order(): void
    {
        $user = $this->makeUser();
        $order = Order::create([
            'user_id' => $user->id,
            'document_id' => null,
            'subtotal_rials' => 50000,
            'discount_rials' => 0,
            'tax_rials' => 0,
            'total_rials' => 50000,
            'status' => 'pending',
            'pricing_snapshot' => ['kind' => 'store'],
        ]);

        $gateway = Mockery::mock(ZarinpalService::class);
        $gateway->shouldNotReceive('verify');
        app()->instance(ZarinpalService::class, $gateway);

        $this->actingAs($user)->withSession([
            'zarinpal_order_id' => $order->id,
            'zarinpal_authority' => 'AUTH-FROM-ANOTHER-ORDER',
        ])->get('/checkout/zarinpal/callback?Authority=AUTH-FROM-ANOTHER-ORDER&Status=OK')
            ->assertRedirect(route('checkout', $order))
            ->assertSessionHasErrors('payment');
    }

    public function test_revoking_a_library_item_invalidates_previously_issued_download_links(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('products/revoked.pdf', 'content');

        $user = $this->makeUser();
        [$product, $file] = $this->makeProduct('revoked-product');
        [$libraryItem, $download, $token] = $this->makeDownload($user, $product, $file);
        $libraryItem->update(['revoked_at' => now()]);

        $url = URL::temporarySignedRoute(
            'store.download.stream',
            now()->addMinutes(10),
            ['download' => $download->id, 'token' => $token]
        );

        $this->actingAs($user)->get($url)->assertForbidden();
        $this->assertDatabaseHas('store_downloads', [
            'id' => $download->id,
            'download_count' => 0,
        ]);
    }

    public function test_download_link_cannot_stream_a_file_other_than_its_library_entitlement(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('products/alternate.pdf', 'alternate');

        $user = $this->makeUser();
        [$product, $entitledFile] = $this->makeProduct('mismatch-product');
        $otherFile = StoreProductFile::create([
            'product_id' => $product->id,
            'version' => '2.0',
            'disk' => 'private',
            'path' => 'products/alternate.pdf',
            'original_name' => 'alternate.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 9,
            'sha256' => hash('sha256', 'alternate'),
            'is_primary' => false,
            'is_active' => true,
        ]);

        [$libraryItem, $download, $token] = $this->makeDownload($user, $product, $entitledFile);
        $download->update(['product_file_id' => $otherFile->id]);

        $url = URL::temporarySignedRoute(
            'store.download.stream',
            now()->addMinutes(10),
            ['download' => $download->id, 'token' => $token]
        );

        $this->actingAs($user)->get($url)->assertForbidden();
    }

    public function test_quarantined_files_cannot_be_issued_or_streamed_from_old_links(): void
    {
        Storage::fake('private');
        $user = $this->makeUser('09123456784');
        [$product, $file] = $this->makeProduct('quarantined-product');
        [$libraryItem, $download, $token] = $this->makeDownload($user, $product, $file);

        $file->update(['scan_status' => 'infected']);

        $this->actingAs($user)
            ->get(route('library'))
            ->assertOk()
            ->assertSee('فایل این محصول فعلاً در دسترس نیست.')
            ->assertDontSee('data-library-download="'.$libraryItem->id.'"', false);

        $this->post(route('library.download.issue', $libraryItem))
            ->assertNotFound();

        $url = URL::temporarySignedRoute(
            'store.download.stream',
            now()->addMinutes(10),
            ['download' => $download->id, 'token' => $token]
        );

        $this->get($url)->assertNotFound();
        $this->assertDatabaseHas('store_downloads', [
            'id' => $download->id,
            'download_count' => 0,
        ]);
    }

    public function test_structurally_scanned_files_need_an_audited_manual_override_before_delivery(): void
    {
        Storage::fake('private');
        $user = $this->makeUser('09123456783');
        [$product, $file] = $this->makeProduct('structural-delivery-product');
        [$libraryItem] = $this->makeDownload($user, $product, $file);

        $file->update(['scan_status' => 'structural']);

        // Without the audited manager override, a structurally-scanned file
        // must not be issued even when the product is published.
        $this->actingAs($user)
            ->post(route('library.download.issue', $libraryItem))
            ->assertNotFound();

        $product->update(['metadata' => [
            'publication_workflow' => [
                'manual_structural_scan_override' => true,
                'manual_structural_scan_override_by' => $user->id,
                'manual_structural_scan_override_at' => now()->toISOString(),
                'manual_structural_scan_override_reason' => 'بررسی دستی مدیر و تأیید محتوا',
            ],
        ]]);

        $response = $this->post(route('library.download.issue', $libraryItem))->assertOk();
        $url = $response->json('url');
        $this->assertIsString($url);
        $this->get($url)->assertOk();
    }

    public function test_download_streams_one_verified_copy_outside_locks_with_a_persian_filename(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        [$product, $file] = $this->makeProduct('stream-a');
        $file->update(['original_name' => 'راهنمای مطالعه.pdf']);
        [, $download, $token] = $this->makeDownload($user, $product, $file);
        $url = URL::temporarySignedRoute('store.download.stream', now()->addMinutes(10), compact('download', 'token'));
        $level = DB::transactionLevel();
        $temporary = null;
        $storage = $this->mock(StorageManager::class);
        $storage->shouldReceive('exists')->with('private', $file->path)->andReturnTrue();
        $storage->shouldNotReceive('get');
        $storage->shouldReceive('downloadTo')->once()->with('private', $file->path, Mockery::type('string'))
            ->andReturnUsing(function ($disk, $path, $target) use (&$temporary, $level) {
                $this->assertSame($level, DB::transactionLevel());
                $temporary = $target;
                file_put_contents($target, 'version-one');
            });

        $response = $this->actingAs($user)->get($url)->assertOk()->assertStreamed()
            ->assertHeader('Content-Length', '11')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("filename*=utf-8''".rawurlencode($file->original_name), $response->headers->get('Content-Disposition'));
        $this->assertSame('version-one', $response->streamedContent());
        $this->assertFileDoesNotExist($temporary);
        $this->assertSame(1, $download->fresh()->download_count);
    }

    public function test_a_revocation_during_storage_read_discards_the_copy_without_consuming_a_download(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        [$product, $file] = $this->makeProduct('stream-b');
        [$item, $download, $token] = $this->makeDownload($user, $product, $file);
        $url = URL::temporarySignedRoute('store.download.stream', now()->addMinutes(10), compact('download', 'token'));
        $temporary = null;
        $storage = $this->mock(StorageManager::class);
        $storage->shouldReceive('exists')->andReturnTrue();
        $storage->shouldReceive('downloadTo')->once()->andReturnUsing(function ($disk, $path, $target) use (&$temporary, $item) {
            $temporary = $target;
            file_put_contents($target, 'version-one');
            $item->update(['revoked_at' => now()]);
        });

        $this->actingAs($user)->get($url)->assertForbidden();
        $this->assertFileDoesNotExist($temporary);
        $this->assertSame(0, $download->fresh()->download_count);
    }

    public function test_changed_or_missing_download_does_not_consume_a_use(): void
    {
        Storage::fake('private');
        $user = $this->makeUser();
        [$product, $file] = $this->makeProduct('stream-c');
        [, $download, $token] = $this->makeDownload($user, $product, $file);
        $url = URL::temporarySignedRoute('store.download.stream', now()->addMinutes(10), compact('download', 'token'));
        Storage::disk('private')->put($file->path, 'version-two');
        $this->actingAs($user)->get($url)->assertConflict();
        Storage::disk('private')->delete($file->path);
        $this->get($url)->assertNotFound();
        $this->assertSame(0, $download->fresh()->download_count);
    }

    public function test_download_limit_stops_at_ten_successful_streams(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('products/limited.pdf', 'content');

        $user = $this->makeUser();
        [$product, $file] = $this->makeProduct('limited-product');
        [, $download, $token] = $this->makeDownload($user, $product, $file, 9);

        $url = URL::temporarySignedRoute(
            'store.download.stream',
            now()->addMinutes(10),
            ['download' => $download->id, 'token' => $token]
        );

        $response = $this->actingAs($user)->get($url)->assertOk();
        $this->assertSame('version-one', $response->streamedContent());
        $this->get($url)->assertTooManyRequests();

        $this->assertDatabaseHas('store_downloads', [
            'id' => $download->id,
            'download_count' => 10,
        ]);
    }

    public function test_library_page_shows_download_details_and_accessible_feedback(): void
    {
        $user = $this->makeUser('09123456780');
        [$product, $file] = $this->makeProduct('library-ui-product');
        [$libraryItem] = $this->makeDownload($user, $product, $file);

        $this->actingAs($user)
            ->get(route('library'))
            ->assertOk()
            ->assertSee('libraryDownloadFeedback', false)
            ->assertSee('aria-live="polite"', false)
            ->assertSee('product-v1.pdf')
            ->assertSee('خریداری‌شده')
            ->assertSee('دریافت امن فایل')
            ->assertDontSee('alert(');
    }

    public function test_library_keeps_course_access_separate_from_file_downloads(): void
    {
        $user = $this->makeUser('09123456781');
        [$product, $file] = $this->makeProduct('library-course');
        $product->update(['type' => 'course']);
        $this->makeDownload($user, $product, $file);

        $this->actingAs($user)
            ->get(route('library'))
            ->assertOk()
            ->assertSee('دوره آموزشی')
            ->assertSee('ورود به دوره')
            ->assertSee(route('store.course.learn', $product), false)
            ->assertDontSee('class="store-primary-btn library-download"', false);
    }


    public function test_empty_library_explains_how_to_get_started(): void
    {
        $user = $this->makeUser('09123456782');

        $this->actingAs($user)
            ->get(route('library'))
            ->assertOk()
            ->assertSee('کتابخانه شما هنوز خالی است')
            ->assertSee('کشف محصولات فروشگاه')
            ->assertDontSee('data-library-download=', false);
    }


    public function test_reader_only_purchase_opens_reader_instead_of_download(): void
    {
        $user = $this->makeUser('09123456783');
        [$product, $file] = $this->makeProduct('reader-only-library');
        $product->update(['download_policy' => 'reader_only']);
        $this->makeDownload($user, $product, $file);

        $this->actingAs($user)
            ->get(route('library'))
            ->assertOk()
            ->assertSee('مطالعه در خوانشگر')
            ->assertSee(route('store.reader', $product->slug), false)
            ->assertDontSee('data-library-download=', false);
    }

    public function test_zarinpal_initialization_reserves_order_against_wallet_double_payment(): void
    {
        $user = $this->makeUser('09123456786');
        Storage::fake('private');
        SiteSetting::write('tax_enabled', '0');
        [$order] = $this->createStoreOrder($user, 'reserve');

        $gateway = Mockery::mock(ZarinpalService::class);
        $gateway->shouldReceive('enabled')->once()->andReturn(true);
        $gateway->shouldReceive('request')->once()->andReturn([
            'authority' => 'AUTH-RESERVED-ORDER',
            'url' => 'https://gateway.example.test/pay/AUTH-RESERVED-ORDER',
        ]);
        app()->instance(ZarinpalService::class, $gateway);

        $this->actingAs($user)
            ->post(route('checkout.zarinpal', $order), ['accept_terms' => '1'])
            ->assertRedirect('https://gateway.example.test/pay/AUTH-RESERVED-ORDER');

        $this->assertSame('gateway_pending', $order->fresh()->status);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'gateway' => 'zarinpal',
            'authority' => 'AUTH-RESERVED-ORDER',
            'status' => 'pending',
            'amount_rials' => 50000,
        ]);

        // The wallet path must reject this order while the gateway attempt is active.
        $this->post(route('checkout.wallet', $order), ['accept_terms' => '1'])
            ->assertSessionHasErrors('payment');

        $this->assertSame('gateway_pending', $order->fresh()->status);
        $this->assertSame(0, Payment::query()->where('order_id', $order->id)->where('gateway', 'wallet')->count());
    }

    public function test_failed_zarinpal_initialization_releases_order_reservation(): void
    {
        $user = $this->makeUser('09123456785');
        Storage::fake('private');
        SiteSetting::write('tax_enabled', '0');
        [$order] = $this->createStoreOrder($user, 'release');

        $gateway = Mockery::mock(ZarinpalService::class);
        $gateway->shouldReceive('enabled')->once()->andReturn(true);
        $gateway->shouldReceive('request')->once()->andThrow(new \RuntimeException('gateway unavailable'));
        app()->instance(ZarinpalService::class, $gateway);

        $this->actingAs($user)
            ->post(route('checkout.zarinpal', $order), ['accept_terms' => '1'])
            ->assertSessionHasErrors('payment');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'gateway' => 'zarinpal',
            'status' => 'failed',
        ]);
    }

    public function test_purchased_access_survives_non_revoking_order_status_changes(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('products/completed-order.pdf', 'completed-order-content');

        $user = $this->makeUser('09123456787');
        [$product, $file] = $this->makeProduct('completed-order-access');
        [$libraryItem, $download, $token] = $this->makeDownload($user, $product, $file);
        $libraryItem->order()->update(['status' => 'completed']);

        $this->actingAs($user)
            ->get(route('library'))
            ->assertOk()
            ->assertSee('خریداری‌شده');

        $this->post(route('library.download.issue', $libraryItem))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $url = URL::temporarySignedRoute(
            'store.download.stream',
            now()->addMinutes(10),
            ['download' => $download->id, 'token' => $token]
        );

        $this->get($url)->assertOk();
        $this->assertNull($libraryItem->fresh()->revoked_at);
    }


}
