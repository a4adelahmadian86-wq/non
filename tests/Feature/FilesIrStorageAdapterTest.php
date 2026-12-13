<?php

namespace Tests\Feature;

use App\Models\StorageVolume;
use App\Services\Storage\FilesIrAdapter;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FilesIrStorageAdapterTest extends TestCase
{
    use RefreshDatabase;

    private function volume(): StorageVolume
    {
        return StorageVolume::create([
            'drive_key' => 'foreign_primary',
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
                new Response(200, [], json_encode(['status' => 'success', 'workspaces' => [['id' => 123]]])),
                new Response(201, [], json_encode(['status' => 'success', 'fileEntry' => [
                    'id' => 42, 'name' => 'document.pdf', 'file_size' => $size, 'mime' => 'application/pdf',
                ]])),
                new Response(200, ['Content-Type' => 'application/octet-stream'], $contents),
                new Response(200, ['Content-Type' => 'application/octet-stream'], $contents),
                new Response(206, ['Content-Range' => 'bytes 2-6/'.$size], substr($contents, 2, 5)),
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

    public function test_filesir_rejects_a_workspace_not_available_to_the_api_key(): void
    {
        $volume = $this->volume();
        $adapter = $this->adapter([
            new Response(200, [], json_encode(['status' => 'success', 'workspaces' => [['id' => 456]]])),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Workspace انتخاب‌شده');
        $adapter->probe($volume);
    }
}
