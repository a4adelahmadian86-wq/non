<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\StoreDownload;
use App\Models\StoreLibraryItem;
use App\Models\StoreProductFile;
use App\Models\StoreProduct;
use App\Services\Storage\StorageManager;
use App\Services\StoreCourseEnrollmentService;
use App\Services\StoreCourseProgressService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        $libraryItem->load(['file', 'product']);
        abort_unless($libraryItem->product && $libraryItem->product->type !== 'course', 422, 'برای ورود به دوره از کتابخانه آموزشی استفاده کنید.');
        abort_if(($libraryItem->product->download_policy ?? 'signed') === 'reader_only', 403, 'این محصول فقط از طریق خوانشگر قابل مطالعه است و دانلود ندارد.');
        abort_unless(
            $libraryItem->file
                && $libraryItem->file->is_active
                && (int) $libraryItem->file->product_id === (int) $libraryItem->product_id
                && $libraryItem->file->purpose === 'product_download'
                && in_array($libraryItem->file->scan_status, app(\App\Services\ProductPublicationReadiness::class)->acceptedScanStatuses($libraryItem->product, true), true),
            404,
            'فایل فعال نیست.'
        );

        abort_unless($storage->exists($libraryItem->file->disk ?: 'private', $libraryItem->file->path), 404, 'فایل پیدا نشد.');

        $token = Str::random(64);
        $download = StoreDownload::create([
            'library_item_id' => $libraryItem->id,
            'user_id' => $request->user()->id,
            'product_file_id' => $libraryItem->file->id,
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

        $file = DB::transaction(function () use ($request, $download, $storage) {
            $lockedDownload = StoreDownload::query()->whereKey($download->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedDownload->expires_at && $lockedDownload->expires_at->isFuture(), 410);
            abort_unless((int) $lockedDownload->user_id === (int) $request->user()->id, 403);
            abort_unless(
                hash_equals($lockedDownload->token_hash, hash('sha256', (string) $request->query('token'))),
                403
            );
            abort_if($lockedDownload->download_count >= 10, 429, 'سقف دریافت این لینک به پایان رسیده است.');

            // Re-check the entitlement while locked so revocation invalidates issued links.
            $libraryItem = StoreLibraryItem::query()
                ->whereKey($lockedDownload->library_item_id)
                ->lockForUpdate()
                ->first();
            abort_unless(
                $libraryItem
                    && (int) $libraryItem->user_id === (int) $request->user()->id
                    && $libraryItem->revoked_at === null
                    && StoreProduct::query()->whereKey($libraryItem->product_id)->value('download_policy') !== 'reader_only'
                    && (int) $libraryItem->product_file_id === (int) $lockedDownload->product_file_id,
                403
            );

            $streamProduct = StoreProduct::query()->whereKey($libraryItem->product_id)->first(['id', 'metadata']);
            $file = StoreProductFile::query()
                ->whereKey($lockedDownload->product_file_id)
                ->where('product_id', $libraryItem->product_id)
                ->where('purpose', 'product_download')
                ->where('is_active', true)
                ->whereIn('scan_status', $streamProduct ? app(\App\Services\ProductPublicationReadiness::class)->acceptedScanStatuses($streamProduct, true) : ['clean', 'legacy'])
                ->first();
            abort_unless($file, 404, 'فایل فعال نیست.');

            abort_unless($storage->exists($file->disk ?: 'private', $file->path), 404, 'فایل پیدا نشد.');
            if ($file->sha256) {
                $actualHash = hash('sha256', $storage->get($file->disk ?: 'private', $file->path));
                abort_unless(is_string($actualHash) && hash_equals((string) $file->sha256, $actualHash), 409, 'محتوای فایل پس از اسکن یا ثبت سفارش تغییر کرده است.');
            }

            // Serialize increments to enforce the per-link download ceiling.
            $lockedDownload->increment('download_count');

            return $file;
        });

        return response($storage->get($file->disk ?: 'private', $file->path), 200, [
            'Content-Type' => $file->mime ?: 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.addslashes($file->original_name ?: basename($file->path)).'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
