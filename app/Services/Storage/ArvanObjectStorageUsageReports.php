<?php

namespace App\Services\Storage;

use App\Models\StorageVolume;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ArvanObjectStorageUsageReports
{
    private const REPORTS = ['storage', 'traffic', 'operations', 'usage-rate'];

    public function refresh(StorageVolume $volume, bool $force = false): array
    {
        $this->assertApprovedVolume($volume);
        $expectedConnectionKey = $volume->physicalConnectionKey();

        $apiKey = trim((string) config('storage_management.arvan.management_api_key'));
        if ($apiKey === '') {
            throw new RuntimeException('کلید Machine User برای گزارش مدیریتی آروان تنظیم نشده است.');
        }

        $lock = Cache::lock('farast:arvan-usage-reports:'.hash('sha256', $expectedConnectionKey), 120);

        return $lock->block(15, function () use ($volume, $apiKey, $force, $expectedConnectionKey): array {
            // Serialize refreshes and re-read state after acquiring the lock.
            $volume->refresh();
            $this->assertApprovedVolume($volume);
            if (! hash_equals($expectedConnectionKey, $volume->physicalConnectionKey())) {
                throw new RuntimeException('اتصال آروان هنگام انتظار برای قفل تغییر کرده است؛ گزارش دریافت نشد.');
            }
            $previousReport = (array) data_get($volume->metadata, 'arvan_usage_reports', []);
            $previousCheckedAt = data_get($previousReport, 'checked_at');
            if (! $force && is_string($previousCheckedAt)) {
                try {
                    $checkedAt = \Illuminate\Support\Carbon::parse($previousCheckedAt);
                    if ((bool) data_get($previousReport, 'complete', false) && $checkedAt->gt(now()->subHours(20))) {
                        return $previousReport;
                    }
                    if (! (bool) data_get($previousReport, 'complete', false) && $checkedAt->gt(now()->subHours(6))) {
                        throw new RuntimeException('گزارش قبلی ناقص است؛ برای جلوگیری از درخواست‌های تکراری، تلاش بعدی پس از شش ساعت انجام می‌شود. برای تلاش فوری از --force استفاده کنید.');
                    }
                } catch (RuntimeException $exception) {
                    throw $exception;
                } catch (\Throwable) {
                    // Invalid timestamps are treated as stale and refreshed below.
                }
            }

            $baseUrl = rtrim((string) config('storage_management.arvan.management_api_base_url'), '/');
            if ($baseUrl !== 'https://storage.arvanapis.ir/v1') {
                throw new RuntimeException('نشانی API مدیریتی آروان با میزبان امن مورد انتظار مطابقت ندارد.');
            }

            $query = [
                'bucket' => (string) $volume->bucket,
                'region' => (string) $volume->region,
            ];
            $freshReports = [];
            $errors = [];

            foreach (self::REPORTS as $report) {
                try {
                    $response = Http::acceptJson()
                        ->withHeaders(['Authorization' => 'Apikey '.$apiKey])
                        ->withOptions(['allow_redirects' => false])
                        ->timeout(15)
                        ->get($baseUrl.'/reports/'.$report, $query);

                    if (! $response->successful()) {
                        $errors[$report] = 'HTTP '.$response->status();
                        continue;
                    }

                    $payload = $response->json();
                    if (! is_array($payload) || ! array_key_exists('data', $payload) || ! is_array($payload['data'])) {
                        $errors[$report] = 'پاسخ API ساختار مورد انتظار data را نداشت.';
                        continue;
                    }

                    // Keep the provider payload intact. Do not infer or fabricate
                    // counters from undocumented fields or mix account and bucket totals.
                    $freshReports[$report] = $payload['data'];
                } catch (\Throwable $exception) {
                    $errors[$report] = 'خطای ارتباط یا پاسخ نامعتبر: '.class_basename($exception);
                }
            }

            // Merge into the latest row so unrelated concurrent volume metadata is preserved.
            // Refuse to attach a response to a volume whose approved identity changed mid-request.
            $volume->refresh();
            $this->assertApprovedVolume($volume);
            if (! hash_equals($expectedConnectionKey, $volume->physicalConnectionKey())) {
                throw new RuntimeException('اتصال آروان هنگام دریافت گزارش تغییر کرده است؛ داده دریافت‌شده ذخیره نشد.');
            }
            $metadata = (array) $volume->metadata;
            $previousReports = (array) data_get($metadata, 'arvan_usage_reports.reports', []);
            $reports = array_merge($previousReports, $freshReports);
            $metadata['arvan_usage_reports'] = [
                'checked_at' => now()->toIso8601String(),
                'complete' => $errors === [],
                'reports' => $reports,
                'errors' => $errors,
            ];
            $volume->forceFill(['metadata' => $metadata])->save();

            if ($errors !== []) {
                throw new RuntimeException('برخی گزارش‌های مصرف آروان دریافت نشدند: '.implode(', ', array_keys($errors)));
            }

            return $metadata['arvan_usage_reports'];
        });
    }

    private function assertApprovedVolume(StorageVolume $volume): void
    {
        if (! $volume->exists
            || ! $volume->is_active
            || $volume->drive_key !== 'iran_primary'
            || $volume->driver !== 's3'
            || strtolower((string) $volume->provider) !== 'arvan'
            || strtolower(rtrim((string) $volume->endpoint, '/')) !== 'https://s3.ir-central1.arvanstorage.ir'
            || $volume->bucket !== 'farast-knowledge-ir'
            || strtolower((string) $volume->region) !== 'ir-central1') {
            throw new RuntimeException('اتصال برای دریافت گزارش مدیریتی آروان معتبر نیست.');
        }
    }

}
