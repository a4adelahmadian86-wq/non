<?php

namespace App\Console\Commands;

use App\Models\StorageManagedFile;
use App\Models\StorageVolume;
use App\Services\Storage\KnowledgeBundleCipher;
use App\Services\Storage\S3CompatibleAdapter;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class VerifyKnowledgeStorageRoundTrip extends Command
{
    protected $signature = 'farast:verify-knowledge-storage-roundtrip';
    protected $description = 'Verify the configured private Arvan knowledge bucket with an encrypted write/read/decrypt/checksum/delete round-trip.';

    public function handle(S3CompatibleAdapter $s3, KnowledgeBundleCipher $cipher): int
    {
        if (! $cipher->configured()) {
            $this->error('کلید مستقل رمزنگاری پایگاه دانش تنظیم نشده است. ابتدا farast:configure-knowledge-encryption-key را اجرا کنید.');
            return self::FAILURE;
        }

        $volumes = StorageVolume::query()
            ->where('drive_key', 'iran_primary')
            ->where('provider', 'arvan')
            ->where('driver', 's3')
            ->where('region', 'ir-central1')
            ->where('endpoint', 'https://s3.ir-central1.arvanstorage.ir')
            ->where('bucket', 'farast-knowledge-ir')
            ->where('is_active', true)
            ->where('status', 'healthy')
            ->orderBy('priority')
            ->get()
            ->filter(function (StorageVolume $candidate): bool {
                $credentials = (array) ($candidate->credentials ?? []);
                return filled($credentials['key'] ?? null) && filled($credentials['secret'] ?? null);
            });

        $volume = StorageVolume::uniquePhysicalConnections($volumes)->first();
        if (! $volume) {
            $this->error('درایو iran_primary به باکت خصوصی مورد انتظار Arvan متصل و سالم نیست؛ هیچ شیء آزمایشی نوشته نشد.');
            return self::FAILURE;
        }

        $inventory = (array) $volume->metadata;
        $inventoryVerified = filled(data_get($inventory, 'inventory_checked_at'))
            && is_numeric(data_get($inventory, 'inventory_snapshot_used_bytes'))
            && is_numeric(data_get($inventory, 'inventory_snapshot_object_count'))
            && in_array(data_get($inventory, 'inventory_source'), ['arvan_bucket_metrics', 's3_list_objects_v2'], true)
            && ! filled(data_get($inventory, 'inventory_error'));

        if (! $inventoryVerified) {
            $this->error('موجودی اولیهٔ باکت هنوز از آروان تأیید نشده است؛ ابتدا storage:verify-arvan-knowledge-volume را اجرا و دوباره تلاش کن.');
            return self::FAILURE;
        }

        $capacityLimit = min(
            max(1, (int) config('storage_management.arvan.knowledge_capacity_bytes', 4_500_000_000)),
            $volume->capacity_bytes === null ? PHP_INT_MAX : max(0, (int) $volume->capacity_bytes)
        );
        $nextBundleBytes = max(1, (int) config('storage_management.knowledge.publication_budget.max_bundle_bytes', 8 * 1024 * 1024));
        if (((int) $volume->used_bytes + $nextBundleBytes) > $capacityLimit) {
            $this->error('فضای امن ذخیره‌سازی دانش آروان برای حداقل یک بستهٔ جدید کافی نیست؛ برای جلوگیری از هزینهٔ ناخواسته، آزمون نوشتن متوقف شد.');
            return self::FAILURE;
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
                        \App\Models\StoreProduct::class,
                        \App\Models\StoreProductFile::class,
                        \App\Models\StoreProductDocumentArtifact::class,
                        \App\Models\StoreProductImage::class,
                        \App\Models\StoreProductPreview::class,
                    ]);
            })
            ->exists();

        if ($legacyProductObjects) {
            $this->error('درایو iran_primary هنوز رکورد فایل محصول دارد؛ برای جلوگیری از قرارگرفتن فایل محصول در باکت دانش، هیچ آزمون یا ذخیره‌ای انجام نشد.');
            return self::FAILURE;
        }

        $credentials = (array) ($volume->credentials ?? []);
        if (trim((string) ($credentials['key'] ?? '')) === ''
            || trim((string) ($credentials['secret'] ?? '')) === '') {
            $this->error('کلید دسترسی S3 برای باکت دانش در پایگاه داده موجود نیست؛ هیچ شیء آزمایشی نوشته نشد.');
            return self::FAILURE;
        }

        $plain = json_encode([
            'purpose' => 'FARAST private knowledge storage round-trip verification',
            'nonce' => bin2hex(random_bytes(24)),
            'created_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $encrypted = $cipher->encrypt($plain);
        $objectKey = '.farast-health/knowledge-roundtrip/'.bin2hex(random_bytes(20)).'.enc';
        $versionId = null;
        $writeAttempted = false;
        $failure = null;

        try {
            $writeAttempted = true;
            $versionId = $s3->putProbeContents($volume, $objectKey, $encrypted);
            $downloaded = $s3->getContents($volume, $objectKey);

            if (! hash_equals(hash('sha256', $encrypted), hash('sha256', $downloaded))) {
                throw new RuntimeException('Checksum داده رمزنگاری‌شده پس از دریافت از Arvan مطابقت ندارد.');
            }

            $decrypted = $cipher->decrypt($downloaded);
            if (! hash_equals(hash('sha256', $plain), hash('sha256', $decrypted))) {
                throw new RuntimeException('رمزگشایی داده دریافت‌شده از Arvan با کلید محلی مطابقت ندارد.');
            }
        } catch (Throwable $exception) {
            $failure = $exception;
        } finally {
            if ($writeAttempted) {
                try {
                    $s3->deleteProbeContents($volume, $objectKey, $versionId);
                    if ($s3->exists($volume, $objectKey)) {
                        throw new RuntimeException('شیء آزمایشی پس از حذف هنوز قابل مشاهده است.');
                    }
                } catch (Throwable $cleanupException) {
                    if ($failure === null) {
                        $failure = new RuntimeException(
                            'پاک‌سازی شیء آزمایشی کامل نشد؛ کلید آن برای حذف دستی: '.$objectKey,
                            0,
                            $cleanupException
                        );
                    } else {
                        report($cleanupException);
                        $failure = new RuntimeException(
                            $failure->getMessage().' پاک‌سازی کامل نشد؛ کلید شیء آزمایشی: '.$objectKey,
                            0,
                            $failure
                        );
                    }
                }
            }
        }

        if ($failure !== null) {
            $this->error('آزمون رفت‌وبرگشت پایگاه دانش ناموفق بود: '.$failure->getMessage());
            return self::FAILURE;
        }

        $this->info('تأیید شد: باکت خصوصی Arvan، نوشتن، خواندن، رمزگشایی، checksum و حذف موفق بودند.');
        $this->line('هیچ فایل محصول یا داده کاربر برای این آزمون استفاده نشد و شیء آزمایشی پاک شد.');

        return self::SUCCESS;
    }
}
