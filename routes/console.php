<?php

use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\WorkflowEngine;
use App\Services\StoreCartAbandonmentService;
use App\Models\SiteSetting;
use App\Services\Storage\ArvanObjectStorageUsageReports;

// پایان مهلت بازیابی حساب‌های درخواست حذف.
Schedule::command('farast:accounts:finalize-deletions')
    ->daily()
    ->withoutOverlapping(30);

// Operational health alerts are transition-aware and rate-limited through the shared cache.
Schedule::command('farast:observability:check')
    ->everyMinute()
    ->withoutOverlapping(5);

// Probe active storage providers and refresh provider-reported usage/counts.
Schedule::command('storage:check-volumes --limit=100')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// Retry staged uploads after remote storage becomes reachable; local staging is never pruned.
Schedule::command('storage:transfer-pending --limit=100')
    ->everyMinute()
    ->withoutOverlapping(10);

// Complete deletes that were intentionally deferred during a backup snapshot.
Schedule::command('storage:cleanup-deferred-deletes --limit=100')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// Reconcile abandoned capacity reservations; uncertain remote objects keep their
// reservation until cleanup is confirmed, so capacity is never undercounted.
Artisan::command('storage:cleanup-upload-reservations {--limit=100}', function (\App\Services\Storage\StorageManager $storage) {
    $cleaned = $storage->cleanupStaleUploadReservations((int) $this->option('limit'));
    $this->info("Cleaned {$cleaned} stale storage reservation(s).");

    return 0;
})->purpose('Reconcile expired and cleanup-pending storage capacity reservations');

Schedule::command('storage:cleanup-upload-reservations --limit=100')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);

// Recover abandoned backup jobs and snapshot locks before they block storage operations.
Schedule::command('storage:recover-stale-backup-runs')
    ->everyFifteenMinutes()
    ->withoutOverlapping(20);

// Encrypted weekly application backup to configured foreign backup volumes.
Schedule::command('storage:backup-weekly')
    ->weeklyOn(0, '02:00')
    ->withoutOverlapping(600);

Schedule::command('farast:purge-files')->daily();
Schedule::command('farast:prune-user-files')->dailyAt('03:20')->withoutOverlapping();
Schedule::command('farast:prune-product-ingestions --limit=200')->hourly()->withoutOverlapping();

// Recover abandoned document jobs only after the worker lease has safely expired.
Schedule::command('farast:recover-product-documents --limit=50')
    ->everyFiveMinutes()
    ->withoutOverlapping(30);

 // Re-run only documents that were extracted by the domestic offline node,
 // and only when the primary model provider is ready again.
 Schedule::command('farast:retry-offline-product-documents --limit=25')
    ->everyThirtyMinutes()
    ->withoutOverlapping(20);

// Process document ingestion and the default queue on cron-only/shared hosting.
// The worker exits when idle and is protected from overlapping scheduler launches.
Schedule::command('queue:work --queue=product-supervisor,documents,documents-audio,default --stop-when-empty --max-time=900 --timeout=900 --tries=3')
    ->everyMinute()
    ->withoutOverlapping(20)
    ->when(fn () => (bool) config('queue.scheduled_worker', true));

// Run long backup jobs on the first-party database-backed backups connection.
// A separate worker keeps the four-hour backup timeout independent of short document jobs.
Schedule::command('queue:work backups --queue=backups --stop-when-empty --max-time=900 --timeout=14400 --tries=1')
    ->everyMinute()
    ->withoutOverlapping(300)
    ->when(fn () => (bool) config('queue.scheduled_worker', true));

// Deliver durable SLA alerts outside ticket transactions; failed deliveries are retried with backoff.
Artisan::command('support:deliver-sla-alerts {--limit=10}', function (\App\Services\SupportSlaAlertOutboxService $outbox) {
    $delivered = $outbox->processPending((int) $this->option('limit'));
    $this->info("Delivered {$delivered} SLA alert(s).");

    return 0;
})->purpose('Deliver and retry durable support SLA alert outbox entries');

Schedule::command('support:deliver-sla-alerts --limit=10')
    ->everyMinute()
    ->withoutOverlapping(10);

// پایش SLA پشتیبانی — هر ۱۵ دقیقه
Schedule::command('support:check-sla')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->when(fn () => config('support.monitor_enabled', true));


// انتشار اعلان‌هایی که زمان شروع‌شان رسیده و هنوز broadcast نشده‌اند
Schedule::command('announcements:broadcast-due')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Retry failed workflow steps without replaying steps that already completed.
Artisan::command('farast:workflows:retry {--limit=50}', function (WorkflowEngine $engine) {
    $completed = $engine->retryFailedEvents((int) $this->option('limit'));
    $this->info("Completed {$completed} retried workflow step(s).");
})->purpose('Retry failed FARAST workflow event steps');

Schedule::command('farast:workflows:retry --limit=50')
    ->everyMinute()
    ->withoutOverlapping();

