<?php

namespace Tests\Feature;

use App\Services\ProductSupervisorClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ProductSupervisorFailoverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.product_supervisor.url' => 'https://online-primary.example',
            'services.product_supervisor.token' => 'primary-secret',
            'services.product_supervisor.fallback_url' => 'https://domestic-node.example',
            'services.product_supervisor.fallback_token' => 'domestic-secret',
            'services.product_supervisor.timeout' => 40,
            'services.product_supervisor.file_timeout' => 540,
            'services.product_supervisor.local_only' => false,
        ]);
    }

    public function test_local_only_mode_rejects_public_supervisor_endpoints(): void
    {
        config([
            'services.product_supervisor.local_only' => true,
            'services.product_supervisor.url' => 'https://online-primary.example',
            'services.product_supervisor.token' => 'online-primary-token',
            'services.product_supervisor.fallback_url' => 'https://online-fallback.example',
            'services.product_supervisor.fallback_token' => 'online-fallback-token',
        ]);

        Http::fake();

        try {
            app(ProductSupervisorClient::class)->review(['product_id' => '42']);
            $this->fail('Expected public endpoints to be rejected in local-only mode.');
        } catch (RuntimeException $exception) {
            $this->assertSame('product_supervisor_not_configured', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_supervisor_endpoint_policy_is_independent_from_voice_local_only(): void
    {
        config([
            'services.voice.local_only' => true,
            'services.product_supervisor.local_only' => false,
            'services.product_supervisor.url' => 'https://online-primary.example',
            'services.product_supervisor.token' => 'primary-secret',
            'services.product_supervisor.fallback_url' => null,
            'services.product_supervisor.fallback_token' => null,
        ]);
        Http::fake([
            'https://online-primary.example/*' => Http::response([
                'review_id' => 'independent-review',
                'product_id' => '42',
                'verdict' => 'needs_changes',
                'score' => 70,
                'findings' => [],
            ]),
        ]);

        $result = app(ProductSupervisorClient::class)->review(['product_id' => '42']);

        $this->assertSame('independent-review', $result['review_id']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://online-primary.example/v1/reviews/products');
    }

    public function test_private_http_supervisor_endpoint_is_allowed_in_local_only_mode(): void
    {
        config([
            'services.product_supervisor.local_only' => true,
            'services.product_supervisor.url' => 'http://127.0.0.1:8088',
            'services.product_supervisor.token' => 'private-token',
            'services.product_supervisor.fallback_url' => null,
            'services.product_supervisor.fallback_token' => null,
        ]);
        Http::fake([
            'http://127.0.0.1:8088/*' => Http::response([
                'review_id' => 'private-http-review',
                'product_id' => '42',
                'verdict' => 'needs_changes',
                'score' => 70,
                'findings' => [],
            ]),
        ]);

        $result = app(ProductSupervisorClient::class)->review(['product_id' => '42']);

        $this->assertSame('private-http-review', $result['review_id']);
        Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:8088/v1/reviews/products');
    }

    public function test_local_only_policy_rejects_link_local_cloud_metadata_address(): void
    {
        config([
            'services.product_supervisor.local_only' => true,
            'services.product_supervisor.url' => 'http://169.254.169.254',
            'services.product_supervisor.token' => 'must-not-be-sent',
            'services.product_supervisor.fallback_url' => null,
            'services.product_supervisor.fallback_token' => null,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('product_supervisor_unsafe_ip');

        app(ProductSupervisorClient::class)->review(['product_id' => '42']);
    }

    public function test_product_review_falls_back_to_domestic_node_after_primary_server_error(): void
    {
        Http::fake([
            'https://online-primary.example/*' => Http::response(['error' => 'temporarily unavailable'], 503),
            'https://domestic-node.example/*' => Http::response([
                'review_id' => 'fallback-review',
                'product_id' => '42',
                'verdict' => 'needs_changes',
                'score' => 70,
                'findings' => [],
            ]),
        ]);

        $result = app(ProductSupervisorClient::class)->review(['product_id' => '42']);

        $this->assertSame('fallback-review', $result['review_id']);
        $this->assertFalse($result['automated_publication']);

        Http::assertSent(fn (Request $request) =>
            $request->url() === 'https://online-primary.example/v1/reviews/products'
            && $request->hasHeader('Authorization', 'Bearer primary-secret')
        );
        Http::assertSent(fn (Request $request) =>
            $request->url() === 'https://domestic-node.example/v1/reviews/products'
            && $request->hasHeader('Authorization', 'Bearer domestic-secret')
        );
    }

    public function test_product_review_falls_back_when_primary_endpoint_forbids_access(): void
    {
        Http::fake([
            'https://online-primary.example/*' => Http::response(['error' => 'forbidden'], 403),
            'https://domestic-node.example/*' => Http::response([
                'review_id' => 'forbidden-fallback-review',
                'product_id' => '42',
                'verdict' => 'needs_changes',
                'score' => 70,
                'findings' => [],
            ]),
        ]);

        $result = app(ProductSupervisorClient::class)->review(['product_id' => '42']);

        $this->assertSame('forbidden-fallback-review', $result['review_id']);
        Http::assertSent(fn (Request $request) =>
            $request->url() === 'https://domestic-node.example/v1/reviews/products'
        );
    }

    public function test_file_review_rewinds_stream_and_falls_back_after_primary_server_error(): void
    {
        Http::fake([
            'https://online-primary.example/*' => Http::response(['error' => 'temporarily unavailable'], 503),
            'https://domestic-node.example/*' => Http::response([
                'review_id' => 'fallback-file-review',
                'product_id' => '42',
                'inspection' => ['detected_type' => 'pdf'],
                'security_gate' => 'manual_scan_required',
            ]),
        ]);

        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'complete-document-payload');
        rewind($stream);

        try {
            $result = app(ProductSupervisorClient::class)->reviewFile(
                $stream,
                'document.pdf',
                ['product_id' => '42']
            );
        } finally {
            fclose($stream);
        }

        $this->assertSame('fallback-file-review', $result['review_id']);
        $this->assertFalse($result['publication_authorized']);

        Http::assertSent(fn (Request $request) =>
            $request->url() === 'https://domestic-node.example/v1/reviews/files'
            && $request->hasHeader('Authorization', 'Bearer domestic-secret')
        );
    }

    public function test_product_review_falls_back_to_domestic_node_after_primary_rate_limit(): void
    {
        Http::fake([
            'https://online-primary.example/*' => Http::response(['error' => 'rate limited'], 429),
            'https://domestic-node.example/*' => Http::response([
                'review_id' => 'rate-limit-fallback-review',
                'product_id' => '42',
                'verdict' => 'needs_changes',
                'score' => 70,
                'findings' => [],
            ]),
        ]);

        $result = app(ProductSupervisorClient::class)->review(['product_id' => '42']);

        $this->assertSame('rate-limit-fallback-review', $result['review_id']);
        Http::assertSent(fn (Request $request) =>
            $request->url() === 'https://domestic-node.example/v1/reviews/products'
        );
    }

    public function test_file_review_falls_back_to_domestic_node_after_primary_rate_limit(): void
    {
        Http::fake([
            'https://online-primary.example/*' => Http::response(['error' => 'rate limited'], 429),
            'https://domestic-node.example/*' => Http::response([
                'review_id' => 'rate-limit-fallback-file-review',
                'product_id' => '42',
                'inspection' => ['detected_type' => 'text'],
                'security_gate' => 'manual_scan_required',
            ]),
        ]);

        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'complete-document-payload');
        rewind($stream);

        try {
            $result = app(ProductSupervisorClient::class)->reviewFile(
                $stream,
                'document.txt',
                ['product_id' => '42']
            );
        } finally {
            fclose($stream);
        }

        $this->assertSame('rate-limit-fallback-file-review', $result['review_id']);
        Http::assertSent(fn (Request $request) =>
            $request->url() === 'https://domestic-node.example/v1/reviews/files'
        );
    }


    public function test_primary_readiness_allows_vision_only_file_recovery(): void
    {
        config([
            'services.product_supervisor.url' => 'https://online-primary.example',
            'services.product_supervisor.token' => 'primary-token',
            'services.product_supervisor.fallback_url' => null,
            'services.product_supervisor.fallback_token' => null,
            'services.product_supervisor.local_only' => false,
        ]);

        Http::fake([
            'https://online-primary.example/v1/ready' => Http::response([
                'processing_mode' => 'provider_assisted',
                'providers' => [
                    'product_ai_broker' => [
                        'ready_for_text' => false,
                        'ready_for_vision' => true,
                    ],
                ],
            ]),
        ]);

        $this->assertTrue(app(ProductSupervisorClient::class)->primaryReadyForAi());
    }

    public function test_primary_readiness_requires_a_provider_assisted_file_review_endpoint(): void
    {
        config([
            'services.product_supervisor.url' => 'https://online-primary.example',
            'services.product_supervisor.token' => 'primary-token',
            'services.product_supervisor.fallback_url' => null,
            'services.product_supervisor.fallback_token' => null,
            'services.product_supervisor.local_only' => false,
        ]);

        Http::fake([
            'https://online-primary.example/v1/ready' => Http::response([
                'processing_mode' => 'provider_assisted',
                'providers' => [
                    'product_ai_broker' => ['ready_for_text' => true],
                ],
            ]),
        ]);

        $this->assertTrue(app(ProductSupervisorClient::class)->primaryReadyForAi());

        Http::assertSent(fn (Request $request) =>
            $request->url() === 'https://online-primary.example/v1/ready'
            && $request->hasHeader('Authorization', 'Bearer primary-token')
        );
    }

}
