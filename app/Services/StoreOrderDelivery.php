<?php

namespace App\Services;

use App\Exceptions\StoreDeliveryUnavailable;
use App\Models\Order;
use App\Models\StoreCart;
use App\Models\StoreLibraryItem;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Services\Storage\StorageManager;

final class StoreOrderDelivery
{
    public function __construct(
        private StoreCartService $cart,
        private ProductPublicationReadiness $readiness,
        private StoreCourseEnrollmentService $enrollments,
        private StorageManager $storage,
    ) {}

    /** Run storage I/O before acquiring any order, wallet or cart locks. */
    public function inspectFiles(Order|StoreCart $source): array
    {
        $items = $source instanceof Order ? $source->storeItems()->with('product')->get() : $source->items;
        $checked = [];
        foreach ($items as $item) {
            $product = $item->product;
            if (! $product || $product->type === 'course') {
                continue;
            }
            $snapshot = $item instanceof StoreOrderItem ? $item->product_snapshot : [];
            $file = $this->resolveFile($product, $snapshot ?? [], false);
            if (! StoreFileSnapshot::available($this->storage, $file)) {
                throw new StoreDeliveryUnavailable('فایل محصول فعلاً در دسترس نیست. کمی بعد دوباره تلاش کنید.');
            }
            $checked[$product->id] = StoreFileSnapshot::identity($file);
        }

        return $checked;
    }

    private function resolveFile(StoreProduct $product, array $snapshot, bool $lock): StoreProductFile
    {
        $files = $product->files()->where('purpose', 'product_download');
        $fileId = (int) ($snapshot['file_id'] ?? 0);
        if ($fileId > 0) {
            $files->whereKey($fileId);
        } else {
            // Carts and legacy orders have no pinned asset yet.
            $files->where('is_active', true)
                ->whereIn('scan_status', $this->readiness->acceptedScanStatuses($product, true))
                ->orderByDesc('is_primary')->orderByDesc('id');
        }
        $file = $files->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $file || ! $this->readiness->isDeliverableFile($product, $file)) {
            throw new StoreDeliveryUnavailable('فایل اصلی محصول پس از اسکن امنیتی برای تحویل آماده نیست.');
        }
        $expectedHash = trim((string) ($snapshot['file_sha256'] ?? ''));
        if ($expectedHash !== '' && ! hash_equals($expectedHash, (string) $file->sha256)) {
            throw new StoreDeliveryUnavailable('نسخه فایل محصول پس از ثبت سفارش تغییر کرده است.');
        }

        return $file;
    }

    /** Resolve again under lock so a concurrent change cannot substitute another file. */
    public function checkedFile(StoreProduct $product, array $checked, array $snapshot = []): ?StoreProductFile
    {
        if ($product->type === 'course') {
            if (isset($checked[$product->id]) || ! empty($snapshot['file_id']) || ! $product->course
                || ! $product->course->sections()->whereHas('lessons', fn ($query) => $query->where('is_published', true))->exists()) {
                throw new StoreDeliveryUnavailable('برنامه آموزشی این دوره هنوز برای تحویل آماده نیست.');
            }

            return null;
        }
        $file = $this->resolveFile($product, $snapshot, true);
        if (($checked[$product->id] ?? null) !== StoreFileSnapshot::identity($file)) {
            throw new StoreDeliveryUnavailable('نسخه فایل محصول تغییر کرده است. دوباره تلاش کنید.');
        }

        return $file;
    }

    /** Resolve the exact checkout snapshot while holding the order lock. Never reprice a pending order.
     * @return list<array{StoreOrderItem, StoreProduct, ?StoreProductFile}>
     */
    public function validateItems(Order $order, array $checked): array
    {
        $items = $order->storeItems()->with('product.category')->orderBy('id')->lockForUpdate()->get();
        if ($items->isEmpty()) {
            throw new StoreDeliveryUnavailable('سفارش فروشگاه فاقد محصول است.');
        }
        if ($items->sum(fn ($item) => $item->total_rials + $item->tax_rials) !== (int) $order->total_rials) {
            throw new StoreDeliveryUnavailable('جمع اقلام سفارش با مبلغ نهایی سفارش مطابقت ندارد.');
        }

        $validated = [];
        foreach ($items as $item) {
            $product = $item->product;
            if (! $product || ! $this->cart->isPurchasable($product)) {
                throw new StoreDeliveryUnavailable('یکی از محصولات دیگر قابل خرید نیست.');
            }
            $snapshot = $item->product_snapshot ?? [];
            if (isset($snapshot['type']) && $snapshot['type'] !== $product->type) {
                throw new StoreDeliveryUnavailable('نوع محصول پس از ثبت سفارش تغییر کرده است.');
            }

            $validated[] = [$item, $product, $this->checkedFile($product, $checked, $snapshot)];
        }

        return $validated;
    }

    /** @param list<array{StoreOrderItem, StoreProduct, ?StoreProductFile}> $items */
    public function grant(Order $order, array $items): void
    {
        if (! $order->isPaid() || ($order->pricing_snapshot['kind'] ?? null) !== 'store') {
            throw new StoreDeliveryUnavailable('تحویل فقط برای سفارش پرداخت‌شده فروشگاه ممکن است.');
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
                throw new StoreDeliveryUnavailable('مجوز کتابخانه با سفارش مطابقت ندارد.');
            }
            $this->enrollments->grant($libraryItem, $product);
        }
    }
}
