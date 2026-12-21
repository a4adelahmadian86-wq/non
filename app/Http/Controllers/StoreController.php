<?php

namespace App\Http\Controllers;

use App\Models\ContentDiscussion;
use App\Models\StoreCategory;
use App\Models\StoreCourseLesson;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Models\StoreProductDocument;
use App\Models\StoreProductPreview;
use App\Models\StoreLibraryItem;
use App\Models\StoreWishlist;
use App\Models\StoreCouponAssignment;
use App\Services\MarketingSignalService;
use App\Services\StoreCourseEnrollmentService;
use App\Services\Storage\StorageManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;

class StoreController extends Controller
{
    public function index(Request $request)
    {
        $rawQuery = $request->query('q', '');
        $q = is_string($rawQuery) ? mb_substr(trim($rawQuery), 0, 120) : '';
        $rawCategory = $request->query('category');
        $category = is_string($rawCategory) && $rawCategory !== '' ? mb_substr($rawCategory, 0, 100) : null;
        $allowedSorts = ['newest', 'price_asc', 'price_desc', 'title', 'featured'];
        $rawSort = $request->query('sort', 'newest');
        $sort = is_string($rawSort) && in_array($rawSort, $allowedSorts, true) ? $rawSort : 'newest';
        $rawPrice = $request->query('price', 'all');
        $price = is_string($rawPrice) && in_array($rawPrice, ['all', 'free', 'paid'], true) ? $rawPrice : 'all';
        $rawType = $request->query('type', 'all');
        $type = is_string($rawType) && in_array($rawType, ['all', 'course', 'digital'], true) ? $rawType : 'all';

        $base = StoreProduct::query()->with(['category', 'images'])->published();
        $catalogCount = (clone $base)->count();
        $freeCount = (clone $base)->where('price_rials', 0)->count();
        $courseCount = (clone $base)->where('type', 'course')->count();
        $digitalCount = max(0, $catalogCount - $courseCount);

        $productsQuery = (clone $base)
            ->when($q !== '', fn ($query) => $query->where(function ($inner) use ($q) {
                $inner->where('title', 'like', '%'.$q.'%')
                    ->orWhere('short_description', 'like', '%'.$q.'%')
                    ->orWhere('description', 'like', '%'.$q.'%')
                    ->orWhereHas('tags', fn ($tagQuery) => $tagQuery->where('name', 'like', '%'.$q.'%'));
            }))
            ->when($category, fn ($query) => $query->whereHas('category', fn ($cat) => $cat->where('slug', $category)->where('is_active', true)))
            ->when($price === 'free', fn ($query) => $query->where('price_rials', 0))
            ->when($price === 'paid', fn ($query) => $query->where('price_rials', '>', 0))
            ->when($type === 'course', fn ($query) => $query->where('type', 'course'))
            ->when($type === 'digital', fn ($query) => $query->where('type', '!=', 'course'));

        $productsQuery = match ($sort) {
            'price_asc' => $productsQuery->orderBy('price_rials')->orderBy('title'),
            'price_desc' => $productsQuery->orderByDesc('price_rials')->orderBy('title'),
            'title' => $productsQuery->orderBy('title'),
            'featured' => $productsQuery->orderByDesc('featured')->orderBy('sort_order'),
            default => $productsQuery->orderByDesc('featured')->orderBy('sort_order')->latest('published_at'),
        };

        $products = $productsQuery->paginate(24)->withQueryString();

        $categories = StoreCategory::query()
            ->where('is_active', true)
            ->whereHas('products', fn ($query) => $query->published())
            ->withCount(['products as published_products_count' => fn ($query) => $query->published()])
            ->orderBy('sort_order')
            ->get();
        $featured = (clone $base)->where('featured', true)->orderBy('sort_order')->limit(12)->get();
        $free = (clone $base)->where('price_rials', 0)->orderBy('sort_order')->limit(12)->get();
        $latest = (clone $base)->latest('published_at')->limit(12)->get();

        $recentIds = collect($request->session()->get('store_recent_ids', []))->take(12)->all();
        $recent = $recentIds
            ? StoreProduct::with(['category', 'images'])->published()->whereIn('id', $recentIds)->get()->sortBy(fn ($p) => array_search($p->id, $recentIds))->values()
            : collect();

        $isBrowsing = $q !== '' || $category || $price !== 'all' || $type !== 'all' || $sort !== 'newest';

        return view('store.index', compact(
            'products', 'categories', 'q', 'category', 'featured', 'free', 'latest', 'recent',
            'isBrowsing', 'sort', 'price', 'type', 'catalogCount', 'freeCount', 'courseCount', 'digitalCount'
        ));
    }

