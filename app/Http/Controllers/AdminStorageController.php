<?php

namespace App\Http\Controllers;

use App\Models\StorageBackupRun;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Jobs\RunStorageBackupJob;
use App\Services\StorageConnectionService;
use App\Services\Storage\StorageManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

class AdminStorageController extends Controller
{
    private const DRIVES = [
        'iran_primary' => ['title' => 'فضای ذخیره‌سازی ایران', 'region' => 'ایران', 'kind' => 'operational'],
        'iran_backup' => ['title' => 'بکاپ ایران', 'region' => 'ایران', 'kind' => 'backup'],
        'foreign_primary' => ['title' => 'فضای ذخیره‌سازی خارج', 'region' => 'خارج از ایران', 'kind' => 'operational'],
        'foreign_backup' => ['title' => 'بکاپ خارج', 'region' => 'خارج از ایران', 'kind' => 'backup'],
    ];

    public function index()
    {
        $volumes = StorageVolume::withCount('files')->withSum('files', 'size_bytes')->orderBy('drive_key')->orderBy('priority')->get()->groupBy('drive_key');
        $inventory = StorageManagedFile::query()->where('status', '!=', 'deleted')
            ->selectRaw('drive_key, COUNT(*) as file_count, COALESCE(SUM(size_bytes), 0) as bytes_used, SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as pending_count', ['pending_transfer', 'transfer_error'])
            ->groupBy('drive_key')->get()->keyBy('drive_key');
        $drives = collect(self::DRIVES)->map(function (array $definition, string $key) use ($volumes, $inventory) {
            $items = $volumes->get($key, collect());
            $files = $inventory->get($key);
            return [
                'key' => $key, 'title' => $definition['title'], 'region' => $definition['region'],
                'kind' => $definition['kind'], 'volumes' => $items,
                'capacity' => $items->isNotEmpty() && $items->every(fn ($v) => $v->capacity_bytes !== null) ? $items->sum('capacity_bytes') : null,
                'used' => (int) $items->sum('used_bytes'),
                'files' => (int) $items->sum('object_count') + (int) ($files->pending_count ?? 0),
                'pending' => (int) ($files->pending_count ?? 0),
                'healthy' => $items->where('status', 'healthy')->count(),
            ];
        });

        return view('admin.storage.index', compact('drives'));
    }

    public function backups()
    {
        $backups = StorageBackupRun::with('volume')->where('source_name', '!=', 'snapshot_lock')->latest()->paginate(30);
        return view('admin.storage.backups', compact('backups'));
    }

