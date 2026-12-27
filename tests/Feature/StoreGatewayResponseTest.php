<?php

namespace Tests\Feature;

use App\Services\ZarinpalService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class StoreGatewayResponseTest extends TestCase
{
    private function gateway(): ZarinpalService
    {
        Http::preventStrayRequests();

        return new class extends ZarinpalService
        {
            public function merchantId(): string
            {
                return 'local-test';
            }

            public function sandbox(): bool
            {
                return true;
            }
        };
    }

    public static function invalidVerifications(): array
    {
        return [
            'failed request with success body' => [503, ['code' => 100]],
            'different amount' => [200, ['code' => 101, 'amount' => 7001]],
            'different authority' => [200, ['code' => 100, 'authority' => 'OTHER']],
            'ambiguous authority' => [200, ['code' => 100, 'authority' => null]],
            'malformed reference' => [200, ['code' => 100, 'ref_id' => ['123']]],
        ];
    }

    #[DataProvider('invalidVerifications')]
    public function test_rejects_inconsistent_verification_responses(int $status, array $data): void
    {
        $gateway = $this->gateway();
        Http::fake(['*/verify.json' => Http::response(['data' => $data], $status)]);
        $this->expectException(RuntimeException::class);
        $gateway->verify('ORDER-1', 7000);
    }

    public function test_verify_checks_exact_amount_in_rials_and_only_accepts_documented_success_codes(): void
    {
        $gateway = $this->gateway();
        Http::fake(['*/verify.json' => Http::sequence()
            ->push(['data' => ['code' => '100unexpected']])
            ->push(['data' => ['code' => '101', 'ref_id' => 123, 'amount' => '7000', 'authority' => 'ORDER-1']])]);
        $this->assertSame(0, $gateway->verify('ORDER-1', 7000)['code']);
        $this->assertSame(['code' => 101, 'ref_id' => '123'], $gateway->verify('ORDER-1', 7000));
        Http::assertSent(fn ($request) => $request['amount'] === 7000 && $request['authority'] === 'ORDER-1');
    }

    public function test_request_rejects_an_unusable_authority_before_redirect(): void
    {
        $gateway = $this->gateway();
        Http::fake(['*/request.json' => Http::response(['data' => ['code' => 100, 'authority' => ['invalid']]])]);
        $this->expectException(RuntimeException::class);
        $gateway->request(7000, 'Store order', 'https://example.test/callback');
    }
}
