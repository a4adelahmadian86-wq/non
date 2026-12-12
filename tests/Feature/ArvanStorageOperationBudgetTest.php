<?php

namespace Tests\Feature;

use App\Exceptions\StorageOperationBudgetExceededException;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Services\Storage\StorageOperationLedger;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ArvanStorageOperationBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_requests_stop_at_7500_and_cleanup_delete_has_a_reserved_window(): void
    {
        $volume = $this->volume();
        $this->seedUsage($volume, requestCount: 7500);
        $ledger = app(StorageOperationLedger::class);

        try {
            $ledger->recordRequest($volume, 'HEAD', '', [], null, []);
            $this->fail('A normal request must stop at the cleanup reserve boundary.');
        } catch (StorageOperationBudgetExceededException) {
            $this->assertDatabaseHas('storage_volume_usage_monthly', [
                'storage_volume_id' => $volume->id,
                'connection_fingerprint' => 'prior-credentials',
                'request_count' => 7500,
            ]);
        }

        $token = $ledger->recordRequest($volume, 'DELETE', 'known-object', [], null, []);
        $this->assertTrue($token['arvan_budgeted']);
        $this->assertSame(7501, (int) DB::table('storage_volume_usage_monthly')
            ->where('drive_key', 'iran_primary')->where('bucket', 'farast-knowledge-ir')
            ->where('usage_month', now()->utc()->format('Y-m'))->sum('request_count'));
    }

    public function test_absolute_request_limit_blocks_even_cleanup_operations(): void
    {
        $volume = $this->volume();
        $this->seedUsage($volume, requestCount: 8000);

        $this->expectException(StorageOperationBudgetExceededException::class);
        app(StorageOperationLedger::class)->recordRequest($volume, 'DELETE', 'known-object', [], null, []);
    }

    public function test_download_bytes_are_reserved_before_arvan_get_and_reconciled_after_response(): void
    {
        $volume = $this->volume();
        $file = $this->managedBundle($volume, 1024);
        $this->seedUsage($volume, downloadBytes: 16_000_000_000 - 1024);
        $ledger = app(StorageOperationLedger::class);

        $token = $ledger->recordRequest($volume, 'GET', $file->file_key, [], null, []);
        $this->assertSame(1024, (int) DB::table('storage_volume_usage_monthly')
            ->where('storage_volume_id', $volume->id)
            ->where('connection_fingerprint', $token['connection_fingerprint'])
            ->value('reserved_download_bytes'));

        try {
            $ledger->recordRequest($volume, 'GET', $file->file_key, [], null, []);
            $this->fail('A second concurrent read must not exceed the reserved monthly transfer ceiling.');
        } catch (StorageOperationBudgetExceededException) {
            $this->assertTrue(true);
        }

        $token = $ledger->recordResponse($token, new Response(200, ['Content-Length' => '1024'], ''));
        $this->assertSame(0, $token['expected_download_bytes']);
        $row = DB::table('storage_volume_usage_monthly')
            ->where('storage_volume_id', $volume->id)
            ->where('connection_fingerprint', $token['connection_fingerprint'])
            ->first();
        $this->assertSame(0, (int) $row->reserved_download_bytes);
        $this->assertSame(1024, (int) $row->download_bytes);
        $this->assertSame(16_000_000_000, (int) DB::table('storage_volume_usage_monthly')
            ->where('drive_key', 'iran_primary')->where('bucket', 'farast-knowledge-ir')
            ->where('usage_month', now()->utc()->format('Y-m'))->sum('download_bytes'));
    }

    public function test_failed_arvan_get_settles_its_reservation_as_worst_case_egress(): void
    {
        $volume = $this->volume();
        $file = $this->managedBundle($volume, 2048);
        $ledger = app(StorageOperationLedger::class);

        $token = $ledger->recordRequest($volume, 'GET', $file->file_key, [], null, []);
        $ledger->recordFailure($token);

        $row = DB::table('storage_volume_usage_monthly')
            ->where('storage_volume_id', $volume->id)
            ->where('connection_fingerprint', $token['connection_fingerprint'])
            ->first();
        $this->assertSame(0, (int) $row->reserved_download_bytes);
        $this->assertSame(2048, (int) $row->download_bytes);
    }

    public function test_unknown_arvan_download_length_fails_closed_for_the_rest_of_the_month(): void
    {
        $volume = $this->volume();
        $file = $this->managedBundle($volume, 512);
        $ledger = app(StorageOperationLedger::class);
        $token = $ledger->recordRequest($volume, 'GET', $file->file_key, [], null, []);

        try {
            $ledger->recordResponse($token, new Response(200, [], ''));
            $this->fail('Unknown response length must fail closed before the stream is consumed.');
        } catch (StorageOperationBudgetExceededException) {
            $this->assertDatabaseHas('storage_volume_usage_monthly', [
                'storage_volume_id' => $volume->id,
                'unknown_downloads' => 1,
                'reserved_download_bytes' => 0,
            ]);
        }

        $this->expectException(StorageOperationBudgetExceededException::class);
        $ledger->recordRequest($volume, 'GET', $file->file_key, [], null, []);
    }

    public function test_arvan_get_rejects_unregistered_and_oversized_objects_before_network_io(): void
    {
        $volume = $this->volume();
        $ledger = app(StorageOperationLedger::class);

        try {
            $ledger->recordRequest($volume, 'GET', 'unregistered/object.bin', [], null, []);
            $this->fail('Unknown object keys must not be downloaded from the Arvan bucket.');
        } catch (StorageOperationBudgetExceededException) {
            $this->assertTrue(true);
        }

        $oversized = $this->managedBundle($volume, 8 * 1024 * 1024 + 1);
        $this->expectException(StorageOperationBudgetExceededException::class);
        $ledger->recordRequest($volume, 'GET', $oversized->file_key, [], null, []);
    }

    public function test_combined_monthly_transfer_limit_counts_upload_bytes_before_sending(): void
    {
        $volume = $this->volume();
        $this->seedUsage($volume, uploadBytes: 16_000_000_000 - 1);

        $this->expectException(StorageOperationBudgetExceededException::class);
        app(StorageOperationLedger::class)->recordRequest($volume, 'PUT', 'bundle.bin', [], 'xx', []);
    }

    private function volume(): StorageVolume
    {
        return StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan operation budget test',
            'provider' => 'arvan',
            'driver' => 's3',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test-access-key', 'secret' => 'test-secret-key'],
            'capacity_bytes' => 4_500_000_000,
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
            'metadata' => [],
        ]);
    }

    private function managedBundle(StorageVolume $volume, int $size): StorageManagedFile
    {
        $key = 'ai-knowledge-bundle/'.bin2hex(random_bytes(8)).'.json.enc';

        return StorageManagedFile::create([
            'storage_volume_id' => $volume->id,
            'drive_key' => 'iran_primary',
            'file_key' => $key,
            'file_key_hash' => hash('sha256', $key),
            'original_name' => 'bundle.json.enc',
            'mime' => 'application/vnd.farast.knowledge-bundle',
            'size_bytes' => $size,
            'checksum' => hash('sha256', $key),
            'classification' => 'critical',
            'source_module' => 'ai-knowledge-bundle',
            'source_type' => \App\Models\StoreProductDocument::class,
            'source_id' => 1,
            'product_id' => 1,
            'visibility' => 'private',
            'status' => 'active',
            'metadata' => [],
        ]);
    }

    private function seedUsage(
        StorageVolume $volume,
        int $requestCount = 0,
        int $uploadBytes = 0,
        int $downloadBytes = 0,
        int $reservedDownloadBytes = 0,
        int $unknownDownloads = 0
    ): void {
        DB::table('storage_volume_usage_monthly')->insert([
            'storage_volume_id' => $volume->id,
            'usage_month' => now()->utc()->format('Y-m'),
            'connection_fingerprint' => 'prior-credentials',
            'volume_name' => $volume->name,
            'drive_key' => 'iran_primary',
            'provider' => 'arvan',
            'endpoint_host' => 's3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'region' => 'ir-central1',
            'request_count' => $requestCount,
            'head_requests' => 0,
            'get_requests' => 0,
            'list_requests' => 0,
            'put_requests' => 0,
            'post_requests' => 0,
            'delete_requests' => 0,
            'other_requests' => 0,
            'multipart_requests' => 0,
            'failed_requests' => 0,
            'upload_bytes' => $uploadBytes,
            'download_bytes' => $downloadBytes,
            'reserved_download_bytes' => $reservedDownloadBytes,
            'unknown_downloads' => $unknownDownloads,
            'created_at' => now(),
            'updated_at' => now(),
            'last_request_at' => now(),
        ]);
    }
}
