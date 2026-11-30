<?php

namespace Tests\Unit\Storage;

use App\Models\StorageVolume;
use App\Services\Storage\S3CompatibleAdapter;
use App\Services\Storage\StorageManager;
use ReflectionMethod;
use Tests\TestCase;
use Mockery;

class S3UploadVerificationTest extends TestCase
{
    public function test_s3_upload_verification_uses_head_metadata_instead_of_downloading_the_entire_object(): void
    {
        $volume = new StorageVolume([
            'drive_key' => 'iran_primary',
            'driver' => 's3',
            'bucket' => 'farast-knowledge-ir',
            'endpoint' => 'https://s3.ir-thr-at1.arvanstorage.ir',
            'region' => 'ir-thr-at1',
        ]);
        $checksum = hash('sha256', 'FARAST knowledge payload');
        $adapter = Mockery::mock(S3CompatibleAdapter::class);
        $adapter->shouldReceive('verifyUploadedObject')
            ->once()
            ->with($volume, 'knowledge/products/1/document.json', $checksum, 25);

        $manager = new StorageManager($adapter);
        $method = new ReflectionMethod($manager, 'verifyWrittenObject');
        $method->invoke($manager, $volume, 'knowledge/products/1/document.json', $checksum, 25);
    }
}
