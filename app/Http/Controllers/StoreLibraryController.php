<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\StoreDownload;
use App\Models\StoreLibraryItem;
use App\Models\StoreProductFile;
use App\Services\ProductPublicationReadiness;
use App\Services\Storage\StorageManager;
use App\Services\StoreFileSnapshot;
use App\Services\StoreCourseEnrollmentService;
use App\Services\StoreCourseProgressService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class StoreLibraryController extends Controller
{
    public function index(
        Request $request,
        StoreCourseEnrollmentService $enrollments,
        StoreCourseProgressService $progress
    ) {
        $items = StoreLibraryItem::query()
            ->with(['product.course', 'file'])
            ->where('user_id', $request->user()->id)
            ->whereNull('revoked_at')
            ->latest('granted_at')
            ->paginate(24);

        // Reuse the canonical enrollment and progress services; the library
        // must not invent its own purchase, access, or completion calculation.
        $learningByProduct = [];
        foreach ($items as $item) {
            $product = $item->product;
            if (! $product || $product->type !== 'course' || ! $product->course) {
                continue;
            }

            $productId = (int) $product->id;
            if (! array_key_exists($productId, $learningByProduct)) {
                $enrollment = $enrollments->activeEnrollmentFor($request->user(), $product);
                if (! $enrollment) {
                    $learningByProduct[$productId] = null;
                } else {
                    $summary = $progress->summarize($enrollment);
                    $availableLessons = $progress->availableLessons($enrollment);
                    $completedLessonIds = $enrollment->progress
                        ->whereNotNull('completed_at')
                        ->pluck('lesson_id')
                        ->map(fn ($id): int => (int) $id);

                    $lastLesson = $availableLessons->firstWhere('id', (int) $enrollment->last_lesson_id);
                    $resumeLesson = $lastLesson
                        && ! $completedLessonIds->contains((int) $lastLesson->id)
                            ? $lastLesson
                            : $availableLessons->first(
                                fn ($lesson): bool => ! $completedLessonIds->contains((int) $lesson->id)
                            );

                    // When every currently released lesson is complete, keep a
                    // useful route back to the last available lesson/dashboard.
                    $resumeLesson ??= $lastLesson ?? $availableLessons->last();

                    $learningByProduct[$productId] = [
                        'progress_percent' => $summary['progress_percent'],
                        'completed' => $summary['completed'],
                        'total' => $summary['total'],
                        'continue_lesson' => $resumeLesson,
                    ];
                }
            }

            $item->setAttribute('course_learning', $learningByProduct[$productId]);
        }

        $openOrders = Order::query()->where('user_id', $request->user()->id)
            ->where('pricing_snapshot->kind', 'store')
            ->where(function ($query) {
                $query->whereIn('status', ['pending', 'gateway_pending'])
                    ->orWhere(fn ($paid) => $paid->where('status', 'paid')
                        ->whereHas('payments', fn ($payments) => $payments->where('gateway', 'zarinpal')
                            ->where('status', 'paid')->where('gateway_response->store_delivery->status', 'pending')));
            })
            ->latest('id')->simplePaginate(5, ['id', 'status', 'total_rials', 'created_at'], 'orders')
            ->withQueryString();

        return view('store.library', compact('items', 'openOrders'));
    }

    public function issue(Request $request, StoreLibraryItem $libraryItem, StorageManager $storage)
    {
        abort_unless($libraryItem->user_id === $request->user()->id && $libraryItem->revoked_at === null, 404);
        $file = $this->downloadableFile($libraryItem);
        abort_unless($storage->exists($file->disk ?: 'private', $file->path), 404, 'فایل پیدا نشد.');

        $token = Str::random(64);
        $download = StoreDownload::create([
            'library_item_id' => $libraryItem->id,
            'user_id' => $request->user()->id,
            'product_file_id' => $file->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addMinutes(10),
            'download_count' => 0,
            'ip_hash' => hash('sha256', (string) $request->ip()),
            'user_agent_hash' => hash('sha256', (string) $request->userAgent()),
        ]);

        return response()->json([
            'ok' => true,
            'url' => URL::temporarySignedRoute(
                'store.download.stream',
                now()->addMinutes(10),
                ['download' => $download->id, 'token' => $token]
            ),
            'expires_at' => $download->expires_at?->toIso8601String(),
        ]);
    }

    public function stream(Request $request, StoreDownload $download, StorageManager $storage)
    {
        abort_unless($request->hasValidSignature(), 403);

        $file = $this->authorizedDownload($request, $download, false);

        // Reading a remote volume can be slow. No financial or entitlement row
        // is locked during the transfer, and no unverified bytes reach the client.
        $copy = StoreFileSnapshot::prepare($storage, $file);
        try {
            $response = response()->stream(fn () => $copy->send(), 200, [
                'Content-Type' => $file->mime ?: 'application/octet-stream',
                'Content-Length' => (string) $copy->size(),
                'Content-Disposition' => StoreFileSnapshot::attachment($file),
                'Cache-Control' => 'private, no-store, max-age=0',
                'Pragma' => 'no-cache',
                'X-Content-Type-Options' => 'nosniff',
            ]);

            DB::transaction(function () use ($request, $download, $file) {
                $locked = StoreDownload::query()->whereKey($download->id)->lockForUpdate()->firstOrFail();
                $current = $this->authorizedDownload($request, $locked, true);
                $identity = ['id', 'product_id', 'disk', 'path', 'sha256', 'size_bytes', 'mime', 'original_name'];
                abort_unless($current->only($identity) === $file->only($identity), 409, 'نسخه فایل تغییر کرده است.');
                $locked->increment('download_count');
            }, 3);

            return $response;
        } catch (\Throwable $error) {
            $copy->discard();
            throw $error;
        }
    }

    private function authorizedDownload(Request $request, StoreDownload $download, bool $lock): StoreProductFile
    {
        abort_unless($download->expires_at?->isFuture(), 410);
        abort_unless((int) $download->user_id === (int) $request->user()->id, 403);
        abort_unless(hash_equals($download->token_hash, hash('sha256', (string) $request->query('token'))), 403);
        abort_if($download->download_count >= 10, 429, 'سقف دریافت این لینک به پایان رسیده است.');

        $item = StoreLibraryItem::query()->whereKey($download->library_item_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($item && (int) $item->user_id === (int) $request->user()->id
            && $item->revoked_at === null && (int) $item->product_file_id === (int) $download->product_file_id, 403);

        return $this->downloadableFile($item, $lock);
    }

    private function downloadableFile(StoreLibraryItem $item, bool $lock = false): StoreProductFile
    {
        $product = $item->product()->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($product && $product->type !== 'course', 422, 'برای ورود به دوره از کتابخانه آموزشی استفاده کنید.');
        abort_if($product->download_policy === 'reader_only', 403, 'این محصول فقط از طریق خوانشگر قابل مطالعه است و دانلود ندارد.');

        $file = $item->file()->where('product_id', $item->product_id)->where('purpose', 'product_download')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless(app(ProductPublicationReadiness::class)->isDeliverableFile($product, $file), 404, 'فایل فعال نیست.');

        if ($item->order_item_id !== null) {
            $line = $item->orderItem()->where('order_id', $item->order_id)->where('product_id', $item->product_id)->first();
            abort_unless($line, 403);
            $snapshot = $line->product_snapshot ?? [];
            abort_if(isset($snapshot['file_id']) && (int) $snapshot['file_id'] !== (int) $file->id, 403);
            abort_if(! empty($snapshot['file_sha256']) && ! hash_equals($snapshot['file_sha256'], (string) $file->sha256),
                409, 'نسخه فایل با سفارش شما مطابقت ندارد.');
        }

        return $file;
    }
}
