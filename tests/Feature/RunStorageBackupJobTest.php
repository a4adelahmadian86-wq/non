<?php

namespace Tests\Feature;

use App\Jobs\RunStorageBackupJob;
use App\Models\StorageBackupRun;
use App\Services\Storage\StorageBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class RunStorageBackupJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_destination_failure_is_not_reported_as_a_clean_backup(): void
    {
        $request = StorageBackupRun::create([
            'backup_type' => 'manual',
            'source_name' => 'scheduler_request',
            'status' => 'queued',
            'metadata' => ['request_only' => true],
        ]);

        $backup = Mockery::mock(StorageBackupService::class);
        $backup->shouldReceive('runWeekly')
            ->once()
            ->with('manual')
            ->andReturn([
                ['volume_id' => 1, 'status' => 'completed'],
                ['volume_id' => 2, 'status' => 'failed'],
            ]);

        (new RunStorageBackupJob((int) $request->id))->handle($backup);

        $this->assertDatabaseHas('storage_backup_runs', [
            'id' => $request->id,
            'status' => 'failed',
            'error_message' => 'تکمیل بکاپ در 1 مقصد ناموفق بود.',
        ]);

        $this->assertSame(
            ['completed', 'failed'],
            array_column(
                (array) StorageBackupRun::query()->findOrFail($request->id)->metadata['destinations'],
                'status'
            )
        );
    }

    public function test_manual_backup_job_rechecks_requesting_admin_at_execution_time(): void
    {
        $actor = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]);
        $request = StorageBackupRun::create([
            'backup_type' => 'manual',
            'source_name' => 'manual_request',
            'status' => 'queued',
            'metadata' => ['request_only' => true, 'requested_by' => $actor->id],
        ]);

        // Simulate the original requester being demoted after enqueue but before execution.
        $actor->forceFill(['role' => 'user', 'access_control_managed' => true])->save();

        $backup = Mockery::mock(StorageBackupService::class);
        $backup->shouldNotReceive('runWeekly');

        (new RunStorageBackupJob((int) $request->id))->handle($backup);

        $this->assertDatabaseHas('storage_backup_runs', [
            'id' => $request->id,
            'status' => 'failed',
            'error_message' => 'درخواست‌دهنده هنگام اجرای بکاپ مجوز سراسری ذخیره‌سازی ندارد.',
        ]);
    }

    public function test_manual_backup_job_runs_for_a_still_authorized_main_admin(): void
    {
        $actor = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]);
        $request = StorageBackupRun::create([
            'backup_type' => 'manual',
            'source_name' => 'manual_request',
            'status' => 'queued',
            'metadata' => ['request_only' => true, 'requested_by' => $actor->id],
        ]);

        $backup = Mockery::mock(StorageBackupService::class);
        $backup->shouldReceive('runWeekly')
            ->once()
            ->with('manual')
            ->andReturn([['volume_id' => 1, 'status' => 'completed']]);

        (new RunStorageBackupJob((int) $request->id))->handle($backup);

        $this->assertDatabaseHas('storage_backup_runs', [
            'id' => $request->id,
            'status' => 'completed',
        ]);
        $this->assertSame(
            (int) $actor->id,
            (int) data_get(StorageBackupRun::query()->findOrFail($request->id)->metadata, 'requested_by')
        );
    }

}
