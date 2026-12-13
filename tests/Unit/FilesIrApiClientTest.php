<?php

namespace Tests\\Unit;

use App\\Services\\Storage\\FilesIrApiClient;
use Illuminate\\Http\\Client\\Request;
use Illuminate\\Support\\Facades\\Http;
use RuntimeException;
use Tests\\TestCase;

class FilesIrApiClientTest extends TestCase
{
    public function test_workspace_discovery_uses_bearer_auth_and_returns_provider_payload(): void
    {
        Http::fake([
            'my.files.ir/api/v1/me/workspaces' => Http::response(['data' => [['id' => 'workspace-1']]], 200),
        ]);

        $client = new FilesIrApiClient('https://my.files.ir/api/v1', 'test-token');
        $result = $client->workspaces();

        $this->assertSame('workspace-1', $result['data'][0]['id']);
        Http::assertSent(fn (Request $request): bool =>
            $request->url() === 'https://my.files.ir/api/v1/me/workspaces'
            && $request->hasHeader('Authorization', 'Bearer test-token')
        );
    }

    public function test_missing_token_fails_closed_before_network_request(): void
    {
        Http::fake();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('توکن Files.ir');

        (new FilesIrApiClient('https://my.files.ir/api/v1', ''))->workspaces();
    }

    public function test_non_https_api_base_is_rejected(): void
    {
        Http::fake();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTPS');

        (new FilesIrApiClient('http://my.files.ir/api/v1', 'test-token'))->workspaces();
    }

    public function test_provider_error_does_not_expose_authorization_token(): void
    {
        Http::fake([
            'my.files.ir/api/v1/me/workspaces' => Http::response(['message' => 'Bearer test-token invalid'], 401),
        ]);

        try {
            (new FilesIrApiClient('https://my.files.ir/api/v1', 'test-token'))->workspaces();
            $this->fail('Expected provider request to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('test-token', $exception->getMessage());
            $this->assertStringContainsString('HTTP 401', $exception->getMessage());
        }
    }
}
