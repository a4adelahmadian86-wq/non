<?php

namespace App\Services\Storage;

use App\Models\StorageManagedFile;
use Closure;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class KnowledgeBundleStorageBudget
{
    /**
     * Enforce conservative FARAST publication limits. These counters describe
     * FARAST-managed records only, not Arvan's authoritative billing meters.
     */
    public function store(int $encryptedBytes, Closure $writer): array
    {
        $maxBundleBytes = (int) config('storage_management.knowledge.publication_budget.max_bundle_bytes');
        $maxMonthlyBytes = (int) config('storage_management.knowledge.publication_budget.max_monthly_bytes');
        $maxMonthlyObjects = (int) config('storage_management.knowledge.publication_budget.max_monthly_objects');

        if ($encryptedBytes < 1 || $encryptedBytes > $maxBundleBytes) {
            throw new KnowledgeBundleBudgetExceeded('انتشار بسته دانش متوقف شد: اندازه بسته از سقف داخلی هر بسته بیشتر است.');
        }

        $monthStart = now()->startOfMonth();
        $lock = Cache::lock('farast:knowledge-publication-budget:'.$monthStart->format('Y-m'), 180);

        return $lock->block(15, function () use ($encryptedBytes, $maxMonthlyBytes, $maxMonthlyObjects, $monthStart, $writer): array {
            $usage = StorageManagedFile::query()
                ->where('drive_key', 'iran_primary')
                ->where('source_module', 'ai-knowledge-bundle')
                ->where('created_at', '>=', $monthStart)
                ->selectRaw('COUNT(*) as object_count, COALESCE(SUM(size_bytes), 0) as used_bytes')
                ->first();

            $objectCount = (int) ($usage->object_count ?? 0);
            $usedBytes = (int) ($usage->used_bytes ?? 0);

            if ($objectCount >= $maxMonthlyObjects || $usedBytes + $encryptedBytes > $maxMonthlyBytes) {
                throw new KnowledgeBundleBudgetExceeded('انتشار بسته دانش متوقف شد: سقف داخلی ماهانه FARAST برای تعداد بسته‌ها یا حجم ذخیره‌سازی پر شده است. پس از بررسی مصرف واقعی و تنظیم آگاهانه سقف، دوباره تلاش کنید.');
            }

            return $writer();
        });
    }
}