    public function product(Request $request, string $slug)
    {
        $product = StoreProduct::with([
            'category',
            'images' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order'),
            'previews' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order'),
            'tags',
            'related',
            'files' => fn ($query) => $query
                ->where('purpose', 'product_download')
                ->where('is_active', true)
                ->whereIn('scan_status', ['clean', 'legacy', 'structural'])
                ->orderByDesc('is_primary')
                ->orderByDesc('id')
                ->select(['id', 'product_id', 'original_name', 'mime', 'size_bytes', 'version', 'is_primary', 'scan_status']),
            'course.sections.lessons' => fn ($query) => $query->publishable(),
        ])
            ->published()
            ->where('slug', $slug)
            ->firstOrFail();

        $smartOffer = null;
        if ($request->user()) {
            app(MarketingSignalService::class)->record($request->user(), 'product_viewed', (int) $product->id);

            if ($request->user()->marketing_consent) {
                $smartOffer = StoreCouponAssignment::query()
                    ->with('coupon')
                    ->where('user_id', $request->user()->id)
                    ->where('product_id', $product->id)
                    ->where('status', 'offered')
                    ->where('expires_at', '>', now())
                    ->whereHas('coupon', fn ($query) => $query
                        ->where('is_active', true)
                        ->where(fn ($active) => $active->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                        ->where(fn ($active) => $active->whereNull('ends_at')->orWhere('ends_at', '>', now())))
                    ->latest('offered_at')
                    ->first();

                if ($smartOffer) {
                    app(MarketingSignalService::class)->record($request->user(), 'offer_viewed', (int) $product->id, 'assignment-'.$smartOffer->id, ['assignment_id' => $smartOffer->id]);
                }
            }
        }

        $ids = collect($request->session()->get('store_recent_ids', []))
            ->reject(fn ($id) => (int) $id === (int) $product->id)
            ->prepend($product->id)
            ->unique()
            ->take(12)
            ->values()
            ->all();
        $request->session()->put('store_recent_ids', $ids);

        $related = $product->related()
            ->with(['category', 'images' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')])
            ->published()
            ->orderByDesc('featured')
            ->limit(8)
            ->get();

        if ($related->isEmpty()) {
            $related = StoreProduct::with(['category', 'images' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')])
                ->published()
                ->where('id', '!=', $product->id)
                ->when($product->category_id, fn ($q) => $q->where('category_id', $product->category_id))
                ->orderByDesc('featured')
                ->limit(8)
                ->get();
        }

        $alsoViewed = StoreProduct::with(['category', 'images' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')])
            ->published()
            ->where('id', '!=', $product->id)
            ->whereIn('id', collect($ids)->reject(fn ($id) => (int) $id === (int) $product->id)->take(8))
            ->get()
            ->sortBy(fn (StoreProduct $viewedProduct) => array_search((int) $viewedProduct->id, $ids, true))
            ->values();

        $inWishlist = false;
        $inLater = false;
        if ($request->user()) {
            $lists = StoreWishlist::where('user_id', $request->user()->id)
                ->where('product_id', $product->id)
                ->pluck('list_type');
            $inWishlist = $lists->contains('wishlist');
            $inLater = $lists->contains('later');
        }

        // Compute the preview collection in the controller so the view receives a stable,
        // explicit contract instead of relying on template-local assignment order.
        $showPreviews = $product->previews
            ->where('is_active', true)
            ->where('access_level', '!=', 'full')
            ->take(max(1, (int) ($product->preview_pages ?: 5)))
            ->values();
        $hasPreview = $showPreviews->isNotEmpty();
        $title = $product->seo_title ?: $product->title;
        // Course ratings require the same active enrollment used by the learner area.
        // Asking a question remains available to every authenticated site member.
        $canReview = $product->type !== 'course'
            || ($request->user() && app(StoreCourseEnrollmentService::class)->activeEnrollmentFor($request->user(), $product) !== null);
        $courseLessons = $product->type === 'course'
            ? ($product->course?->sections?->flatMap(fn ($section) => $section->lessons)->filter(fn ($lesson) => $lesson->is_published)->values() ?? collect())
            : collect();
        $discussionSort = in_array(request()->query('discussion_sort'), ['helpful','newest','oldest','highest_rated','most_replied'], true) ? request()->query('discussion_sort') : 'newest';
        if (Schema::hasTable('content_discussions')) {
            $discussions = ContentDiscussion::query()->where('target_type', 'product')->where('target_key', (string) $product->id)->whereNull('parent_id')->where('status', 'approved')->withExists(['user as is_verified_purchase' => fn ($q) => $q->whereHas('orders', fn ($orders) => $orders->where('status', 'paid')->whereNotNull('paid_at')->whereHas('storeItems', fn ($items) => $items->where('product_id', $product->id)))])->withExists(['subscriptions as is_following' => fn ($q) => $q->where('user_id', auth()->id() ?? 0)])->withCount(['subscriptions as followers_count', 'replies as replies_count' => fn ($q) => $q->where('status', 'approved'), 'reactions as likes_count' => fn ($q) => $q->where('type', 'like'), 'reactions as dislikes_count' => fn ($q) => $q->where('type', 'dislike')])->with(['user', 'courseLesson', 'reactions' => fn ($q) => $q->where('user_id', auth()->id()), 'replies' => fn ($q) => $q->where('status', 'approved')->withCount(['reactions as likes_count' => fn ($r) => $r->where('type', 'like'), 'reactions as dislikes_count' => fn ($r) => $r->where('type', 'dislike')])->with(['user', 'reactions' => fn ($r) => $r->where('user_id', auth()->id())])->oldest()])->when($discussionSort==='helpful', fn($q)=>$q->orderByRaw("(SELECT COUNT(*) FROM discussion_reactions dr WHERE dr.discussion_id = content_discussions.id AND dr.type = 'like') - (SELECT COUNT(*) FROM discussion_reactions dr2 WHERE dr2.discussion_id = content_discussions.id AND dr2.type = 'dislike') DESC"))
                ->when($discussionSort==='oldest', fn($q)=>$q->oldest())
                ->when($discussionSort==='most_replied', fn($q)=>$q->orderByDesc('replies_count')->orderByDesc('created_at'))
                ->when($discussionSort==='highest_rated', fn($q)=>$q->orderByDesc('rating')->orderByDesc('created_at'))
                ->when($discussionSort==='newest', fn($q)=>$q->latest())
                ->paginate(15)->withQueryString();
            $discussionCounts = [
                'reviews' => ContentDiscussion::query()->where('target_type', 'product')->where('target_key', (string) $product->id)->where('kind', 'review')->whereNull('parent_id')->where('status', 'approved')->count(),
                'questions' => ContentDiscussion::query()->where('target_type', 'product')->where('target_key', (string) $product->id)->where('kind', 'question')->whereNull('parent_id')->where('status', 'approved')->count(),
            ];
            $averageRating = ContentDiscussion::query()->where('target_type', 'product')->where('target_key', (string) $product->id)->where('kind', 'review')->where('status', 'approved')->whereNotNull('rating')->avg('rating');
            $ratingBreakdown = ContentDiscussion::query()->where('target_type', 'product')->where('target_key', (string) $product->id)->where('kind', 'review')->where('status', 'approved')->whereNotNull('rating')->selectRaw('rating, COUNT(*) as aggregate')->groupBy('rating')->pluck('aggregate', 'rating')->all();
        } else {
            $discussions = collect();
            $discussionCounts = ['reviews' => 0, 'questions' => 0];
            $averageRating = null;
            $ratingBreakdown = [];
        }

        return view('store.product', compact('product', 'related', 'alsoViewed', 'inWishlist', 'inLater', 'smartOffer', 'hasPreview', 'showPreviews', 'title', 'discussions', 'discussionCounts', 'averageRating', 'ratingBreakdown', 'discussionSort', 'canReview', 'courseLessons'));
    }

    public function trackSmartOfferInteraction(Request $request, StoreCouponAssignment $assignment, MarketingSignalService $signals)
    {
        abort_unless(
            (int) $assignment->user_id === (int) $request->user()->id
                && $request->user()->marketing_consent
                && $assignment->status === 'offered'
                && $assignment->expires_at?->isFuture()
                && $assignment->coupon()->where('is_active', true)->exists(),
            404
        );

        $signals->record(
            $request->user(),
            'offer_clicked',
            (int) $assignment->product_id,
            'assignment-'.$assignment->id,
            ['assignment_id' => $assignment->id]
        );

        return response()->json(['ok' => true]);
    }

    public function coursePreview(StoreProduct $product, StoreCourseLesson $lesson)
    {
        abort_unless(
            $product->type === 'course'
                && $product->status === 'published'
                && $product->published_at?->lte(now())
                && $product->course
                && $lesson->section()->where('course_id', $product->course->id)->exists()
                && $lesson->is_preview
                && StoreCourseLesson::query()->publishable()->whereKey($lesson->id)->exists(), 
            404
        );

        return view('store.course-preview', compact('product', 'lesson'));
    }

    public function category(string $slug)
    {
        $cat = StoreCategory::where('slug', $slug)->where('is_active', true)->firstOrFail();

        return redirect()->route('store', ['category' => $cat->slug]);
    }

    public function preview(StoreProductPreview $preview, StorageManager $storage)
    {
        $preview->load('product');
        abort_unless($preview->is_active && $preview->product && $preview->product->status === 'published' && $preview->product->published_at?->lte(now()), 404);
        if (($preview->access_level ?? 'sample') === 'full') {
            $user = request()->user();
            abort_unless($user && ($preview->product->download_policy ?? 'signed') === 'reader_only', 403);
            abort_unless(StoreLibraryItem::query()->where('user_id', $user->id)->where('product_id', $preview->product_id)->whereNull('revoked_at')->exists(), 403);
            abort(404, 'نسخه کامل فایل از مسیر پیش‌نمایش ارائه نمی‌شود؛ از خوانشگر صفحه‌ای استفاده کنید.');
        }
        $previewDisk = $preview->disk ?: 'private';
        abort_unless($storage->exists($previewDisk, $preview->path), 404);

        $headers = [
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Referrer-Policy' => 'no-referrer',
            'X-Permitted-Cross-Domain-Policies' => 'none',
            'Content-Disposition' => 'inline',
        ];

        $kind = strtolower((string) $preview->kind);
        if ($kind === 'html' || strtolower(pathinfo($preview->path, PATHINFO_EXTENSION)) === 'html') {
            $headers['Content-Type'] = 'text/html; charset=UTF-8';
            $headers['Content-Disposition'] = 'inline; filename="farast-workbook-preview.html"';
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'";

            $html = $storage->get($previewDisk, $preview->path);
            abort_unless(is_string($html), 404);
            $user = request()->user();
            $identity = $user
                ? (trim((string) $user->mobile) !== '' ? trim((string) $user->mobile) : 'حساب #'.$user->id)
                : (request()->ip() ?: 'کاربر مهمان');
            $escapedIdentity = htmlspecialchars($identity, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if (str_contains($html, '__FARAST_READER_IDENTITY__')) {
                $html = str_replace('__FARAST_READER_IDENTITY__', $escapedIdentity, $html);
            } else {
                // Backfill the dynamic mark for workbooks prepared before the placeholder was introduced.
                $marks = '';
                for ($index = 0; $index < 12; $index++) {
                    $top = 8 + (($index % 4) * 25);
                    $left = 3 + (intdiv($index, 4) * 32);
                    $marks .= '<span style="top:'.$top.'%;left:'.$left.'%">'.$escapedIdentity.' · پیش‌نمایش فراست</span>';
                }
                $emptyWatermark = '<div class="watermark"></div>';
                if (str_contains($html, $emptyWatermark)) {
                    $html = str_replace($emptyWatermark, '<div class="watermark">'.$marks.'</div>', $html);
                } elseif (str_contains($html, '</body>')) {
                    $html = str_replace('</body>', '<div class="watermark">'.$marks.'</div></body>', $html);
                }
            }

            return response($html, 200, $headers);
        }

        abort_unless(!in_array($kind, ['docx', 'xlsx'], true), 409, 'این پیش‌نمایش هنوز آماده‌سازی نشده است؛ نسخهٔ آماده را دوباره بارگذاری کنید.');
        $headers['Content-Security-Policy'] = "default-src 'none'; frame-ancestors 'self'";

        // PDF.js can request only the bytes it needs. Keep the file on the server's
        // storage backend and stream a bounded range instead of materializing it in PHP memory.
        $size = $storage->size($previewDisk, $preview->path);
        abort_unless($size > 0, 404);
        $version = (string) ($preview->updated_at?->getTimestamp() ?? 0);
        $etag = '"'.hash('sha256', $preview->id.'|'.$version.'|'.$size).'"';
        $headers['ETag'] = $etag;
        if ($preview->updated_at) {
            $headers['Last-Modified'] = $preview->updated_at->copy()->utc()->format('D, d M Y H:i:s').' GMT';
        }
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $range = request()->header('Range');
        $ifRange = request()->header('If-Range');
        if (is_string($ifRange) && $ifRange !== '' && ! hash_equals($etag, trim($ifRange))) {
            $range = null;
        }

        if (is_string($range) && preg_match('/^bytes=/i', $range)) {
            if (preg_match('/\\Abytes=(\\d*)-(\\d*)\\z/i', trim($range), $matches)) {
                if ($matches[1] === '' && $matches[2] !== '') {
                    $suffixLength = (int) $matches[2];
                    if ($suffixLength <= 0) {
                        return response('', 416, ['Content-Range' => 'bytes */'.$size, 'Accept-Ranges' => 'bytes']);
                    }
                    $start = max(0, $size - $suffixLength);
                } elseif ($matches[1] !== '') {
                    $start = (int) $matches[1];
                    $end = $matches[2] !== '' ? min($size - 1, (int) $matches[2]) : $end;
                } else {
                    return response('', 416, ['Content-Range' => 'bytes */'.$size, 'Accept-Ranges' => 'bytes']);
                }

                if ($start > $end || $start >= $size) {
                    return response('', 416, ['Content-Range' => 'bytes */'.$size, 'Accept-Ranges' => 'bytes']);
                }
                $status = 206;
            }
            // Malformed and multi-range requests fall back to a normal full response.
        }

        $length = $end - $start + 1;
        $headers['Content-Type'] = $preview->mime ?: 'application/octet-stream';
        $headers['Content-Length'] = (string) $length;
        $headers['Accept-Ranges'] = 'bytes';
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.$size;
        }

        return response()->stream(function () use ($storage, $previewDisk, $preview, $start, $length): void {
            $output = fopen('php://output', 'wb');
            if (! is_resource($output)) {
                throw new \RuntimeException('جریان خروجی سند در دسترس نیست.');
            }
            try {
                $storage->streamRange($previewDisk, $preview->path, $start, $length, $output);
            } finally {
                fclose($output);
            }
        }, $status, $headers);
    }

    public function previewAudio(StoreProductPreview $preview, StorageManager $storage)
    {
        $preview->load('product');
        abort_unless(
            $preview->is_active
                && $preview->audio_path
                && $preview->product
                && $preview->product->status === 'published'
                && $preview->product->published_at?->lte(now()),
            404
        );

        if (($preview->access_level ?? 'sample') === 'full') {
            $user = request()->user();
            abort_unless($user && ($preview->product->download_policy ?? 'signed') === 'reader_only', 403);
            abort_unless(
                StoreLibraryItem::query()
                    ->where('user_id', $user->id)
                    ->where('product_id', $preview->product_id)
                    ->whereNull('revoked_at')
                    ->exists(),
                403
            );
        }

        $audioDisk = $preview->audio_disk ?: 'private';
        abort_unless($storage->exists($audioDisk, $preview->audio_path), 404);
        // Stream audio directly from its configured storage backend. Avoid creating a
        // complete temporary copy for every player request, especially for long narration.
        $size = $storage->size($audioDisk, $preview->audio_path);
        abort_unless($size > 0, 404);

        $start = 0;
        $end = $size - 1;
        $status = 200;
        $range = request()->header('Range');
        if (is_string($range) && preg_match('/^bytes=/i', $range)) {
            if (preg_match('/\\Abytes=(\\d*)-(\\d*)\\z/i', trim($range), $matches)) {
                if ($matches[1] === '' && $matches[2] !== '') {
                    $suffixLength = (int) $matches[2];
                    if ($suffixLength <= 0) {
                        return response('', 416, ['Content-Range' => 'bytes */'.$size, 'Accept-Ranges' => 'bytes']);
                    }
                    $start = max(0, $size - min($size, $suffixLength));
                } elseif ($matches[1] !== '') {
                    $start = (int) $matches[1];
                    $end = $matches[2] !== '' ? min($size - 1, (int) $matches[2]) : $end;
                } else {
                    return response('', 416, ['Content-Range' => 'bytes */'.$size, 'Accept-Ranges' => 'bytes']);
                }

                if ($start > $end || $start >= $size) {
                    return response('', 416, ['Content-Range' => 'bytes */'.$size, 'Accept-Ranges' => 'bytes']);
                }
                $status = 206;
            }
            // Malformed and multi-range requests are ignored and served as a full response.
        }

        $length = $end - $start + 1;
        $version = (string) ($preview->updated_at?->getTimestamp() ?? 0);
        $etag = '"'.hash('sha256', $preview->id.'|'.$preview->audio_path.'|'.$version.'|'.$size).'"';
        $ifRange = request()->header('If-Range');
        if ($status === 206 && is_string($ifRange) && trim($ifRange) !== '') {
            $validator = trim($ifRange);
            $matchesEtag = hash_equals($etag, $validator);
            $ifRangeTimestamp = strtotime($validator);
            $lastModifiedTimestamp = $preview->updated_at?->getTimestamp();
            $matchesDate = $ifRangeTimestamp !== false
                && $lastModifiedTimestamp !== null
                && $lastModifiedTimestamp <= $ifRangeTimestamp;

            if (! $matchesEtag && ! $matchesDate) {
                $start = 0;
                $end = $size - 1;
                $length = $size;
                $status = 200;
            }
        }

        $headers = [
            'Content-Type' => $preview->audio_mime ?: 'audio/mpeg',
            'Content-Disposition' => 'inline; filename="farast-reader-audio"',
            'Content-Length' => (string) $length,
            'Accept-Ranges' => 'bytes',
            'ETag' => $etag,
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Referrer-Policy' => 'no-referrer',
        ];
        if ($preview->updated_at) {
            $headers['Last-Modified'] = $preview->updated_at->copy()->utc()->format('D, d M Y H:i:s').' GMT';
        }
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.$size;
        }

        return response()->stream(function () use ($storage, $audioDisk, $preview, $start, $length): void {
            $output = fopen('php://output', 'wb');
            if (! is_resource($output)) {
                throw new \RuntimeException('جریان خروجی صوت در دسترس نیست.');
            }
            try {
                $storage->streamRange($audioDisk, $preview->audio_path, $start, $length, $output);
            } finally {
                fclose($output);
            }
        }, $status, $headers);
    }

    public function reader(string $slug, StorageManager $storage, \App\Services\ProductKnowledgeBundleReader $bundleReader)
    {
        $product = StoreProduct::with([
            'previews' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order'),
            'files' => fn ($query) => $query->where('purpose', 'product_download')
                ->where('is_primary', true)->where('is_active', true)->whereIn('scan_status', ['clean', 'structural'])->orderByDesc('id'),
        ])->published()->where('slug', $slug)->firstOrFail();

        $user = request()->user();
        $samplePreviews = $product->previews->where('access_level', '!=', 'full')->values();
        $hasReaderEntitlement = $user
            && ($product->download_policy ?? 'signed') === 'reader_only'
            && StoreLibraryItem::query()->where('user_id', $user->id)
                ->where('product_id', $product->id)->whereNull('revoked_at')->exists();

        $readerMode = 'sample';
        $readerDocument = null;
        $readerAudioUrl = null;
        $readerAudioTiming = [];
        $readerAudioPollUrl = null;
        $readerAudioStatus = '';
        $previews = $samplePreviews;

        if ($hasReaderEntitlement && $product->type === 'digital_file') {
            $primaryFile = $product->files->first();
            $document = $primaryFile?->document;
            if ($document) {
                $document->loadMissing(['artifacts']);
                $bundleReader->hydrateDocument($document, null, true);
                $structure = (array) ($document->structure_json ?? []);
                $sourceMatches = (int) $document->product_id === (int) $product->id
                    && (int) $document->product_file_id === (int) $primaryFile->id
                    && filled($primaryFile->sha256)
                    && hash_equals((string) $primaryFile->sha256, (string) $document->source_sha256);
                $sourceExtension = strtolower(pathinfo((string) $primaryFile->original_name, PATHINFO_EXTENSION));
                $isOriginalPdf = $document->detected_type === 'pdf'
                    || $sourceExtension === 'pdf'
                    || strtolower((string) $primaryFile->mime) === 'application/pdf';
                $readerPages = $document->pages;
                $readerReady = $sourceMatches
                    && in_array($document->processing_status, ['completed', 'extracted'], true)
                    && (bool) data_get($structure, 'reader.ready', false);
                $readerPdfArtifact = ($readerReady && ! $isOriginalPdf && $readerPages->isEmpty())
                    ? $this->currentReaderPdfArtifact($document, $storage)
                    : null;
                $canStreamPdf = $isOriginalPdf || $readerPdfArtifact !== null;

                if ($readerReady && ! $canStreamPdf && $readerPages->isEmpty()) {
                    // Full page data is unavailable from both the private bundle and SQL.
                    // Never show a sample as if it were the purchased document.
                    return response()
                        ->view('store.reader-unavailable', [
                            'product' => $product,
                            'unavailableReason' => 'document_bundle_unavailable',
                        ], 503)
                        ->header('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0');
                }

                // A PDF's original, access-controlled source remains readable even when
                // its optional encrypted extraction bundle cannot be hydrated.
                if ($readerReady && ($readerPages->isNotEmpty() || $canStreamPdf)) {
                    $readerDocument = $document;
                    $readerMode = 'document';
                    // Artifact locations may be managed remote volumes; never probe them via a Laravel disk directly.
                    $audioArtifact = $document->artifacts
                        ->where('artifact_type', 'audio_full_wav')
                        ->where('version', '>=', 2)
                        ->sortByDesc('version')
                        ->first(fn ($artifact) => hash_equals((string) $document->source_sha256, (string) data_get($artifact->metadata_json, 'source_sha256', ''))
                            && $storage->exists($artifact->disk ?: 'private', $artifact->path));
                    $audioArtifactReady = (bool) $audioArtifact;

                    // Reading a PDF must never trigger a remote speech-provider call.
                    // Audio generation is scheduled by the document-processing pipeline, not by this page request.
                    $audioState = (string) data_get($structure, 'audio.status', '');
                    $audioPending = in_array($audioState, ['pending', 'queued', 'processing'], true)
                        || ($audioState === 'upgrading' && ! $audioArtifactReady);
                    $audioUpgrading = $audioState === 'upgrading' && $audioArtifactReady;
                    $audioFailed = ! $audioArtifactReady && in_array($audioState, ['failed', 'partial', 'completed', 'ready'], true);
                    $audioUnavailable = in_array($audioState, ['awaiting_provider', 'unavailable', 'not_applicable'], true);
                    $readerAudioStatus = $audioArtifactReady
                        ? ($audioUpgrading ? 'upgrading' : 'ready')
                        : ($audioPending ? 'pending' : ($audioFailed ? 'failed' : ($audioUnavailable ? 'unavailable' : '')));

                    if ($audioArtifactReady) {
                        $readerAudioUrl = route('store.reader.audio', [$product, $document]).'?version='.(int) $audioArtifact->version;
                        $segments = (array) data_get($audioArtifact->metadata_json, 'segments', []);
                        $chunksByIndex = $document->chunks->keyBy('chunk_index');
                        foreach ($segments as $segment) {
                            if (! is_array($segment)) continue;
                            $chunk = $chunksByIndex->get((int) ($segment['chunk_index'] ?? -1));
                            if (! $chunk) continue;
                            $locator = (array) ($chunk->locator_json ?? []);
                            $page = (int) ($locator['reader_page'] ?? $locator['page'] ?? 0);
                            $text = trim((string) ($segment['text'] ?? $chunk->content_text));
                            if ($page < 1 || $text === '') continue;
                            $readerAudioTiming[] = [
                                'text' => $text,
                                'words' => array_map(static fn (array $word) => [
                                    'text' => (string) ($word['text'] ?? ''),
                                    'start' => round(((int) ($word['start_ms'] ?? 0)) / 1000, 3),
                                    'end' => round(((int) ($word['end_ms'] ?? 0)) / 1000, 3),
                                ], array_filter((array) ($segment['words'] ?? []), 'is_array')),
                                'alignment_quality' => (string) ($segment['alignment_quality'] ?? 'estimated'),
                                'start' => round(((int) ($segment['start_ms'] ?? 0)) / 1000, 3),
                                'end' => round(((int) ($segment['end_ms'] ?? 0)) / 1000, 3),
                                'page' => $page,
                            ];
                        }
                        if ($audioUpgrading) {
                            // Keep the current playable artifact while polling for the newer version.
                            $readerAudioPollUrl = route('store.reader.audio', [$product, $document]).'?version=3';
                        }
                    } elseif ($audioPending) {
                        // The browser polls the entitlement-checked endpoint until the new artifact is ready.
                        $readerAudioPollUrl = route('store.reader.audio', [$product, $document]).'?version=3';
                    }

                    if ($canStreamPdf && ($readerPages->isEmpty() || $isOriginalPdf)) {
                        // Keep the original PDF or the private ingestion-time DOCX PDF as the visual source.
                        // Conversion is never performed during a reader request.
                        $previews = collect([(object) [
                            'id' => 'reader-pdf-'.$document->id,
                            'kind' => 'reader_source_pdf',
                            'mime' => 'application/pdf',
                            'page_number' => 1,
                            'page_count' => max(1, (int) data_get($structure, 'reader.page_count', $document->page_count)),
                            'page_label' => $isOriginalPdf ? 'سند PDF' : 'نسخهٔ PDF آماده‌شده از Word',
                            'reader_pdf_url' => route('store.reader.pdf', $product),
                        ]]);
                    } else {
                        $previews = $readerPages->map(function ($page) use ($product) {
                            $label = match ($page->page_kind) {
                                'pdf_page' => 'صفحه '.$page->page_number,
                                'slide' => 'اسلاید '.$page->page_number,
                                'sheet' => (string) data_get($page->locator_json, 'sheet', 'برگه '.$page->page_number),
                                'archive_entry' => (string) data_get($page->locator_json, 'archive_entry', 'فایل داخل آرشیو'),
                                default => 'بخش '.$page->page_number,
                            };

                            return (object) [
                                'id' => $page->id,
                                'kind' => 'reader_document',
                                'mime' => 'text/plain',
                                'page_number' => $page->page_number,
                                'page_kind' => $page->page_kind,
                                'page_label' => $label,
                                'reader_page_url' => route('store.reader.page', [$product, $page->page_number]),
                            ];
                        })->values();
                    }
                }
            }
        }

        // Never send a reader page to a generic error screen just because a sample
        // preview row exists in the database while its private file is absent.
        // Reader-document pages are generated from persisted extraction records and
        // intentionally do not require the original PDF to be exposed to the browser.
        $missingPreviewCount = 0;
        $storageCheckFailureCount = 0;
        $previews = $previews->filter(function ($preview) use ($storage, &$missingPreviewCount, &$storageCheckFailureCount) {
            if (in_array(($preview->kind ?? ''), ['reader_document', 'reader_source_pdf'], true)) {
                return true;
            }

            $disk = filled($preview->disk ?? null) ? $preview->disk : 'private';
            try {
                $available = $storage->exists($disk, (string) $preview->path);
            } catch (\Throwable $exception) {
                $storageCheckFailureCount++;
                report($exception);
                return false;
            }

            if (! $available) {
                $missingPreviewCount++;
            }

            return $available;
        })->values();

        if ($previews->isEmpty()) {
            $unavailableReason = $storageCheckFailureCount > 0
                ? 'storage_unavailable'
                : ($missingPreviewCount > 0
                    ? 'sample_file_missing'
                    : ($samplePreviews->isEmpty()
                    ? 'sample_not_configured'
                    : ($hasReaderEntitlement && $product->type === 'digital_file'
                        ? 'document_not_ready'
                        : 'no_readable_content')));

            return response()
                ->view('store.reader-unavailable', compact('product', 'unavailableReason'), 503)
                ->header('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0');
        }

        $readerDiscussions = collect();
        $discussionSection = null;
        if (Schema::hasTable('content_discussions')) {
            $discussionSection = filter_var(request()->query('discussion_section'), FILTER_VALIDATE_INT);
            if ($discussionSection === false || $discussionSection === null || $discussionSection < 0 || $discussionSection >= $previews->count()) {
                $discussionSection = null;
            }
            $discussionQuery = ContentDiscussion::query()
                ->where('target_type', 'reader')
                ->where('target_key', (string) $product->id);
            if ($discussionSection !== null) {
                $discussionQuery->where('anchor_section', $discussionSection);
            }
            $readerDiscussions = $discussionQuery
                ->whereNull('parent_id')
                ->where(function ($visibility) use ($user) {
                    $visibility->where('status', 'approved');
                    if ($user) {
                        $visibility->orWhere(fn ($pending) => $pending
                            ->where('status', 'pending')
                            ->where('user_id', $user->id));
                    }
                })
                ->withCount([
                    'replies as replies_count' => fn ($query) => $query->where('status', 'approved'),
                    'reactions as likes_count' => fn ($query) => $query->where('type', 'like'),
                    'reactions as dislikes_count' => fn ($query) => $query->where('type', 'dislike'),
                    'subscriptions as followers_count',
                ])
                ->withExists(['subscriptions as is_following' => fn ($query) => $query->where('user_id', $user?->id ?? 0)])
                ->with([
                    'user',
                    'reactions' => fn ($query) => $query->where('user_id', $user?->id ?? 0),
                    'subscriptions' => fn ($query) => $query->where('user_id', $user?->id ?? 0),
                    'replies' => fn ($query) => $query->where('status', 'approved')
                        ->withCount([
                            'reactions as likes_count' => fn ($reaction) => $reaction->where('type', 'like'),
                            'reactions as dislikes_count' => fn ($reaction) => $reaction->where('type', 'dislike'),
                        ])
                        ->with(['user', 'reactions' => fn ($reaction) => $reaction->where('user_id', $user?->id ?? 0)])
                        ->oldest(),
                ])
                ->latest()
                ->paginate(20)
                ->withQueryString();
        }

        $readerIdentity = $user
            ? (trim((string) $user->mobile) !== '' ? trim((string) $user->mobile) : 'حساب #'.$user->id)
            : (string) request()->ip();
        $pdfJsRoot = public_path('vendor/pdfjs');
        $pdfJsIntegrity = 'sha512-vg8Pw1x+AFKy4AMDvhuWl5cOYV8d698UoEANoFFhc79hqXDnZQqnOXoxw3HG907WHOg1JYOvLhP756boddFxpA==';
        $pdfJsRequiredAssets = [
            'legacy/build/pdf.mjs',
            'legacy/build/pdf.worker.mjs',
            'legacy/web/pdf_viewer.mjs',
            'legacy/web/pdf_viewer.css',
            'web/pdf_viewer.css',
            'cmaps/Adobe-GB1-UCS2.bcmap',
            'standard_fonts/LiberationSans-Regular.ttf',
        ];
        $pdfJsManifest = [];
        $pdfJsManifestPath = $pdfJsRoot.'/SHA256SUMS';
        if (is_file($pdfJsManifestPath)) {
            foreach (file($pdfJsManifestPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $manifestLine) {
                if (preg_match('/^([a-f0-9]{64})  \.\\/(.+)$/', $manifestLine, $matches)) {
                    $pdfJsManifest[$matches[2]] = $matches[1];
                }
            }
        }
        $readerPdfEngineReady = is_file($pdfJsRoot.'/VERSION')
            && trim((string) file_get_contents($pdfJsRoot.'/VERSION')) === '6.5.438'
            && is_file($pdfJsRoot.'/NPM_INTEGRITY')
            && hash_equals($pdfJsIntegrity, trim((string) file_get_contents($pdfJsRoot.'/NPM_INTEGRITY')))
            && is_file($pdfJsManifestPath)
            && count($pdfJsManifest) > 0;
        foreach ($pdfJsRequiredAssets as $asset) {
            $assetPath = $pdfJsRoot.'/'.$asset;
            if (!is_file($assetPath) || !isset($pdfJsManifest[$asset])) {
                $readerPdfEngineReady = false;
                break;
            }
            $assetHash = hash_file('sha256', $assetPath);
            if (!is_string($assetHash) || !hash_equals($pdfJsManifest[$asset], $assetHash)) {
                $readerPdfEngineReady = false;
                break;
            }
        }

        return response()
            ->view('store.reader', compact(
                'product',
                'previews',
                'readerPdfEngineReady',
                'readerIdentity',
                'readerMode',
                'readerDocument',
                'readerAudioUrl',
                'readerAudioTiming',
                'readerAudioPollUrl',
                'readerAudioStatus',
                'readerDiscussions',
                'discussionSection'
            ))
            ->header('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Frame-Options', 'SAMEORIGIN')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Content-Security-Policy', "default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'self'; form-action 'self'; script-src 'self' blob: 'wasm-unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; media-src 'self' blob:; connect-src 'self'; frame-src 'self'; worker-src 'self' blob:")
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    public function readerPdf(Request $request, StoreProduct $product, StorageManager $storage)
    {
        $user = $request->user();
        abort_unless(
            $user
                && $product->status === 'published'
                && $product->published_at?->lte(now())
                && $product->type === 'digital_file'
                && ($product->download_policy ?? 'signed') === 'reader_only'
                && StoreLibraryItem::query()->where('user_id', $user->id)
                    ->where('product_id', $product->id)->whereNull('revoked_at')->exists(),
            403
        );

        $file = StoreProductFile::query()
            ->where('product_id', $product->id)
            ->where('purpose', 'product_download')
            ->where('is_primary', true)
            ->where('is_active', true)
            ->whereIn('scan_status', ['clean', 'structural'])
            ->firstOrFail();
        $document = $file->document()->first();
        abort_unless(
            $document
                && (int) $document->product_id === (int) $product->id
                && (int) $document->product_file_id === (int) $file->id
                && filled($file->sha256)
                && hash_equals((string) $file->sha256, (string) $document->source_sha256)
                && in_array($document->processing_status, ['completed', 'extracted'], true)
                && (bool) data_get($document->structure_json, 'reader.ready', false),
            409,
            'نسخه PDF خوانش این فایل هنوز آماده یا تأیید نشده است.'
        );

        $extension = strtolower(pathinfo((string) $file->original_name, PATHINFO_EXTENSION));
        $isPdfSource = $document->detected_type === 'pdf'
            || $extension === 'pdf'
            || strtolower((string) $file->mime) === 'application/pdf';

        if ($isPdfSource) {
            $disk = $file->disk ?: 'private';
            $path = (string) $file->path;
            $size = (int) ($file->size_bytes ?: 0);
        } elseif ($extension === 'docx' && $document->detected_type === 'docx') {
            // DOCX is served only through its existing private PDF artifact, generated
            // once during ingestion. Never convert or create files during a read request.
            $readerPdfArtifact = $this->currentReaderPdfArtifact($document, $storage);
            abort_unless(
                $readerPdfArtifact,
                503,
                'نسخه PDF خصوصیِ آماده‌شده برای خوانش فایل Word در دسترس نیست.'
            );
            $disk = $readerPdfArtifact->disk ?: 'private';
            $path = (string) $readerPdfArtifact->path;
            $size = (int) $readerPdfArtifact->size_bytes;
        } else {
            abort(415, 'این مسیر فقط برای PDF اصلی یا نسخه PDF خصوصیِ آماده‌شده از فایل Word است.');
        }

        abort_unless($path !== '' && $size > 0 && $storage->exists($disk, $path), 404,
            'فایل PDF اصلی یا نسخه آماده‌شده آن در فضای خصوصی پیدا نشد.');

        $start = 0;
        $length = $size;
        $status = 200;
        $rangeHeader = trim((string) $request->header('Range', ''));

        if ($rangeHeader !== '') {
            if (! preg_match('/^bytes=(\d*)-(\d*)$/D', $rangeHeader, $matches)
                || ($matches[1] === '' && $matches[2] === '')) {
                return response('', 416, [
                    'Content-Range' => 'bytes */'.$size,
                    'Accept-Ranges' => 'bytes',
                    'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
                ]);
            }

            if ($matches[1] === '') {
                $suffixLength = (int) $matches[2];
                if ($suffixLength < 1) {
                    return response('', 416, ['Content-Range' => 'bytes */'.$size, 'Accept-Ranges' => 'bytes']);
                }
                $start = max(0, $size - $suffixLength);
                $end = $size - 1;
            } else {
                $start = (int) $matches[1];
                $end = $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1);
            }

            if ($start >= $size || $end < $start) {
                return response('', 416, [
                    'Content-Range' => 'bytes */'.$size,
                    'Accept-Ranges' => 'bytes',
                    'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
                ]);
            }

            $length = $end - $start + 1;
            $status = 206;
        }

        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) $length,
            'Content-Disposition' => 'inline; filename="document.pdf"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = 'bytes '.$start.'-'.($start + $length - 1).'/'.$size;
        }

        if ($request->isMethod('HEAD')) {
            return response('', $status, $headers);
        }

        return response()->stream(function () use ($storage, $disk, $path, $start, $length): void {
            $output = fopen('php://output', 'wb');
            if (! is_resource($output)) {
                throw new \RuntimeException('جریان خروجی PDF برای خوانشگر در دسترس نیست.');
            }
            try {
                $storage->streamRange($disk, $path, $start, $length, $output);
            } catch (\Throwable $exception) {
                report($exception);
                throw $exception;
            } finally {
                fclose($output);
            }
        }, $status, $headers);
    }

    /**
     * Return only the current, ingestion-created private PDF for a DOCX document.
     * The checksum is bound to the source document; no conversion happens here.
     */
    private function currentReaderPdfArtifact(\App\Models\StoreProductDocument $document, StorageManager $storage): ?\App\Models\StoreProductDocumentArtifact
    {
        $document->loadMissing('artifacts');
        $sourceSha = strtolower((string) $document->source_sha256);
        if (! preg_match('/^[a-f0-9]{64}$/', $sourceSha)) {
            return null;
        }

        return $document->artifacts
            ->where('artifact_type', 'reader_pdf')
            ->where('version', 1)
            ->first(function ($artifact) use ($document, $sourceSha, $storage): bool {
                $artifactSourceSha = strtolower((string) data_get($artifact->metadata_json, 'source_sha256', ''));
                $artifactSha = strtolower((string) $artifact->sha256);
                $disk = trim((string) ($artifact->disk ?: 'private'));
                $path = trim((string) $artifact->path);
                $size = (int) $artifact->size_bytes;

                if ($artifact->mime !== 'application/pdf'
                    || ! hash_equals($sourceSha, $artifactSourceSha)
                    || ! preg_match('/^[a-f0-9]{64}$/', $artifactSha)
                    || $disk === ''
                    || $path === ''
                    || $size < 1
                    || $size > 25 * 1024 * 1024) {
                    return false;
                }

                $managedFile = \App\Models\StorageManagedFile::query()
                    ->where('source_type', \App\Models\StoreProductDocumentArtifact::class)
                    ->where('source_id', (int) $artifact->id)
                    ->where('product_id', (int) $document->product_id)
                    ->where('file_key', $path)
                    ->where('mime', 'application/pdf')
                    ->where('size_bytes', $size)
                    ->where('checksum', $artifactSha)
                    ->where('classification', StorageManager::NON_CRITICAL)
                    ->where('visibility', 'private')
                    ->whereIn('status', ['active', 'pending_transfer'])
                    ->first();

                if (! $managedFile
                    || (bool) data_get($managedFile->metadata, 'reference_pending', true)) {
                    return false;
                }

                $managedDisk = $managedFile->storage_volume_id
                    ? 'storage_volume:'.$managedFile->storage_volume_id
                    : (string) data_get($managedFile->metadata, 'disk', 'private');
                if ($managedDisk !== $disk || (! $managedFile->storage_volume_id && $disk !== 'private')) {
                    return false;
                }

                try {
                    return $storage->exists($disk, $path)
                        && $storage->size($disk, $path) === $size;
                } catch (\Throwable) {
                    return false;
                }
            });
    }

    public function readerPage(StoreProduct $product, int $page, \App\Services\ProductKnowledgeBundleReader $bundleReader)
    {
        $user = request()->user();
        abort_unless(
            $user
                && $product->status === 'published'
                && $product->published_at?->lte(now())
                && $product->type === 'digital_file'
                && ($product->download_policy ?? 'signed') === 'reader_only'
                && StoreLibraryItem::query()->where('user_id', $user->id)
                    ->where('product_id', $product->id)->whereNull('revoked_at')->exists(),
            403
        );

        $file = StoreProductFile::query()
            ->where('product_id', $product->id)
            ->where('purpose', 'product_download')
            ->where('is_primary', true)
            ->where('is_active', true)
            ->whereIn('scan_status', ['clean', 'structural'])
            ->firstOrFail();
        $document = $file->document;
        if ($document) {
            $bundleReader->hydrateDocument($document, null, true);
        }
        abort_unless(
            $document
                && hash_equals((string) $file->sha256, (string) $document->source_sha256)
                && in_array($document->processing_status, ['completed', 'extracted'], true)
                && (bool) data_get($document->structure_json, 'reader.ready', false),
            409,
            'نسخه خوانش این فایل هنوز آماده یا تأیید نشده است.'
        );

        $pageRecord = $document->pages->firstWhere('page_number', $page);
        abort_unless($pageRecord, 404);

        return response()->json([
            'page_number' => (int) $pageRecord->page_number,
            'page_count' => (int) data_get($document->structure_json, 'reader.page_count', 0),
            'page_kind' => (string) $pageRecord->page_kind,
            'sheet_name' => $pageRecord->page_kind === 'sheet'
                ? mb_substr((string) data_get($pageRecord->locator_json, 'sheet', ''), 0, 120)
                : null,
            'row_start' => $pageRecord->page_kind === 'sheet'
                ? max(1, min(1000000, (int) data_get($pageRecord->locator_json, 'row_start', 1)))
                : null,
            'row_end' => $pageRecord->page_kind === 'sheet'
                ? max(1, min(1000000, (int) data_get($pageRecord->locator_json, 'row_end', 1)))
                : null,
            'label' => match ($pageRecord->page_kind) {
                'pdf_page' => 'صفحه '.$pageRecord->page_number,
                'slide' => 'اسلاید '.$pageRecord->page_number,
                'sheet' => 'برگه '.(string) data_get($pageRecord->locator_json, 'sheet', $pageRecord->page_number),
                'archive_entry' => (string) data_get($pageRecord->locator_json, 'archive_entry', 'فایل داخل آرشیو'),
                default => 'بخش '.$pageRecord->page_number,
            },
            'content_blocks' => collect(
                data_get($pageRecord->locator_json, 'content_blocks', [])
            )->take(120)->map(function ($block) {
                if (! is_array($block)) {
                    return null;
                }
                $type = (string) ($block['type'] ?? '');
                if (! in_array($type, ['heading', 'paragraph', 'list_item', 'table_row'], true)) {
                    return null;
                }

                $safe = [
                    'type' => $type,
                    'text' => mb_substr((string) ($block['text'] ?? ''), 0, 1800),
                ];
                if ($type === 'heading') {
                    $safe['level'] = max(1, min(6, (int) ($block['level'] ?? 2)));
                } elseif ($type === 'list_item') {
                    $safe['list_kind'] = ($block['list_kind'] ?? '') === 'number' ? 'number' : 'bullet';
                    $safe['list_level'] = max(1, min(5, (int) ($block['list_level'] ?? 1)));
                } elseif ($type === 'table_row') {
                    $safe['cells'] = array_slice(array_map(
                        fn ($cell) => mb_substr((string) $cell, 0, 500),
                        is_array($block['cells'] ?? null) ? $block['cells'] : []
                    ), 0, 50);
                    $safe['table_index'] = max(1, min(100, (int) ($block['table_index'] ?? 1)));
                    $safe['row_index'] = max(1, min(1000, (int) ($block['row_index'] ?? 1)));
                }
                return $safe;
            })->filter()->values()->all(),
            'content_text' => (string) $pageRecord->content_text,
            'has_extracted_text' => (bool) $pageRecord->has_extracted_text,
            'content_sha256' => (string) $pageRecord->content_sha256,
        ])->header('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->header('Cross-Origin-Resource-Policy', 'same-origin');
    }

    public function readerAudio(StoreProduct $product, StoreProductDocument $document, StorageManager $storage)
    {
        $user = request()->user();
        abort_unless(
            $user
                && $product->status === 'published'
                && $product->published_at?->lte(now())
                && $product->type === 'digital_file'
                && ($product->download_policy ?? 'signed') === 'reader_only'
                && StoreLibraryItem::query()->where('user_id', $user->id)
                    ->where('product_id', $product->id)->whereNull('revoked_at')->exists(),
            403
        );

        $file = StoreProductFile::query()
            ->where('product_id', $product->id)
            ->where('purpose', 'product_download')
            ->where('is_primary', true)
            ->where('is_active', true)
            ->whereIn('scan_status', ['clean', 'structural'])
            ->firstOrFail();
        abort_unless(
            (int) $document->product_id === (int) $product->id
                && (int) $document->product_file_id === (int) $file->id
                && hash_equals((string) $file->sha256, (string) $document->source_sha256)
                && in_array($document->processing_status, ['completed', 'extracted'], true),
            404
        );

        abort_unless((bool) data_get($document->structure_json, 'reader.ready', false), 409);
        $artifactQuery = $document->artifacts()->where('artifact_type', 'audio_full_wav');
        $requestedVersion = (int) request()->query('version', 0);
        if ($requestedVersion >= 2) {
            $artifactQuery->where('version', $requestedVersion);
        } else {
            $artifactQuery->where('version', '>=', 2)->orderByDesc('version');
        }
        $artifact = $artifactQuery->get()
            ->first(fn ($candidate) => hash_equals((string) $document->source_sha256, (string) data_get($candidate->metadata_json, 'source_sha256', ''))
                && $storage->exists($candidate->disk ?: 'private', $candidate->path));
        if (! $artifact && request()->isMethod('HEAD')) {
            $audioState = (string) data_get($document->structure_json, 'audio.status', '');
            $pollHeaders = [
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ];

            if (in_array($audioState, ['pending', 'queued', 'processing', 'upgrading'], true)) {
                return response('', 202, $pollHeaders + ['Retry-After' => '5']);
            }

            if (in_array($audioState, ['failed', 'partial', 'completed', 'ready'], true)) {
                return response('', 409, $pollHeaders);
            }

            if (in_array($audioState, ['awaiting_provider', 'unavailable', 'not_applicable'], true)) {
                return response('', 410, $pollHeaders);
            }
        }
        abort_unless($artifact, 404);
        abort_unless(hash_equals((string) $document->source_sha256, (string) data_get($artifact->metadata_json, 'source_sha256', '')), 409);
        $artifactDisk = $artifact->disk ?: 'private';
        $size = $storage->size($artifactDisk, $artifact->path);
        abort_unless($size > 0, 404);
        $start = 0;
        $end = max(0, $size - 1);
        $status = 200;
        $range = request()->header('Range');

        if ($range !== null) {
            if (! preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $matches) || $size < 1) {
                return response('', 416, ['Content-Range' => 'bytes */'.$size]);
            }
            if ($matches[1] === '' && $matches[2] !== '') {
                $suffixLength = (int) $matches[2];
                $start = max(0, $size - $suffixLength);
            } else {
                $start = (int) $matches[1];
                if ($matches[2] !== '') $end = min($end, (int) $matches[2]);
            }
            if ($start > $end || $start >= $size) {
                return response('', 416, ['Content-Range' => 'bytes */'.$size]);
            }
            $status = 206;
        }

        $length = max(0, $end - $start + 1);
        $headers = [
            'Content-Type' => $artifact->mime ?: 'audio/wav',
            'Content-Length' => (string) $length,
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline; filename="farast-reader-audio.wav"',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
        if ($status === 206) $headers['Content-Range'] = 'bytes '.$start.'-'.$end.'/'.$size;

        // Readiness polling uses HEAD: return the same protected metadata without opening the WAV.
        if (request()->isMethod('HEAD')) {
            return response('', $status, $headers);
        }

        return response()->stream(function () use ($storage, $artifactDisk, $artifact, $start, $length) {
            $output = fopen('php://output', 'wb');
            if (! is_resource($output)) {
                throw new \RuntimeException('جریان خروجی فایل صوتی در دسترس نیست.');
            }

            try {
                $storage->streamRange($artifactDisk, $artifact->path, $start, $length, $output);
            } finally {
                fclose($output);
            }
        }, $status, $headers);
    }

    /**
     * Convert an uploaded DOCX preview to a read-only, sanitized HTML document.
     * The source document is never exposed through a public storage URL.
     */
    public function prepareDocxPreview(string $docxBytes): string
    {
        return $this->renderDocxPreview($docxBytes);
    }

    private function renderDocxPreview(string $docxBytes): string
    {
        abort_unless(
            class_exists(\PhpOffice\PhpWord\IOFactory::class)
                && class_exists(\Dompdf\Dompdf::class)
                && class_exists(\Dompdf\Options::class),
            503,
            'موتور نمایش Word در دسترس نیست.'
        );

        $sourcePath = tempnam(sys_get_temp_dir(), 'farast-docx-');
        $htmlPath = tempnam(sys_get_temp_dir(), 'farast-html-');

        try {
            if (file_put_contents($sourcePath, $docxBytes) === false) {
                abort(500, 'ذخیره موقت سند Word ممکن نشد.');
            }
            $this->assertSafeDocxArchive($sourcePath);
            $document = \PhpOffice\PhpWord\IOFactory::createReader('Word2007')->load($sourcePath);
            $writer = \PhpOffice\PhpWord\IOFactory::createWriter($document, 'HTML');
            $writer->save($htmlPath);
            $html = file_get_contents($htmlPath) ?: '';
            $html = $this->applyDocxPagination($html, $sourcePath);
            $pageLayout = $this->docxPageLayout($sourcePath);
            $body = $this->sanitizeDocxHtml($html);

            // Convert the source document once into a neutral PDF. The reader paints
            // the current account identity into each rendered page canvas at view time.
            $marks = '';
            $page = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><style>
                @page{size:'.$pageLayout['width'].'pt '.$pageLayout['height'].'pt;margin:'.$pageLayout['top'].'pt '.$pageLayout['right'].'pt '.$pageLayout['bottom'].'pt '.$pageLayout['left'].'pt}
                *{box-sizing:border-box}html,body{margin:0;font-family:"DejaVu Sans",Tahoma,sans-serif;color:#1f2937;background:#fff}
                body{font-size:10pt;line-height:1.85;overflow-wrap:anywhere}
                .docx-content{width:100%;direction:rtl}
                .docx-content table{border-collapse:collapse;width:100%;margin:1em 0;page-break-inside:auto}
                .docx-content tr{page-break-inside:avoid;page-break-after:auto}
                .docx-content thead{display:table-header-group}.docx-content tfoot{display:table-footer-group}
                .docx-content p{margin:.45em 0;orphans:2;widows:2}
                .docx-content li{margin:.2em 0}
                .docx-content td,.docx-content th{border:1px solid #cbd5e1;padding:6px;vertical-align:top}
                .docx-content img{max-width:100%;height:auto}
                .docx-content h1,.docx-content h2,.docx-content h3,.docx-content h4{line-height:1.5;margin:1.2em 0 .5em;page-break-after:avoid}
                .docx-content blockquote{margin:1em 1.5em;padding:0 1em;border-right:3px solid #94a3b8;color:#475569}
                .docx-watermark{position:fixed;inset:0;z-index:20;opacity:.15;pointer-events:none}.docx-watermark span{position:absolute;display:block;transform:rotate(-25deg)}
                .docx-watermark span{font:700 10px "DejaVu Sans",Tahoma,sans-serif;color:#334155;white-space:nowrap;transform:rotate(-25deg);background:rgba(255,255,255,.18);padding:5px}
            </style></head><body><div class="docx-watermark">'.$marks.'</div><main class="docx-content">'.$body.'</main></body></html>';

            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('isPhpEnabled', false);
            $options->set('isJavascriptEnabled', false);
            $options->set('isHtml5ParserEnabled', true);
            $options->set('defaultFont', 'DejaVu Sans');
            $options->set('dpi', 96);

            $renderer = new \Dompdf\Dompdf($options);
            $renderer->setPaper([0, 0, $pageLayout['width'], $pageLayout['height']]);
            $renderer->loadHtml($page, 'UTF-8');
            $renderer->render();

            $canvas = $renderer->getCanvas();
            $font = $renderer->getFontMetrics()->getFont('DejaVu Sans', 'normal');
            $canvas->page_text(max(12, ($pageLayout['width'] / 2) - 25), max(12, $pageLayout['height'] - 16), '{PAGE_NUM} / {PAGE_COUNT}', $font, 8, [0.38, 0.43, 0.52]);

            return $renderer->output();
        } catch (\Throwable $exception) {
            report($exception);
            abort(422, 'نمایش این فایل Word ممکن نیست. لطفاً فایل DOCX سالم‌تری بارگذاری کنید.');
        } finally {
            if (is_file($sourcePath)) {
                @unlink($sourcePath);
            }
            if (is_file($htmlPath)) {
                @unlink($htmlPath);
            }
        }
    }

    /**
     * Restore pagination cues that PHPWord's HTML writer does not emit.
     * Paragraph text is matched in document order so empty page-break paragraphs
     * do not shift the mapping between DOCX and generated HTML.
     */
    private function applyDocxPagination(string $html, string $docxPath): string
    {
        $archive = new \ZipArchive();
        if ($archive->open($docxPath) !== true) {
            return $html;
        }

        try {
            $xmlBytes = $archive->getFromName('word/document.xml');
        } finally {
            $archive->close();
        }
        if (!is_string($xmlBytes) || $xmlBytes === '') {
            return $html;
        }

        $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $source = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $source->loadXML($xmlBytes, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return $html;
        }

        $sourceXPath = new \DOMXPath($source);
        $sourceXPath->registerNamespace('w', $wordNs);
        $sourceParagraphs = $sourceXPath->query('//w:body//w:p');
        $sectionProperties = $sourceXPath->query('//w:sectPr');
        $finalSectionProperties = $sectionProperties && $sectionProperties->length > 0
            ? $sectionProperties->item($sectionProperties->length - 1)
            : null;
        if (!$sourceParagraphs || $sourceParagraphs->length === 0) {
            return $html;
        }

        $htmlDocument = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $htmlLoaded = $htmlDocument->loadHTML('<?xml encoding="UTF-8"><div id="farast-docx-pagination-root">'.$html.'</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$htmlLoaded) {
            return $html;
        }

        $htmlXPath = new \DOMXPath($htmlDocument);
        $htmlParagraphs = $htmlXPath->query('//*[@id="farast-docx-pagination-root"]//p');
        if (!$htmlParagraphs || $htmlParagraphs->length === 0) {
            return $html;
        }

        $styles = [];
        $htmlCursor = 0;
        $pendingPageBreak = false;
        foreach ($sourceParagraphs as $sourceIndex => $sourceParagraph) {
            $sourceText = '';
            foreach ($sourceXPath->query('.//w:t', $sourceParagraph) as $textNode) {
                $sourceText .= $textNode->textContent;
            }
            $sourceText = $this->normalizeDocxParagraphText($sourceText);

            $pageBreakBefore = false;
            $beforeNode = $sourceXPath->query('./w:pPr/w:pageBreakBefore', $sourceParagraph)->item(0);
            if ($beforeNode instanceof \DOMElement) {
                $value = strtolower($beforeNode->getAttributeNS($wordNs, 'val'));
                $pageBreakBefore = !in_array($value, ['0', 'false', 'off', 'none'], true);
            }

            $pageBreakAfter = $sourceXPath->query('.//w:br[@w:type="page"] | .//w:lastRenderedPageBreak', $sourceParagraph)->length > 0;
            $sectionBreak = $sourceXPath->query('./w:pPr/w:sectPr', $sourceParagraph)->item(0);
            if ($sectionBreak instanceof \DOMElement
                && !($finalSectionProperties instanceof \DOMNode
                    && $sectionBreak->getNodePath() === $finalSectionProperties->getNodePath())) {
                $sectionType = $sourceXPath->query('./w:type', $sectionBreak)->item(0);
                $sectionValue = $sectionType instanceof \DOMElement
                    ? strtolower($sectionType->getAttributeNS($wordNs, 'val'))
                    : 'nextpage';
                $pageBreakAfter = $pageBreakAfter || !in_array($sectionValue, ['continuous'], true);
            }

            if ($sourceText === '') {
                $pendingPageBreak = $pendingPageBreak || $pageBreakBefore || $pageBreakAfter;
                continue;
            }

            $matchedIndex = null;
            for ($index = $htmlCursor; $index < $htmlParagraphs->length; $index++) {
                $htmlText = $this->normalizeDocxParagraphText($htmlParagraphs->item($index)->textContent);
                if ($htmlText === '') {
                    continue;
                }
                if ($htmlText === $sourceText
                    || (mb_strlen($sourceText) >= 3 && str_contains($htmlText, $sourceText))
                    || (mb_strlen($htmlText) >= 3 && str_contains($sourceText, $htmlText))) {
                    $matchedIndex = $index;
                    break;
                }
            }

            if ($matchedIndex === null) {
                $matchedIndex = min($sourceIndex, $htmlParagraphs->length - 1);
            }
            if ($pendingPageBreak || $pageBreakBefore) {
                $styles[$matchedIndex]['before'] = true;
            }
            if ($pageBreakAfter) {
                $styles[$matchedIndex]['after'] = true;
            }
            $pendingPageBreak = false;
            $htmlCursor = $matchedIndex + 1;
        }

        if ($styles === []) {
            return $html;
        }

        $paragraphIndex = 0;
        return preg_replace_callback('/<p\b([^>]*)>/i', function (array $matches) use (&$paragraphIndex, $styles): string {
            $index = $paragraphIndex++;
            if (!isset($styles[$index])) {
                return $matches[0];
            }

            $attributes = $matches[1];
            $style = '';
            if (preg_match('/\sstyle\s*=\s*(["\'])(.*?)\1/is', $attributes, $styleMatch) === 1) {
                $style = $styleMatch[2];
                $attributes = preg_replace('/\sstyle\s*=\s*(["\'])(.*?)\1/is', '', $attributes, 1) ?? $attributes;
            }
            $declarations = [];
            if (!empty($styles[$index]['before'])) {
                $declarations[] = 'page-break-before:always';
            }
            if (!empty($styles[$index]['after'])) {
                $declarations[] = 'page-break-after:always';
            }
            $style = trim($style);
            $style = ($style !== '' ? rtrim($style, ';').';' : '').implode(';', $declarations);
            $attributes .= ' style="'.htmlspecialchars($style, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"';

            return '<p'.$attributes.'>';
        }, $html) ?? $html;
    }

    private function normalizeDocxParagraphText(string $text): string
    {
        $text = str_replace(["\r", "\n", "\t", "\u{00A0}"], ' ', $text);
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * Preserve the document's first section page size and margins when converting to PDF.
     */
    private function docxPageLayout(string $docxPath): array
    {
        $layout = [
            'width' => 595.28,
            'height' => 841.89,
            'top' => 62.36,
            'right' => 51.02,
            'bottom' => 62.36,
            'left' => 51.02,
        ];
        $archive = new \ZipArchive();
        if ($archive->open($docxPath) !== true) {
            return $layout;
        }
        try {
            $xmlBytes = $archive->getFromName('word/document.xml');
        } finally {
            $archive->close();
        }
        if (!is_string($xmlBytes) || $xmlBytes === '') {
            return $layout;
        }

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xmlBytes, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return $layout;
        }
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $section = $xpath->query('//w:sectPr')->item(0);
        if (!$section instanceof \DOMElement) {
            return $layout;
        }

        $pageSize = $xpath->query('./w:pgSz', $section)->item(0);
        if ($pageSize instanceof \DOMElement) {
            $width = (int) $pageSize->getAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'w');
            $height = (int) $pageSize->getAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'h');
            if ($width >= 4000 && $width <= 40000 && $height >= 4000 && $height <= 40000) {
                $layout['width'] = $width / 20;
                $layout['height'] = $height / 20;
            }
        }

        $margins = $xpath->query('./w:pgMar', $section)->item(0);
        if ($margins instanceof \DOMElement) {
            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                $twips = (int) $margins->getAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', $side);
                if ($twips >= 0 && $twips <= 7200) {
                    $layout[$side] = $twips / 20;
                }
            }
        }

        return $layout;
    }

    /**
     * Reject malformed or oversized DOCX archives before passing them to PHPWord.
     */
    private function assertSafeDocxArchive(string $path): void
    {
        abort_unless(class_exists(\ZipArchive::class), 503, 'پشتیبانی ZIP در سرور فعال نیست.');

        $archive = new \ZipArchive();
        if ($archive->open($path) !== true) {
            abort(422, 'ساختار فایل Word معتبر نیست.');
        }

        try {
            if ($archive->numFiles < 1 || $archive->numFiles > 5000) {
                abort(422, 'تعداد اجزای فایل Word از حد مجاز بیشتر است.');
            }

            $uncompressedBytes = 0;
            $compressedBytes = 0;
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);
                if (!is_array($entry)) {
                    abort(422, 'ساختار فایل Word قابل خواندن نیست.');
                }

                $name = (string) ($entry['name'] ?? '');
                if ($name === '' || str_starts_with($name, '/') || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $name)) {
                    abort(422, 'مسیر داخلی نامعتبر در فایل Word شناسایی شد.');
                }

                $uncompressedBytes += (int) ($entry['size'] ?? 0);
                $compressedBytes += (int) ($entry['comp_size'] ?? 0);
                if ($uncompressedBytes > 100 * 1024 * 1024) {
                    abort(422, 'حجم بازشده فایل Word از حد مجاز بیشتر است.');
                }
            }

            if ($compressedBytes > 0 && $uncompressedBytes > max(20 * 1024 * 1024, $compressedBytes * 200)) {
                abort(422, 'نسبت فشرده‌سازی فایل Word غیرعادی است.');
            }

            if ($archive->locateName('[Content_Types].xml') === false || $archive->locateName('word/document.xml') === false) {
                abort(422, 'فایل بارگذاری‌شده یک سند DOCX معتبر نیست.');
            }

            for ($index = 0; $index < $archive->numFiles; $index++) {
                $entry = $archive->statIndex($index);
                $name = (string) ($entry['name'] ?? '');
                if (!str_ends_with(strtolower($name), '.rels')) {
                    continue;
                }

                $relationships = $archive->getFromIndex($index);
                if (!is_string($relationships)) {
                    continue;
                }
                if (strlen($relationships) > 2 * 1024 * 1024) {
                    abort(422, 'اندازه پیوندهای داخلی فایل Word از حد مجاز بیشتر است.');
                }

                $xml = new \DOMDocument();
                $previous = libxml_use_internal_errors(true);
                $loaded = $xml->loadXML($relationships, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                if (!$loaded) {
                    abort(422, 'پیوندهای داخلی فایل Word معتبر نیستند.');
                }

                $xpath = new \DOMXPath($xml);
                if ($xpath->query('//*[local-name()="Relationship" and translate(normalize-space(@TargetMode), "EXTERNAL", "external")="external"]')->length > 0) {
                    abort(422, 'پیوند خارجی در فایل Word مجاز نیست.');
                }
            }
        } finally {
            $archive->close();
        }
    }

    /**
     * Keep document structure while dropping active content, remote resources and event attributes.
     */
    private function sanitizeDocxStyle(string $style): string
    {
        $allowed = ['color','background-color','font-family','font-size','font-weight','font-style','text-decoration','text-align','vertical-align','width','height','margin-left','margin-right','margin-top','margin-bottom','padding','border','border-collapse','page-break-before','page-break-after','line-height','direction'];
        $safe = [];
        foreach (explode(';', $style) as $declaration) {
            if (!str_contains($declaration, ':')) {
                continue;
            }
            [$property, $value] = array_map('trim', explode(':', $declaration, 2));
            $property = strtolower($property);
            if (!in_array($property, $allowed, true) || $value === '' || preg_match('/url\\s*\\(|expression|javascript|@import/i', $value)) {
                continue;
            }
            if (!preg_match('/^[#(),.%\\w\\s\\-]+$/u', $value)) {
                continue;
            }
            $safe[] = $property.':'.$value;
        }

        return implode(';', $safe);
    }

    private function sanitizeDocxHtml(string $html): string
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML('<?xml encoding="UTF-8"><div id="farast-docx-root">'.$html.'</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $allowed = ['div','p','span','table','thead','tbody','tfoot','tr','td','th','ul','ol','li','br','strong','b','em','i','u','h1','h2','h3','h4','h5','h6','blockquote','img'];
        $xpath = new \DOMXPath($dom);
        $root = $xpath->query('//*[@id="farast-docx-root"]')->item(0);
        if (!$root) {
            return '';
        }

        // Keep embedded image work bounded independently of the DOCX ZIP size.
        $embeddedImageBytes = 0;
        $embeddedImageCount = 0;
        $walk = function (\DOMNode $node) use (&$walk, $allowed, &$embeddedImageBytes, &$embeddedImageCount): void {
            for ($child = $node->firstChild; $child; ) {
                $next = $child->nextSibling;
                if ($child instanceof \DOMElement) {
                    $tag = strtolower($child->tagName);
                    if (!in_array($tag, $allowed, true)) {
                        if (in_array($tag, ['script','style','iframe','object','embed','link','meta','form'], true)) {
                            $node->removeChild($child);
                        } else {
                            while ($child->firstChild) {
                                $node->insertBefore($child->firstChild, $child);
                            }
                            $node->removeChild($child);
                        }
                    } else {
                        $keep = [];
                        if (in_array($tag, ['td','th'], true)) {
                            $keep = ['colspan','rowspan','style'];
                        } elseif ($tag === 'img') {
                            $keep = ['src','alt','width','height'];
                        } else {
                            $keep = ['style'];
                        }
                        foreach (iterator_to_array($child->attributes) as $attribute) {
                            $name = strtolower($attribute->name);
                            $value = $attribute->value;
                            $safeImage = false;
                            if ($name === 'src' && strlen($value) <= 6 * 1024 * 1024
                                && preg_match('#^data:image/(?:png|jpe?g|gif|webp);base64,([A-Za-z0-9+/=]+)$#i', $value, $imageMatch) === 1) {
                                $imageBytes = (int) floor(strlen($imageMatch[1]) * 3 / 4);
                                $safeImage = $imageBytes <= 4 * 1024 * 1024
                                    && $embeddedImageCount < 32
                                    && ($embeddedImageBytes + $imageBytes) <= 16 * 1024 * 1024;
                                if ($safeImage) {
                                    $embeddedImageCount++;
                                    $embeddedImageBytes += $imageBytes;
                                }
                            }
                            if (!in_array($name, $keep, true) || ($name === 'src' && !$safeImage)) {
                                $child->removeAttribute($attribute->name);
                            } elseif ($name === 'style') {
                                $child->setAttribute('style', $this->sanitizeDocxStyle($value));
                            }
                        }
                        $walk($child);
                    }
                }
                $child = $next;
            }
        };
        $walk($root);

        $result = '';
        foreach ($root->childNodes as $child) {
            $result .= $dom->saveHTML($child);
        }

        return $result;
    }

}
