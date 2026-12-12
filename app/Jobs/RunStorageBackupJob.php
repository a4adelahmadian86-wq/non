<?php

namespace App\Jobs;

use App\Models\StorageBackupRun;
use App\Models\User;
use App\Services\AuthorizationService;
use App\Services\Storage\StorageBackupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunStorageBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Network retries happen inside StorageBackupService against the same archive and object key.
    // Keep the queue attempt at one so a worker restart cannot rebuild and reread a full source snapshot.
    public int $tries = 1;
    public int $timeout = 14400;

    public function __construct(public readonly int $requestRunId)
    {
        $this->onConnection('backups')->onQueue('backups');
    }

    public function handle(StorageBackupService $backup): void
    {
        $request = StorageBackupRun::findOrFail($this->requestRunId);
        if ($request->status !== 'queued') {
            return;
        }

        // Manual backups are privileged operations. Re-check the original actor
        // at execution time so a demoted/revoked requester cannot use a queued job.
        if ($request->source_name === 'manual_request') {
            $actorId = (int) data_get($request->metadata, 'requested_by', 0);
            $actor = $actorId > 0 ? User::query()->find($actorId) : null;
            if (! $actor || ! $this->canRunManualBackup($actor)) {
                $request->update([
                    'status' => 'failed',
                    'completed_at' => now(),
                    'error_message' => 'درخواست‌دهنده هنگام اجرای بکاپ مجوز سراسری ذخیره‌سازی ندارد.',
                ]);

                return;
            }
        }

        $request->update(['status' => 'running', 'started_at' => now(), 'error_message' => null]);

        try {
            $results = $backup->runWeekly((string) $request->backup_type);
            $completed = collect($results)->where('status', 'completed')->count();
            $failed = collect($results)->where('status', 'failed')->count();
            $request->update([
                'status' => $completed > 0 && $failed === 0 ? 'completed' : 'failed',
                'completed_at' => now(),
                'metadata' => array_merge((array) $request->metadata, ['destinations' => $results]),
                'error_message' => $failed > 0
                    ? "تکمیل بکاپ در {$failed} مقصد ناموفق بود."
                    : ($completed === 0 ? 'هیچ مقصدی بکاپ را با موفقیت تکمیل نکرد.' : null),
            ]);
        } catch (\Throwable $exception) {
            $request->update(['status' => 'failed', 'completed_at' => now(), 'error_message' => mb_substr($exception->getMessage(), 0, 1000)]);
            throw $exception;
        }
    }

    private function canRunManualBackup(User $actor): bool
    {
        $authorization = app(AuthorizationService::class);
        $scope = $authorization->effectiveScope($actor);
        $rank = (array) config('farast_admin.scope_rank', [
            'global' => 0,
            'organization' => 1,
            'team' => 2,
            'own' => 3,
        ]);

        return ($rank[$scope] ?? 4) <= ($rank['global'] ?? 0)
            && $authorization->allowsWithinEffectiveScope($actor, 'integrations.manage', $scope);
    }

    public function failed(\Throwable $exception): void
    {
        StorageBackupRun::whereKey($this->requestRunId)->update([
            'status' => 'failed',
            'completed_at' => now(),
            'error_message' => mb_substr($exception->getMessage(), 0, 1000),
        ]);
    }
}