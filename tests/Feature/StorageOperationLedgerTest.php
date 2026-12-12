<?php

namespace Tests\Feature;

use App\Models\StorageVolume;
use App\Services\Storage\S3CompatibleAdapter;
use App\Services\Storage\StorageOperationLedger;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class StorageOperationLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_counts_s3_methods_lists_and_observed_transfer_bytes_per_month(): void
    {
        $volume = $this->volume();
        $ledger = app(StorageOperationLedger::class);
        $list = $ledger->recordRequest($volume, 'GET', '', ['list-type' => '2'], null, []);
        $ledger->recordResponse($list, new Response(200, ['Content-Length' => '123'], ''));
        $put = $ledger->recordRequest($volume, 'PUT', 'knowledge/bundle.gz', [], 'abc', []);
        $ledger->recordResponse($put, new Response(200));
        $head = $ledger->recordRequest($volume, 'HEAD', 'knowledge/bundle.gz', [], null, []);
        $ledger->recordResponse($head, new Response(200, ['Content-Length' => '999']));

        $this->assertDatabaseHas('storage_volume_usage_monthly', [
            'storage_volume_id' => $volume->id,
            'usage_month' => now()->utc()->format('Y-m'),
            'request_count' => 3,
            'head_requests' => 1,
            'get_requests' => 1,
            'list_requests' => 1,
            'put_requests' => 1,
            'upload_bytes' => 3,
            'download_bytes' => 123,
            'unknown_downloads' => 0,
        ]);
    }

    public function test_it_counts_failed_attempts_and_get_responses_without_content_length_as_unknown(): void
    {
        $volume = $this->volume();
        $ledger = app(StorageOperationLedger::class);
        $token = $ledger->recordRequest($volume, 'GET', 'knowledge/bundle.gz', [], null, []);
        $ledger->recordFailure($token);
        $ledger->recordResponse($token, new Response(503, ['Content-Length' => '7'], 'failure'));
        $unknown = $ledger->recordRequest($volume, 'GET', 'knowledge/other.gz', [], null, []);
        $ledger->recordResponse($unknown, new Response(200, [], 'payload'));

        $this->assertDatabaseHas('storage_volume_usage_monthly', [
            'storage_volume_id' => $volume->id,
            'usage_month' => now()->utc()->format('Y-m'),
            'request_count' => 2,
            'get_requests' => 2,
            'failed_requests' => 1,
            'unknown_downloads' => 1,
            'download_bytes' => 7,
        ]);
    }

    public function test_connection_changes_are_separated_without_persisting_credentials(): void
    {
        $volume = $this->volume();
        $ledger = app(StorageOperationLedger::class);
        $ledger->recordRequest($volume, 'HEAD', '', [], null, []);
        $volume->forceFill([
            'bucket' => 'farast-knowledge-next',
            'credentials' => ['key' => 'new-access-key', 'secret' => 'new-secret-key'],
        ])->save();
        $ledger->recordRequest($volume->fresh(), 'HEAD', '', [], null, []);

        $rows = DB::table('storage_volume_usage_monthly')
            ->where('storage_volume_id', $volume->id)
            ->where('usage_month', now()->utc()->format('Y-m'))
            ->get();
        $this->assertCount(2, $rows);
        $this->assertSame('farast-knowledge', $rows->first()->bucket);
        $this->assertSame('farast-knowledge-next', $rows->last()->bucket);
        $serialized = json_encode($rows->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('secret-key', $serialized);
        $this->assertStringNotContainsString('access-key', $serialized);
    }

    public function test_it_fails_closed_before_any_s3_request_when_the_ledger_migration_is_missing(): void
    {
        $volume = $this->volume();
        Schema::drop('storage_volume_usage_monthly');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('دفتر ثبت مصرف S3 نصب نشده است');
        app(StorageOperationLedger::class)->recordRequest($volume, 'HEAD', '', [], null, []);
    }

    public function test_it_counts_each_multipart_request_including_part_uploads(): void
    {
        $volume = $this->volume();
        $ledger = app(StorageOperationLedger::class);
        $ledger->recordRequest($volume, 'POST', 'backup.zip', ['uploads' => ''], null, []);
        $ledger->recordRequest($volume, 'PUT', 'backup.zip', ['partNumber' => '1', 'uploadId' => 'upload-1'], 'part', []);
        $ledger->recordRequest($volume, 'POST', 'backup.zip', ['uploadId' => 'upload-1'], '<Complete/>', []);
        $ledger->recordRequest($volume, 'DELETE', 'backup.zip', ['uploadId' => 'upload-1'], null, []);

        $this->assertDatabaseHas('storage_volume_usage_monthly', [
            'storage_volume_id' => $volume->id,
            'usage_month' => now()->utc()->format('Y-m'),
            'request_count' => 4,
            'put_requests' => 1,
            'post_requests' => 2,
            'delete_requests' => 1,
            'multipart_requests' => 4,
            'upload_bytes' => 15,
        ]);
    }

    public function test_s3_adapter_stops_before_network_io_when_the_ledger_cannot_record_an_attempt(): void
    {
        $volume = $this->volume();
        $ledger = Mockery::mock(StorageOperationLedger::class);
        $ledger->shouldReceive('recordRequest')->once()->andThrow(new RuntimeException('ledger unavailable'));
        $this->app->instance(StorageOperationLedger::class, $ledger);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ledger unavailable');
        (new S3CompatibleAdapter())->probe($volume);
    }

    private function volume(): StorageVolume
    {
        return StorageVolume::create([
            'drive_key' => 'iran_primary',
            'name' => 'Arvan knowledge volume',
            'provider' => 'arvan',
            'driver' => 's3',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'region' => 'ir-central1',
            'bucket' => 'farast-knowledge',
            'credentials' => ['key' => 'test-access-key', 'secret' => 'test-secret-key'],
            'used_bytes' => 0,
            'object_count' => 0,
            'status' => 'healthy',
            'is_active' => true,
            'priority' => 1,
            'metadata' => [],
        ]);
    }
}
