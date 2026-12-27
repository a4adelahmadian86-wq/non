<?php

namespace App\Services;

use App\Models\Order;
use App\Models\StoreLibraryItem;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use RuntimeException;

final class StoreOrderDelivery
{
    public function __construct(
        private StoreCartService $cart,
        private ProductPublicationReadiness $readiness,
        private StoreCourseEnrollmentService $enrollments,
    ) {}

    /** Resolve the exact checkout snapshot while holding the order lock. Never reprice a pending order.
     * @return list<array{StoreOrderItem, StoreProduct, ?StoreProductFile}>
     */
    public function validateItems(Order $order): array
    {
        $items = $order->storeItems()->with('product.category')->orderBy('id')->lockForUpdate()->get();
        if ($items->isEmpty()) {
            throw new RuntimeException('سفارش فروشگاه فاقد محصول است.');
        }
        if ($items->sum(fn ($item) => $item->total_rials + $item->tax_rials) !== (int) $order->total_rials) {
            throw new RuntimeException('جمع اقلام سفارش با مبلغ نهایی سفارش مطابقت ندارد.');
        }

        $validated = [];
        foreach ($items as $item) {
            $product = $item->product;
            if (! $product || ! $this->cart->isPurchasable($product)) {
                throw new RuntimeException('یکی از محصولات دیگر قابل خرید نیست.');
            }
            $snapshot = $item->product_snapshot ?? [];
            if (isset($snapshot['type']) && $snapshot['type'] !== $product->type) {
                throw new RuntimeException('نوع محصول پس از ثبت سفارش تغییر کرده است.');
            }

            $file = null;
            if ($product->type === 'course') {
                if (! empty($snapshot['file_id']) || ! $product->course
                    || ! $product->course->sections()->whereHas('lessons', fn ($query) => $query->where('is_published', true))->exists()) {
                    throw new RuntimeException('برنامه آموزشی این دوره هنوز برای تحویل آماده نیست.');
                }
            } else {
                $files = $product->files()->where('purpose', 'product_download');
                $fileId = (int) ($snapshot['file_id'] ?? 0);
                if ($fileId > 0) {
                    $files->whereKey($fileId);
                } else {
                    // Only legacy orders may lack a pinned file.
                    $files->where('is_active', true)
                        ->whereIn('scan_status', $this->readiness->acceptedScanStatuses($product, true))
                        ->orderByDesc('is_primary')->orderByDesc('id');
                }
                $file = $files->lockForUpdate()->first();
                if (! $file || ! $this->readiness->isDeliverableFile($product, $file)) {
                    throw new RuntimeException('فایل اصلی محصول پس از اسکن امنیتی برای تحویل آماده نیست.');
                }
                $expectedHash = trim((string) ($snapshot['file_sha256'] ?? ''));
                if ($expectedHash !== '' && ! hash_equals($expectedHash, (string) $file->sha256)) {
                    throw new RuntimeException('نسخه فایل محصول پس از ثبت سفارش تغییر کرده است.');
                }
            }
            $validated[] = [$item, $product, $file];
        }

        return $validated;
    }

    /** @param list<array{StoreOrderItem, StoreProduct, ?StoreProductFile}> $items */
    public function grant(Order $order, array $items): void
    {
        if (! $order->isPaid() || ($order->pricing_snapshot['kind'] ?? null) !== 'store') {
            throw new RuntimeException('تحویل فقط برای سفارش پرداخت‌شده فروشگاه ممکن است.');
        }
        foreach ($items as [$item, $product, $file]) {
            $libraryItem = StoreLibraryItem::firstOrCreate(
                ['user_id' => $order->user_id, 'product_id' => $product->id, 'order_id' => $order->id],
                [
                    'order_item_id' => $item->id,
                    'product_file_id' => $file?->id,
                    'granted_at' => now(),
                    'revoked_at' => null,
                ]
            );
            if ($libraryItem->revoked_at !== null
                || (int) $libraryItem->order_item_id !== (int) $item->id
                || (int) $libraryItem->product_file_id !== (int) $file?->id) {
                throw new RuntimeException('مجوز کتابخانه با سفارش مطابقت ندارد.');
            }
            $this->enrollments->grant($libraryItem, $product);
        }
    }
}
