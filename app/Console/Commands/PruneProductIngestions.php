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
                // Existing-product uploads still use the original preflight
                // flow and have a non-null product_id. Intake uploads are
                // product-less until the catalog record is committed.
                $query->where('status', 'inspected')
                    ->orWhere(function ($intake): void {
                        $intake->whereNull('product_id')->where('status', 'uploaded');
                    });
            })
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->limit($limit)
            ->get()
            ->each(function (StoreProductIngestion $ingestion) use ($storage, &$removed, &$failed) {
                try {
                    if ($ingestion->status === 'uploaded' && filled($ingestion->storage_disk) && filled($ingestion->storage_path)) {
                        $storage->delete((string) $ingestion->storage_disk, (string) $ingestion->storage_path);
                    } elseif (filled($ingestion->staging_path) && ! in_array($ingestion->staging_path, ['expired', 'cancelled'], true)) {
                        $disk = Storage::disk($ingestion->staging_disk ?: 'private');
                        if ($disk->exists($ingestion->staging_path) && ! $disk->delete($ingestion->staging_path)) {
                            throw new \RuntimeException('expired_intake_quarantine_delete_failed');
                        }
                    }

                    $ingestion->update([
                        'status' => 'expired',
                        'staging_path' => 'expired',
                        'storage_disk' => null,
                        'storage_path' => null,
                        'managed_file_id' => null,
                        'supervisor_status' => 'expired',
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
