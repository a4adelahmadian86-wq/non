<?php

namespace Tests\Feature;

use App\Models\StorageVolume;
use App\Services\StorageConnectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Mockery;
use Tests\TestCase;

class VerifyArvanKnowledgeVolumeCommandTest extends TestCase
{
    use RefreshDatabase;

    private function volume(): StorageVolume
    {
        return StorageVolume::query()->create([
            'drive_key' => 'iran_primary',
            'name' => 'FARAST AI Knowledge',
            'provider' => 'arvan',
            'driver' => 's3',
            'region' => 'ir-central1',
            'endpoint' => 'https://s3.ir-central1.arvanstorage.ir',
            'bucket' => 'farast-knowledge-ir',
            'credentials' => ['key' => 'test-access-key', 'secret' => 'test-secret-key'],
            'is_active' => true,
            'status' => 'healthy',
        ]);
    }

    public function test_verifies_the_exact_arvan_knowledge_volume_with_read_only_inventory(): void
    {
        $volume = $this->volume();
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->withArgs(fn ($candidate, $refreshInventory, $skipInventory, $verifyWriteAccess) =>
                $candidate->id === $volume->id
                && $refreshInventory === true
                && $skipInventory === false
                && $verifyWriteAccess === false
            )
            ->andReturn(['inventory_refreshed' => true, 'inventory_error' => null]);
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->assertSame(0, Artisan::call('storage:verify-arvan-knowledge-volume'));
    }

    public function test_prefers_the_credentialed_record_when_duplicate_rows_exist_for_the_same_bucket(): void
    {
        $withoutCredentials = $this->volume();
        $withoutCredentials->credentials = [];
        $withoutCredentials->save();

        $withCredentials = $this->volume();
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->withArgs(fn ($candidate) => $candidate->id === $withCredentials->id)
            ->andReturn(['inventory_refreshed' => true, 'inventory_error' => null]);
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->assertSame(0, Artisan::call('storage:verify-arvan-knowledge-volume'));
    }

    public function test_fails_when_read_only_inventory_cannot_be_verified(): void
    {
        $this->volume();
        $connections = Mockery::mock(StorageConnectionService::class);
        $connections->shouldReceive('verify')
            ->once()
            ->andReturn(['inventory_refreshed' => false, 'inventory_error' => 'AccessDenied']);
        $this->app->instance(StorageConnectionService::class, $connections);

        $this->assertSame(1, Artisan::call('storage:verify-arvan-knowledge-volume'));
    }
}
