<?php

namespace App\Services;

use App\Models\SiteSetting;
use Illuminate\Support\Facades\Http;

class ZarinpalService
{
    public function enabled(): bool
    {
        return SiteSetting::read('payment_gateway', 'none') === 'zarinpal'
            && filled(SiteSetting::read('gateway_merchant_id'));
    }

    public function merchantId(): string
    {
        return (string) SiteSetting::read('gateway_merchant_id', '');
    }

    public function sandbox(): bool
    {
        return filter_var(SiteSetting::read('zarinpal_sandbox', true), FILTER_VALIDATE_BOOLEAN);
    }

    private function baseApi(): string
    {
        return $this->sandbox()
            ? 'https://sandbox.zarinpal.com/pg/v4/payment'
            : 'https://api.zarinpal.com/pg/v4/payment';
    }

    public function startPayUrl(string $authority): string
    {
        $host = $this->sandbox() ? 'https://sandbox.zarinpal.com' : 'https://www.zarinpal.com';

        return $host.'/pg/StartPay/'.rawurlencode($authority);
    }

    /** @return array{authority:string,url:string} */
    public function request(int $amountRials, string $description, string $callbackUrl, ?string $mobile = null, ?string $email = null): array
    {
        if ($amountRials < 1000) {
            throw new \RuntimeException('مبلغ برای درگاه معتبر نیست.');
        }

        $payload = [
            'merchant_id' => $this->merchantId(),
            'amount' => $amountRials,
            'description' => mb_substr($description, 0, 250),
            'callback_url' => $callbackUrl,
            'metadata' => array_filter([
                'mobile' => $mobile,
                'email' => $email,
            ]),
        ];

        $response = Http::timeout(20)->acceptJson()->post($this->baseApi().'/request.json', $payload);
        $data = $response->json('data') ?? [];
        if (! $response->successful() || ! is_array($data) || ! in_array($data['code'] ?? null, [100, '100'], true)
            || ! is_string($data['authority'] ?? null) || ! preg_match('/\A[A-Za-z0-9_-]{1,160}\z/', $data['authority'])) {
            throw new \RuntimeException('پاسخ درخواست پرداخت زرین‌پال معتبر نیست.');
        }

        return [
            'authority' => (string) $data['authority'],
            'url' => $this->startPayUrl((string) $data['authority']),
        ];
    }

    /** @return array{ref_id:string|null,code:int} */
    public function verify(string $authority, int $amountRials): array
    {
        $response = Http::timeout(20)->acceptJson()->post($this->baseApi().'/verify.json', [
            'merchant_id' => $this->merchantId(),
            'amount' => $amountRials,
            'authority' => $authority,
        ]);

        if (! $response->successful()) {
            throw new \RuntimeException('پاسخ معتبر برای تأیید پرداخت دریافت نشد.');
        }
        $data = $response->json('data');
        if (! is_array($data) || ! in_array($data['code'] ?? null, [100, 101, '100', '101'], true)) {
            return ['code' => 0, 'ref_id' => null];
        }
        if ((array_key_exists('authority', $data) && $data['authority'] !== $authority)
            || (array_key_exists('amount', $data) && ! in_array($data['amount'], [$amountRials, (string) $amountRials], true))
            || (isset($data['ref_id']) && ((! is_string($data['ref_id']) && ! is_int($data['ref_id']))
                || strlen((string) $data['ref_id']) > 157))) {
            throw new \RuntimeException('اطلاعات تأیید درگاه با تراکنش مطابقت ندارد.');
        }

        return [
            'code' => (int) $data['code'],
            'ref_id' => isset($data['ref_id']) ? (string) $data['ref_id'] : null,
        ];
    }
}
