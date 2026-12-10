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
        'iran_primary' => [
            'title' => 'مخزن پایگاه دانش هوش مصنوعی',
            'region' => 'ایران',
            'kind' => 'knowledge',
            'purpose' => 'فقط بسته‌های دانش مشتق‌شده و پالایش‌شده؛ فایل اصلی محصول، تصویر، کاور، پیش‌نمایش و صوت محصول در این درایو ممنوع است.',
        ],
        'iran_backup' => [
            'title' => 'بکاپ ایران',
            'region' => 'ایران',
            'kind' => 'backup',
            'purpose' => 'مقصد مستقل نسخه‌های پشتیبان.',
        ],
        'foreign_primary' => [
            'title' => 'فضای ذخیره‌سازی عملیاتی خارج',
            'region' => 'خارج از ایران',
            'kind' => 'operational',
            'purpose' => 'فضای غیرایرانی برای فایل‌های عملیاتی و فایل‌های محصولات.',
        ],
        'foreign_backup' => [
            'title' => 'بکاپ خارج',
            'region' => 'خارج از ایران',
            'kind' => 'backup',
            'purpose' => 'مقصد نسخه‌های پشتیبان رمزنگاری‌شده.',
        ],
    ];

    public function index(?StorageConnectionService $connections = null)
    {
        // Only registered S3 endpoints are remote storage connections. Local
        // staging disks and historical logical drive definitions are not buckets.
        $volumes = StorageVolume::uniquePhysicalConnections(
            StorageVolume::query()->where('driver', 's3')
                ->orderBy('drive_key')->orderBy('priority')->get()
        )->groupBy('drive_key');

        $inventory = StorageManagedFile::query()->where('status', '!=', 'deleted')
            ->selectRaw('drive_key, SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as pending_count', ['pending_transfer', 'transfer_error'])
            ->groupBy('drive_key')->get()->keyBy('drive_key');

        $drives = collect(self::DRIVES)->map(function (array $definition, string $key) use ($volumes, $inventory) {
            $items = $volumes->get($key, collect());
            if ($items->isEmpty()) return null;

            $files = $inventory->get($key);
            $inventoryKnown = $items->every(function (StorageVolume $volume): bool {
                return filled(data_get($volume->metadata, 'inventory_checked_at'))
                    && is_numeric(data_get($volume->metadata, 'inventory_snapshot_used_bytes'))
                    && is_numeric(data_get($volume->metadata, 'inventory_snapshot_object_count'))
                    && ! filled(data_get($volume->metadata, 'inventory_error'));
            });
            $hasInternalCaps = $items->every(fn (StorageVolume $volume) => $volume->capacity_bytes !== null);

            return [
                'key' => $key, 'title' => $definition['title'], 'region' => $definition['region'],
                'kind' => $definition['kind'], 'purpose' => $definition['purpose'], 'volumes' => $items,
                // Optional FARAST safety cap; this is never provider quota.
                'internal_cap' => $hasInternalCaps ? $items->sum('capacity_bytes') : null,
                'used' => $inventoryKnown ? (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($volume->metadata, 'inventory_snapshot_used_bytes')) : null,
                'objects' => $inventoryKnown ? (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($volume->metadata, 'inventory_snapshot_object_count')) : null,
                'usage_label' => $inventoryKnown && $items->every(fn (StorageVolume $volume) => data_get($volume->metadata, 'inventory_source') === 'arvan_bucket_metrics') ? 'مصرف اعلامی آروان' : 'اندازه اشیای فهرست‌شده',
                'objects_label' => $inventoryKnown && $items->every(fn (StorageVolume $volume) => data_get($volume->metadata, 'inventory_source') === 'arvan_bucket_metrics') ? 'تعداد اشیای آروان' : 'تعداد اشیای فهرست‌شده',
                'inventory_known' => $inventoryKnown,
                'pending' => (int) ($files->pending_count ?? 0),
                'healthy' => $items->where('status', 'healthy')->count(),
            ];
        })->filter()->values();

        $driveOptions = collect(self::DRIVES)->map(fn (array $definition, string $key) => [
            'key' => $key,
            'title' => $definition['title'],
            'purpose' => $definition['purpose'],
        ]);

        return view('admin.storage.index', compact('drives', 'driveOptions'));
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
        if (in_array($data['drive_key'], ['iran_primary', 'foreign_backup', 'iran_backup'], true) && $healthCheckInterval !== 1440) {
            return back()->withErrors([
                'connection_json' => 'برای جلوگیری از مصرف غیرضروری عملیات ذخیره‌سازی، بررسی خودکار درایوهای اصلی، پشتیبان ایران و پشتیبان خارجی دقیقاً هر ۱۴۴۰ دقیقه انجام می‌شود.',
            ])->withInput($request->except('connection_json'));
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
        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $provider = trim((string) ($connection['provider'] ?? $host));
        $name = trim((string) ($connection['name'] ?? (($bucket !== '' ? $bucket.' · ' : '').($provider ?: 'فضای ذخیره‌سازی جدید'))));
        if ($name === '') $name = 'فضای ذخیره‌سازی جدید';

        $isArvanEndpoint = str_contains(strtolower($provider), 'arvan')
            || str_ends_with(strtolower($host), '.arvanstorage.ir')
            || strtolower($host) === 'arvanstorage.ir';
        if (! app()->environment('testing') && $data['drive_key'] === 'iran_primary' && $bucket !== 'farast-knowledge-ir') {
            return back()->withErrors([
                'connection_json' => 'درایو iran_primary فقط مجاز به استفاده از باکت اختصاصی farast-knowledge-ir است.',
            ])->withInput($request->except('connection_json'));
        }

        if ($isArvanEndpoint && $data['drive_key'] !== 'iran_primary') {
            return back()->withErrors([
                'connection_json' => 'آروان فقط برای مخزن اختصاصی پایگاه دانش هوش مصنوعی مجاز است و نمی‌تواند به درایو فایل‌های عملیاتی یا بکاپ متصل شود.',
            ])->withInput($request->except('connection_json'));
        }

        $isTigrisEndpoint = strtolower($provider) === 'tigris' || strtolower($host) === 't3.storage.dev';
        if ($isTigrisEndpoint && $data['drive_key'] !== 'foreign_backup') {
            return back()->withErrors([
                'connection_json' => 'Tigris فقط برای درایو اختصاصی پشتیبان خارجی مجاز است.',
            ])->withInput($request->except('connection_json'));
        }
        if ($data['drive_key'] === 'foreign_backup') {
            $region = strtolower(trim((string) ($connection['region'] ?? ($credentials['region'] ?? ''))));
            $endpointPath = (string) ($parsedEndpoint['path'] ?? '');
            $bucketValid = preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $bucket) === 1;
            $pathStyle = filter_var($credentials['use_path_style_endpoint'] ?? $connection['use_path_style_endpoint'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($driver !== 's3'
                || strtolower($provider) !== 'tigris'
                || strtolower($host) !== 't3.storage.dev'
                || $region !== 'auto'
                || isset($parsedEndpoint['port'])
                || ($endpointPath !== '' && $endpointPath !== '/')
                || $pathStyle
                || ! $bucketValid
                || trim((string) ($credentials['key'] ?? $connection['key'] ?? '')) === ''
                || trim((string) ($credentials['secret'] ?? $connection['secret'] ?? '')) === '') {
                return back()->withErrors([
                    'connection_json' => 'درایو foreign_backup فقط با Tigris S3، endpoint دقیق https://t3.storage.dev، Region برابر auto، آدرس virtual-hosted (بدون path-style) و کلیدهای معتبر مجاز است.',
                ])->withInput($request->except('connection_json'));
            }

            $provider = 'tigris';
            $endpoint = 'https://t3.storage.dev';
            $connection['region'] = 'auto';
            $credentials['region'] = 'auto';
            $credentials['endpoint'] = 'https://t3.storage.dev';
            $credentials['use_path_style_endpoint'] = false;
        }

        $existingTigrisVolume = null;
        if ($data['drive_key'] === 'foreign_backup' && strtolower($provider) === 'tigris') {
            $existingTigrisVolume = StorageVolume::query()
                ->where('drive_key', 'foreign_backup')
                ->where('driver', 's3')
                ->where('provider', 'tigris')
                ->orderByDesc('is_active')
                ->orderBy('priority')
                ->first();
        }

        $existingArvanVolume = null;
        if ($isArvanEndpoint && $data['drive_key'] === 'iran_primary') {
            $normalizedEndpoint = strtolower(rtrim($endpoint, '/'));
            $duplicateArvanBucket = StorageVolume::query()
                ->where('driver', 's3')
                ->where('bucket', $bucket)
                ->get()
                ->first(function (StorageVolume $existing) use ($normalizedEndpoint): bool {
                    $existingEndpoint = strtolower(rtrim((string) $existing->endpoint, '/'));
                    $existingHost = strtolower((string) parse_url($existingEndpoint, PHP_URL_HOST));
                    $existingProvider = strtolower((string) $existing->provider);

                    return $existingEndpoint === $normalizedEndpoint
                        && ($existingProvider === 'arvan' || str_ends_with($existingHost, '.arvanstorage.ir'));
                });

            if ($duplicateArvanBucket) {
                if (in_array($duplicateArvanBucket->status, ['error', 'unverified'], true)) {
                    // Reuse a failed/incomplete registration so correcting a key
                    // never creates a duplicate volume or locks the administrator out.
                    $existingArvanVolume = $duplicateArvanBucket;
                } else {
                    return back()->withErrors([
                        'connection_json' => 'این باکت آروان قبلاً ثبت شده است؛ از همان volume موجود استفاده کنید و اتصال تکراری نسازید.',
                    ])->withInput($request->except('connection_json'));
                }
            }
        }

        if ($data['drive_key'] === 'iran_primary') {
            $legacyProductObjects = StorageManagedFile::query()
                ->where('drive_key', 'iran_primary')
                ->where('status', '!=', 'deleted')
                ->where(function ($query): void {
                    $query->where(function ($productRows): void {
                        $productRows->whereNotNull('product_id')
                            ->where(function ($module): void {
                                $module->whereNull('source_module')
                                    ->orWhere('source_module', '!=', 'ai-knowledge-bundle');
                            });
                    })
                        ->orWhere('source_module', 'like', '%product%')
                        ->orWhereIn('source_module', ['products', 'store-cover'])
                        ->orWhereIn('source_type', [
                            \App\Models\StoreProduct::class,
                            \App\Models\StoreProductFile::class,
                            \App\Models\StoreProductDocumentArtifact::class,
                            \App\Models\StoreProductImage::class,
                            \App\Models\StoreProductPreview::class,
                        ]);
                })
                ->count();

            if ($legacyProductObjects > 0) {
                return back()->withErrors([
                    'connection_json' => 'تا زمانی که فایل‌های محصول قدیمی از درایو ایران خارج و بررسی نشده‌اند، اتصال آروان برای پایگاه دانش مجاز نیست.',
                ])->withInput($request->except('connection_json'));
            }
        }

        if ($data['drive_key'] === 'iran_primary') {
            $region = strtolower(trim((string) ($connection['region'] ?? ($credentials['region'] ?? ''))));
            $allowedArvanRegions = [
                'ir-central1' => 's3.ir-central1.arvanstorage.ir',
            ];
            $bucketValid = preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $bucket) === 1;
            $endpointPath = (string) ($parsedEndpoint['path'] ?? '');
            if (strtolower($provider) !== 'arvan'
                || ! isset($allowedArvanRegions[$region])
                || strtolower($host) !== $allowedArvanRegions[$region]
                || isset($parsedEndpoint['port'])
                || ($endpointPath !== '' && $endpointPath !== '/')
                || ! $bucketValid) {
                return back()->withErrors([
                    'connection_json' => 'درایو اصلی ایران فقط برای endpoint فعال Standard ایران مرکزی (ir-central1) مجاز است. Endpoint و Region باید دقیقاً مطابق یکدیگر باشند و نام باکت فقط شامل حروف کوچک انگلیسی، عدد و خط تیره باشد. endpointهای در حال راه‌اندازی، اروپا و HiOps پذیرفته نمی‌شوند.',
                ])->withInput($request->except('connection_json'));
            }

            $provider = 'arvan';
            $connection['region'] = $region;
            $credentials['region'] = $region;
            $credentials['use_path_style_endpoint'] = true;
        }

        foreach (['key', 'secret', 'bucket', 'region', 'endpoint', 'use_path_style_endpoint'] as $key) {
            if (array_key_exists($key, $connection) && ! array_key_exists($key, $credentials)) {
                $credentials[$key] = $connection[$key];
            }
        }

        $volumeAttributes = [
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
            'status' => 'unverified',
        ];

        $existingVolume = $existingArvanVolume ?? $existingTigrisVolume;
        if ($existingVolume) {
            $metadata = (array) $existingVolume->metadata;
            $metadata['provider_metadata'] = (array) ($connection['metadata'] ?? []);
            $metadata['health_check_interval_minutes'] = $healthCheckInterval;
            unset($metadata['last_error'], $metadata['health_check_failures'], $metadata['health_check_next_at']);
            $existingVolume->update($volumeAttributes + ['metadata' => $metadata]);
            $volume = $existingVolume->fresh();
        } else {
            $volume = StorageVolume::create($volumeAttributes + [
                'used_bytes' => 0,
                'object_count' => 0,
                'priority' => ((int) StorageVolume::query()->where('drive_key', $data['drive_key'])->max('priority')) + 100,
                'metadata' => [
                    'provider_metadata' => (array) ($connection['metadata'] ?? []),
                    'health_check_interval_minutes' => $healthCheckInterval,
                ],
            ]);
        }

        try {
            $connections->verify($volume, true, false, true);
            return redirect()->route('admin.storage.index')->with('status', 'اتصال و مجوزهای نوشتن، خواندن و حذف تأیید شد؛ فایل آزمایشی حذف شد. موجودی کامل باکت هنگام ثبت اتصال اسکن نشد و فقط با درخواست صریح مدیر به‌روزرسانی می‌شود.');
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
            $verification = $connections->verify($volume, true, false, true);
            if (filled($verification['inventory_error'] ?? null)) {
                return back()->with('warning', 'اتصال با موفقیت تأیید شد و آزمون نوشتن، خواندن و حذف موفق بود؛ اما دریافت موجودی باکت در دسترس نیست. سلامت اتصال حفظ شد و موجودی به‌عنوان نامشخص نمایش داده می‌شود.');
            }

            return back()->with('status', 'دسترسی باکت و مجوزهای نوشتن، خواندن، حذف و فهرست اشیای واقعی باکت بررسی شد؛ فایل آزمایشی حذف و موجودی باکت به‌روزرسانی شد.');
        } catch (Throwable $e) {
            $this->recordVerificationFailure($volume, $e);
            return back()->with('warning', 'آزمون اتصال ناموفق بود: '.$e->getMessage());
        }
    }

    private function recordVerificationFailure(StorageVolume $volume, Throwable $exception): void
    {
        $interval = filter_var(data_get($volume->metadata, 'health_check_interval_minutes', 5), FILTER_VALIDATE_INT);
        $interval = $interval === false ? 5 : max(5, min(1440, $interval));
        $failureCount = max(0, (int) data_get($volume->metadata, 'health_check_failures', 0)) + 1;
        $backoffMinutes = min(1440, $interval * (2 ** min(5, $failureCount - 1)));
        $metadata = array_merge((array) $volume->metadata, [
            'last_error' => mb_substr($exception->getMessage(), 0, 500),
            'health_check_failures' => $failureCount,
            'health_check_next_at' => now()->addMinutes($backoffMinutes)->toIso8601String(),
        ]);
        $host = strtolower((string) parse_url((string) $volume->endpoint, PHP_URL_HOST));
        $isArvan = str_ends_with($host, '.arvanstorage.ir');
        if ($isArvan
            || str_contains($exception->getMessage(), 'فهرست اشیای باکت ناموفق بود')
            || str_contains($exception->getMessage(), 'موجودی ناقص ثبت نشد')) {
            // Once a refresh or connection check fails, an older snapshot is
            // no longer presented as current/verified usage.
            $metadata['inventory_attempted_at'] = now()->toIso8601String();
            $metadata['inventory_error'] = mb_substr($exception->getMessage(), 0, 400);
            unset(
                $metadata['inventory_source'],
                $metadata['inventory_snapshot_used_bytes'],
                $metadata['inventory_snapshot_object_count']
            );
        }

        $volume->update([
            'status' => 'error',
            'last_checked_at' => now(),
            'metadata' => $metadata,
        ]);
    }

    public function toggle(StorageVolume $volume)
    {
        $volume->update(['is_active' => ! $volume->is_active]);
        return back()->with('status', 'وضعیت اتصال به‌روزرسانی شد.');
    }

    public function destroy(StorageVolume $volume)
    {
        $hasManagedFiles = $volume->files()->whereNotIn('status', ['deleted'])->exists();
        $hasOrphanedObjects = StorageManagedFile::query()
            ->where('metadata->orphaned_source->volume_id', $volume->id)
            ->exists();
        $hasProviderObjects = (int) data_get($volume->metadata, 'inventory_snapshot_object_count', 0) > 0
            || (int) $volume->object_count > 0;
        $inventoryIsFresh = false;
        $inventoryCheckedAt = data_get($volume->metadata, 'inventory_checked_at');
        if ($volume->status === 'healthy'
            && is_string($inventoryCheckedAt)
            && $inventoryCheckedAt !== ''
            && is_numeric(data_get($volume->metadata, 'inventory_snapshot_used_bytes'))
            && is_numeric(data_get($volume->metadata, 'inventory_snapshot_object_count'))
            && ! filled(data_get($volume->metadata, 'inventory_error'))) {
            try {
                $inventoryIsFresh = \Illuminate\Support\Carbon::parse($inventoryCheckedAt)->gte(now()->subMinutes(30));
            } catch (\Throwable) {
                $inventoryIsFresh = false;
            }
        }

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