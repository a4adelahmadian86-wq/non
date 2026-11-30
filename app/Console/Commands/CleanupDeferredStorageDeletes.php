<?php

namespace App\Console\Commands;

use App\Services\Storage\StorageManager;
use Illuminate\Console\Command;

class CleanupDeferredStorageDeletes extends Command
{
    protected $signature = 'storage:cleanup-deferred-deletes {--limit=100}';
    protected $description = 'Finalize deferred object deletions and stale upload reservations';

    public function handle(StorageManager $storage): int
    {
        $count = $storage->cleanupDeferredDeletes(max(1, min(500, (int) $this->option('limit'))));
        $this->info("Cleaned {$count} deferred deletion(s) or stale upload reservation(s).");
        return self::SUCCESS;
    }
}