// Move legacy support attachments out of the public web root in bounded batches.
Schedule::command('farast:secure-ticket-attachments --limit=100')
    ->everyFiveMinutes()
    ->withoutOverlapping();


Artisan::command('store:carts:process-abandoned {--limit=200}', function (StoreCartAbandonmentService $service) {
    $count = $service->process((int) $this->option('limit'));
    $this->info("Recorded {$count} consented abandoned-cart signal(s).");
})->purpose('Process consented abandoned store carts for smart discount marketing');

Schedule::command('store:recover-payments --limit=50')
    ->everyFiveMinutes()
    ->withoutOverlapping(15);

Schedule::command('store:carts:process-abandoned --limit=200')
    ->everyThirtyMinutes()
    ->withoutOverlapping();

Artisan::command('store:marketing:prune-signals {--limit=5000}', function () {
    if (! Schema::hasTable('farast_workflow_events')) {
        $this->info('Marketing signal storage is not installed; nothing to prune.');
        return 0;
    }

    $days = max(7, min(180, (int) SiteSetting::read('marketing_signal_retention_days', 90)));
    $limit = max(100, min(20000, (int) $this->option('limit')));
    $ids = DB::table('farast_workflow_events')
        ->where('event_type', 'like', 'marketing.%')
        ->where('created_at', '<', now()->subDays($days))
        ->orderBy('id')
        ->limit($limit)
        ->pluck('id');

    if ($ids->isNotEmpty()) {
        DB::table('farast_workflow_events')->whereIn('id', $ids)->delete();
    }

    $this->info('Pruned '.$ids->count().' expired marketing signal(s).');
    return 0;
})->purpose('Delete first-party marketing signals after the retention period');

Schedule::command('store:marketing:prune-signals --limit=5000')
    ->dailyAt('03:45')
    ->withoutOverlapping();


Artisan::command('storage:verify-arvan-knowledge-volume', function (\App\Services\StorageConnectionService $connections) {
    $volumes = \App\Models\StorageVolume::query()
        ->where('drive_key', 'iran_primary')
        ->where('driver', 's3')
        ->where('provider', 'arvan')
        ->where('region', 'ir-central1')
        ->where('endpoint', 'https://s3.ir-central1.arvanstorage.ir')
        ->where('bucket', 'farast-knowledge-ir')
        ->where('is_active', true)
        ->get()
        ->filter(function (\App\Models\StorageVolume $volume): bool {
            $credentials = (array) ($volume->credentials ?? []);
            return filled($credentials['key'] ?? null) && filled($credentials['secret'] ?? null);
        });

    $unique = \App\Models\StorageVolume::uniquePhysicalConnections($volumes);
    if ($unique->count() !== 1) {
        $this->error('اتصال فعال و یکتای باکت خصوصی دانش آروان پیدا نشد.');
        return 1;
    }

    $volume = $unique->first();
    $result = $connections->verify($volume, true, false, false);
    if (! ($result['inventory_refreshed'] ?? false) || filled($result['inventory_error'] ?? null)) {
        $this->error('اتصال برقرار شد اما موجودی اولیهٔ باکت تأیید نشد؛ مجوز ListBucket یا گزارش موجودی آروان را بررسی کن.');
        return 1;
    }

    $this->info('اتصال خصوصی و موجودی اولیهٔ باکت آروان با موفقیت تأیید شد؛ هیچ فایلی نوشته یا حذف نشد.');
    return 0;
})->purpose('Verify the private Arvan AI knowledge volume and refresh its read-only inventory');

Artisan::command('storage:refresh-arvan-usage-reports {--force}', function (ArvanObjectStorageUsageReports $reports) {
    $volumes = \App\Models\StorageVolume::query()
        ->where('driver', 's3')
        ->where('provider', 'arvan')
        ->where('drive_key', 'iran_primary')
        ->where('bucket', 'farast-knowledge-ir')
        ->where('is_active', true)
        ->get();

    if (! config('storage_management.arvan.management_api_key')) {
        $this->warn('Arvan Management API key is not configured; account usage reports were not requested.');
        return 0;
    }

    $refreshed = 0;
    $failed = 0;
    foreach (\App\Models\StorageVolume::uniquePhysicalConnections($volumes) as $volume) {
        try {
            $reports->refresh($volume, (bool) $this->option('force'));
            $refreshed++;
        } catch (\Throwable $exception) {
            $failed++;
            $this->error('Volume #'.$volume->id.': '.$exception->getMessage());
        }
    }

    $this->info("Arvan usage reports refreshed: {$refreshed}; failed: {$failed}.");
    return $failed > 0 ? 1 : 0;
})->purpose('Fetch read-only Arvan Object Storage account usage reports');

Schedule::command('storage:refresh-arvan-usage-reports')
    ->dailyAt('04:30')
    ->withoutOverlapping(30);