    public function requestBackup()
    {
        abort_unless(config('storage_management.backup.encryption_key'), 422, 'کلید رمزنگاری بکاپ تنظیم نشده است.');
        abort_unless(StorageVolume::query()->where('drive_key', 'foreign_backup')->where('is_active', true)->where('status', 'healthy')->exists(), 422, 'ابتدا حداقل یک هاست سالم در درایو بکاپ خارجی متصل کنید.');

        $lock = Cache::lock('farast:backup:dispatch', 30);
        abort_unless($lock->get(), 409, 'درخواست دیگری برای شروع بکاپ در حال ثبت است؛ دوباره تلاش کنید.');

        try {
            \Illuminate\Support\Facades\Artisan::call('storage:recover-stale-backup-runs');
            abort_if(
                StorageBackupRun::query()
                    ->whereIn('source_name', ['scheduler_request', 'manual_request'])
                    ->whereIn('status', ['queued', 'running'])
                    ->exists(),
                409,
                'یک درخواست بکاپ در صف یا در حال اجراست؛ پس از پایان آن دوباره تلاش کنید.'
            );

            $run = StorageBackupRun::create([
                'backup_type' => 'manual',
                'source_name' => 'manual_request',
                'status' => 'queued',
                'metadata' => ['request_only' => true],
            ]);

            try {
                RunStorageBackupJob::dispatch($run->id);
            } catch (Throwable $exception) {
                $run->update([
                    'status' => 'failed',
                    'completed_at' => now(),
                    'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                ]);
                throw $exception;
            }

            return back()->with('status', 'درخواست بکاپ در صف اجرا قرار گرفت.');
        } finally {
            $lock->release();
        }
    }

    public function store(Request $request, StorageConnectionService $connections)
    {
        $data = $request->validate([
            'drive_key' => ['required', Rule::in(array_keys(self::DRIVES))],
            'connection_json' => ['required', 'string', 'max:16000'],
        ]);

        $connection = json_decode($data['connection_json'], true);
        if (! is_array($connection) || json_last_error() !== JSON_ERROR_NONE) {
            return back()->withErrors(['connection_json' => 'اطلاعات اتصال باید JSON معتبر باشد.'])->withInput($request->except('connection_json'));
        }

        $driver = (string) ($connection['driver'] ?? 's3');
        if ($driver !== 's3') {
            return back()->withErrors(['connection_json' => 'هاست‌های قابل افزودن باید API سازگار با S3 داشته باشند؛ فضای محلی فقط staging داخلی FARAST است و به‌عنوان هاست ثبت نمی‌شود.'])->withInput($request->except('connection_json'));
        }

        $limits = [];
        foreach (['capacity_bytes', 'file_limit', 'max_file_bytes'] as $field) {
            if (! array_key_exists($field, $connection)) {
                $limits[$field] = null;
                continue;
            }

            $value = filter_var($connection[$field], FILTER_VALIDATE_INT);
            if ($value === false || $value < 1) {
                return back()->withErrors(['connection_json' => "مقدار {$field} باید عدد صحیح مثبت باشد."])->withInput($request->except('connection_json'));
            }

            $limits[$field] = $value;
        }

        $defaultHealthCheckInterval = in_array($data['drive_key'], ['iran_primary', 'foreign_backup', 'iran_backup'], true) ? 1440 : 5;
        $healthCheckInterval = filter_var($connection['health_check_interval_minutes'] ?? $defaultHealthCheckInterval, FILTER_VALIDATE_INT);
        if ($healthCheckInterval === false || $healthCheckInterval < 5 || $healthCheckInterval > 1440) {
            return back()->withErrors(['connection_json' => 'فاصله بررسی سلامت باید عددی بین ۵ تا ۱۴۴۰ دقیقه باشد.'])->withInput($request->except('connection_json'));
        }

        $credentials = (array) ($connection['credentials'] ?? []);
        $endpoint = (string) ($connection['endpoint'] ?? ($credentials['endpoint'] ?? ''));
        if ($driver === 's3') {
            $parsedEndpoint = parse_url($endpoint);
            if (! is_array($parsedEndpoint)
                || strtolower((string) ($parsedEndpoint['scheme'] ?? '')) !== 'https'
                || empty($parsedEndpoint['host'])
                || isset($parsedEndpoint['user'])
                || isset($parsedEndpoint['pass'])
                || isset($parsedEndpoint['query'])
                || isset($parsedEndpoint['fragment'])) {
                return back()->withErrors(['connection_json' => 'Endpoint سرویس ذخیره‌سازی باید HTTPS معتبر و بدون اطلاعات محرمانه داخل URL باشد.'])->withInput($request->except('connection_json'));
            }
        }
        $bucket = (string) ($connection['bucket'] ?? ($credentials['bucket'] ?? ''));
        $host = strtolower((string) parse_url($endpoint, PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($endpoint, PHP_URL_SCHEME));
        $port = parse_url($endpoint, PHP_URL_PORT);
        $endpointPath = (string) parse_url($endpoint, PHP_URL_PATH);
        $provider = strtolower(trim((string) ($connection['provider'] ?? ($data['drive_key'] === 'foreign_backup' ? 'backblaze' : $host))));
        if ($data['drive_key'] === 'foreign_backup') {
            if (StorageVolume::query()->where('drive_key', 'foreign_backup')->where('is_active', true)->exists()) {
                return back()->withErrors([
                    'drive_key' => 'برای رعایت سقف مصرف رایگان، فقط یک مقصد بکاپ خارجی می‌تواند فعال باشد؛ مقصد فعلی را ویرایش یا غیرفعال کنید.',
                ])->withInput($request->except('connection_json'));
            }

            $region = strtolower((string) ($connection['region'] ?? ($credentials['region'] ?? '')));
            $pathStyleValue = $connection['use_path_style_endpoint'] ?? ($credentials['use_path_style_endpoint'] ?? true);
            $pathStyle = filter_var($pathStyleValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $validCommon = $driver === 's3'
                && $scheme === 'https'
                && ($port === null || $port === 443)
                && in_array($endpointPath, ['', '/'], true);

            if ($provider === 'backblaze') {
                $validEndpoint = preg_match('/^s3\.([a-z0-9-]+)\.backblazeb2\.com$/', $host, $matches) === 1;
                if (! $validCommon || ! $validEndpoint || $region === '' || $region !== strtolower($matches[1]) || $pathStyle !== true) {
                    return back()->withErrors([
                        'connection_json' => 'برای بکاپ رایگان Backblaze B2 باید endpoint دقیق ناحیه حساب، مانند https://s3.eu-central-003.backblazeb2.com، region مطابق همان endpoint و use_path_style_endpoint برابر true باشد.',
                    ])->withInput($request->except('connection_json'));
                }
                $credentials['region'] = $region;
                $credentials['use_path_style_endpoint'] = true;
            } elseif ($provider === 'tigris') {
                if (! $validCommon || $host !== 't3.storage.dev' || $region !== 'auto' || $pathStyle !== false) {
                    return back()->withErrors([
                        'connection_json' => 'برای Tigris Standard باید endpoint برابر https://t3.storage.dev، region برابر auto و use_path_style_endpoint برابر false باشد.',
                    ])->withInput($request->except('connection_json'));
                }
                $credentials['region'] = 'auto';
                $credentials['use_path_style_endpoint'] = false;
            } else {
                return back()->withErrors([
                    'connection_json' => 'برای جلوگیری از هزینه ناخواسته، مقصد بکاپ فقط می‌تواند Backblaze B2 یا Tigris Standard باشد.',
                ])->withInput($request->except('connection_json'));
            }
        }
        $name = trim((string) ($connection['name'] ?? (($bucket !== '' ? $bucket.' · ' : '').($provider ?: 'فضای ذخیره‌سازی جدید'))));
        if ($name === '') $name = 'فضای ذخیره‌سازی جدید';
        foreach (['key', 'secret', 'bucket', 'region', 'endpoint', 'use_path_style_endpoint'] as $key) {
            if (array_key_exists($key, $connection) && ! array_key_exists($key, $credentials)) {
                $credentials[$key] = $connection[$key];
            }
        }

        $volume = StorageVolume::create([
            'drive_key' => $data['drive_key'],
            'name' => mb_substr($name, 0, 120),
            'provider' => $provider !== '' ? mb_substr($provider, 0, 120) : null,
            'driver' => $driver,
            'region' => isset($connection['region']) ? mb_substr((string) $connection['region'], 0, 80) : (isset($credentials['region']) ? mb_substr((string) $credentials['region'], 0, 80) : null),
            'endpoint' => $endpoint ?: null,
            'bucket' => $bucket ?: null,
            'credentials' => $credentials,
            // Optional administrator-configured safety caps; S3 APIs do not expose plan quotas.
            'capacity_bytes' => $limits['capacity_bytes'],
            'file_limit' => $limits['file_limit'],
            'max_file_bytes' => $limits['max_file_bytes'],
            'priority' => ((int) StorageVolume::query()->where('drive_key', $data['drive_key'])->max('priority')) + 100,
            'status' => 'unverified',
            'metadata' => [
                'provider_metadata' => (array) ($connection['metadata'] ?? []),
                'health_check_interval_minutes' => $healthCheckInterval,
            ],
        ]);

        try {
            $connections->verify($volume, false, true);
            return redirect()->route('admin.storage.index')->with('status', 'اتصال با موفقیت بررسی و ثبت شد؛ موجودی کامل اشیا عمداً در این مرحله خوانده نشد.');
        } catch (Throwable $e) {
            $this->recordVerificationFailure($volume, $e);
            return redirect()->route('admin.storage.index')->with('warning', 'اتصال ثبت شد اما آزمون سلامت ناموفق بود: '.$e->getMessage());
        }
    }

    public function show(StorageVolume $volume)
    {
        $files = $volume->files()->whereNotIn('status', ['deleted'])->latest()->paginate(50);
        $backups = StorageBackupRun::where('storage_volume_id', $volume->id)->latest()->limit(30)->get();
        return view('admin.storage.volume', compact('volume', 'files', 'backups'));
    }

    public function downloadFile(StorageManagedFile $file, StorageManager $storage)
    {
        abort_unless(! in_array($file->status, ['deleted', 'delete_pending'], true), 404);
        $disk = (string) data_get($file->metadata, 'disk', $file->storage_volume_id ? 'storage_volume:'.$file->storage_volume_id : 'private');
        abort_unless($storage->exists($disk, $file->file_key), 404);

        $temporaryPath = tempnam(sys_get_temp_dir(), 'farast-admin-storage');
        abort_unless(is_string($temporaryPath), 503, 'ساخت فایل موقت برای دریافت ممکن نشد.');
        try {
            $storage->downloadTo($disk, $file->file_key, $temporaryPath);
        } catch (Throwable $exception) {
            @unlink($temporaryPath);
            throw $exception;
        }

        return response()->download($temporaryPath, $file->original_name, [
            'Content-Type' => $file->mime ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    public function verify(StorageVolume $volume, StorageConnectionService $connections)
    {
        try {
            $connections->verify($volume, true);
            return back()->with('status', 'آزمون خواندن، نوشتن و حذف موفق بود.');
        } catch (Throwable $e) {
            $this->recordVerificationFailure($volume, $e);
            return back()->with('warning', 'آزمون اتصال ناموفق بود: '.$e->getMessage());
        }
    }

    private function recordVerificationFailure(StorageVolume $volume, Throwable $exception): void
    {
        $defaultInterval = in_array($volume->drive_key, ['iran_primary', 'foreign_backup', 'iran_backup'], true) ? 1440 : 5;
        $interval = filter_var(data_get($volume->metadata, 'health_check_interval_minutes', $defaultInterval), FILTER_VALIDATE_INT);
        $interval = $interval === false ? $defaultInterval : max(5, min(1440, $interval));
        $failureCount = max(0, (int) data_get($volume->metadata, 'health_check_failures', 0)) + 1;
        $backoffMinutes = min(1440, $interval * (2 ** min(5, $failureCount - 1)));
        $metadata = array_merge((array) $volume->metadata, [
            'last_error' => mb_substr($exception->getMessage(), 0, 500),
            'health_check_failures' => $failureCount,
            'health_check_next_at' => now()->addMinutes($backoffMinutes)->toIso8601String(),
        ]);

        $volume->update([
            'status' => 'error',
            'last_checked_at' => now(),
            'metadata' => $metadata,
        ]);
    }

    public function toggle(StorageVolume $volume)
    {
        if (! $volume->is_active && $volume->drive_key === 'foreign_backup' && strtolower((string) $volume->provider) === 'tigris') {
            $anotherActiveTarget = StorageVolume::query()
                ->where('drive_key', 'foreign_backup')
                ->where('provider', 'tigris')
                ->where('is_active', true)
                ->where('id', '!=', $volume->id)
                ->exists();
            if ($anotherActiveTarget) {
                return back()->withErrors([
                    'storage' => 'برای جلوگیری از دوبرابر شدن خواندن آروان و مصرف سهمیه رایگان، فقط یک مقصد Tigris می‌تواند فعال باشد.',
                ]);
            }
        }

        $volume->update(['is_active' => ! $volume->is_active]);

        return back()->with('status', 'وضعیت اتصال به‌روزرسانی شد.');
    }

    public function destroy(StorageVolume $volume)
    {
        $hasManagedFiles = $volume->files()->whereNotIn('status', ['deleted'])->exists();
        $hasOrphanedObjects = StorageManagedFile::query()
            ->where('metadata->orphaned_source->volume_id', $volume->id)
            ->exists();
        $hasProviderObjects = (int) $volume->object_count > 0;
        $inventoryIsFresh = $volume->status === 'healthy'
            && $volume->last_checked_at
            && $volume->last_checked_at->gte(now()->subMinutes(30));

        abort_if(
            $hasManagedFiles || $hasOrphanedObjects || $hasProviderObjects || ! $inventoryIsFresh,
            409,
            'برای حذف امن، ابتدا اتصال را بررسی کنید و مطمئن شوید موجودی سرویس‌دهنده در ۳۰ دقیقه اخیر صفر بوده و هیچ فایل یا نسخه پشتیبانی باقی نمانده است.'
        );

        // The public files() relation intentionally hides deleted records. Detach
        // those historical rows through the unfiltered relation before deleting
        // the volume because the database foreign key is RESTRICT.
        $volume->allFiles()->where('status', 'deleted')->update(['storage_volume_id' => null]);
        StorageBackupRun::query()->where('storage_volume_id', $volume->id)->update(['storage_volume_id' => null]);
        $volume->delete();
        return redirect()->route('admin.storage.index')->with('status', 'اتصال حذف شد.');
    }
}