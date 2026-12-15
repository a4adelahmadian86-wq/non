<?php

namespace App\Http\Controllers;

use App\Models\StorageBackupRun;
use App\Exceptions\StorageOperationBudgetExceededException;
use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Jobs\RunStorageBackupJob;
use App\Services\StorageConnectionService;
use App\Services\Storage\StorageManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        'iran_product_primary' => [
            'title' => 'مخزن عملیاتی محصولات ایران',
            'region' => 'ایران (شبکه قابل‌مشاهده؛ مبدأ نیازمند تأیید)',
            'kind' => 'operational',
            'purpose' => 'فایل اصلی محصولات، تصاویر، کاورها، پیش‌نمایش‌ها و رسانه‌های محصول؛ مستقل از مخزن بسته‌های دانش هوش مصنوعی. موقعیت IP عمومی Files.ir در شبکه ایران است، اما محل فیزیکی مبدأ ذخیره‌سازی باید از ارائه‌دهنده تأیید شود.',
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
            'purpose' => 'فضای غیرایرانی برای فایل‌های غیرمحصولی و داده‌های عملیاتی.',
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
        // Only registered remote S3 and Files.ir connections are shown. Local
        // staging disks and historical logical drive definitions are not hosts.
        $volumes = StorageVolume::uniquePhysicalConnections(
            StorageVolume::query()->whereIn('driver', ['s3', 'filesir'])
                ->orderBy('drive_key')->orderBy('priority')->get()
        )->groupBy('drive_key');

        $inventory = StorageManagedFile::query()->where('status', '!=', 'deleted')
            ->selectRaw('drive_key, SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as pending_count', ['pending_transfer', 'transfer_error'])
            ->groupBy('drive_key')->get()->keyBy('drive_key');
        $usageLedgerAvailable = Schema::hasTable('storage_volume_usage_monthly');
        $reservedDownloadColumnAvailable = $usageLedgerAvailable && Schema::hasColumn('storage_volume_usage_monthly', 'reserved_download_bytes');
        $usageByVolume = collect();
        if ($usageLedgerAvailable) {
            $volumeIds = $volumes->flatten(1)->pluck('id')->all();
            if ($volumeIds !== []) {
                $usageByVolume = DB::table('storage_volume_usage_monthly')
                    ->whereIn('storage_volume_id', $volumeIds)
                    ->where('usage_month', now()->utc()->format('Y-m'))
                    ->select('storage_volume_id')
                    ->selectRaw('SUM(request_count) as request_count')
                    ->selectRaw('SUM(head_requests) as head_requests')
                    ->selectRaw('SUM(get_requests) as get_requests')
                    ->selectRaw('SUM(list_requests) as list_requests')
                    ->selectRaw('SUM(put_requests) as put_requests')
                    ->selectRaw('SUM(post_requests) as post_requests')
                    ->selectRaw('SUM(delete_requests) as delete_requests')
                    ->selectRaw('SUM(other_requests) as other_requests')
                    ->selectRaw('SUM(multipart_requests) as multipart_requests')
                    ->selectRaw('SUM(failed_requests) as failed_requests')
                    ->selectRaw('SUM(upload_bytes) as upload_bytes')
                    ->selectRaw('SUM(download_bytes) as download_bytes')
                    ->when($reservedDownloadColumnAvailable,
                        fn ($query) => $query->selectRaw('SUM(reserved_download_bytes) as reserved_download_bytes'),
                        fn ($query) => $query->selectRaw('0 as reserved_download_bytes'))
                    ->selectRaw('SUM(unknown_downloads) as unknown_downloads')
                    ->groupBy('storage_volume_id')
                    ->get()
                    ->keyBy('storage_volume_id');
            }
        }


        $reservationTotals = collect();
        if (Schema::hasTable('storage_volume_reservations')) {
            $reservationTotals = DB::table('storage_volume_reservations as r')
                ->join('storage_volumes as v', 'v.id', '=', 'r.storage_volume_id')
                ->whereIn('v.driver', ['s3', 'filesir'])
                ->where(function ($query): void {
                    $query->whereIn('r.status', ['cleanup_pending', 'cleaning'])
                        ->orWhere(function ($active): void {
                            $active->where('r.status', 'active')
                                ->where(function ($expiry): void {
                                    $expiry->whereNull('r.expires_at')->orWhere('r.expires_at', '>', now());
                                });
                        });
                })
                ->select('v.drive_key')
                ->selectRaw('COALESCE(SUM(r.bytes), 0) as reserved_bytes')
                ->selectRaw('COALESCE(SUM(r.objects), 0) as reserved_objects')
                ->selectRaw('SUM(CASE WHEN r.status IN (?, ?) THEN 1 ELSE 0 END) as cleanup_pending_count', ['cleanup_pending', 'cleaning'])
                ->groupBy('v.drive_key')
                ->get()
                ->keyBy('drive_key');
        }

        $drives = collect(self::DRIVES)->map(function (array $definition, string $key) use ($volumes, $inventory, $reservationTotals, $usageByVolume, $usageLedgerAvailable) {
            $items = $volumes->get($key, collect());
            if ($items->isEmpty()) return null;

            $items->each(function (StorageVolume $volume) use ($usageByVolume, $usageLedgerAvailable): void {
                $usage = $usageByVolume->get($volume->id);
                $volume->setAttribute('monthly_usage', [
                    'available' => $usageLedgerAvailable && $volume->driver === 's3',
                    'requests' => (int) data_get($usage, 'request_count', 0),
                    'upload_bytes' => (int) data_get($usage, 'upload_bytes', 0),
                    'download_bytes' => (int) data_get($usage, 'download_bytes', 0),
                    'reserved_download_bytes' => (int) data_get($usage, 'reserved_download_bytes', 0),
                    'failed' => (int) data_get($usage, 'failed_requests', 0),
                    'other' => (int) data_get($usage, 'other_requests', 0),
                    'unknown_downloads' => (int) data_get($usage, 'unknown_downloads', 0),
                ]);
            });

            $files = $inventory->get($key);
            $reservations = $reservationTotals->get($key);
            $inventoryKnown = $items->every(function (StorageVolume $volume): bool {
                return filled(data_get($volume->metadata, 'inventory_checked_at'))
                    && is_numeric(data_get($volume->metadata, 'inventory_snapshot_used_bytes'))
                    && is_numeric(data_get($volume->metadata, 'inventory_snapshot_object_count'))
                    && ! filled(data_get($volume->metadata, 'inventory_error'));
            });
            $effectiveVolumeCap = function (StorageVolume $volume) use ($key): ?int {
                $configured = $volume->capacity_bytes === null ? null : max(0, (int) $volume->capacity_bytes);
                if ($volume->driver === 'filesir') {
                    $providerCapacity = data_get($volume->metadata, 'provider_total_bytes');
                    $providerCapacity = is_numeric($providerCapacity) ? max(0, (int) $providerCapacity) : null;
                    if ($providerCapacity === null) {
                        $remaining = data_get($volume->metadata, 'provider_remaining_bytes');
                        if (is_numeric($remaining)) {
                            $providerCapacity = max(0, (int) $volume->used_bytes) + max(0, (int) $remaining);
                        }
                    }
                    if ($configured === null) return $providerCapacity;
                    return $providerCapacity === null ? $configured : min($configured, $providerCapacity);
                }
                $isArvanKnowledge = $key === 'iran_primary'
                    && $volume->driver === 's3'
                    && strtolower((string) $volume->provider) === 'arvan'
                    && $volume->bucket === 'farast-knowledge-ir';
                if ($isArvanKnowledge) {
                    return min((int) ($configured ?? 4_500_000_000), 4_500_000_000);
                }

                return $configured;
            };
            $hasInternalCaps = $items->every(fn (StorageVolume $volume) => $effectiveVolumeCap($volume) !== null);

            return [
                'key' => $key, 'title' => $definition['title'], 'region' => $definition['region'],
                'kind' => $definition['kind'], 'purpose' => $definition['purpose'], 'volumes' => $items,
                // The Arvan ceiling remains effective even when no optional cap was submitted.
                'internal_cap' => $hasInternalCaps ? $items->sum(fn (StorageVolume $volume) => (int) $effectiveVolumeCap($volume)) : null,
                'used' => $inventoryKnown ? (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($volume->metadata, 'inventory_snapshot_used_bytes')) : null,
                'objects' => $inventoryKnown ? (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($volume->metadata, 'inventory_snapshot_object_count')) : null,
                'usage_label' => $inventoryKnown && $items->every(fn (StorageVolume $volume) => data_get($volume->metadata, 'inventory_source') === 'arvan_bucket_metrics') ? 'مصرف اعلامی آروان' : ($inventoryKnown && $items->every(fn (StorageVolume $volume) => data_get($volume->metadata, 'inventory_source') === 'filesir_account_usage_managed_index') ? 'مصرف کل حساب Files.ir' : 'اندازه اشیای فهرست‌شده'),
                'objects_label' => $inventoryKnown && $items->every(fn (StorageVolume $volume) => data_get($volume->metadata, 'inventory_source') === 'arvan_bucket_metrics') ? 'تعداد اشیای آروان' : ($inventoryKnown && $items->every(fn (StorageVolume $volume) => data_get($volume->metadata, 'inventory_source') === 'filesir_account_usage_managed_index') ? 'فایل‌های ثبت‌شده در FARAST' : 'تعداد اشیای فهرست‌شده'),
                'inventory_known' => $inventoryKnown,
                'pending' => (int) ($files->pending_count ?? 0),
                'reserved_bytes' => (int) ($reservations->reserved_bytes ?? 0),
                'reserved_objects' => (int) ($reservations->reserved_objects ?? 0),
                'cleanup_pending' => (int) ($reservations->cleanup_pending_count ?? 0),
                'monthly_usage' => [
                    'available' => $usageLedgerAvailable && $items->every(fn (StorageVolume $volume) => $volume->driver === 's3'),
                    'requests' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'request_count', 0)),
                    'head' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'head_requests', 0)),
                    'get' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'get_requests', 0)),
                    'list' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'list_requests', 0)),
                    'put' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'put_requests', 0)),
                    'post' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'post_requests', 0)),
                    'delete' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'delete_requests', 0)),
                    'other' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'other_requests', 0)),
                    'multipart' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'multipart_requests', 0)),
                    'failed' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'failed_requests', 0)),
                    'upload_bytes' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'upload_bytes', 0)),
                    'download_bytes' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'download_bytes', 0)),
                    'reserved_download_bytes' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'reserved_download_bytes', 0)),
                    'unknown_downloads' => (int) $items->sum(fn (StorageVolume $volume) => (int) data_get($usageByVolume->get($volume->id), 'unknown_downloads', 0)),
                ],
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
                'metadata' => ['request_only' => true, 'requested_by' => (int) auth()->id()],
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
        $isFilesIrForm = $request->input('driver') === 'filesir';
        $data = $request->validate([
            'drive_key' => ['required', Rule::in(array_keys(self::DRIVES))],
            'connection_json' => [$isFilesIrForm ? 'nullable' : 'required', 'string', 'max:16000'],
            'driver' => ['nullable', Rule::in(['filesir'])],
            'workspace_id' => [$isFilesIrForm ? 'required' : 'nullable', 'integer', 'min:0'],
            'password' => [$isFilesIrForm ? 'required' : 'nullable', 'string', 'max:4000'],
        ]);

        if ($isFilesIrForm) {
            $connection = [
                'driver' => 'filesir',
                'provider' => 'files.ir',
                'endpoint' => 'https://my.files.ir/api/v1',
                'workspace_id' => (int) $data['workspace_id'],
                'credentials' => ['api_key' => trim((string) $data['password'])],
            ];
            foreach (['capacity_bytes', 'file_limit', 'max_file_bytes'] as $limitField) {
                if ($request->filled($limitField)) {
                    $connection[$limitField] = $request->input($limitField);
                }
            }
        } else {
            $connection = json_decode($data['connection_json'], true);
            if (! is_array($connection) || json_last_error() !== JSON_ERROR_NONE) {
                return back()->withErrors(['connection_json' => 'اطلاعات اتصال باید JSON معتبر باشد.'])->withInput($request->except(['connection_json', 'password']));
            }
        }

        $driver = (string) ($connection['driver'] ?? 's3');
        if (! in_array($driver, ['s3', 'filesir'], true)) {
            return back()->withErrors(['connection_json' => 'درایور پشتیبانی‌شده فقط S3 یا Files.ir است؛ فضای محلی صرفاً staging داخلی FARAST است.'])->withInput($request->except(['connection_json', 'password']));
        }

        $limits = [];
        foreach (['capacity_bytes', 'file_limit', 'max_file_bytes'] as $field) {
            if (! array_key_exists($field, $connection)) {
                $limits[$field] = null;
                continue;
            }

            $value = filter_var($connection[$field], FILTER_VALIDATE_INT);
            if ($value === false || $value < 1) {
                return back()->withErrors(['connection_json' => "مقدار {$field} باید عدد صحیح مثبت باشد."])->withInput($request->except(['connection_json', 'password']));
            }

            $limits[$field] = $value;
        }

        $defaultHealthCheckInterval = $driver === 'filesir' ? 60 : ($data['drive_key'] === 'iran_primary' ? 1440 : 5);
        $healthCheckInterval = filter_var($connection['health_check_interval_minutes'] ?? $defaultHealthCheckInterval, FILTER_VALIDATE_INT);
        if ($healthCheckInterval === false || $healthCheckInterval < 5 || $healthCheckInterval > 1440) {
            return back()->withErrors(['connection_json' => 'فاصله بررسی سلامت باید عددی بین ۵ تا ۱۴۴۰ دقیقه باشد.'])->withInput($request->except(['connection_json', 'password']));
        }
        if ($data['drive_key'] === 'iran_primary' && $healthCheckInterval !== 1440) {
            return back()->withErrors([
                'connection_json' => 'برای جلوگیری از مصرف غیرضروری عملیات رایگان آروان، بررسی خودکار درایو اصلی ایران حداقل روزی یک‌بار و دقیقاً هر ۱۴۴۰ دقیقه انجام می‌شود.',
            ])->withInput($request->except(['connection_json', 'password']));
        }

        $credentials = (array) ($connection['credentials'] ?? []);
        $endpoint = (string) ($connection['endpoint'] ?? ($credentials['endpoint'] ?? ''));
        if ($driver === 'filesir') {
            $endpoint = rtrim($endpoint !== '' ? $endpoint : 'https://my.files.ir/api/v1', '/');
            $parsedFilesIr = parse_url($endpoint);
            if (! is_array($parsedFilesIr)
                || strtolower((string) ($parsedFilesIr['scheme'] ?? '')) !== 'https'
                || strtolower((string) ($parsedFilesIr['host'] ?? '')) !== 'my.files.ir'
                || (isset($parsedFilesIr['port']) && (int) $parsedFilesIr['port'] !== 443)
                || rtrim((string) ($parsedFilesIr['path'] ?? ''), '/') !== '/api/v1'
                || isset($parsedFilesIr['user']) || isset($parsedFilesIr['pass'])
                || isset($parsedFilesIr['query']) || isset($parsedFilesIr['fragment'])) {
                return back()->withErrors(['connection_json' => 'نشانی API فایلز باید دقیقاً HTTPS://my.files.ir/api/v1 و بدون اطلاعات محرمانه داخل URL باشد.'])->withInput($request->except(['connection_json', 'password']));
            }
            $apiKey = trim((string) ($credentials['api_key'] ?? ''));
            $workspaceId = filter_var($connection['workspace_id'] ?? ($credentials['workspace_id'] ?? null), FILTER_VALIDATE_INT);
            if ($apiKey === '' || $workspaceId === false || $workspaceId === null || $workspaceId < 0) {
                return back()->withErrors(['connection_json' => 'برای Files.ir واردکردن credentials.api_key و workspace_id معتبر الزامی است.'])->withInput($request->except(['connection_json', 'password']));
            }
            $accountFingerprint = hash('sha256', $apiKey);
            $existingFilesIrAccount = StorageVolume::query()
                ->where('driver', 'filesir')
                ->get()
                ->first(function (StorageVolume $existing) use ($accountFingerprint): bool {
                    $existingKey = trim((string) data_get($existing->credentials, 'api_key', ''));

                    return $existingKey !== '' && hash_equals($accountFingerprint, hash('sha256', $existingKey));
                });
            if ($existingFilesIrAccount) {
                return back()->withErrors(['connection_json' => 'این حساب Files.ir قبلاً ثبت شده است؛ برای جلوگیری از دوباره‌شماری سهمیه، همان اتصال را استفاده کنید یا ابتدا اتصال قبلی را حذف کنید.'])->withInput($request->except(['connection_json', 'password']));
            }
            $credentials['api_key'] = $apiKey;
            $credentials['workspace_id'] = (int) $workspaceId;
            $credentials['bucket'] = (string) $workspaceId;
            $bucket = (string) $workspaceId;
            $provider = 'files.ir';
            if ($data['drive_key'] !== 'iran_product_primary') {
                return back()->withErrors(['connection_json' => 'Files.ir برای فایل‌های محصول فقط در درایو عملیاتی محصولات ثبت می‌شود؛ IP عمومی آن در شبکه ایران است، اما محل فیزیکی مبدأ ذخیره‌سازی باید از ارائه‌دهنده تأیید شود. مخزن دانش هوش مصنوعی و مقصد بکاپ خارجی جدا می‌مانند.'])->withInput($request->except(['connection_json', 'password']));
            }
        } elseif ($driver === 's3') {
            $parsedEndpoint = parse_url($endpoint);
            if (! is_array($parsedEndpoint)
                || strtolower((string) ($parsedEndpoint['scheme'] ?? '')) !== 'https'
                || empty($parsedEndpoint['host'])
                || isset($parsedEndpoint['user'])
                || isset($parsedEndpoint['pass'])
                || isset($parsedEndpoint['query'])
                || isset($parsedEndpoint['fragment'])) {
                return back()->withErrors(['connection_json' => 'Endpoint سرویس ذخیره‌سازی باید HTTPS معتبر و بدون اطلاعات محرمانه داخل URL باشد.'])->withInput($request->except(['connection_json', 'password']));
            }
        }
        $bucket = $driver === 'filesir'
            ? (string) ($credentials['workspace_id'] ?? '')
            : (string) ($connection['bucket'] ?? ($credentials['bucket'] ?? ''));
        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $provider = trim((string) ($connection['provider'] ?? ($driver === 'filesir' ? 'files.ir' : $host)));
        $name = trim((string) ($connection['name'] ?? (($bucket !== '' ? $bucket.' · ' : '').($provider ?: 'فضای ذخیره‌سازی جدید'))));
        if ($name === '') $name = 'فضای ذخیره‌سازی جدید';

        $isArvanEndpoint = $driver === 's3' && (str_contains(strtolower($provider), 'arvan')
            || str_ends_with(strtolower($host), '.arvanstorage.ir')
            || strtolower($host) === 'arvanstorage.ir');
        if (! app()->environment('testing') && $data['drive_key'] === 'iran_primary' && $bucket !== 'farast-knowledge-ir') {
            return back()->withErrors([
                'connection_json' => 'درایو iran_primary فقط مجاز به استفاده از باکت اختصاصی farast-knowledge-ir است.',
            ])->withInput($request->except(['connection_json', 'password']));
        }

        if ($isArvanEndpoint && $data['drive_key'] !== 'iran_primary') {
            return back()->withErrors([
                'connection_json' => 'آروان فقط برای مخزن اختصاصی پایگاه دانش هوش مصنوعی مجاز است و نمی‌تواند به درایو فایل‌های عملیاتی یا بکاپ متصل شود.',
            ])->withInput($request->except(['connection_json', 'password']));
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
                    ])->withInput($request->except(['connection_json', 'password']));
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
                ])->withInput($request->except(['connection_json', 'password']));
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
                ])->withInput($request->except(['connection_json', 'password']));
            }

            $provider = 'arvan';
            $connection['region'] = $region;
            $credentials['region'] = $region;
            $credentials['use_path_style_endpoint'] = true;
            $limits['capacity_bytes'] = min($limits['capacity_bytes'] ?? 4_500_000_000, 4_500_000_000);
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

        if ($existingArvanVolume
            && Schema::hasTable('storage_volume_reservations')
            && DB::table('storage_volume_reservations')->where('storage_volume_id', $existingArvanVolume->id)->exists()) {
            return back()->withErrors([
                'connection_json' => 'تا زمان تعیین تکلیف رزروهای فعال یا پاک‌سازی‌نشده، تغییر endpoint، bucket یا کلیدهای این اتصال مجاز نیست.',
            ])->withInput($request->except(['connection_json', 'password']));
        }

        if ($existingArvanVolume) {
            $metadata = (array) $existingArvanVolume->metadata;
            $metadata['provider_metadata'] = (array) ($connection['metadata'] ?? []);
            $metadata['health_check_interval_minutes'] = $healthCheckInterval;
            unset($metadata['last_error'], $metadata['health_check_failures'], $metadata['health_check_next_at']);
            $existingArvanVolume->update($volumeAttributes + ['metadata' => $metadata]);
            $volume = $existingArvanVolume->fresh();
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
            $verification = $connections->verify($volume, false, true, true);
            if ($driver === 'filesir' && empty($verification['inventory_refreshed'])) {
                return redirect()->route('admin.storage.index')->with('warning', 'اتصال و دسترسی Workspace تأیید شد، اما سهمیه حساب دریافت نشد؛ برای جلوگیری از عبور از سقف حساب، آپلودهای جدید به Files.ir تا تأیید مجدد سهمیه متوقف می‌مانند.');
            }

            return redirect()->route('admin.storage.index')->with('status', $driver === 'filesir'
                ? 'اتصال Files.ir و Workspace تأیید شد؛ فایل آزمایشی حذف و سهمیه حساب دریافت شد.'
                : 'دسترسی باکت و مجوزهای نوشتن، خواندن و حذف بررسی شد؛ فایل آزمایشی حذف شد. برای جلوگیری از فهرست‌برداری پرهزینه، موجودی کامل هنگام ثبت اتصال اسکن نشد.');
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
                return back()->with('warning', $volume->driver === 'filesir'
                    ? 'اتصال Files.ir تأیید شد، اما دریافت سهمیه حساب ناموفق بود؛ مقدار مصرف به‌عنوان نامشخص نمایش داده می‌شود.'
                    : 'اتصال با موفقیت تأیید شد و آزمون نوشتن، خواندن و حذف موفق بود؛ اما دریافت موجودی باکت در دسترس نیست. سلامت اتصال حفظ شد و موجودی به‌عنوان نامشخص نمایش داده می‌شود.');
            }

            return back()->with('status', $volume->driver === 'filesir'
                ? 'دسترسی API و Workspace فایلز بررسی شد؛ فایل آزمایشی حذف و مصرف کل حساب و نمایه فایل‌های FARAST به‌روزرسانی شد.'
                : 'دسترسی باکت و مجوزهای نوشتن، خواندن، حذف و فهرست اشیای واقعی باکت بررسی شد؛ فایل آزمایشی حذف و موجودی باکت به‌روزرسانی شد.');
        } catch (StorageOperationBudgetExceededException $e) {
            return back()->with('warning', $e->getMessage());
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
        $hasMappedObjects = Schema::hasTable('storage_volume_objects')
            && DB::table('storage_volume_objects')->where('storage_volume_id', $volume->id)->exists();
        $hasProviderObjects = (int) data_get($volume->metadata, 'inventory_snapshot_object_count', 0) > 0
            || (int) data_get($volume->metadata, 'inventory_snapshot_used_bytes', 0) > 0
            || (int) $volume->object_count > 0
            || $hasMappedObjects;
        $hasReservations = Schema::hasTable('storage_volume_reservations')
            && DB::table('storage_volume_reservations')->where('storage_volume_id', $volume->id)->exists();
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
            $hasManagedFiles || $hasOrphanedObjects || $hasProviderObjects || $hasReservations || ! $inventoryIsFresh,
            409,
            'برای حذف امن، ابتدا اتصال را بررسی کنید و مطمئن شوید موجودی سرویس‌دهنده در ۳۰ دقیقه اخیر صفر بوده و هیچ فایل، نسخه پشتیبان یا رزرو ظرفیت حل‌نشده‌ای باقی نمانده است.'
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