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
                'kind' => $definition['kind'], 'purpose' => $definition['purpose'], 'volumes' => $items,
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

        $defaultHealthCheckInterval = $data['drive_key'] === 'iran_primary' ? 1440 : 5;
        $healthCheckInterval = filter_var($connection['health_check_interval_minutes'] ?? $defaultHealthCheckInterval, FILTER_VALIDATE_INT);
        if ($healthCheckInterval === false || $healthCheckInterval < 5 || $healthCheckInterval > 1440) {
            return back()->withErrors(['connection_json' => 'فاصله بررسی سلامت باید عددی بین ۵ تا ۱۴۴۰ دقیقه باشد.'])->withInput($request->except('connection_json'));
        }
        if ($data['drive_key'] === 'iran_primary' && $healthCheckInterval !== 1440) {
            return back()->withErrors([
                'connection_json' => 'برای جلوگیری از مصرف غیرضروری عملیات رایگان آروان، بررسی خودکار درایو اصلی ایران حداقل روزی یک‌بار و دقیقاً هر ۱۴۴۰ دقیقه انجام می‌شود.',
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
                return back()->withErrors([
                    'connection_json' => 'این باکت آروان قبلاً در FARAST ثبت شده است؛ رکورد جدید نسازید و همان volume موجود را بررسی کنید.',
                ])->withInput($request->except('connection_json'));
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

            if (($limits['capacity_bytes'] ?? null) === null) {
                $limits['capacity_bytes'] = 4500000000;
            }
            if (($limits['capacity_bytes'] ?? 0) > 4500000000) {
                return back()->withErrors([
                    'connection_json' => 'سقف داخلی FARAST برای باکت رایگان آروان حداکثر ۴٫۵ میلیارد بایت است تا سهمیه ۵ گیگابایتی ناخواسته پر نشود.',
                ])->withInput($request->except('connection_json'));
            }
            if (($limits['max_file_bytes'] ?? null) === null) {
                $limits['max_file_bytes'] = 4294967296;
            }
            if (($limits['max_file_bytes'] ?? 0) > 4294967296) {
                return back()->withErrors([
                    'connection_json' => 'برای فضای رایگان آروان، حداکثر اندازه هر فایل در FARAST برابر ۴ گیگابایت تنظیم می‌شود.',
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
            'used_bytes' => 0,
            'object_count' => 0,
            'priority' => ((int) StorageVolume::query()->where('drive_key', $data['drive_key'])->max('priority')) + 100,
            'status' => 'unverified',
            'metadata' => [
                'provider_metadata' => (array) ($connection['metadata'] ?? []),
                'health_check_interval_minutes' => $healthCheckInterval,
            ],
        ]);

        try {
            $connections->verify($volume, false, true);
            return redirect()->route('admin.storage.index')->with('status', 'دسترسی احراز هویت‌شده به باکت بررسی و اتصال ثبت شد؛ هیچ فایل آزمایشی یا فهرست کاملی از اشیا خوانده نشد. مجوز نوشتن هنگام اولین آپلود واقعی بررسی می‌شود.');
        } catch (Throwable $e) {
            $this->recordVerificationFailure($volume, $e);
            return redirect()->route('admin.storage.index')->with('warning', 'اتصال ثبت شد اما آزمون سلامت ناموفق بود: '.$e->getMessage());
        }
    }

    public function updateArvanConnection(Request $request, StorageVolume $volume, StorageConnectionService $connections)
    {
        abort_unless($volume->drive_key === 'iran_primary' && $volume->driver === 's3', 404);

        $data = $request->validate([
            'connection_json' => ['required', 'string', 'max:16000'],
        ]);
        $connection = json_decode($data['connection_json'], true);
        if (! is_array($connection) || json_last_error() !== JSON_ERROR_NONE) {
            return back()->withErrors(['connection_json' => 'اطلاعات اتصال باید JSON معتبر باشد.']);
        }

        $credentials = (array) ($connection['credentials'] ?? []);
        $endpoint = rtrim(trim((string) ($connection['endpoint'] ?? '')), '/');
        $region = strtolower(trim((string) ($connection['region'] ?? '')));
        $bucket = trim((string) ($connection['bucket'] ?? ''));
        $accessKey = trim((string) ($credentials['key'] ?? ''));
        $secretKey = trim((string) ($credentials['secret'] ?? ''));
        $parsedEndpoint = parse_url($endpoint);

        if (($connection['provider'] ?? null) !== 'arvan'
            || ($connection['driver'] ?? null) !== 's3'
            || $region !== 'ir-central1'
            || $endpoint !== 'https://s3.ir-central1.arvanstorage.ir'
            || $bucket !== 'farast-knowledge-ir'
            || $accessKey === ''
            || $secretKey === ''
            || ! is_array($parsedEndpoint)
            || strtolower((string) ($parsedEndpoint['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parsedEndpoint['host'] ?? '')) !== 's3.ir-central1.arvanstorage.ir'
            || isset($parsedEndpoint['port'])
            || isset($parsedEndpoint['user'])
            || isset($parsedEndpoint['pass'])
            || isset($parsedEndpoint['query'])
            || isset($parsedEndpoint['fragment'])) {
            return back()->withErrors([
                'connection_json' => 'مقادیر اتصال آروان معتبر نیست. provider=arvan، driver=s3، region=ir-central1، endpoint=https://s3.ir-central1.arvanstorage.ir و bucket=farast-knowledge-ir را دقیق وارد کنید؛ Access Key و Secret Key نیز الزامی‌اند.',
            ]);
        }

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
                        \\App\\Models\\StoreProduct::class,
                        \\App\\Models\\StoreProductFile::class,
                        \\App\\Models\\StoreProductDocumentArtifact::class,
                        \\App\\Models\\StoreProductImage::class,
                        \\App\\Models\\StoreProductPreview::class,
                    ]);
            })
            ->count();

        if ($legacyProductObjects > 0) {
            return back()->withErrors([
                'connection_json' => 'تا زمان بررسی و خارج‌کردن فایل‌های محصول قدیمی از درایو ایران، اتصال آروان برای پایگاه دانش مجاز نیست.',
            ]);
        }

        $duplicateVolumes = StorageVolume::query()
            ->where('drive_key', 'iran_primary')
            ->where('driver', 's3')
            ->where('bucket', $bucket)
            ->where('endpoint', $endpoint)
            ->where('id', '!=', $volume->id)
            ->get();

        if ($duplicateVolumes->contains(fn (StorageVolume $duplicate): bool => $duplicate->files()->exists())) {
            return back()->withErrors([
                'connection_json' => 'یک اتصال تکراری به همین باکت دارای فایل‌های ثبت‌شده است؛ برای جلوگیری از قطع ارجاع بسته‌های دانش، ابتدا باید همان volume دارای فایل را اصلاح کنید.',
            ]);
        }

        foreach ($duplicateVolumes as $duplicate) {
            $duplicate->update([
                'is_active' => false,
                'status' => 'unverified',
                'last_checked_at' => null,
                'last_success_at' => null,
                'capabilities' => null,
                'metadata' => array_merge((array) $duplicate->metadata, [
                    'duplicate_of_volume_id' => $volume->id,
                    'duplicate_disabled_at' => now()->toIso8601String(),
                ]),
            ]);
        }

        $storedCredentials = [
            'key' => $accessKey,
            'secret' => $secretKey,
            'bucket' => $bucket,
            'region' => $region,
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
        ];

        $volume->forceFill([
            'provider' => 'arvan',
            'region' => $region,
            'endpoint' => $endpoint,
            'bucket' => $bucket,
            'credentials' => $storedCredentials,
            'capacity_bytes' => min((int) ($volume->capacity_bytes ?: 4500000000), 4500000000),
            'max_file_bytes' => min((int) ($volume->max_file_bytes ?: 4294967296), 4294967296),
            'is_active' => true,
            'status' => 'unverified',
            'last_checked_at' => null,
            'last_success_at' => null,
            'capabilities' => null,
            'metadata' => array_merge((array) $volume->metadata, [
                'health_check_interval_minutes' => 1440,
                'last_error' => null,
                'health_check_failures' => 0,
                'health_check_next_at' => null,
                'inventory_error' => null,
            ]),
        ])->save();

        try {
            $connections->verify($volume->fresh(), false, true);
            return redirect()->route('admin.storage.volume', $volume)->with('status', 'اطلاعات محرمانه به‌صورت رمزنگاری‌شده ذخیره شد و دسترسی احرازشده به باکت آروان موفق بود. هنوز هیچ فایل آزمایشی یا فایل محصولی ارسال نشده است.');
        } catch (Throwable $exception) {
            $this->recordVerificationFailure($volume->fresh(), $exception);
            return redirect()->route('admin.storage.volume', $volume)->with('warning', 'اطلاعات اتصال ذخیره شد اما بررسی دسترسی باکت ناموفق بود: '.$exception->getMessage());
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
            $connections->verify($volume, false, true);
            return back()->with('status', 'دسترسی احراز هویت‌شده به باکت بررسی شد؛ هیچ فایل آزمایشی آپلود/حذف و هیچ فهرست کاملی از اشیا خوانده نشد.');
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