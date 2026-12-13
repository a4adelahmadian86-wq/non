<?php

namespace App\Console\Commands;

use App\Models\StoreProductIngestion;
use App\Models\StoreProductIntakeSession;
use App\Services\Storage\StorageManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PruneProductIngestions extends Command
{
    protected $signature = 'farast:prune-product-ingestions {--limit=200}';
    protected $description = 'Delete expired unconfirmed product files and abandoned file-first intake assets.';

    public function handle(StorageManager $storage): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $removed = 0;
        $failed = 0;

        StoreProductIngestion::query()
            ->where(function ($query): void {
                // Expired preflight assets and post-commit cancellation cleanup
                // are both retried here. A pending cancellation is independent
                // of the original upload expiry.
                $query->where('status', 'cleanup_pending')
                    ->orWhere(function ($expired): void {
                        $expired->where(function ($active): void {
                            $active->where('status', 'inspected')
                                ->orWhere(function ($intake): void {
                                    $intake->whereNull('product_id')->where('status', 'uploaded');
                                });
                        })->where('expires_at', '<=', now());
                    });
            })
            ->orderBy('expires_at')
            ->limit($limit)
            ->get()
            ->each(function (StoreProductIngestion $ingestion) use ($storage, &$removed, &$failed) {
                try {
                    $pendingCancellation = $ingestion->status === 'cleanup_pending';
                    if (filled($ingestion->storage_disk) && filled($ingestion->storage_path)) {
                        $storage->delete((string) $ingestion->storage_disk, (string) $ingestion->storage_path);
                    } elseif ($pendingCancellation && $ingestion->managed_file_id) {
                        throw new \RuntimeException('intake_managed_file_reference_incomplete');
                    } elseif (filled($ingestion->staging_path) && ! in_array($ingestion->staging_path, ['expired', 'cancelled'], true)) {
                        $disk = Storage::disk($ingestion->staging_disk ?: 'private');
                        if ($disk->exists($ingestion->staging_path) && ! $disk->delete($ingestion->staging_path)) {
                            throw new \RuntimeException('expired_intake_quarantine_delete_failed');
                        }
                    }

                    $ingestion->update([
                        'status' => $pendingCancellation ? 'rejected' : 'expired',
                        'staging_path' => $pendingCancellation
                            ? ($ingestion->antivirus_status === 'infected' ? 'rejected' : 'cancelled')
                            : 'expired',
                        'storage_disk' => null,
                        'storage_path' => null,
                        'managed_file_id' => null,
                        'supervisor_status' => $pendingCancellation
                            ? ($ingestion->antivirus_status === 'infected' ? 'blocked' : 'cancelled')
                            : 'expired',
                    ]);
                    $removed++;
                } catch (Throwable $exception) {
                    $failed++;
                    Log::warning('Expired product intake asset cleanup failed; it will be retried', [
                        'ingestion_id' => $ingestion->id,
                        'intake_session_id' => $ingestion->intake_session_id,
                        'exception' => class_basename($exception),
                    ]);
                }
            });

        StoreProductIntakeSession::query()
            ->where('expires_at', '<=', now())
            ->whereNotIn('status', ['submitted', 'completed', 'cancelled', 'expired'])
            ->update(['status' => 'expired']);

        $this->info("Removed {$removed} expired product intake asset(s); {$failed} cleanup(s) will be retried.");
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
