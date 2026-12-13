<?php

namespace Tests\Feature;

use App\Models\AiProviderAccount;
use App\Models\User;
use App\Services\ProductAiAccountBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ProductAiProviderAccountPoolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Existing Gemini unit/feature coverage opts in explicitly; runtime defaults remain off.
        config(['services.product_ai.gemini_free_local_testing' => true]);
    }

    private function account(array $overrides = []): AiProviderAccount
    {
        $account = new AiProviderAccount();
        $account->fill(array_merge([
            'provider' => 'cloudflare',
            'account_label' => 'Cloudflare test',
            'account_identifier' => '0123456789abcdef0123456789abcdef',
            'quota_group' => 'cf-test-account',
            'models' => ['text' => '@cf/openai/gpt-oss-20b'],
            'capabilities' => ['text'],
            'enabled' => true,
            'free_tier_confirmed' => true,
            'privacy_confirmed' => true,
            'content_training_confirmed' => false,
            'vision_privacy_confirmed' => false,
            'audio_privacy_confirmed' => false,
            'provider_terms_confirmed' => true,
            'zdr_confirmed' => false,
            'requests_per_day' => 10,
            'daily_provider_units_limit' => 10000,
            'max_concurrency' => 2,
            'priority' => 10,
            'last_success_at' => now(),
        ], $overrides));
        $account->api_key = 'test-secret-key-'.$account->account_label;
        $account->save();

        return $account;
    }

    public function test_free_provider_quota_migration_backfills_and_clamps_existing_accounts(): void
    {
        $groq = $this->account([
            'provider' => 'groq',
            'account_label' => 'Legacy Groq audio account',
            'quota_group' => 'groq-legacy-org',
            'capabilities' => ['text', 'audio'],
            'requests_per_minute' => 100,
            'requests_per_day' => 100000,
            'tokens_per_minute' => 1000000,
            'tokens_per_day' => 100000000,
        ]);
        $cloudflare = $this->account([
            'account_label' => 'Legacy Cloudflare account',
            'daily_provider_units_limit' => null,
        ]);

        $migration = require database_path('migrations/2026_12_12_000005_enforce_free_ai_provider_quota_ceilings.php');
        $migration->up();

        $groq->refresh();
        $cloudflare->refresh();
        $this->assertSame(20, $groq->requests_per_minute);
        $this->assertSame(900, $groq->requests_per_day);
        $this->assertSame(8000, $groq->tokens_per_minute);
        $this->assertSame(180000, $groq->tokens_per_day);
        $this->assertSame(10000, $cloudflare->daily_provider_units_limit);
    }


    public function test_provider_key_is_encrypted_and_never_mass_exposed(): void
    {
        $account = $this->account();

        $this->assertNotSame('test-secret-key-Cloudflare test', $account->credentials);
        $this->assertSame('test-secret-key-Cloudflare test', $account->getApiKey());
        $this->assertArrayNotHasKey('credentials', $account->toArray());
        $this->assertArrayNotHasKey('api_key', $account->toArray());
    }

    public function test_group_token_per_minute_limit_includes_reserved_tokens(): void
    {
        $this->account([
            'account_label' => 'Minute quota account',
            'tokens_per_minute' => 1000,
            'max_concurrency' => 3,
        ]);

        $broker = app(ProductAiAccountBroker::class);
        $broker->lease('text', 800);

        try {
            $broker->lease('text', 300);
            $this->fail('A new reservation must not exceed the shared per-minute token limit.');
        } catch (RuntimeException $exception) {
            $this->assertSame('no_eligible_ai_provider_capacity', $exception->getMessage());
        }
    }

    public function test_multiple_keys_in_one_quota_group_share_one_daily_request_limit(): void
    {
        $first = $this->account(['account_label' => 'Key one', 'quota_group' => 'shared-billing-account', 'requests_per_day' => 1]);
        $this->account(['account_label' => 'Key two', 'quota_group' => 'shared-billing-account', 'requests_per_day' => 1]);

        $lease = app(ProductAiAccountBroker::class)->lease('text', 100);
        $this->assertSame($first->id, $lease['account_id']);
        $this->assertSame('test-secret-key-Key one', $lease['api_key']);

        try {
            app(ProductAiAccountBroker::class)->lease('text', 100);
            $this->fail('A second API key must not multiply the same account quota.');
        } catch (RuntimeException $exception) {
            $this->assertSame('no_eligible_ai_provider_capacity', $exception->getMessage());
        }
    }

    public function test_broker_fails_over_to_another_key_in_the_same_quota_group_when_one_credential_is_corrupt(): void
    {
        $first = $this->account([
            'account_label' => 'Corrupt key',
            'quota_group' => 'shared-provider-organization',
            'priority' => 1,
        ]);
        $second = $this->account([
            'account_label' => 'Healthy key',
            'quota_group' => 'shared-provider-organization',
            'priority' => 2,
        ]);
        $first->forceFill(['credentials' => 'not-encrypted'])->save();

        $lease = app(ProductAiAccountBroker::class)->lease('text', 100);

        $this->assertSame($second->id, $lease['account_id']);
        $this->assertSame('test-secret-key-Healthy key', $lease['api_key']);
        $this->assertFalse($first->fresh()->enabled);
    }

    public function test_keys_in_one_group_are_load_balanced_without_multiplying_quota(): void
    {
        $first = $this->account(['account_label' => 'Round robin one', 'quota_group' => 'same-billing-group', 'requests_per_day' => 10]);
        $second = $this->account(['account_label' => 'Round robin two', 'quota_group' => 'same-billing-group', 'requests_per_day' => 10]);

        $broker = app(ProductAiAccountBroker::class);
        $one = $broker->lease('text', 100);
        $two = $broker->lease('text', 100);

        $this->assertSame($first->id, $one['account_id']);
        $this->assertSame($second->id, $two['account_id']);
    }

    public function test_cloudflare_free_neuron_budget_is_reserved_before_concurrent_requests(): void
    {
        $this->account([
            'requests_per_day' => 10,
            'tokens_per_day' => 1000000,
            'daily_provider_units_limit' => 10000,
            'max_concurrency' => 10,
        ]);
        $broker = app(ProductAiAccountBroker::class);

        $lease = $broker->lease('text', 200000);
        $this->assertGreaterThan(0, $lease['estimated_provider_units']);
        $this->assertSame('neurons', $lease['provider_unit_type']);

        try {
            $broker->lease('text', 200000);
            $this->fail('A second request must not reserve more than the remaining Cloudflare Free Neurons.');
        } catch (RuntimeException $exception) {
            $this->assertSame('no_eligible_ai_provider_capacity', $exception->getMessage());
        }
    }

    public function test_cloudflare_free_cap_cannot_be_raised_by_account_configuration(): void
    {
        $this->account([
            'requests_per_day' => 100,
            'tokens_per_day' => 1000000,
            'daily_provider_units_limit' => 50000,
            'max_concurrency' => 10,
        ]);
        $broker = app(ProductAiAccountBroker::class);

        $lease = $broker->lease('text', 200000);
        $this->assertGreaterThan(5000, $lease['estimated_provider_units']);

        try {
            $broker->lease('text', 200000);
            $this->fail('The account must stop at the free daily allocation even if its custom limit is higher.');
        } catch (RuntimeException $exception) {
            $this->assertSame('no_eligible_ai_provider_capacity', $exception->getMessage());
        }
    }

    public function test_readiness_becomes_false_when_shared_daily_quota_is_exhausted(): void
    {
        $this->account(['requests_per_day' => 1]);
        $broker = app(ProductAiAccountBroker::class);
        $broker->lease('text', 100);

        $this->assertFalse($broker->readinessSummary()['ready_for_text']);
    }

    public function test_cloudflare_daily_quota_exhaustion_cools_group_without_disabling_key(): void
    {
        $account = $this->account();
        $broker = app(ProductAiAccountBroker::class);
        $lease = $broker->lease('text', 100);

        $broker->report($lease['request_id'], [
            'success' => false,
            'http_status' => 400,
            'retry_after_seconds' => 86400,
            'error_code' => 'provider_quota_exhausted',
            'rate_limits' => ['reset_seconds' => 86400],
        ]);

        $fresh = $account->fresh();
        $this->assertTrue($fresh->enabled);
        $this->assertNotNull($fresh->last_success_at);
        $this->assertTrue($fresh->cooldown_until?->isFuture());
        $this->assertFalse($fresh->isEligibleFor('text'));
    }

    public function test_invalid_provider_credentials_are_disabled_after_report(): void
    {
        $account = $this->account();
        $broker = app(ProductAiAccountBroker::class);
        $lease = $broker->lease('text', 100);

        $broker->report($lease['request_id'], ['success' => false, 'http_status' => 401]);

        $this->assertFalse($account->fresh()->enabled);
        $this->assertFalse($account->fresh()->isEligibleFor('text'));
    }

    public function test_rate_limit_cools_down_all_keys_and_never_switches_to_a_second_free_account_group(): void
    {
        $first = $this->account(['account_label' => 'Key one', 'quota_group' => 'same-account']);
        $second = $this->account(['account_label' => 'Key two', 'quota_group' => 'same-account']);
        $other = $this->account(['account_label' => 'Separate account', 'quota_group' => 'separate-account', 'priority' => 20]);

        $broker = app(ProductAiAccountBroker::class);
        $lease = $broker->lease('text', 100);
        $broker->report($lease['request_id'], ['success' => false, 'http_status' => 429, 'retry_after_seconds' => 120]);

        $this->assertTrue($first->fresh()->cooldown_until?->isFuture());
        $this->assertTrue($second->fresh()->cooldown_until?->isFuture());

        try {
            $broker->lease('text', 100);
            $this->fail('A second free account group must not be used to multiply the provider quota.');
        } catch (RuntimeException $exception) {
            $this->assertSame('no_eligible_ai_provider_capacity', $exception->getMessage());
        }
        $this->assertNull($other->fresh()->last_used_at);
    }

    public function test_groq_requires_account_zdr_and_media_requires_explicit_privacy_confirmation(): void
    {
        $groq = $this->account([
            'provider' => 'groq',
            'account_identifier' => null,
            'quota_group' => 'groq-test',
            'models' => ['text' => 'openai/gpt-oss-20b', 'vision' => 'qwen/qwen3.8-27b', 'audio' => 'whisper-large-v3-turbo'],
            'capabilities' => ['text', 'vision', 'audio'],
            'vision_privacy_confirmed' => false,
            'zdr_confirmed' => false,
        ]);

        $this->assertFalse($groq->isEligibleFor('text'));
        $groq->zdr_confirmed = true;
        $groq->audio_privacy_confirmed = false;
        $groq->save();
        $this->assertTrue($groq->isEligibleFor('text'));
        $this->assertFalse($groq->isEligibleFor('audio'));
        $this->assertFalse($groq->isEligibleFor('vision'));
        $groq->audio_privacy_confirmed = true;
        $groq->vision_privacy_confirmed = true;
        $groq->save();
        $this->assertTrue($groq->isEligibleFor('audio'));
        $this->assertTrue($groq->isEligibleFor('vision'));
    }

    public function test_gemini_free_requires_explicit_data_training_consent(): void
    {
        $gemini = $this->account([
            'provider' => 'gemini',
            'account_identifier' => null,
            'quota_group' => 'gemini-free',
            'models' => ['text' => 'gemini-3.8-flash'],
            'content_training_confirmed' => false,
        ]);

        $this->assertFalse($gemini->isEligibleFor('text', 'file_analysis'));
        $this->assertFalse($gemini->isEligibleFor('text', 'product_metadata'));
        $gemini->content_training_confirmed = true;
        $gemini->save();
        $this->assertFalse($gemini->isEligibleFor('text', 'file_analysis'));
        $this->assertTrue($gemini->isEligibleFor('text', 'product_metadata'));
    }

    public function test_gemini_free_requires_explicit_local_testing_opt_in(): void
    {
        config(['services.product_ai.gemini_free_local_testing' => false]);
        $gemini = $this->account([
            'provider' => 'gemini',
            'account_identifier' => null,
            'quota_group' => 'gemini-project',
            'models' => ['text' => 'gemini-3.8-flash'],
            'capabilities' => ['text'],
            'content_training_confirmed' => true,
        ]);

        $this->assertFalse($gemini->isEligibleFor('text', 'product_metadata'));
    }

    public function test_gemini_free_is_not_eligible_outside_local_or_testing_environments(): void
    {
        $gemini = $this->account([
            'provider' => 'gemini',
            'account_identifier' => null,
            'quota_group' => 'gemini-project',
            'models' => ['text' => 'gemini-3.8-flash'],
            'capabilities' => ['text'],
            'content_training_confirmed' => true,
        ]);

        config(['app.env' => 'production']);

        $this->assertFalse($gemini->isEligibleFor('text', 'product_metadata'));
    }

    public function test_admin_cannot_add_gemini_free_in_a_public_production_environment(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        config(['app.env' => 'production']);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.store'), [
                'provider' => 'gemini',
                'account_label' => 'Gemini production attempt',
                'quota_group' => 'gemini-production-project',
                'api_key' => 'gemini-test-key',
                'capabilities' => ['text'],
                'free_tier_confirmed' => '1',
                'provider_terms_confirmed' => '1',
                'privacy_confirmed' => '1',
                'content_training_confirmed' => '1',
                'max_concurrency' => 1,
                'priority' => 100,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('provider');

        $this->assertSame(0, AiProviderAccount::query()->where('provider', 'gemini')->count());
    }

    public function test_admin_cannot_probe_or_enable_gemini_free_in_production(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $gemini = $this->account([
            'provider' => 'gemini',
            'account_identifier' => null,
            'quota_group' => 'gemini-project',
            'models' => ['text' => 'gemini-3.8-flash'],
            'capabilities' => ['text'],
            'content_training_confirmed' => true,
            'enabled' => false,
        ]);
        config(['app.env' => 'production']);
        Http::fake();

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.test', $gemini))
            ->assertRedirect()
            ->assertSessionHasErrors('provider_test');

        $this->actingAs($admin)
            ->patch(route('admin.product-ai-providers.toggle', $gemini))
            ->assertRedirect()
            ->assertSessionHasErrors('provider_account');

        Http::assertNothingSent();
        $this->assertFalse($gemini->fresh()->enabled);
    }

    public function test_gemini_is_only_leased_for_product_metadata_not_file_analysis(): void
    {
        $this->account([
            'provider' => 'gemini',
            'account_identifier' => null,
            'quota_group' => 'gemini-project',
            'models' => ['text' => 'gemini-3.8-flash'],
            'content_training_confirmed' => true,
        ]);
        $broker = app(ProductAiAccountBroker::class);

        try {
            $broker->lease('text', 100, 0, 'file_analysis');
            $this->fail('Gemini must never receive extracted file text.');
        } catch (RuntimeException $exception) {
            $this->assertSame('no_eligible_ai_provider_capacity', $exception->getMessage());
        }

        $lease = $broker->lease('text', 100, 0, 'product_metadata');
        $this->assertSame('gemini', $lease['provider']);
        $this->assertSame('product_metadata', $lease['purpose']);

        try {
            $broker->lease('text', 100, 0, 'product_metadata_with_file_knowledge');
            $this->fail('Gemini Free must not receive file-derived knowledge, even as a compact summary.');
        } catch (RuntimeException $exception) {
            $this->assertSame('no_eligible_ai_provider_capacity', $exception->getMessage());
        }
    }

    public function test_image_and_audio_privacy_approvals_are_independent(): void
    {
        $account = $this->account([
            'account_label' => 'Separate media consent',
            'capabilities' => ['vision', 'audio'],
            'models' => ['vision' => '@cf/moondream/moondream3.1-9B-A2B', 'audio' => '@cf/openai/whisper-large-v3-turbo'],
            'vision_privacy_confirmed' => false,
            'audio_privacy_confirmed' => true,
        ]);

        $this->assertFalse($account->isEligibleFor('vision'));
        $this->assertTrue($account->isEligibleFor('audio'));

        $account->vision_privacy_confirmed = true;
        $account->audio_privacy_confirmed = false;
        $account->save();

        $this->assertTrue($account->isEligibleFor('vision'));
        $this->assertFalse($account->isEligibleFor('audio'));
    }

    public function test_provider_filter_shows_only_accounts_for_the_selected_engine(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->account(['account_label' => 'Cloudflare only account']);
        $this->account([
            'provider' => 'groq',
            'account_label' => 'Groq organization account',
            'quota_group' => 'groq-shared-organization',
            'models' => ['text' => 'openai/gpt-oss-20b'],
            'capabilities' => ['text'],
            'account_identifier' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.product-ai-providers.index', ['provider' => 'groq']))
            ->assertOk()
            ->assertSee('Groq organization account')
            ->assertDontSee('Cloudflare only account');
    }

    public function test_admin_can_add_multiple_keys_for_the_same_cloudflare_account_group(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->account([
            'account_label' => 'First Cloudflare key',
            'quota_group' => 'cloudflare-0123456789abcdef0123456789abcdef',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.store'), [
                'provider' => 'cloudflare',
                'account_label' => 'Second Cloudflare key',
                'account_identifier' => '0123456789abcdef0123456789abcdef',
                'api_key' => 'second-key-same-cloudflare-account',
                'capabilities' => ['text'],
                'free_tier_confirmed' => '1',
                'provider_terms_confirmed' => '1',
                'privacy_confirmed' => '1',
                'max_concurrency' => 1,
                'priority' => 100,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(2, AiProviderAccount::query()->where('provider', 'cloudflare')->count());
        $this->assertSame(
            1,
            AiProviderAccount::query()->where('provider', 'cloudflare')->distinct('quota_group')->count('quota_group')
        );
    }

    public function test_admin_cannot_add_a_second_free_quota_group_for_the_same_provider(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->account(['account_label' => 'First Cloudflare account', 'quota_group' => 'cloudflare-0123456789abcdef0123456789abcdef']);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.store'), [
                'provider' => 'cloudflare',
                'account_label' => 'Second Cloudflare account',
                'account_identifier' => 'fedcba9876543210fedcba9876543210',
                'api_key' => 'second-cloudflare-test-key',
                'capabilities' => ['text'],
                'free_tier_confirmed' => '1',
                'provider_terms_confirmed' => '1',
                'privacy_confirmed' => '1',
                'max_concurrency' => 1,
                'priority' => 100,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('quota_group');

        $this->assertSame(1, AiProviderAccount::query()->where('provider', 'cloudflare')->count());
    }

    public function test_soft_deleted_provider_account_cannot_be_replaced_with_a_different_quota_group(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $old = $this->account([
            'account_label' => 'Retired Cloudflare account',
            'quota_group' => 'cloudflare-0123456789abcdef0123456789abcdef',
        ]);
        $old->delete();

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.store'), [
                'provider' => 'cloudflare',
                'account_label' => 'Replacement Cloudflare account',
                'account_identifier' => 'fedcba9876543210fedcba9876543210',
                'api_key' => 'replacement-cloudflare-test-key',
                'capabilities' => ['text'],
                'free_tier_confirmed' => '1',
                'provider_terms_confirmed' => '1',
                'privacy_confirmed' => '1',
                'max_concurrency' => 1,
                'priority' => 100,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('quota_group');

        $this->assertSame(0, AiProviderAccount::query()->where('provider', 'cloudflare')->count());
        $this->assertSame(1, AiProviderAccount::withTrashed()->where('provider', 'cloudflare')->count());
    }

    public function test_admin_cannot_change_the_provider_of_an_existing_account(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account();

        $this->actingAs($admin)
            ->put(route('admin.product-ai-providers.update', $account), [
                'provider' => 'groq',
                'account_label' => $account->account_label,
                'quota_group' => 'groq-organization',
                'capabilities' => ['text'],
                'free_tier_confirmed' => '1',
                'provider_terms_confirmed' => '1',
                'privacy_confirmed' => '1',
                'zdr_confirmed' => '1',
                'max_concurrency' => 1,
                'priority' => 10,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('provider');

        $this->assertSame('cloudflare', $account->fresh()->provider);
        $this->assertSame('cf-test-account', $account->fresh()->quota_group);
    }

    public function test_admin_cannot_change_a_quota_group_after_usage_has_been_recorded(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account();
        app(ProductAiAccountBroker::class)->lease('text', 100);

        $this->actingAs($admin)
            ->put(route('admin.product-ai-providers.update', $account), [
                'provider' => 'cloudflare',
                'account_label' => $account->account_label,
                'account_identifier' => 'fedcba9876543210fedcba9876543210',
                'capabilities' => ['text'],
                'free_tier_confirmed' => '1',
                'provider_terms_confirmed' => '1',
                'privacy_confirmed' => '1',
                'max_concurrency' => 2,
                'priority' => 10,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('quota_group');

        $this->assertSame('0123456789abcdef0123456789abcdef', $account->fresh()->account_identifier);
        $this->assertSame('cf-test-account', $account->fresh()->quota_group);
        $this->assertSame(1, DB::table('ai_provider_usage_events')->count());
    }

    public function test_unknown_duration_audio_lease_skips_cloudflare_and_uses_zdr_groq(): void
    {
        $cloudflare = $this->account([
            'provider' => 'cloudflare',
            'capabilities' => ['audio'],
            'models' => ['audio' => '@cf/openai/whisper-large-v3-turbo'],
            'audio_privacy_confirmed' => true,
            'priority' => 1,
        ]);
        $groq = $this->account([
            'provider' => 'groq',
            'account_identifier' => null,
            'quota_group' => 'groq-audio-organization',
            'capabilities' => ['audio'],
            'models' => ['audio' => 'whisper-large-v3-turbo'],
            'audio_privacy_confirmed' => true,
            'zdr_confirmed' => true,
            'priority' => 2,
        ]);

        $lease = app(ProductAiAccountBroker::class)->lease('audio', 0, 0, 'file_analysis');

        $this->assertSame('groq', $lease['provider']);
        $this->assertSame($groq->id, $lease['account_id']);
        $this->assertSame(1, DB::table('ai_provider_usage_events')->count());
        $this->assertSame(
            $groq->id,
            DB::table('ai_provider_usage_events')->value('ai_provider_account_id')
        );
        $this->assertNotSame($cloudflare->id, $lease['account_id']);
    }

    public function test_admin_can_revoke_gemini_training_consent_and_account_is_disabled(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account([
            'provider' => 'gemini',
            'account_identifier' => null,
            'quota_group' => 'gemini-project',
            'models' => ['text' => 'gemini-3.8-flash'],
            'capabilities' => ['text'],
            'content_training_confirmed' => true,
            'enabled' => true,
        ]);

        $this->actingAs($admin)
            ->put(route('admin.product-ai-providers.update', $account), [
                'provider' => 'gemini',
                'account_label' => $account->account_label,
                'quota_group' => 'gemini-project',
                'capabilities' => ['text'],
                'free_tier_confirmed' => '1',
                'provider_terms_confirmed' => '1',
                'privacy_confirmed' => '1',
                'content_training_confirmed' => false,
                'max_concurrency' => 2,
                'priority' => 10,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $updated = $account->fresh();
        $this->assertFalse($updated->content_training_confirmed);
        $this->assertFalse($updated->enabled);
        $this->assertNull($updated->last_success_at);
        $this->assertFalse($updated->isEligibleFor('text', 'product_metadata'));

        // Even after a fresh connection probe, revoked Gemini data consent must block reactivation.
        $updated->forceFill(['last_success_at' => now()])->save();
        $this->actingAs($admin)
            ->patch(route('admin.product-ai-providers.toggle', $updated))
            ->assertRedirect()
            ->assertSessionHasErrors('provider_account');
        $this->assertFalse($updated->fresh()->enabled);
    }

    public function test_migration_rollback_refuses_to_delete_provider_accounts_or_usage_history(): void
    {
        $this->account();
        $migration = require base_path('database/migrations/2026_12_12_000003_create_product_ai_provider_pools.php');

        try {
            $migration->down();
            $this->fail('Rollback must preserve configured provider credentials and usage history.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Refusing to roll back Product AI provider tables while provider accounts exist. Export or migrate the data first.',
                $exception->getMessage()
            );
        }

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('ai_provider_accounts'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('ai_provider_usage_events'));
    }

    public function test_admin_cannot_activate_a_provider_account_before_a_successful_probe(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account(['enabled' => false, 'last_success_at' => null]);

        $this->actingAs($admin)
            ->patch(route('admin.product-ai-providers.toggle', $account))
            ->assertRedirect()
            ->assertSessionHasErrors('provider_account');

        $this->assertFalse($account->fresh()->enabled);
    }

    public function test_admin_pool_page_does_not_render_provider_secrets(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->account();

        $this->actingAs($admin)
            ->get(route('admin.product-ai-providers.index'))
            ->assertOk()
            ->assertSee('مدیریت موتورهای هوش مصنوعی فراست')
            ->assertSee(route('admin.product-ai-providers.index'))
            ->assertSee(route('admin.product-ai-providers.index', ['provider' => 'groq']))
            ->assertDontSee('test-secret-key-Cloudflare test');
    }

    public function test_internal_broker_requires_a_server_to_server_secret(): void
    {
        config(['services.product_ai_broker_token' => 'broker-test-secret']);

        $this->postJson('/api/internal/product-ai/lease', [
            'capability' => 'text',
            'estimated_tokens' => 100,
        ])->assertUnauthorized();

        $this->account();

        $response = $this->withHeader('Authorization', 'Bearer broker-test-secret')->postJson('/api/internal/product-ai/lease', [
            'capability' => 'text',
            'estimated_tokens' => 100,
        ]);

        $response->assertOk()
            ->assertJsonPath('provider', 'cloudflare')
            ->assertJsonPath('api_key', 'test-secret-key-Cloudflare test');
    }

    public function test_admin_provider_probe_runs_real_text_inference_before_marking_account_verified(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account(['enabled' => false, 'last_success_at' => null]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/*/ai/models/search' => Http::response([
                'success' => true,
                'result' => [['name' => '@cf/openai/gpt-oss-20b']],
            ], 200),
            'https://api.cloudflare.com/client/v4/accounts/*/ai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'FARAST_PROVIDER_OK']]],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.test', $account))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNotNull($account->fresh()->last_success_at);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/ai/v1/chat/completions')
            && $request['model'] === '@cf/openai/gpt-oss-20b'
            && data_get($request->data(), 'messages.0.content') === 'Reply with exactly: FARAST_PROVIDER_OK');
    }

    public function test_cloudflare_vision_capability_requires_a_real_synthetic_image_probe(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account([
            'enabled' => false,
            'last_success_at' => null,
            'capabilities' => ['vision'],
            'models' => ['vision' => '@cf/moondream/moondream3.1-9B-A2B'],
            'vision_privacy_confirmed' => true,
        ]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/*/ai/models/search' => Http::response([
                'success' => true,
                'result' => [['name' => '@cf/moondream/moondream3.1-9B-A2B']],
            ], 200),
            'https://api.cloudflare.com/client/v4/accounts/*/ai/run/@cf/moondream/moondream3.1-9B-A2B' => Http::response([
                'success' => true,
                'result' => ['answer' => 'A red square.'],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.test', $account))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNotNull($account->fresh()->last_success_at);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/ai/run/@cf/moondream/moondream3.1-9B-A2B')
            && $request['task'] === 'query'
            && str_starts_with((string) $request['image'], 'data:image/png;base64,'));
    }

    public function test_cloudflare_vision_account_is_not_verified_when_image_inference_fails(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account([
            'enabled' => false,
            'last_success_at' => null,
            'capabilities' => ['vision'],
            'models' => ['vision' => '@cf/moondream/moondream3.1-9B-A2B'],
            'vision_privacy_confirmed' => true,
        ]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/*/ai/models/search' => Http::response([
                'success' => true,
                'result' => [['name' => '@cf/moondream/moondream3.1-9B-A2B']],
            ], 200),
            'https://api.cloudflare.com/client/v4/accounts/*/ai/run/@cf/moondream/moondream3.1-9B-A2B' => Http::response([
                'success' => false,
                'errors' => [['message' => 'Unauthorized']],
            ], 401),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.test', $account))
            ->assertRedirect()
            ->assertSessionHasErrors('provider_test');

        $this->assertNull($account->fresh()->last_success_at);
        $this->assertFalse($account->fresh()->enabled);
    }

    public function test_groq_vision_capability_requires_a_real_synthetic_image_probe(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account([
            'provider' => 'groq',
            'account_identifier' => null,
            'quota_group' => 'groq-test-organization',
            'enabled' => false,
            'last_success_at' => null,
            'capabilities' => ['vision'],
            'models' => ['vision' => 'qwen/qwen3.8-27b'],
            'vision_privacy_confirmed' => true,
            'zdr_confirmed' => true,
        ]);

        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response([
                'data' => [['id' => 'qwen/qwen3.8-27b']],
            ], 200),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'A red square.']]],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.test', $account))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNotNull($account->fresh()->last_success_at);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/chat/completions')
            && $request['model'] === 'qwen/qwen3.8-27b'
            && str_starts_with((string) data_get($request->data(), 'messages.0.content.1.image_url.url'), 'data:image/png;base64,'));
    }

    public function test_groq_vision_account_is_not_verified_when_image_inference_fails(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account([
            'provider' => 'groq',
            'account_identifier' => null,
            'quota_group' => 'groq-test-organization',
            'enabled' => false,
            'last_success_at' => null,
            'capabilities' => ['vision'],
            'models' => ['vision' => 'qwen/qwen3.8-27b'],
            'vision_privacy_confirmed' => true,
            'zdr_confirmed' => true,
        ]);

        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response([
                'data' => [['id' => 'qwen/qwen3.8-27b']],
            ], 200),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'error' => ['message' => 'Unauthorized'],
            ], 401),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.test', $account))
            ->assertRedirect()
            ->assertSessionHasErrors('provider_test');

        $this->assertNull($account->fresh()->last_success_at);
        $this->assertFalse($account->fresh()->enabled);
    }

    public function test_groq_audio_capability_requires_a_real_synthetic_audio_probe(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account([
            'provider' => 'groq',
            'account_identifier' => null,
            'quota_group' => 'groq-test-organization',
            'enabled' => false,
            'last_success_at' => null,
            'capabilities' => ['audio'],
            'models' => ['audio' => 'whisper-large-v3-turbo'],
            'audio_privacy_confirmed' => true,
            'zdr_confirmed' => true,
        ]);

        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response([
                'data' => [['id' => 'whisper-large-v3-turbo']],
            ], 200),
            'https://api.groq.com/openai/v1/audio/transcriptions' => Http::response([
                'text' => '',
            ], 200),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.test', $account))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNotNull($account->fresh()->last_success_at);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/audio/transcriptions'));
    }

    public function test_provider_account_is_not_verified_when_inference_probe_fails_after_model_catalog_succeeds(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account(['enabled' => false, 'last_success_at' => null]);

        Http::fake([
            'https://api.cloudflare.com/client/v4/accounts/*/ai/models/search' => Http::response([
                'success' => true,
                'result' => [['name' => '@cf/openai/gpt-oss-20b']],
            ], 200),
            'https://api.cloudflare.com/client/v4/accounts/*/ai/v1/chat/completions' => Http::response([
                'success' => false,
                'errors' => [['message' => 'Unauthorized']],
            ], 401),
        ]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.test', $account))
            ->assertRedirect()
            ->assertSessionHasErrors('provider_test');

        $this->assertFalse($account->fresh()->enabled);
        $this->assertNull($account->fresh()->last_success_at);
    }


    public function test_new_groq_free_account_receives_conservative_group_quota_defaults(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.store'), [
                'provider' => 'groq',
                'account_label' => 'Groq free primary',
                'quota_group' => 'groq-primary-organization',
                'api_key' => 'groq-free-test-key',
                'capabilities' => ['text'],
                'free_tier_confirmed' => '1',
                'provider_terms_confirmed' => '1',
                'privacy_confirmed' => '1',
                'zdr_confirmed' => '1',
                'max_concurrency' => 1,
                'priority' => 100,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $account = AiProviderAccount::query()->where('provider', 'groq')->firstOrFail();
        $this->assertSame(25, $account->requests_per_minute);
        $this->assertSame(900, $account->requests_per_day);
        $this->assertSame(8000, $account->tokens_per_minute);
        $this->assertSame(180000, $account->tokens_per_day);
        $this->assertFalse($account->enabled);
    }


    public function test_groq_quota_inputs_cannot_raise_the_free_plan_ceiling(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.store'), [
                'provider' => 'groq',
                'account_label' => 'Groq free audio account',
                'quota_group' => 'groq-audio-organization',
                'api_key' => 'groq-free-audio-test-key',
                'capabilities' => ['text', 'audio'],
                'free_tier_confirmed' => '1',
                'provider_terms_confirmed' => '1',
                'privacy_confirmed' => '1',
                'zdr_confirmed' => '1',
                'audio_privacy_confirmed' => '1',
                'requests_per_minute' => 100,
                'requests_per_day' => 100000,
                'tokens_per_minute' => 1000000,
                'tokens_per_day' => 100000000,
                'max_concurrency' => 1,
                'priority' => 100,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $account = AiProviderAccount::query()->where('provider', 'groq')->firstOrFail();
        $this->assertSame(20, $account->requests_per_minute);
        $this->assertSame(900, $account->requests_per_day);
        $this->assertSame(8000, $account->tokens_per_minute);
        $this->assertSame(180000, $account->tokens_per_day);
    }


    public function test_provider_probe_does_not_contact_gemini_after_training_consent_is_revoked(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $account = $this->account([
            'provider' => 'gemini',
            'account_identifier' => null,
            'quota_group' => 'gemini-primary-project',
            'models' => ['text' => 'gemini-3.8-flash'],
            'content_training_confirmed' => false,
            'enabled' => false,
            'last_success_at' => null,
        ]);

        Http::fake();

        $this->actingAs($admin)
            ->post(route('admin.product-ai-providers.test', $account))
            ->assertRedirect()
            ->assertSessionHasErrors('provider_test');

        Http::assertNothingSent();
    }



    public function test_parallel_mysql_leases_cannot_oversubscribe_a_shared_provider_quota(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This concurrency regression requires MySQL row locks.');
        }
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('The MySQL concurrency runner requires pcntl.');
        }

        $defaultConnection = DB::getDefaultConnection();
        $concurrentConnection = 'mysql_parallel_ai_test';
        config([
            'database.connections.'.$concurrentConnection => config('database.connections.'.$defaultConnection),
        ]);
        DB::purge($concurrentConnection);
        $quotaGroup = 'parallel-test-'.bin2hex(random_bytes(8));
        $triggerName = 'farast_ai_quota_delay_'.bin2hex(random_bytes(6));
        $connection = DB::connection($concurrentConnection);

        $account = new AiProviderAccount();
        $account->setConnection($concurrentConnection);
        $account->fill([
            'provider' => 'cloudflare',
            'account_label' => 'Parallel quota regression',
            'account_identifier' => '0123456789abcdef0123456789abcdef',
            'quota_group' => $quotaGroup,
            'models' => ['text' => '@cf/openai/gpt-oss-20b'],
            'capabilities' => ['text'],
            'enabled' => true,
            'free_tier_confirmed' => true,
            'privacy_confirmed' => true,
            'content_training_confirmed' => false,
            'vision_privacy_confirmed' => false,
            'audio_privacy_confirmed' => false,
            'provider_terms_confirmed' => true,
            'zdr_confirmed' => false,
            'requests_per_day' => 1,
            'tokens_per_day' => 100000,
            'daily_provider_units_limit' => 10000,
            'max_concurrency' => 10,
            'priority' => 1,
            'last_success_at' => now(),
        ]);
        $account->api_key = 'parallel-test-secret';
        $account->save();

        // Widen the race window after each transaction has checked the quota
        // but before its reservation is inserted. With the row lock, only one
        // transaction can reach this trigger before the daily quota is consumed.
        $connection->unprepared(
            "CREATE TRIGGER `{$triggerName}` BEFORE INSERT ON `ai_provider_usage_events` FOR EACH ROW SET @farast_ai_quota_delay = SLEEP(1)"
        );

        DB::purge($concurrentConnection);
        $default = DB::connection($defaultConnection);
        if ($default->transactionLevel() > 0) {
            $default->commit();
        }
        $default->disconnect();

        $children = [];
        $goSent = false;
        try {
            for ($index = 0; $index < 2; $index++) {
                $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) {
                    throw new RuntimeException('Unable to create the MySQL concurrency test socket.');
                }

                $pid = pcntl_fork();
                if ($pid === -1) {
                    fclose($pair[0]);
                    fclose($pair[1]);
                    throw new RuntimeException('Unable to fork a MySQL concurrency test worker.');
                }

                if ($pid === 0) {
                    fclose($pair[0]);
                    fwrite($pair[1], "READY\n");
                    fgets($pair[1]);
                    DB::purge($concurrentConnection);
                    DB::purge($defaultConnection);
                    fwrite($pair[1], "STARTED\n");

                    try {
                        $lease = app(ProductAiAccountBroker::class)->lease('text', 100);
                        $result = ['success' => true, 'request_id' => $lease['request_id']];
                    } catch (\Throwable $exception) {
                        $result = ['success' => false, 'error' => $exception->getMessage()];
                    }

                    fwrite($pair[1], json_encode($result, JSON_UNESCAPED_SLASHES)."\n");
                    fclose($pair[1]);
                    exit(0);
                }

                fclose($pair[1]);
                stream_set_blocking($pair[0], true);
                $children[] = ['pid' => $pid, 'socket' => $pair[0]];
            }

            foreach ($children as $child) {
                $this->assertSame("READY", trim((string) fgets($child['socket'])));
            }
            // Re-open the parent's test transaction only after the workers fork.
            $default->beginTransaction();
            foreach ($children as $child) {
                fwrite($child['socket'], "GO\n");
            }
            $goSent = true;

            // Both workers have cleared inherited PDO state and are about to
            // execute independent broker leases at the same time.
            foreach ($children as $child) {
                $this->assertSame("STARTED", trim((string) fgets($child['socket'])));
            }

            $results = [];
            foreach ($children as $child) {
                $line = fgets($child['socket']);
                $this->assertIsString($line, 'A parallel broker worker did not return a result.');
                $results[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                fclose($child['socket']);
                pcntl_waitpid($child['pid'], $status);
                $this->assertSame(0, pcntl_wexitstatus($status));
            }

            $successful = array_values(array_filter($results, fn (array $result) => ($result['success'] ?? false) === true));
            $rejected = array_values(array_filter($results, fn (array $result) => ($result['error'] ?? null) === 'no_eligible_ai_provider_capacity'));
            $this->assertCount(1, $successful, json_encode($results));
            $this->assertCount(1, $rejected, json_encode($results));

            $usage = DB::connection($concurrentConnection)->table('ai_provider_usage_events')
                ->where('quota_group', $quotaGroup)
                ->count();
            $this->assertSame(1, $usage);
        } finally {
            if (! $goSent) {
                foreach ($children as $child) {
                    if (is_resource($child['socket'])) {
                        fwrite($child['socket'], "GO\n");
                    }
                }
                $goSent = true;
            }
            foreach ($children as $child) {
                if (is_resource($child['socket'])) {
                    stream_set_blocking($child['socket'], true);
                    fgets($child['socket']);
                    fclose($child['socket']);
                }
                pcntl_waitpid($child['pid'], $status);
            }

            $cleanup = DB::connection($concurrentConnection);
            $cleanup->unprepared("DROP TRIGGER IF EXISTS `{$triggerName}`");
            $cleanup->table('ai_provider_usage_events')->where('quota_group', $quotaGroup)->delete();
            $cleanup->table('ai_provider_accounts')->where('id', $account->id)->delete();
            DB::purge($concurrentConnection);
        }
    }


}
