<?php

namespace Tests\Unit\Storage;

use App\Models\StorageVolume;
use App\Services\Storage\FilesIrAdapter;
use App\Services\Storage\StorageHttpException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use RuntimeException;
use Tests\TestCase;

class FilesIrAdapterTest extends TestCase
{
    private function volume(array $overrides = []): StorageVolume
    {
        return new StorageVolume(array_merge([
            'driver' => 'files_ir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'credentials' => ['token' => 'unit-test-token', 'workspace_id' => 12, 'parent_id' => 0],
        ], $overrides));
    }

    private function adapter(array $responses, array &$history = []): FilesIrAdapter
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        // Capture multipart bytes while the adapter still owns an open upload
        // stream; the adapter correctly closes that stream after the request.
        $stack->push(Middleware::mapRequest(function ($request) use (&$history) {
            $body = (string) $request->getBody();
            $request->getBody()->rewind();
            $last = array_key_last($history);
            if ($last !== null) {
                $history[$last]['captured_body'] = $body;
            }
            return $request;
        }));
        return new FilesIrAdapter(new Client(['handler' => $stack, 'http_errors' => false]));
    }

    public function test_lookup_uses_encrypted_volume_token_and_exact_workspace_entry(): void
    {
        $history = [];
        $adapter = $this->adapter([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([[
                'id' => 321,
                'name' => 'unique-report.pdf',
                'file_size' => 1234,
                'workspace_id' => 12,
                'deleted_at' => null,
            ]], JSON_THROW_ON_ERROR)),
        ], $history);

        $this->assertSame(1234, $adapter->size($this->volume(), 'products/2026/12/unique-report.pdf'));
        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertSame('Bearer unit-test-token', $request->getHeaderLine('Authorization'));
        $this->assertSame('/api/v1/drive/file-entries', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame('12', $query['workspaceId']);
        $this->assertSame('1000', $query['perPage']);
        $this->assertSame('unique-report.pdf', $query['query']);
    }

    public function test_quota_and_inventory_are_scoped_to_the_configured_workspace(): void
    {
        $history = [];
        $entries = [
            ['id' => 1, 'name' => 'current.pdf', 'type' => 'file', 'file_size' => 10, 'workspace_id' => 12, 'deleted_at' => null],
            ['id' => 2, 'name' => 'other.pdf', 'type' => 'file', 'file_size' => 90, 'workspace_id' => 13, 'deleted_at' => null],
            ['id' => 3, 'name' => 'folder', 'type' => 'folder', 'file_size' => 0, 'workspace_id' => 12, 'deleted_at' => null],
            ['id' => 4, 'name' => 'trashed.pdf', 'type' => 'file', 'file_size' => 50, 'workspace_id' => 12, 'deleted_at' => '2026-12-12T00:00:00Z'],
        ];
        $adapter = $this->adapter([
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"success","used":10,"available":1000,"remaining":990}'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode($entries, JSON_THROW_ON_ERROR)),
        ], $history);

        $this->assertSame([
            'used_bytes' => 10,
            'capacity_bytes' => 1000,
            'remaining_bytes' => 990,
        ], $adapter->spaceUsage($this->volume()));
        $this->assertSame([
            'used_bytes' => 10,
            'object_count' => 1,
            'source' => 'files_ir_file_entries',
            'complete' => true,
        ], $adapter->inventory($this->volume()));
        $this->assertCount(2, $history);
        parse_str($history[1]['request']->getUri()->getQuery(), $query);
        $this->assertSame('12', $query['workspaceId']);
        $this->assertSame('1000', $query['perPage']);
    }

    public function test_upload_uses_multipart_and_rejects_mismatched_provider_size(): void
    {
        $history = [];
        $temporary = tempnam(sys_get_temp_dir(), 'files-ir-test-');
        file_put_contents($temporary, 'sample');
        try {
            $adapter = $this->adapter([
                new Response(200, ['Content-Type' => 'application/json'], '[]'),
                new Response(200, ['Content-Type' => 'application/json'], '[]'),
                new Response(201, ['Content-Type' => 'application/json'], json_encode([
                    'status' => 'success',
                    'fileEntry' => ['id' => 55, 'file_size' => 6],
                ], JSON_THROW_ON_ERROR)),
            ], $history);

            $adapter->putFile($this->volume(), 'product/unique-file.txt', $temporary);
            $request = $history[2]['request'];
            $this->assertStringContainsString('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
            $body = (string) ($history[2]['captured_body'] ?? '');
            $this->assertStringContainsString('name="relativePath"', $body);
            $this->assertStringContainsString('/product/unique-file.txt', $body);
        } finally {
            @unlink($temporary);
        }

        $temporary = tempnam(sys_get_temp_dir(), 'files-ir-test-');
        file_put_contents($temporary, 'sample');
        try {
            $adapter = $this->adapter([
                new Response(200, ['Content-Type' => 'application/json'], '[]'),
                new Response(200, ['Content-Type' => 'application/json'], '[]'),
                new Response(201, ['Content-Type' => 'application/json'], json_encode([
                    'status' => 'success',
                    'fileEntry' => ['id' => 55, 'file_size' => 5],
                ], JSON_THROW_ON_ERROR)),
            ]);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('پاسخ ثبت فایل Files.ir ناقص است یا اندازه فایل مطابقت ندارد.');
            $adapter->putFile($this->volume(), 'product/unique-file.txt', $temporary);
        } finally {
            @unlink($temporary);
        }
    }

    public function test_upload_retry_reuses_existing_object_only_when_sha256_matches(): void
    {
        $history = [];
        $temporary = tempnam(sys_get_temp_dir(), 'files-ir-idempotent-');
        file_put_contents($temporary, 'sample');
        try {
            $adapter = $this->adapter([
                new Response(200, ['Content-Type' => 'application/json'], json_encode([[
                    'id' => 99,
                    'name' => 'unique-file.txt',
                    'file_size' => 6,
                    'workspace_id' => 12,
                    'deleted_at' => null,
                ]], JSON_THROW_ON_ERROR)),
                new Response(200, ['Content-Type' => 'application/octet-stream'], 'sample'),
            ], $history);

            $adapter->putFile($this->volume(), 'product/unique-file.txt', $temporary);
            $this->assertCount(2, $history);
            $this->assertSame('GET', $history[1]['request']->getMethod());
        } finally {
            @unlink($temporary);
        }
    }

    public function test_delete_moves_entry_to_trash_then_permanently_deletes_it(): void
    {
        $history = [];
        $adapter = $this->adapter([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([[
                'id' => 77,
                'name' => 'unique-report.pdf',
                'file_size' => 12,
                'workspace_id' => 12,
                'deleted_at' => null,
            ]], JSON_THROW_ON_ERROR)),
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"success"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"success"}'),
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
        ], $history);

        $adapter->delete($this->volume(), 'unique-report.pdf');
        $this->assertCount(5, $history);
        $this->assertSame('GET', $history[0]['request']->getMethod());
        $this->assertSame('POST', $history[1]['request']->getMethod());
        $this->assertSame('POST', $history[2]['request']->getMethod());
        $this->assertStringContainsString('"deleteForever":"false"', (string) $history[1]['request']->getBody());
        $this->assertStringContainsString('"deleteForever":"true"', (string) $history[2]['request']->getBody());
    }

    public function test_delete_retry_finishes_permanent_removal_after_a_prior_trash_step(): void
    {
        $history = [];
        $adapter = $this->adapter([
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([[
                'id' => 78,
                'name' => 'unique-report.pdf',
                'file_size' => 12,
                'workspace_id' => 12,
                'deleted_at' => '2026-12-12T00:00:00Z',
            ]], JSON_THROW_ON_ERROR)),
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"success"}'),
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
            new Response(200, ['Content-Type' => 'application/json'], '[]'),
        ], $history);

        $adapter->delete($this->volume(), 'unique-report.pdf');
        $this->assertCount(5, $history);
        $this->assertSame('true', json_decode((string) $history[2]['request']->getBody(), true)['deleteForever']);
    }

    public function test_http_errors_keep_status_and_retry_after_without_exposing_credentials(): void
    {
        $adapter = $this->adapter([
            new Response(429, ['Retry-After' => '3'], '{"message":"rate limited"}'),
        ]);

        try {
            $adapter->spaceUsage($this->volume());
            $this->fail('A provider rate limit must not be reported as a successful quota read.');
        } catch (StorageHttpException $exception) {
            $this->assertSame(429, $exception->statusCode());
            $this->assertSame('3', $exception->retryAfterHeader());
            $this->assertStringNotContainsString('unit-test-token', $exception->getMessage());
        }
    }

    public function test_endpoint_must_be_https_and_inside_files_ir_domain(): void
    {
        $adapter = $this->adapter([]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('نشانی API فایلز باید HTTPS و متعلق به دامنه Files.ir باشد.');
        $adapter->exists($this->volume(['endpoint' => 'http://127.0.0.1:8080/api/v1']), 'file.txt');
    }
}
