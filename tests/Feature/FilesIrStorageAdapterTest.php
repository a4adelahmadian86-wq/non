<?php

namespace Tests\Feature;

use App\Models\StorageVolume;
use App\Services\Storage\FilesIrAdapter;
use App\Services\StorageConnectionService;
use App\Services\Storage\S3CompatibleAdapter;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FilesIrStorageAdapterTest extends TestCase
{
    use RefreshDatabase;

    private function volume(): StorageVolume
    {
        return StorageVolume::create([
            'drive_key' => 'iran_product_primary',
            'name' => 'Files.ir test workspace',
            'provider' => 'files.ir',
            'driver' => 'filesir',
            'endpoint' => 'https://my.files.ir/api/v1',
            'bucket' => '123',
            'credentials' => ['api_key' => 'test-api-key', 'workspace_id' => 123, 'bucket' => '123'],
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
        ]);
    }

    private function adapter(array $responses): FilesIrAdapter
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $client = new Client([
            'base_uri' => 'https://my.files.ir/api/v1/',
            'handler' => $handler,
            'http_errors' => false,
        ]);

        return new FilesIrAdapter($client);
    }

    public function test_filesir_upload_is_mapped_verified_downloaded_ranged_and_deleted(): void
    {
        $volume = $this->volume();
        $contents = 'FARAST Files.ir adapter integration contract';
        $size = strlen($contents);
        $checksum = hash('sha256', $contents);
        $source = tempnam(sys_get_temp_dir(), 'farast-filesir-source');
        $download = tempnam(sys_get_temp_dir(), 'farast-filesir-download');
        $range = fopen('php://temp', 'w+b');

        file_put_contents($source, $contents);

        try {
            $adapter = $this->adapter([
                new Response(200, [], json_encode(['status' => 'success', 'workspace' => ['id' => 123]])),
                new Response(201, [], json_encode(['status' => 'success', 'fileEntry' => [
                    'id' => 42, 'name' => 'document.pdf', 'file_size' => $size, 'mime' => 'application/pdf',
                ]])),
                new Response(200, ['Content-Type' => 'application/octet-stream'], $contents),
                new Response(200, ['Content-Type' => 'application/octet-stream'], $contents),
                new Response(206, ['Content-Range' => 'bytes 2-6/'.$size], substr($contents, 2, 5)),
                new Response(200, ['Content-Type' => 'application/octet-stream'], $contents),
                new Response(200, [], ''),
                new Response(200, [], json_encode(['status' => 'success'])),
                new Response(200, [], json_encode(['status' => 'success'])),
            ]);

            $this->assertTrue($adapter->probe($volume)['workspace_access']);
            $adapter->putFile($volume, 'products/1/original/document.pdf', $source);
            $this->assertDatabaseHas('storage_volume_objects', [
                'storage_volume_id' => $volume->id,
                'object_key' => 'products/1/original/document.pdf',
                'remote_entry_id' => '42',
                'size_bytes' => $size,
                'checksum' => $checksum,
            ]);

            $adapter->verifyUploadedObject($volume, 'products/1/original/document.pdf', $checksum, $size);
            $adapter->downloadTo($volume, 'products/1/original/document.pdf', $download);
            $this->assertSame($contents, file_get_contents($download));

            $adapter->streamRange($volume, 'products/1/original/document.pdf', 2, 5, $range);
            rewind($range);
            $this->assertSame(substr($contents, 2, 5), stream_get_contents($range));

            // The public API contract does not promise Range support. Verify the
            // streamed full-response fallback still seeks and returns exact bytes.
            rewind($range);
            ftruncate($range, 0);
            $adapter->streamRange($volume, 'products/1/original/document.pdf', 2, 5, $range);
            rewind($range);
            $this->assertSame(substr($contents, 2, 5), stream_get_contents($range));

            $this->assertTrue($adapter->exists($volume, 'products/1/original/document.pdf'));
            $adapter->delete($volume, 'products/1/original/document.pdf');
            $this->assertDatabaseMissing('storage_volume_objects', [
                'storage_volume_id' => $volume->id,
                'object_key' => 'products/1/original/document.pdf',
            ]);
        } finally {
            fclose($range);
            @unlink($source);
            @unlink($download);
        }
    }

    public function test_filesir_delete_uses_permanent_boolean_flag_and_removes_mapping(): void
    {
        $volume = $this->volume();
        $key = 'products/1/delete-contract.pdf';
        DB::table('storage_volume_objects')->insert([
            'storage_volume_id' => $volume->id,
            'object_key' => $key,
            'object_key_hash' => hash('sha256', $key),
            'remote_entry_id' => '91',
            'size_bytes' => 1,
            'checksum' => hash('sha256', 'x'),
            'metadata' => json_encode(['workspace_id' => 123]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode(['status' => 'success'])),
        ]));
        $stack->push(Middleware::history($history));
        $client = new Client([
            'base_uri' => 'https://my.files.ir/api/v1/',
            'handler' => $stack,
            'http_errors' => false,
        ]);

        (new FilesIrAdapter($client))->delete($volume, $key);

        $requestBody = $history[0]['request']->getBody();
        $requestBody->rewind();
        $this->assertSame(true, json_decode((string) $requestBody, true)['deleteForever']);
        $this->assertDatabaseMissing('storage_volume_objects', [
            'storage_volume_id' => $volume->id,
            'object_key' => $key,
        ]);
    }

    public function test_provider_error_details_never_echo_the_filesir_api_key(): void
    {
        $volume = $this->volume();
        $adapter = $this->adapter([
            new Response(401, [], json_encode(['message' => 'Bearer test-api-key is invalid'])),
        ]);

        try {
            $adapter->probe($volume);
            $this->fail('Expected unauthorized Files.ir request to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertStringNotContainsString('test-api-key', $exception->getMessage());
            $this->assertStringContainsString('HTTP 401', $exception->getMessage());
        }
    }

    public function test_filesir_rejects_nonstandard_api_ports_before_network_requests(): void
    {
        $volume = $this->volume();
        $volume->forceFill(['endpoint' => 'https://my.files.ir:8443/api/v1']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('تنظیمات امن Files.ir');

        $this->adapter([])->probe($volume);
    }

    public function test_filesir_rejects_a_workspace_not_available_to_the_api_key(): void
    {
        $volume = $this->volume();
        $adapter = $this->adapter([
            new Response(200, [], json_encode(['status' => 'success', 'workspace' => ['id' => 456]])),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Workspace انتخاب‌شده');
        $adapter->probe($volume);
    }
    public function test_initial_filesir_connection_persists_account_quota_even_when_s3_inventory_is_skipped(): void
    {
        $volume = $this->volume();
        $filesIr = \Mockery::mock(FilesIrAdapter::class);
        $filesIr->shouldReceive('probeWriteAccess')->once()->with($volume)->andReturn([
            'account_access' => true, 'workspace_access' => true, 'write' => true, 'read' => true, 'delete' => true,
        ]);
        $filesIr->shouldReceive('inventory')->once()->with($volume)->andReturn([
            'used_bytes' => 500,
            'provider_total_bytes' => 2000,
            'provider_remaining_bytes' => 1500,
            'object_count' => 0,
            'source' => 'filesir_account_usage_managed_index',
        ]);

        $service = new StorageConnectionService(\Mockery::mock(S3CompatibleAdapter::class), $filesIr);
        $service->verify($volume, false, true, true);

        $fresh = $volume->fresh();
        $this->assertSame('healthy', $fresh->status);
        $this->assertSame(500, (int) $fresh->used_bytes);
        $this->assertSame(2000, (int) data_get($fresh->metadata, 'provider_total_bytes'));
        $this->assertSame(1500, (int) data_get($fresh->metadata, 'provider_remaining_bytes'));
        $this->assertSame('filesir_account_usage_managed_index', data_get($fresh->metadata, 'inventory_source'));
    }

    public function test_filesir_inventory_maps_provider_quota_bytes_and_managed_object_count(): void
    {
        $volume = $this->volume();
        $adapter = $this->adapter([
            new Response(200, [], json_encode([
                'status' => 'success',
                'used' => 3793236,
                'available' => 2147483648,
                'remaining' => 2143680412,
            ])),
        ]);

        $inventory = $adapter->inventory($volume);

        $this->assertSame(3793236, $inventory['used_bytes']);
        $this->assertSame(2147483648, $inventory['provider_total_bytes']);
        $this->assertSame(2143680412, $inventory['provider_remaining_bytes']);
        $this->assertSame(0, $inventory['object_count']);
        $this->assertSame('filesir_account_usage_managed_index', $inventory['source']);
    }

    public function test_filesir_upload_reconciles_a_lost_success_response_by_unique_workspace_filename(): void
    {
        $volume = $this->volume();
        $contents = 'reconcile-upload-after-timeout';
        $source = tempnam(sys_get_temp_dir(), 'farast-filesir-reconcile');
        file_put_contents($source, $contents);
        $key = 'products/77/'.bin2hex(random_bytes(8)).'.pdf';

        try {
            $adapter = $this->adapter([
                new Response(500, [], json_encode(['message' => 'upstream timeout after accepting upload'])),
                new Response(200, [], json_encode([[
                    'id' => 91,
                    'name' => basename($key),
                    'file_size' => strlen($contents),
                ]])),
            ]);

            $adapter->putFile($volume, $key, $source);

            $this->assertDatabaseHas('storage_volume_objects', [
                'storage_volume_id' => $volume->id,
                'object_key' => $key,
                'remote_entry_id' => '91',
                'size_bytes' => strlen($contents),
            ]);
        } finally {
            @unlink($source);
        }
    }

    public function test_filesir_upload_does_not_reconcile_when_multiple_workspace_files_share_name_and_size(): void
    {
        $volume = $this->volume();
        $contents = 'ambiguous-reconcile-upload';
        $source = tempnam(sys_get_temp_dir(), 'farast-filesir-ambiguous');
        file_put_contents($source, $contents);
        $key = 'products/77/shared-name.pdf';

        try {
            $adapter = $this->adapter([
                new Response(500, [], json_encode(['message' => 'upstream timeout after accepting upload'])),
                new Response(200, [], json_encode([
                    ['id' => 91, 'name' => basename($key), 'file_size' => strlen($contents), 'relativePath' => 'products/76/shared-name.pdf'],
                    ['id' => 92, 'name' => basename($key), 'file_size' => strlen($contents), 'relativePath' => 'products/78/shared-name.pdf'],
                ])),
            ]);

            try {
                $adapter->putFile($volume, $key, $source);
                $this->fail('An ambiguous remote upload must not be attached to a managed object key.');
            } catch (\\RuntimeException $exception) {
                $this->assertStringContainsString('HTTP 500', $exception->getMessage());
            }

            $this->assertDatabaseMissing('storage_volume_objects', [
                'storage_volume_id' => $volume->id,
                'object_key' => $key,
            ]);
        } finally {
            @unlink($source);
        }
    }

    public function test_filesir_quota_refresh_failure_preserves_last_snapshot_and_records_error(): void
    {
        $volume = $this->volume();
        $volume->forceFill(['metadata' => ['provider_total_bytes' => 2000]])->save();

        $filesIr = \Mockery::mock(FilesIrAdapter::class);
        $filesIr->shouldReceive('probe')->once()->with($volume)->andReturn([
            'account_access' => true, 'workspace_access' => true, 'read' => true,
        ]);
        $filesIr->shouldReceive('inventory')->once()->with($volume)
            ->andThrow(new \RuntimeException('Files.ir quota endpoint unavailable'));

        $service = new StorageConnectionService(\Mockery::mock(S3CompatibleAdapter::class), $filesIr);
        $service->verify($volume, false, true, false);

        $fresh = $volume->fresh();
        $this->assertSame('healthy', $fresh->status);
        $this->assertSame(2000, (int) data_get($fresh->metadata, 'provider_total_bytes'));
        $this->assertSame('Files.ir quota endpoint unavailable', data_get($fresh->metadata, 'inventory_error'));
    }

}
