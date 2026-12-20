<?php

namespace App\Http\Controllers;

use App\Models\StoreCategory;
use App\Models\StoreCourse;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Models\StorageManagedFile;
use App\Models\StoreProductIngestion;
use App\Models\StoreProductIntakeSession;
use App\Jobs\ProcessProductDocument;
use App\Jobs\ReviewProductIntakeFile;
use App\Jobs\ReviewProductForPublication;
use App\Models\StoreProductImage;
use App\Models\StoreProductPreview;
use App\Models\StoreTag;
use App\Services\ProductSupervisorSnapshotBuilder;
use App\Services\ProductSupervisorClient;
use App\Services\ProductRelatedProductsService;
use App\Services\StoreProductMarketingDetailsService;
use App\Services\StoreProductIntakeService;
use App\Services\AuthorizationService;
use App\Services\UploadSecurityService;
use App\Services\Storage\StorageManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminStoreController extends Controller
{
    public function index(Request $request)
    {
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 120);
        $type = in_array($request->query('type'), ['digital_file', 'course'], true) ? $request->query('type') : '';
        $status = in_array($request->query('status'), ['draft', 'published', 'archived'], true) ? $request->query('status') : '';
        $categoryId = filter_var($request->query('category_id'), FILTER_VALIDATE_INT) ?: null;
        $sort = in_array($request->query('sort'), ['newest', 'oldest', 'title_asc', 'price_asc', 'price_desc', 'updated'], true)
            ? $request->query('sort')
            : 'newest';

        $productsQuery = StoreProduct::query()
            ->with(['category', 'files', 'images', 'tags'])
            ->when($q !== '', fn ($query) => $query->where(function ($inner) use ($q) {
                $inner->where('title', 'like', '%'.$q.'%')
                    ->orWhere('sku', 'like', '%'.$q.'%')
                    ->orWhereHas('tags', fn ($tagQuery) => $tagQuery->where('name', 'like', '%'.$q.'%'));
            }))
            ->when($type !== '', fn ($query) => $query->where('type', $type))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($categoryId, fn ($query) => $query->where('category_id', $categoryId));

        match ($sort) {
            'oldest' => $productsQuery->orderBy('id'),
            'title_asc' => $productsQuery->orderBy('title')->orderByDesc('id'),
            'price_asc' => $productsQuery->orderBy('price_rials')->orderByDesc('id'),
            'price_desc' => $productsQuery->orderByDesc('price_rials')->orderByDesc('id'),
            'updated' => $productsQuery->orderByDesc('updated_at')->orderByDesc('id'),
            default => $productsQuery->orderByDesc('id'),
        };

        $products = $productsQuery->paginate(30)->withQueryString();
        $categories = StoreCategory::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'is_active']);
        $stats = [
            'total' => StoreProduct::count(),
            'published' => StoreProduct::where('status', 'published')->count(),
            'drafts' => StoreProduct::where('status', 'draft')->count(),
            'archived' => StoreProduct::where('status', 'archived')->count(),
            'courses' => StoreProduct::where('type', 'course')->count(),
            'files' => StoreProduct::where('type', 'digital_file')->count(),
        ];

        $processingStats = array_fill_keys(['pending', 'processing', 'completed', 'extracted', 'failed', 'awaiting_provider', 'awaiting_security_scan', 'stale'], 0);
        foreach (DB::table('store_product_documents')
            ->select('processing_status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('processing_status')
            ->get() as $row) {
            if (array_key_exists($row->processing_status, $processingStats)) {
                $processingStats[$row->processing_status] = (int) $row->aggregate;
            }
        }

        $ingestionStats = array_fill_keys(['inspected', 'uploaded', 'expired'], 0);
        foreach (DB::table('store_product_ingestions')
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->get() as $row) {
            if (array_key_exists($row->status, $ingestionStats)) {
                $ingestionStats[$row->status] = (int) $row->aggregate;
            }
        }

        $queueStats = [
            'pending' => \Illuminate\Support\Facades\Schema::hasTable('jobs')
                ? DB::table('jobs')->where('queue', 'documents')->count()
                : null,
            'failed' => \Illuminate\Support\Facades\Schema::hasTable('failed_jobs')
                ? DB::table('failed_jobs')->where('queue', 'documents')->count()
                : null,
        ];

        $stalePendingBefore = now()->subMinutes(30);
        $staleProcessingBefore = now()->subMinutes(15);
        $attentionQuery = \App\Models\StoreProductDocument::query()
            ->with(['product:id,title,slug', 'file:id,product_id,size_bytes,scan_status'])
            ->where(function ($query) use ($stalePendingBefore, $staleProcessingBefore) {
                $query->whereIn('processing_status', ['failed', 'stale', 'awaiting_provider', 'awaiting_security_scan'])
                    ->orWhere(fn ($pending) => $pending->where('processing_status', 'pending')->where('updated_at', '<', $stalePendingBefore))
                    ->orWhere(fn ($processing) => $processing->where('processing_status', 'processing')->where('updated_at', '<', $staleProcessingBefore));
            });
        $attentionCount = (clone $attentionQuery)->count();
        $attentionDocuments = $attentionQuery->orderByDesc('updated_at')->limit(8)->get();
        $supervisorConfigured = app(\App\Services\ProductSupervisorClient::class)->configured();

        return view('admin.store.index', compact(
            'products', 'categories', 'q', 'type', 'status', 'categoryId', 'sort', 'stats',
            'processingStats', 'ingestionStats', 'queueStats', 'attentionCount', 'attentionDocuments',
            'supervisorConfigured'
        ));
    }

    public function bulkArchive(Request $request)
    {
        $data = $request->validate([
            'product_ids' => 'required|array|min:1|max:50',
            'product_ids.*' => 'required|integer|distinct|exists:store_products,id',
        ]);

        $archivedCount = DB::transaction(function () use ($data): int {
            $products = StoreProduct::query()
                ->whereIn('id', $data['product_ids'])
                ->lockForUpdate()
                ->get();

            $count = 0;
            foreach ($products as $product) {
                if ($product->status === 'archived') {
                    continue;
                }

                $product->update(['status' => 'archived', 'published_at' => null]);
                $this->audit('store.product.archived', $product, [
                    'reason' => 'bulk_admin_action',
                    'had_orders' => $product->orderItems()->exists(),
                    'had_entitlements' => $product->libraryItems()->exists(),
                ]);
                $count++;
            }

            return $count;
        }, 3);

        return redirect()->route('admin.store.index')
            ->with('status', $archivedCount.' محصول با موفقیت به بایگانی منتقل شد.');
    }

    public function create()
    {
        $categories = StoreCategory::query()->where('is_active', true)->orderBy('sort_order')->get();
        $tags = StoreTag::query()->orderBy('name')->get();
        $relatedProducts = collect();
        $product = new StoreProduct([
            'status' => 'draft',
            'price_rials' => 0,
            'preview_pages' => 3,
            'type' => 'digital_file',
        ]);

        // Start with the actual product editor. The private intake session is
        // created only after step 1 is validated; file selection happens in step 4.
        return view('admin.store.form', [
            'product' => $product,
            'categories' => $categories,
            'tags' => $tags,
            'relatedProducts' => $relatedProducts,
            'intakeMode' => true,
            'intakeSession' => null,
        ]);
    }

    public function intakeDetails(Request $request, StoreProductIntakeSession $session, StoreProductIntakeService $intake)
    {
        $intake->assertOwnedAndActive($session, $request->user());
        $progress = $intake->progress($session);
        abort_unless(
            $session->status === 'files_reviewed'
                && $progress['file_count'] > 0
                && $progress['uploaded_count'] === $progress['file_count']
                && $progress['review_completed_count'] === $progress['file_count'],
            409,
            'ابتدا همه فایل‌ها را بارگذاری کنید و تا پایان بررسی ناظر منتظر بمانید.'
        );

        $ingestions = $session->ingestions()
            ->where('status', 'uploaded')
            ->where('supervisor_status', 'completed')
            ->get();
        abort_unless($session->product_type !== 'digital_file' || $ingestions->where('is_primary', true)->count() === 1, 409, 'برای محصول فایل‌محور باید دقیقاً یک فایل اصلی مشخص شده باشد.');

        $categories = StoreCategory::where('is_active', true)->orderBy('sort_order')->get();
        $tags = StoreTag::query()->orderBy('name')->get();
        $relatedProducts = collect();
        $product = new StoreProduct([
            'status' => 'draft',
            'price_rials' => 0,
            'preview_pages' => 3,
            'type' => $session->product_type,
        ]);

        return view('admin.store.form', [
            'product' => $product,
            'categories' => $categories,
            'tags' => $tags,
            'relatedProducts' => $relatedProducts,
            'intakeMode' => true,
            'intakeSession' => $session,
        ]);
    }

    public function store(Request $request)
    {
        // Keep the established direct-create route as a compatible entry point.
        // File-first intake is the preferred guided workflow, not a breaking
        // replacement for existing admin screens or integrations.
        $data = $this->validated($request);
        $data['sku'] = filled($data['sku'] ?? null) ? $data['sku'] : $this->uniqueSku();
        $data['slug'] = $this->uniqueSlug($data['title'], $data['slug'] ?? null);
        $data['download_policy'] = $data['download_policy'] ?? 'signed';
        $data['status'] = 'draft';
        $data['published_at'] = null;
        $tagIds = $data['tag_ids'] ?? [];
        unset($data['tag_ids'], $data['related_product_ids'], $data['seo_focus_keyword'], $data['seo_secondary_keywords'], $data['ai_content_source_fingerprints'], $data['ai_content_signature'], $data['ai_content_request_id'], $data['ai_content_model'], $data['ai_content_field_evidence']);
        $product = DB::transaction(function () use ($data, $tagIds) {
            $product = StoreProduct::create($data);
            if ($product->type === 'course') {
                StoreCourse::firstOrCreate(['product_id' => $product->id]);
            }
            $product->tags()->sync($tagIds);
            $product->related()->sync(app(ProductRelatedProductsService::class)->recommend($product)->pluck('id')->all());
            $this->audit('store.product.created', $product, ['type' => $product->type, 'sku' => $product->sku]);

            return $product;
        });

        if ($product->type === 'course') {
            return redirect()->route('admin.store.course.edit', $product)->with('status', 'محصول دوره ایجاد شد؛ اکنون ساختار آموزشی آن را تکمیل کنید.');
        }

        return redirect()->to(route('admin.store.edit', $product).'#product-files')->with('status', 'پیش‌نویس ایجاد شد؛ اکنون فایل اصلی را در بخش بارگذاری امن انتخاب کنید.');
    }

    public function submitIntake(Request $request, StoreProductIntakeSession $session, StoreProductIntakeService $intake, StorageManager $storage)
    {
        $intake->assertOwnedAndActive($session, $request->user());
        abort_unless($session->status === 'files_reviewed', 409, 'بازبینی همه فایل‌ها باید پیش از ثبت مشخصات محصول تکمیل شود.');

        $data = $this->validated($request);
        $marketingDetails = $request->validate([
            'faqs' => 'sometimes|array|max:30',
            'audiences' => 'sometimes|array|max:20',
        ]);
        $faqs = $marketingDetails['faqs'] ?? [];
        $audiences = $marketingDetails['audiences'] ?? [];
        abort_unless($data['type'] === $session->product_type, 422, 'نوع محصول با نوع انتخاب‌شده در ابتدای فرایند مطابقت ندارد.');
        $data['sku'] = filled($data['sku'] ?? null) ? $data['sku'] : $this->uniqueSku();
        $data['slug'] = $this->uniqueSlug($data['title'], $data['slug'] ?? null);
        $data['status'] = 'draft';
        $data['published_at'] = null;

        $tagIds = $data['tag_ids'] ?? [];
        unset(
            $data['tag_ids'],
            $data['related_product_ids'],
            $data['seo_focus_keyword'],
            $data['seo_secondary_keywords'],
            $data['ai_content_source_fingerprints'],
            $data['ai_content_signature'],
            $data['ai_content_request_id'],
            $data['ai_content_model'],
            $data['ai_content_field_evidence']
        );

        $ingestions = $session->ingestions()
            ->where('status', 'uploaded')
            ->where('supervisor_status', 'completed')
            ->orderBy('created_at')
            ->get();
        abort_unless($ingestions->isNotEmpty(), 409, 'هیچ فایل بررسی‌شده‌ای برای اتصال به محصول وجود ندارد.');
        abort_unless(
            $session->product_type !== 'digital_file' || $ingestions->where('is_primary', true)->count() === 1,
            409,
            'برای محصول فایل‌محور باید دقیقاً یک فایل اصلی مشخص شده باشد.'
        );

        $documentIds = [];
        try {
            $product = DB::transaction(function () use ($request, $session, $data, $tagIds, $faqs, $audiences, $storage, &$documentIds) {
                $lockedSession = StoreProductIntakeSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
                abort_unless(
                    $lockedSession->status === 'files_reviewed'
                        && $lockedSession->product_id === null
                        && $lockedSession->expires_at !== null
                        && $lockedSession->expires_at->isFuture(),
                    409,
                    'این فرایند قبلاً ثبت، تغییر یا منقضی شده است.'
                );

                // Re-read and lock the authoritative file set inside the same
                // transaction. The pre-transaction collection is only a UI
                // precheck and must never authorize a stale attachment.
                $lockedIngestions = StoreProductIngestion::query()
                    ->where('intake_session_id', $lockedSession->id)
                    ->whereNull('product_id')
                    ->where('status', 'uploaded')
                    ->where('supervisor_status', 'completed')
                    ->where('expires_at', '>', now())
                    ->orderBy('created_at')
                    ->lockForUpdate()
                    ->get();

                abort_unless($lockedIngestions->isNotEmpty(), 409, 'هیچ فایل بررسی‌شده و معتبری برای اتصال به محصول باقی نمانده است.');
                abort_unless(
                    $lockedSession->product_type !== 'digital_file' || $lockedIngestions->where('is_primary', true)->count() === 1,
                    409,
                    'برای محصول فایل‌محور باید دقیقاً یک فایل اصلی معتبر باقی مانده باشد.'
                );

                $product = StoreProduct::create($data);
                if ($product->type === 'course') {
                    StoreCourse::firstOrCreate(['product_id' => $product->id]);
                }
                // Marketing details are part of the same product-intake unit of work.
                // A validation or persistence failure rolls back the product and file bindings too.
                if ($product->type === 'digital_file') {
                    app(StoreProductMarketingDetailsService::class)->save($product, $faqs, $audiences);
                }
                $product->tags()->sync($tagIds);
                $product->related()->sync(app(ProductRelatedProductsService::class)->recommend($product)->pluck('id')->all());

                $metadata = (array) ($product->metadata ?? []);
                $supervisor = (array) ($metadata['ai_supervisor'] ?? []);
                $metadata['ai_supervisor'] = array_replace([
                    'enabled' => true,
                    'mode' => 'review_gate',
                    'checks' => [
                        'content' => true,
                        'pricing' => true,
                        'seo' => true,
                        'media' => true,
                        'policy' => true,
                        'course' => true,
                    ],
                ], $supervisor, ['enabled' => true, 'mode' => 'review_gate']);
                $metadata['publication_workflow'] = [
                    'status' => 'queued',
                    'submitted_by' => (int) $request->user()->id,
                    'submitted_at' => now()->toISOString(),
                    'source_intake_session_id' => (string) $lockedSession->id,
                    'automated_publication' => false,
                ];
                $product->update(['metadata' => $metadata]);

                foreach ($lockedIngestions as $ingestion) {
                    $disk = (string) ($ingestion->storage_disk ?: '');
                    $path = (string) ($ingestion->storage_path ?: '');
                    abort_if($disk === '' || $path === '' || ! $ingestion->managed_file_id, 409, 'مرجع فایل مدیریت‌شده ناقص است.');
                    abort_unless($storage->exists($disk, $path), 409, 'یکی از فایل‌های مدیریت‌شده دیگر در دسترس نیست.');

                    $purpose = $product->type === 'course' ? 'course_resource' : 'product_download';
                    $antivirusClean = $ingestion->antivirus_status === 'clean';
                    $riskLevel = (string) data_get($ingestion->inspection_json, 'risk_level', 'low');
                    $scanStatus = $antivirusClean && $riskLevel !== 'warning'
                        ? 'clean'
                        : ($riskLevel === 'warning' ? 'warning' : 'structural');
                    $file = StoreProductFile::create([
                        'product_id' => $product->id,
                        'course_lesson_id' => null,
                        'purpose' => $purpose,
                        'version' => $product->version,
                        'disk' => $disk,
                        'path' => $path,
                        'original_name' => $ingestion->original_name,
                        'mime' => $ingestion->mime,
                        'size_bytes' => $ingestion->size_bytes,
                        'sha256' => $ingestion->sha256,
                        'is_primary' => $product->type === 'digital_file' && $ingestion->is_primary,
                        'is_active' => true,
                        'scan_status' => $scanStatus,
                        'scan_engine' => $scanStatus === 'clean'
                            ? ($ingestion->antivirus_engine ?: 'clamav')
                            : 'farast_static_v1',
                        'scanned_at' => $ingestion->antivirus_scanned_at ?: now(),
                    ]);

                    $storage->bindReference((int) $ingestion->managed_file_id, StoreProductFile::class, (int) $file->id, (int) $product->id);

                    $processingStatus = $scanStatus !== 'clean'
                        ? 'awaiting_security_scan'
                        : ((int) $file->size_bytes <= 25 * 1024 * 1024 ? 'pending' : 'awaiting_provider');
                    $documentIds[] = [
                        'id' => DB::table('store_product_documents')->insertGetId([
                            'product_id' => $product->id,
                            'product_file_id' => $file->id,
                            'source_sha256' => $file->sha256,
                            'processing_status' => $processingStatus,
                            'detected_type' => data_get($ingestion->inspection_json, 'detected_type'),
                            'page_count' => data_get($ingestion->inspection_json, 'page_count'),
                            'character_count' => 0,
                            'word_count' => 0,
                            'failure_code' => $processingStatus === 'awaiting_security_scan' ? 'antivirus_scan_required' : ($processingStatus === 'awaiting_provider' ? 'ai_processing_size_limit' : null),
                            'structure_json' => json_encode(['preflight' => $ingestion->inspection_json, 'intake_session_id' => $lockedSession->id], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]),
                        'size_bytes' => (int) $file->size_bytes,
                        'processing_status' => $processingStatus,
                    ];

                    $ingestion->update([
                        'product_id' => $product->id,
                        'status' => 'attached',
                    ]);
                }

                $lockedSession->update([
                    'product_id' => $product->id,
                    'status' => 'submitted',
                    'submitted_at' => now(),
                ]);

                $this->audit('store.product.created_from_intake', $product, [
                    'type' => $product->type,
                    'intake_session_id' => $lockedSession->id,
                    'file_count' => $lockedIngestions->count(),
                    'faq_count' => $product->type === 'digital_file' ? count($faqs) : 0,
                    'audience_count' => $product->type === 'digital_file' ? count($audiences) : 0,
                ]);

                return $product;
            }, 3);
        } catch (Throwable $exception) {
            // The database transaction rolls back product/file references, but the
            // intake session and its managed objects must remain retryable.
            Log::warning('Product intake submission failed; staged managed files were preserved', [
                'intake_session_id' => $session->id,
                'user_id' => $request->user()->id,
                'exception' => class_basename($exception),
            ]);
            throw $exception;
        }

        foreach ($documentIds as $document) {
            if ($document['processing_status'] === 'pending') {
                ProcessProductDocument::dispatch((int) $document['id']);
            }
        }

        try {
            ReviewProductForPublication::dispatch((int) $product->id);
        } catch (Throwable $exception) {
            $metadata = (array) ($product->fresh()->metadata ?? []);
            $workflow = (array) data_get($metadata, 'publication_workflow', []);
            $workflow['status'] = 'awaiting_supervisor';
            $workflow['last_error_code'] = 'supervisor_dispatch_failed';
            $metadata['publication_workflow'] = $workflow;
            $product->update(['metadata' => $metadata]);
            Log::warning('Product publication supervisor could not be dispatched', [
                'product_id' => $product->id,
                'exception' => class_basename($exception),
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'created' => true,
                'product_id' => $product->id,
                'product_type' => $product->type,
                'edit_url' => route('admin.store.edit', $product),
                'course_url' => $product->type === 'course' ? route('admin.store.course.edit', $product) : null,
            ], 201);
        }

        return $product->type === 'course'
            ? redirect()->route('admin.store.course.edit', $product)->with('status', 'دوره و منابع اولیه ثبت شدند؛ اکنون فصل‌ها و جلسات را تکمیل کنید. محصول تا پایان بررسی نهایی در صف انتشار خصوصی می‌ماند.')
            : redirect()->to(route('admin.store.edit', $product).'#product-files')->with('status', 'محصول و فایل‌های بررسی‌شده ثبت شدند؛ انتشار فقط پس از بررسی ناظر و مجوز لازم انجام می‌شود.');
    }

    public function approveManualPublication(
        Request $request,
        StoreProduct $product,
        AuthorizationService $authorization,
        \App\Services\ProductPublicationReadiness $readiness,
        ProductSupervisorSnapshotBuilder $snapshotBuilder
    ) {
        abort_unless($request->user()?->isAdmin(), 403, 'تأیید نهایی انتشار فقط در اختیار مدیر اصلی است.');
        abort_unless($authorization->allows($request->user(), 'store.products.publish'), 403, 'مجوز انتشار محصول را ندارید.');
        $data = $request->validate([
            'reason' => 'required|string|min:10|max:1000',
        ]);

        $staleReview = false;
        DB::transaction(function () use ($request, $product, $readiness, $snapshotBuilder, $data, &$staleReview) {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            // Lock the reviewed inputs in the same transaction before rebuilding
            // the supervisor snapshot. This closes the stale-review approval gap.
            if ($lockedProduct->type === 'course') {
                $course = $lockedProduct->course()->lockForUpdate()->first();
                if ($course) {
                    $sectionIds = \App\Models\StoreCourseSection::query()
                        ->where('course_id', $course->id)
                        ->lockForUpdate()
                        ->pluck('id')
                        ->all();
                    if ($sectionIds) {
                        \App\Models\StoreCourseLesson::query()
                            ->whereIn('section_id', $sectionIds)
                            ->lockForUpdate()
                            ->get(['id']);
                    }
                }
            }
            StoreProductFile::query()->where('product_id', $lockedProduct->id)->lockForUpdate()->get(['id']);
            \App\Models\StoreProductDocument::query()->where('product_id', $lockedProduct->id)->lockForUpdate()->get(['id']);
            $lockedProduct->images()->lockForUpdate()->get(['id']);
            $lockedProduct->previews()->lockForUpdate()->get(['id']);
            $lockedProduct->faqs()->lockForUpdate()->get(['id']);
            $lockedProduct->audiences()->lockForUpdate()->get(['id']);

            $metadata = (array) ($lockedProduct->metadata ?? []);
            $workflow = (array) data_get($metadata, 'publication_workflow', []);
            abort_unless(
                in_array($workflow['status'] ?? null, ['awaiting_admin_approval', 'awaiting_manual_approval'], true),
                409,
                'این محصول در صف تأیید دستی قرار ندارد.'
            );

            $review = data_get($metadata, 'ai_supervisor.last_review');
            abort_unless(is_array($review) && filled($review['review_id'] ?? null), 409, 'گزارش ناظر برای تأیید دستی موجود نیست.');
            $supervisorSettings = (array) data_get($metadata, 'ai_supervisor', []);
            $supervisorSettings['enabled'] = true;
            $supervisorSettings['mode'] = 'review_gate';
            $defaultChecks = [
                'content' => true,
                'pricing' => true,
                'seo' => true,
                'media' => true,
                'policy' => true,
                'course' => true,
            ];
            $configuredChecks = (array) ($supervisorSettings['checks'] ?? []);
            $supervisorSettings['checks'] = $configuredChecks === [] ? $defaultChecks : $configuredChecks;

            $currentSnapshot = $snapshotBuilder->buildReviewSnapshot($lockedProduct, $supervisorSettings);
            abort_unless(($currentSnapshot['checks'] ?? []) !== [], 409, 'برای تأیید انتشار باید دست‌کم یک حوزه بازبینی فعال باشد.');
            $currentSnapshotHash = $snapshotBuilder->fingerprint($currentSnapshot);
            if (! filled($review['snapshot_hash'] ?? null)
                || ! hash_equals((string) $review['snapshot_hash'], $currentSnapshotHash)) {
                $workflow['status'] = 'stale';
                $workflow['last_error_code'] = 'manual_approval_rejected_stale_supervisor_snapshot';
                $workflow['stale_at'] = now()->toISOString();
                $workflow['publication_authorized'] = false;
                $workflow['automated_publication'] = false;
                $metadata['publication_workflow'] = $workflow;
                $lockedProduct->metadata = $metadata;
                $lockedProduct->save();
                $staleReview = true;

                $this->audit('store.product.manual_publication_rejected_stale_review', $lockedProduct, [
                    'review_id' => (string) ($review['review_id'] ?? ''),
                    'reason' => 'supervisor_snapshot_changed_before_manual_approval',
                ]);

                return;
            }

            $primaryScanStatus = $lockedProduct->files()
                ->where('purpose', 'product_download')
                ->where('is_active', true)
                ->where('is_primary', true)
                ->value('scan_status');
            $structuralOnlyOverride = $primaryScanStatus === 'structural';
            $blockers = $readiness->publicationBlockers($lockedProduct, true);
            abort_if($blockers !== [], 409, 'ابتدا موانع فنی انتشار را برطرف کنید: '.implode(' ', $blockers));

            $lockedProduct->status = 'published';
            $lockedProduct->published_at = now();
            $workflow['status'] = 'published_by_manager';
            $workflow['manual_approved_by'] = (int) $request->user()->id;
            $workflow['manual_approved_at'] = now()->toISOString();
            $workflow['manual_approval_reason'] = trim($data['reason']);
            $workflow['publication_authorized'] = true;
            $workflow['automated_publication'] = false;
            $workflow['manual_structural_scan_override'] = $structuralOnlyOverride;
            $workflow['manual_structural_scan_override_available'] = false;
            $workflow['published_at'] = now()->toISOString();
            $workflow['last_error_code'] = null;
            $metadata['publication_workflow'] = $workflow;
            $lockedProduct->metadata = $metadata;
            $lockedProduct->save();

            $this->audit('store.product.manual_publication_approved', $lockedProduct, [
                'ai_verdict' => (string) ($workflow['ai_verdict'] ?? data_get($review, 'verdict', 'unknown')),
                'reason' => trim($data['reason']),
                'manual_approved_by' => (int) $request->user()->id,
                'structural_only_scan_override' => $structuralOnlyOverride,
                'review_id' => (string) $review['review_id'],
                'snapshot_hash' => (string) $review['snapshot_hash'],
            ]);
        }, 3);

        if ($staleReview) {
            return back()->withErrors([
                'status' => 'گزارش ناظر با وضعیت فعلی محصول منطبق نیست؛ محصول به وضعیت بازبینی مجدد منتقل شد و تأیید دستی انجام نشد.',
            ]);
        }

        return redirect()->route('admin.store.edit', $product)->with('status', 'تأیید دستی ثبت شد و محصول منتشر گردید.');
    }

    public function edit(StoreProduct $product, ProductSupervisorSnapshotBuilder $snapshotBuilder, \App\Services\ProductPublicationReadiness $publicationReadiness, \App\Services\ProductContentGenerationService $contentGenerator)
    {
        $product->load(['files.document', 'previews', 'images', 'category', 'course.sections.lessons', 'tags', 'related']);
        $categories = StoreCategory::orderBy('sort_order')->get();
        $tags = StoreTag::query()->orderBy('name')->get();
        $relatedProducts = app(ProductRelatedProductsService::class)->recommend($product);
        $aiContentReadiness = $contentGenerator->readiness($product);

        $hasSafePrimaryFile = $product->files->contains(fn ($file) => $file->purpose === 'product_download'
            && $file->is_active && $file->is_primary && $file->scan_status === 'clean');
        $hasReadyReaderDocument = ($product->download_policy ?? 'signed') === 'reader_only'
            && $publicationReadiness->hasReadyPrimaryReader($product);
        $contentReady = $product->type === 'course'
            ? ($product->course?->sections()->whereHas('lessons', fn ($query) => $query->publishable())->exists() ?? false)
            : ($hasSafePrimaryFile && (($product->download_policy ?? 'signed') !== 'reader_only' || $hasReadyReaderDocument));

        $supervisorSettings = (array) data_get($product->metadata, 'ai_supervisor', []);
        $supervisorEnabled = (bool) data_get($supervisorSettings, 'enabled', false);
        $storedSupervisorReview = data_get($supervisorSettings, 'last_review');
        $supervisorReviewFresh = false;
        if (is_array($storedSupervisorReview) && filled($storedSupervisorReview['snapshot_hash'] ?? null)) {
            $currentSnapshot = $snapshotBuilder->buildReviewSnapshot($product, $supervisorSettings);
            $supervisorReviewFresh = hash_equals(
                (string) $storedSupervisorReview['snapshot_hash'],
                $snapshotBuilder->fingerprint($currentSnapshot)
            );
        }
        $readiness = [
            ['label' => 'مشخصات و دسته‌بندی', 'ready' => filled($product->title) && filled($product->sku) && $product->category !== null && (bool) $product->category?->is_active, 'required' => true],
            ['label' => 'قیمت‌گذاری', 'ready' => $product->price_rials !== null && $product->price_rials >= 0 && ($product->compare_at_price_rials === null || $product->compare_at_price_rials > $product->price_rials), 'required' => true],
            ['label' => 'معرفی محصول', 'ready' => filled($product->short_description) || filled($product->description), 'required' => false],
            ['label' => 'تصویر کاور', 'ready' => filled($product->cover_path), 'required' => false],
            ['label' => $product->type === 'course' ? 'حداقل یک جلسه معتبر و منتشرشده' : (($product->download_policy ?? 'signed') === 'reader_only' ? 'فایل اصلی سالم و محتوای کامل خوانشگر' : 'فایل اصلی سالم و فعال'), 'ready' => $contentReady, 'required' => true],
            ['label' => 'اطلاعات سئو', 'ready' => filled($product->seo_title) && filled($product->seo_description), 'required' => false],
            ['label' => 'سیاست ناظر هوشمند', 'ready' => ! $supervisorEnabled || filled(data_get($product->metadata, 'ai_supervisor.mode')), 'required' => false],
        ];
        $publicationReady = collect($readiness)->where('required', true)->every(fn ($item) => $item['ready']);
        $canPublishProducts = app(AuthorizationService::class)->allows(request()->user(), 'store.products.publish');

        return view('admin.store.form', compact('product', 'categories', 'tags', 'relatedProducts', 'readiness', 'publicationReady', 'supervisorReviewFresh', 'aiContentReadiness', 'canPublishProducts'));
    }

    public function update(Request $request, StoreProduct $product, ProductSupervisorSnapshotBuilder $snapshotBuilder, \App\Services\ProductPublicationReadiness $publicationReadiness, \App\Services\ProductContentGenerationService $contentGenerator, StoreProductMarketingDetailsService $marketingDetails)
    {
        $provenance = null;
        $submittedFingerprints = null;
        $submittedSignature = null;
        $submittedFieldEvidence = null;
        $fieldEvidence = null;
        if ($request->filled('ai_content_source_fingerprints') || $request->filled('ai_content_signature')) {
            $request->validate([
                'ai_content_source_fingerprints' => 'required|string|max:12000',
                'ai_content_signature' => 'required|string|size:64',
                'ai_content_request_id' => 'nullable|string|max:64',
                'ai_content_model' => 'nullable|string|max:120',
                'ai_content_field_evidence' => 'required|string|max:12000',
            ]);
            $submittedFingerprints = (string) $request->input('ai_content_source_fingerprints');
            $submittedSignature = (string) $request->input('ai_content_signature');
            $submittedFieldEvidence = (string) $request->input('ai_content_field_evidence');
            $provenance = $contentGenerator->assertFreshProvenance($product, $submittedFingerprints, $submittedSignature);
            $fieldEvidence = $contentGenerator->validateFieldEvidence($product, $submittedFieldEvidence);
        }
        $data = $this->validated($request, $product);
        $marketingPayload = $request->validate([
            'faqs_present' => 'sometimes|boolean',
            'audiences_present' => 'sometimes|boolean',
            'faqs' => 'sometimes|array|max:30',
            'audiences' => 'sometimes|array|max:20',
        ]);
        $saveMarketingDetails = $product->type === 'digital_file' && ($request->boolean('faqs_present') || $request->boolean('audiences_present')
            || array_key_exists('faqs', $marketingPayload) || array_key_exists('audiences', $marketingPayload));
        $faqs = $marketingPayload['faqs'] ?? [];
        $audiences = $marketingPayload['audiences'] ?? [];
        $manualPublicationReason = $request->validate([
            'manual_publication_reason' => 'nullable|string|max:1000',
        ])['manual_publication_reason'] ?? null;
        $tagIds = $data['tag_ids'] ?? [];
        $aiTagNames = $request->validate([
            'ai_content_tag_names' => 'nullable|array|max:10',
            'ai_content_tag_names.*' => 'required|string|max:80',
        ])['ai_content_tag_names'] ?? [];
        unset($data['tag_ids'], $data['related_product_ids'], $data['seo_focus_keyword'], $data['seo_secondary_keywords'], $data['ai_content_source_fingerprints'], $data['ai_content_signature'], $data['ai_content_request_id'], $data['ai_content_model'], $data['ai_content_field_evidence']);
        if ($provenance !== null) {
            $metadata = $data['metadata'] ?? $product->metadata ?? [];
            $metadata['ai_content'] = [
                'source_fingerprints' => $provenance,
                'generated_at' => now()->toISOString(),
                'request_id' => (string) $request->input('ai_content_request_id', ''),
                'model' => (string) $request->input('ai_content_model', ''),
                'field_evidence' => $fieldEvidence,
            ];
            $data['metadata'] = $metadata;
        }
        if (! empty($data['slug'])) {
            $data['slug'] = $this->uniqueSlug($data['title'], $data['slug'], $product->id);
        }

        DB::transaction(function () use ($product, $data, $tagIds, $aiTagNames, $snapshotBuilder, $publicationReadiness, $contentGenerator, $marketingDetails, $saveMarketingDetails, $faqs, $audiences, $provenance, $submittedFingerprints, $submittedSignature, $submittedFieldEvidence, $manualPublicationReason) {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($provenance !== null && $lockedProduct->type === 'course') {
                $course = $lockedProduct->course()->lockForUpdate()->first();
                if ($course) {
                    $sectionIds = \App\Models\StoreCourseSection::query()
                        ->where('course_id', $course->id)
                        ->lockForUpdate()
                        ->pluck('id')
                        ->all();
                    if ($sectionIds) {
                        \App\Models\StoreCourseLesson::query()
                            ->whereIn('section_id', $sectionIds)
                            ->lockForUpdate()
                            ->get(['id']);
                    }
                }
            }
            $marketingDetailsChanged = false;
            if ($saveMarketingDetails) {
                $existingFaqs = \App\Models\StoreProductFaq::query()
                    ->where('product_id', $lockedProduct->id)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['question', 'answer', 'sort_order'])
                    ->map(fn ($item) => [
                        'question' => trim((string) $item->question),
                        'answer' => trim((string) $item->answer),
                        'sort_order' => (int) $item->sort_order,
                    ])->all();
                $submittedFaqs = collect($faqs)->map(function ($item, $index): array {
                    if (! is_array($item)) return ['invalid' => get_debug_type($item)];

                    return [
                        'question' => trim((string) ($item['question'] ?? '')),
                        'answer' => trim((string) ($item['answer'] ?? '')),
                        'sort_order' => (int) ($item['sort_order'] ?? $index),
                    ];
                })->values()->all();
                $existingAudiences = \App\Models\StoreProductAudience::query()
                    ->where('product_id', $lockedProduct->id)
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get(['name', 'description', 'sort_order'])
                    ->map(fn ($item) => [
                        'name' => trim((string) $item->name),
                        'description' => filled($item->description) ? trim((string) $item->description) : null,
                        'sort_order' => (int) $item->sort_order,
                    ])->all();
                $submittedAudiences = collect($audiences)->map(function ($item, $index): array {
                    if (! is_array($item)) return ['invalid' => get_debug_type($item)];
                    $description = trim((string) ($item['description'] ?? ''));

                    return [
                        'name' => trim((string) ($item['name'] ?? '')),
                        'description' => $description !== '' ? $description : null,
                        'sort_order' => (int) ($item['sort_order'] ?? $index),
                    ];
                })->values()->all();

                $existingMarketingFingerprint = ProductSupervisorSnapshotBuilder::fingerprintMetadata([
                    'faqs' => $existingFaqs,
                    'audiences' => $existingAudiences,
                ]);
                $submittedMarketingFingerprint = ProductSupervisorSnapshotBuilder::fingerprintMetadata([
                    'faqs' => $submittedFaqs,
                    'audiences' => $submittedAudiences,
                ]);
                $marketingDetailsChanged = ! hash_equals($existingMarketingFingerprint, $submittedMarketingFingerprint);
            }
            if ($provenance !== null) {
                StoreProductFile::query()
                    ->where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->get(['id']);
                \App\Models\StoreProductDocument::query()
                    ->where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->get(['id']);
                $contentGenerator->assertFreshProvenance($lockedProduct, (string) $submittedFingerprints, (string) $submittedSignature);
                $fieldEvidence = $contentGenerator->validateFieldEvidence($lockedProduct, (string) $submittedFieldEvidence);
                $metadataWithEvidence = (array) ($data['metadata'] ?? $lockedProduct->metadata ?? []);
                $metadataWithEvidence['ai_content']['field_evidence'] = $fieldEvidence;
                $data['metadata'] = $metadataWithEvidence;
            }
            foreach ($aiTagNames as $tagName) {
                $tagName = trim((string) $tagName);
                if ($tagName === '') continue;
                $tag = StoreTag::query()->where('name', $tagName)->first();
                if (! $tag) {
                    $base = Str::slug($tagName) ?: 'tag-'.Str::random(6);
                    $slug = $base;
                    $suffix = 1;
                    while (StoreTag::query()->where('slug', $slug)->exists()) {
                        $slug = $base.'-'.$suffix++;
                    }
                    $tag = StoreTag::create(['name' => $tagName, 'slug' => $slug]);
                }
                $tagIds[] = $tag->id;
            }
            $tagIds = collect($tagIds)->map(fn ($id) => (int) $id)->unique()->values()->all();
            if ($data['type'] !== $lockedProduct->type) {
                throw ValidationException::withMessages([
                    'type' => 'نوع محصول پس از ایجاد قابل تغییر نیست؛ برای نوع دیگر یک محصول جدید بسازید تا فایل‌ها و دسترسی‌های قبلی مخلوط نشوند.',
                ]);
            }

            if (($data['status'] ?? '') === 'published') {
                if ($lockedProduct->status !== 'published') {
                    if ($lockedProduct->type === 'course') {
                        $lockedProduct->course()->lockForUpdate()->first();
                        $ownershipBlockers = app(\App\Services\ProductPublicationReadiness::class)->courseOwnershipBlockers($lockedProduct);
                        abort_if($ownershipBlockers !== [], 422, implode(' ', $ownershipBlockers));
                    }
                    abort_unless(
                        request()->user()?->isAdmin(),
                        403,
                        'انتشار نهایی محصول و دوره فقط در اختیار مدیر اصلی است.'
                    );
                    abort_unless(
                        app(\App\Services\AuthorizationService::class)->allows(request()->user(), 'store.products.publish'),
                        403,
                        'مجوز مستقل تأیید و انتشار محصول برای این حساب فعال نیست.'
                    );
                }

                $supervisorSettings = (array) data_get($data, 'metadata.ai_supervisor', []);
                if ((bool) data_get($supervisorSettings, 'enabled', false)
                    && data_get($supervisorSettings, 'mode', 'suggest') === 'review_gate') {
                    $lastReview = data_get($lockedProduct->metadata, 'ai_supervisor.last_review');
                    $snapshot = $snapshotBuilder->buildReviewSnapshot($lockedProduct, $supervisorSettings);
                    $snapshotMatches = is_array($lastReview)
                        && filled($lastReview['snapshot_hash'] ?? null)
                        && hash_equals((string) $lastReview['snapshot_hash'], $snapshotBuilder->fingerprint($snapshot));
                    $reviewFields = ['category_id', 'title', 'sku', 'type', 'short_description', 'description', 'price_rials', 'compare_at_price_rials', 'download_policy', 'seo_title', 'seo_description'];
                    $reviewInputsChanged = collect($reviewFields)->contains(
                        fn ($field) => array_key_exists($field, $data)
                            && (string) ($data[$field] ?? '') !== (string) ($lockedProduct->getAttribute($field) ?? '')
                    );
                    $currentTagIds = $lockedProduct->tags()->pluck('store_tags.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                    $submittedTagIds = collect($tagIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
                    if (! $snapshotMatches || $reviewInputsChanged || $marketingDetailsChanged || $currentTagIds !== $submittedTagIds || ($lastReview['verdict'] ?? null) !== 'approved') {
                        throw ValidationException::withMessages([
                            'status' => 'برای انتشار در حالت تأییدمحور، ابتدا اطلاعات و رسانه‌ها را ذخیره کنید و پس از اجرای یک بررسی تازه با نتیجه تأیید، دوباره انتشار را انجام دهید.',
                        ]);
                    }
                }
                // Validate the category being saved, not the one currently persisted:
                // otherwise a published product can be moved into an inactive category.
                $publishedCategoryId = $data['category_id'] ?? $lockedProduct->category_id;
                if (! StoreCategory::query()->whereKey($publishedCategoryId)->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['category_id' => 'برای انتشار محصول، دسته‌بندی آن باید فعال باشد.']);
                }
                if ($data['type'] === 'course') {
                    $hasPublishableLesson = $lockedProduct->course()
                        ->whereHas('sections.lessons', fn ($query) => $query->publishable())
                        ->exists();
                    if (! $hasPublishableLesson) {
                        throw ValidationException::withMessages(['status' => 'برای انتشار دوره، دست‌کم یک جلسه منتشرشده با محتوای معتبر یا منبع سالم لازم است.']);
                    }
                    $hasUnverifiedPublishedLessonResource = $lockedProduct->files()
                        ->where('purpose', 'lesson_resource')
                        ->where('is_active', true)
                        ->whereHas('lesson', fn ($query) => $query->where('is_published', true))
                        ->where(function ($query) {
                            $query->whereNull('scan_status')
                                ->orWhereNotIn('scan_status', ['clean', 'structural']);
                        })
                        ->exists();
                    if ($hasUnverifiedPublishedLessonResource) {
                        throw ValidationException::withMessages(['status' => 'منابع فعال جلسات منتشرشده دوره باید دست‌کم بررسی ساختاری معتبر داشته باشند.']);
                    }
                } else {
                    $hasSafePrimaryFile = $lockedProduct->files()
                        ->where('purpose', 'product_download')
                        ->where('is_active', true)
                        ->where('is_primary', true)
                        ->whereIn('scan_status', ['clean', 'structural'])
                        ->exists();
                    if (! $hasSafePrimaryFile) {
                        throw ValidationException::withMessages(['status' => 'برای انتشار محصول، یک فایل اصلی فعال با اسکن امنیتی موفق لازم است.']);
                    }
                    $downloadPolicy = $data['download_policy'] ?? $lockedProduct->download_policy;
                    if ($downloadPolicy === 'reader_only' && ! $publicationReadiness->hasReadyPrimaryReader($lockedProduct)) {
                        throw ValidationException::withMessages([
                            'status' => 'برای انتشار محصول فقط‌خواندنی، فایل اصلی باید استخراج کامل شده و صفحات کامل خوانشگر آن آماده باشند.',
                        ]);
                    }
                }
                if (! $lockedProduct->published_at && empty($data['published_at'])) {
                    $data['published_at'] = now();
                }
            } else {
                $data['published_at'] = null;
            }

            // Only changes to reviewed inputs/policy invalidate the report; a status-only publish
            // transition may retain the exact fresh approval that authorized it.
            $metadata = $data['metadata'] ?? $lockedProduct->metadata ?? [];
            $previousSupervisorSettings = (array) data_get($lockedProduct->metadata, 'ai_supervisor', []);
            $nextSupervisorSettings = (array) data_get($metadata, 'ai_supervisor', []);
            $reviewFields = ['category_id', 'title', 'sku', 'type', 'short_description', 'description', 'price_rials', 'compare_at_price_rials', 'download_policy', 'seo_title', 'seo_description'];
            $reviewInputsChanged = collect($reviewFields)->contains(
                fn ($field) => array_key_exists($field, $data)
                    && (string) ($data[$field] ?? '') !== (string) ($lockedProduct->getAttribute($field) ?? '')
            );
            $currentTagIds = $lockedProduct->tags()->pluck('store_tags.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $submittedTagIds = collect($tagIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
            $reviewPolicyChanged = collect(['enabled', 'mode', 'checks', 'instructions'])->contains(
                fn ($key) => ($previousSupervisorSettings[$key] ?? null) !== ($nextSupervisorSettings[$key] ?? null)
            );
            if (isset($metadata['ai_supervisor']) && is_array($metadata['ai_supervisor'])) {
                if ($reviewInputsChanged || $marketingDetailsChanged || $currentTagIds !== $submittedTagIds || $reviewPolicyChanged) {
                    unset(
                        $metadata['ai_supervisor']['last_review'],
                        $metadata['ai_supervisor']['last_reviewed_at'],
                        $metadata['ai_supervisor']['asset_reviews']
                    );
                } else {
                    $previousReview = data_get($lockedProduct->metadata, 'ai_supervisor.last_review');
                    $previousReviewedAt = data_get($lockedProduct->metadata, 'ai_supervisor.last_reviewed_at');
                    $previousAssetReviews = data_get($lockedProduct->metadata, 'ai_supervisor.asset_reviews', []);
                    if (is_array($previousReview)) {
                        $metadata['ai_supervisor']['last_review'] = $previousReview;
                        $metadata['ai_supervisor']['last_reviewed_at'] = $previousReviewedAt;
                    }
                    if (is_array($previousAssetReviews) && $previousAssetReviews !== []) {
                        $metadata['ai_supervisor']['asset_reviews'] = $previousAssetReviews;
                    }
                }
                $data['metadata'] = $metadata;
            }
            $primaryScanStatus = $lockedProduct->files()
                ->where('purpose', 'product_download')
                ->where('is_active', true)
                ->where('is_primary', true)
                ->value('scan_status');
            $structuralCourseResourceExists = $lockedProduct->files()
                ->where('purpose', 'lesson_resource')
                ->where('is_active', true)
                ->whereHas('lesson', fn ($query) => $query->where('is_published', true))
                ->where('scan_status', 'structural')
                ->exists();
            $structuralOnlyOverride = ($data['status'] ?? $lockedProduct->status) === 'published'
                && (
                    ($lockedProduct->type === 'digital_file' && $primaryScanStatus === 'structural')
                    || ($lockedProduct->type === 'course' && $structuralCourseResourceExists)
                );
            if (($data['status'] ?? null) === 'published') {
                $publicationMetadata = (array) ($data['metadata'] ?? $lockedProduct->metadata ?? []);
                $publicationWorkflow = (array) data_get($publicationMetadata, 'publication_workflow', []);
                $publicationWorkflow['manual_structural_scan_override'] = $structuralOnlyOverride;
                $publicationWorkflow['manual_structural_scan_override_available'] = false;
                if ($structuralOnlyOverride) {
                    if ($lockedProduct->status !== 'published' && ! filled($manualPublicationReason)) {
                        throw ValidationException::withMessages([
                            'manual_publication_reason' => 'برای انتشار دستی بدون وضعیت پاک آنتی‌ویروس، ثبت دلیل تأیید مدیر الزامی است.',
                        ]);
                    }
                    $publicationWorkflow['manual_structural_scan_override_by'] = (int) request()->user()->id;
                    $publicationWorkflow['manual_structural_scan_override_at'] = now()->toISOString();
                    if (filled($manualPublicationReason)) {
                        $publicationWorkflow['manual_structural_scan_override_reason'] = trim((string) $manualPublicationReason);
                    }
                } else {
                    unset(
                        $publicationWorkflow['manual_structural_scan_override_by'],
                        $publicationWorkflow['manual_structural_scan_override_at'],
                        $publicationWorkflow['manual_structural_scan_override_reason']
                    );
                }
                $publicationMetadata['publication_workflow'] = $publicationWorkflow;
                $data['metadata'] = $publicationMetadata;
            } elseif (array_key_exists('status', $data)) {
                $publicationMetadata = (array) ($data['metadata'] ?? $lockedProduct->metadata ?? []);
                $publicationWorkflow = (array) data_get($publicationMetadata, 'publication_workflow', []);
                $publicationWorkflow['manual_structural_scan_override'] = false;
                $publicationWorkflow['manual_structural_scan_override_available'] = false;
                unset(
                    $publicationWorkflow['manual_structural_scan_override_by'],
                    $publicationWorkflow['manual_structural_scan_override_at'],
                    $publicationWorkflow['manual_structural_scan_override_reason']
                );
                $publicationMetadata['publication_workflow'] = $publicationWorkflow;
                $data['metadata'] = $publicationMetadata;
            }

            $previousStatus = (string) $lockedProduct->status;
            $lockedProduct->update($data);
            if ($marketingDetailsChanged) {
                $marketingDetails->save($lockedProduct, $faqs, $audiences);
            }
            $lockedProduct->tags()->sync($tagIds);
            $lockedProduct->related()->sync(app(ProductRelatedProductsService::class)->recommend($lockedProduct)->pluck('id')->all());
            if ($provenance !== null) {
                $lockedProduct->refresh();
                $freshFingerprints = $contentGenerator->currentSourceFingerprints($lockedProduct);
                $freshMetadata = (array) ($lockedProduct->metadata ?? []);
                $freshMetadata['ai_content']['source_fingerprints'] = $freshFingerprints;
                $lockedProduct->update(['metadata' => $freshMetadata]);
            }
            
            $eventType = $previousStatus !== 'published' && $lockedProduct->status === 'published'
                ? 'store.product.published'
                : 'store.product.updated';
            $this->audit($eventType, $lockedProduct, [
                'type' => $lockedProduct->type,
                'previous_status' => $previousStatus,
                'status' => $lockedProduct->status,
                'price_rials' => $lockedProduct->price_rials,
                'marketing_details_changed' => $marketingDetailsChanged,
                'faq_count' => $marketingDetailsChanged ? count($faqs) : null,
                'audience_count' => $marketingDetailsChanged ? count($audiences) : null,
                'approval_action' => $eventType === 'store.product.published',
                'structural_only_scan_override' => $eventType === 'store.product.published' && $structuralOnlyOverride,
                'manual_publication_reason' => $eventType === 'store.product.published' && $structuralOnlyOverride ? trim((string) $manualPublicationReason) : null,
            ]);
        });

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'created' => false,
                'product_id' => $product->id,
                'edit_url' => route('admin.store.edit', $product),
            ]);
        }

        return back()->with('status', 'محصول به‌روزرسانی شد.');
    }

    public function destroy(StoreProduct $product)
    {
        $outcome = DB::transaction(function () use ($product): array {
            $lockedProduct = StoreProduct::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            // A catalog row must not be hard-deleted while any child asset or
            // managed storage reference can still own physical bytes.
            $preservation = [
                'orders' => $lockedProduct->orderItems()->exists(),
                'entitlements' => $lockedProduct->libraryItems()->exists(),
                'files' => $lockedProduct->files()->exists(),
                'images' => $lockedProduct->images()->exists(),
                'previews' => $lockedProduct->previews()->exists(),
                'course' => $lockedProduct->course()->exists(),
                'faqs' => \App\Models\StoreProductFaq::query()->where('product_id', $lockedProduct->id)->exists(),
                'audiences' => \App\Models\StoreProductAudience::query()->where('product_id', $lockedProduct->id)->exists(),
                'cover' => filled($lockedProduct->cover_path),
                'documents' => DB::table('store_product_documents')->where('product_id', $lockedProduct->id)->exists(),
                'ingestions' => DB::table('store_product_ingestions')->where('product_id', $lockedProduct->id)->exists(),
                'managed_files' => StorageManagedFile::query()->where('product_id', $lockedProduct->id)->exists(),
            ];

            if (in_array(true, $preservation, true)) {
                $lockedProduct->update(['status' => 'archived', 'published_at' => null]);
                $this->audit('store.product.archived', $lockedProduct, [
                    'reason' => 'preserve_business_or_storage_assets',
                    'preservation' => $preservation,
                ]);

                return ['status' => 'archived'];
            }

            $this->audit('store.product.deleted', $lockedProduct, [
                'type' => $lockedProduct->type,
                'reason' => 'empty_draft_without_assets',
            ]);
            $lockedProduct->delete();

            return ['status' => 'deleted'];
        }, 3);

        if ($outcome['status'] === 'archived') {
            return redirect()->route('admin.store.index')
                ->with('status', 'این محصول دارای سابقه یا دارایی ذخیره‌شده است؛ برای حفظ سوابق و جلوگیری از فایل‌های یتیم، بایگانی شد.');
        }

        return redirect()->route('admin.store.index')->with('status', 'پیش‌نویس خالی و بدون دارایی حذف شد.');
    }

    public function startIntake(Request $request, StoreProductIntakeService $intake)
    {
        $data = $request->validate([
            'product_type' => 'required|in:digital_file,course',
        ]);
        $session = $intake->start($request->user(), $data['product_type']);

        return response()->json([
            'success' => true,
            'intake_session_id' => $session->id,
            'product_type' => $session->product_type,
            'status' => $session->status,
            'expires_at' => $session->expires_at?->toISOString(),
        ], 201);
    }

    public function intakeProgress(Request $request, StoreProductIntakeSession $session, StoreProductIntakeService $intake)
    {
        $intake->assertOwnedAndActive($session, $request->user());

        return response()->json([
            'success' => true,
            'session' => [
                'id' => $session->id,
                'product_type' => $session->product_type,
                'status' => $session->status,
                'expires_at' => $session->expires_at?->toISOString(),
            ],
            'progress' => $intake->progress($session),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function preflightIntakeFile(Request $request, StoreProductIntakeSession $session, StoreProductIntakeService $intake, UploadSecurityService $security)
    {
        $intake->assertOwnedAndActive($session, $request->user());
        abort_unless(in_array($session->status, ['selecting_files', 'review_pending', 'review_attention'], true), 409);

        $maxKilobytes = $session->product_type === 'course' ? 262144 : 51200;
        $maxBytes = $maxKilobytes * 1024;
        $request->validate([
            'file' => ['required', 'file', 'max:'.$maxKilobytes],
            'is_primary' => 'nullable|boolean',
            'relative_path' => 'nullable|string|max:1024',
        ]);

        $upload = $request->file('file');
        $originalNameLower = strtolower(str_replace('\\', '/', $upload->getClientOriginalName()));
        $extension = str_ends_with($originalNameLower, '.tar.gz')
            ? 'tar.gz'
            : (str_ends_with($originalNameLower, '.tar.bz2') ? 'tar.bz2' : strtolower($upload->getClientOriginalExtension()));
        $allowedExtensions = ['pdf','zip','tar','tar.gz','tar.bz2','jpg','jpeg','png','webp','gif','docx','xlsx','pptx','txt','csv','md','mp3','wav','ogg','flac','m4a','mp4','webm','mov'];
        abort_unless(in_array($extension, $allowedExtensions, true), 422, 'این پسوند در فهرست فرمت‌های مجاز فراست نیست.');

        $safeName = mb_substr(basename(str_replace('\\', '/', $upload->getClientOriginalName())), 0, 255);
        $relativePath = str_replace('\\', '/', trim((string) $request->input('relative_path', '')));
        $relativePath = preg_replace('~/+~', '/', $relativePath) ?: '';
        abort_if(
            strlen($relativePath) > 1024
                || str_starts_with($relativePath, '/')
                || preg_match('/^[A-Za-z]:/', $relativePath) === 1
                || str_contains($relativePath, "\0")
                || preg_match('~(^|/)\\.\\.?(/|$)~', $relativePath) === 1
                || preg_match('/[\\x00-\\x1F\\x7F]/', $relativePath) === 1,
            422,
            'مسیر نسبی فایل معتبر نیست.'
        );
        $relativePath = $relativePath !== '' ? $relativePath : $safeName;
        $path = $upload->storeAs(
            'store/quarantine/product-ingestions/'.$session->id,
            (string) Str::uuid().'.'.$extension,
            'private'
        );
        if (! $path) {
            return response()->json(['message' => 'ذخیره موقت فایل در قرنطینه ممکن نشد.'], 503);
        }

        try {
            $inspection = $security->inspect($path, $upload->getMimeType(), $maxBytes, null, false);
            abort_unless($inspection['safe'] ?? false, 422, 'فایل از بررسی ساختاری و امنیتی عبور نکرده است.');
            // Keep the browser-relative path for inspection and duplicate-name
            // disambiguation; never persist the absolute local device path.
            $inspection['relative_path'] = $relativePath;

            $isPrimary = $session->product_type === 'digital_file'
                && $request->boolean('is_primary', ! $session->ingestions()->where('is_primary', true)->exists());
            if ($isPrimary) {
                $session->ingestions()->where('is_primary', true)->update(['is_primary' => false]);
            }

            $ingestion = StoreProductIngestion::create([
                'id' => (string) Str::uuid(),
                'product_id' => null,
                'intake_session_id' => $session->id,
                'user_id' => $request->user()->id,
                'status' => 'inspected',
                'staging_disk' => 'private',
                'staging_path' => $path,
                'original_name' => $safeName,
                'mime' => $inspection['mime'],
                'size_bytes' => $inspection['size'],
                'sha256' => $inspection['checksum'],
                'inspection_json' => $inspection,
                'is_primary' => $isPrimary,
                'expires_at' => now()->addMinutes(30),
                'supervisor_status' => 'pending',
                'antivirus_status' => 'not_requested',
            ]);

            $session->update(['status' => 'selecting_files']);
        } catch (Throwable $exception) {
            Storage::disk('private')->delete($path);
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            return response()->json([
                'message' => 'بررسی اولیه فایل کامل نشد؛ فایل ذخیره نشده است.',
                'code' => class_basename($exception) === 'RuntimeException' ? $exception->getMessage() : 'inspection_failed',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'ingestion_id' => $ingestion->id,
            'expires_at' => $ingestion->expires_at?->toISOString(),
            'file' => [
                'name' => $ingestion->original_name,
                'mime' => $ingestion->mime,
                'size_bytes' => $ingestion->size_bytes,
                'sha256' => $ingestion->sha256,
            ],
            'inspection' => $inspection,
            'progress' => $intake->progress($session->fresh()),
        ], 201);
    }

    public function confirmIntakeFile(Request $request, StoreProductIntakeSession $session, string $ingestionId, StoreProductIntakeService $intake, UploadSecurityService $security, StorageManager $storage)
    {
        $intake->assertOwnedAndActive($session, $request->user());
        $ingestion = StoreProductIngestion::query()
            ->whereKey($ingestionId)
            ->where('intake_session_id', $session->id)
            ->whereNull('product_id')
            ->where('user_id', $request->user()->id)
            ->where('status', 'inspected')
            ->where('expires_at', '>', now())
            ->firstOrFail();

        $maxBytes = $session->product_type === 'course' ? 256 * 1024 * 1024 : 50 * 1024 * 1024;
        $disk = Storage::disk($ingestion->staging_disk ?: 'private');
        $stagingPath = (string) $ingestion->staging_path;
        abort_unless($stagingPath !== '' && $disk->exists($stagingPath), 410, 'مهلت نگهداری فایل موقت تمام شده است؛ فایل را دوباره انتخاب کنید.');

        $inspection = $security->inspect($stagingPath, $ingestion->mime, $maxBytes);
        if (! ($inspection['safe'] ?? false)) {
            $ingestion->update([
                'status' => 'cleanup_pending',
                'antivirus_status' => $inspection['antivirus_status'] ?? 'error',
                'antivirus_engine' => $inspection['antivirus_engine'] ?? null,
                'antivirus_scanned_at' => $inspection['antivirus_scanned_at'] ?? now(),
                'supervisor_status' => 'blocked',
                'supervisor_review_json' => [
                    'status' => 'blocked',
                    'reason' => 'final_security_scan_rejected',
                    'reviewed_at' => now()->toISOString(),
                    'automated_publication' => false,
                ],
            ]);
            $session->update(['status' => 'review_attention']);
            try {
                $deleted = $disk->delete($stagingPath);
            } catch (Throwable) {
                $deleted = false;
            }
            if (! $deleted && $disk->exists($stagingPath)) {
                abort(503, 'فایل آلوده رد شد، اما پاک‌سازی قرنطینه در صف تلاش مجدد قرار گرفت.');
            }
            $ingestion->update(['status' => 'rejected', 'staging_path' => 'rejected']);
            abort(422, 'فایل در بررسی امنیتی نهایی رد شد؛ نسخهٔ آلوده وارد محصول نمی‌شود.');
        }
        abort_unless(
            hash_equals((string) $ingestion->sha256, (string) $inspection['checksum']),
            409,
            'فایل پس از بررسی اولیه تغییر کرده است؛ دوباره آن را بارگذاری کنید.'
        );

        $managed = null;
        $reviewStatus = (int) $inspection['size'] > 25 * 1024 * 1024
            ? 'manual_review_required'
            : 'queued';

        try {
            // Adopt from the existing quarantine path without moving it first.
            // If storage or the DB transaction fails, the user's original staged
            // bytes remain available for a safe retry.
            $managed = $storage->adoptExistingPrivate(
                $stagingPath,
                $ingestion->original_name,
                (string) $inspection['mime'],
                (int) $inspection['size'],
                'products',
                StoreProductIngestion::class,
                null,
                null,
                StorageManager::CRITICAL
            );

            DB::transaction(function () use ($session, $ingestion, $inspection, $managed, $reviewStatus, $stagingPath) {
                $lockedSession = StoreProductIntakeSession::query()
                    ->whereKey($session->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $lockedIngestion = StoreProductIngestion::query()
                    ->whereKey($ingestion->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $lockedSession->expires_at !== null
                        && $lockedSession->expires_at->isFuture()
                        && ! in_array($lockedSession->status, ['cancelled', 'expired', 'submitted', 'completed'], true)
                        && in_array($lockedSession->product_type, StoreProductIntakeService::PRODUCT_TYPES, true)
                        && $lockedIngestion->status === 'inspected'
                        && $lockedIngestion->product_id === null
                        && $lockedIngestion->intake_session_id === $lockedSession->id
                        && $lockedIngestion->user_id === $ingestion->user_id
                        && $lockedIngestion->staging_path === $stagingPath
                        && $lockedIngestion->expires_at?->isFuture()
                        && hash_equals((string) $lockedIngestion->sha256, (string) $inspection['checksum']),
                    409,
                    'این مرحله قبلاً تأیید، تغییر یا منقضی شده است.'
                );

                $reviewJson = $reviewStatus === 'manual_review_required'
                    ? [
                        'status' => 'manual_review_required',
                        'reason' => 'supervisor_file_size_limit',
                        'size_bytes' => (int) $inspection['size'],
                        'automated_publication' => false,
                    ]
                    : null;

                $lockedIngestion->update([
                    'status' => 'uploaded',
                    'storage_disk' => $managed['disk'],
                    'storage_path' => $managed['path'],
                    'managed_file_id' => $managed['managed_file_id'],
                    // Keep the quarantine path until it has actually been deleted.
                    'confirmed_at' => now(),
                    'supervisor_status' => $reviewStatus,
                    'supervisor_review_json' => $reviewJson,
                    'antivirus_status' => $inspection['antivirus_status'] ?? 'not_configured',
                    'antivirus_engine' => $inspection['antivirus_engine'] ?? null,
                    'antivirus_scanned_at' => $inspection['antivirus_scanned_at'] ?? null,
                ]);
                $lockedSession->update([
                    'status' => $reviewStatus === 'queued' ? 'review_pending' : 'review_attention',
                ]);
            }, 3);
        } catch (Throwable $exception) {
            if (is_array($managed) && filled($managed['disk'] ?? null) && filled($managed['path'] ?? null)) {
                try {
                    $storage->delete((string) $managed['disk'], (string) $managed['path']);
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            // Do not delete the quarantine object here: the DB transaction may
            // have rolled back and the user must be able to retry confirmation.
            throw $exception;
        }

        if ($disk->delete($stagingPath)) {
            $ingestion->fresh()?->update([
                'staging_path' => 'uploaded:'.$managed['managed_file_id'],
            ]);
        } else {
            Log::warning('Product intake quarantine cleanup is pending', [
                'intake_session_id' => $session->id,
                'ingestion_id' => $ingestion->id,
            ]);
        }

        if ($reviewStatus === 'queued') {
            try {
                \App\Jobs\ReviewProductIntakeFile::dispatch((string) $ingestion->id)->afterCommit();
            } catch (Throwable $exception) {
                DB::transaction(function () use ($session, $ingestion, $exception) {
                    $lockedIngestion = StoreProductIngestion::query()->whereKey($ingestion->id)->lockForUpdate()->first();
                    $lockedSession = StoreProductIntakeSession::query()->whereKey($session->id)->lockForUpdate()->first();
                    if ($lockedIngestion && $lockedIngestion->product_id === null) {
                        $lockedIngestion->update([
                            'supervisor_status' => 'manual_review_required',
                            'supervisor_review_json' => [
                                'status' => 'manual_review_required',
                                'reason' => 'supervisor_dispatch_failed',
                                'automated_publication' => false,
                            ],
                        ]);
                    }
                    if ($lockedSession && $lockedSession->product_id === null) {
                        $lockedSession->update(['status' => 'review_attention']);
                    }
                }, 3);
                Log::warning('Product intake file review could not be dispatched', [
                    'intake_session_id' => $session->id,
                    'ingestion_id' => $ingestion->id,
                    'exception' => class_basename($exception),
                ]);
            }
        }

        $session->refresh();

        return response()->json([
            'success' => true,
            'message' => 'فایل در فضای مدیریت‌شده ذخیره شد و بازبینی ناظر در صف قرار گرفت.',
            'file' => [
                'id' => $ingestion->id,
                'name' => $ingestion->original_name,
                'size_bytes' => $ingestion->size_bytes,
                'supervisor_status' => $reviewStatus,
            ],
            'session' => ['id' => $session->id, 'status' => $session->status],
            'progress' => $intake->progress($session),
        ]);
    }

    public function retryIntakeFileReview(Request $request, StoreProductIntakeSession $session, string $ingestionId, StoreProductIntakeService $intake, ProductSupervisorClient $supervisor)
    {
        $intake->assertOwnedAndActive($session, $request->user());
        abort_unless($supervisor->configured(), 503, 'سرویس بازبینی ناظر در دسترس یا پیکربندی‌شده نیست.');

        DB::transaction(function () use ($session, $ingestionId, $request) {
            $lockedSession = StoreProductIntakeSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless(
                (int) $lockedSession->user_id === (int) $request->user()->id
                    && $lockedSession->product_id === null
                    && ! in_array($lockedSession->status, ['cancelled', 'expired', 'submitted', 'completed'], true)
                    && $lockedSession->expires_at?->isFuture(),
                409,
                'این فرایند دیگر قابل ویرایش نیست.'
            );

            $ingestion = StoreProductIngestion::query()
                ->whereKey($ingestionId)
                ->where('intake_session_id', $lockedSession->id)
                ->where('user_id', $request->user()->id)
                ->whereNull('product_id')
                ->where('status', 'uploaded')
                ->lockForUpdate()
                ->firstOrFail();

            $status = (string) $ingestion->supervisor_status;
            $reason = (string) data_get($ingestion->supervisor_review_json, 'reason', '');
            $retryable = in_array($status, ['failed', 'awaiting_supervisor'], true)
                || ($status === 'manual_review_required' && $reason === 'supervisor_dispatch_failed');
            abort_unless($retryable, 409, 'وضعیت فعلی فایل نیازمند بازبینی مجدد خودکار نیست.');
            abort_if((int) $ingestion->size_bytes > 25 * 1024 * 1024, 422, 'حجم این فایل از سقف پردازش فعلی ناظر بیشتر است و باید در مسیر رسیدگی دستی بررسی شود.');

            $ingestion->update([
                'supervisor_status' => 'queued',
                'supervisor_review_json' => null,
                'supervisor_reviewed_at' => null,
            ]);
            $lockedSession->update(['status' => 'review_pending']);
        }, 3);

        try {
            ReviewProductIntakeFile::dispatch((string) $ingestionId);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($ingestionId, $session) {
                StoreProductIngestion::query()->whereKey($ingestionId)->lockForUpdate()->update([
                    'supervisor_status' => 'failed',
                    'supervisor_review_json' => json_encode([
                        'status' => 'failed',
                        'reason' => 'supervisor_dispatch_failed',
                        'automated_publication' => false,
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
                StoreProductIntakeSession::query()->whereKey($session->id)->lockForUpdate()->update(['status' => 'review_attention']);
            }, 3);
            Log::warning('Product intake supervisor retry could not be dispatched', [
                'intake_session_id' => $session->id,
                'ingestion_id' => $ingestionId,
                'exception' => class_basename($exception),
            ]);
            abort(503, 'ارسال مجدد فایل به صف ناظر ممکن نشد؛ وضعیت برای تلاش دوباره حفظ شد.');
        }

        return response()->json([
            'success' => true,
            'message' => 'بازبینی فایل دوباره در صف ناظر قرار گرفت.',
            'session' => ['id' => $session->id, 'status' => 'review_pending'],
            'progress' => $intake->progress($session->fresh()),
        ]);
    }

    public function cancelIntakeFile(Request $request, StoreProductIntakeSession $session, string $ingestionId, StoreProductIntakeService $intake, StorageManager $storage)
    {
        $intake->assertOwnedAndActive($session, $request->user());

        $ingestion = DB::transaction(function () use ($session, $ingestionId, $request) {
            $lockedSession = StoreProductIntakeSession::query()
                ->whereKey($session->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless(
                (int) $lockedSession->user_id === (int) $request->user()->id
                    && $lockedSession->product_id === null
                    && ! in_array($lockedSession->status, ['cancelled', 'expired', 'submitted', 'completed'], true)
                    && $lockedSession->expires_at?->isFuture(),
                409,
                'این فرایند دیگر قابل ویرایش نیست.'
            );

            $ingestion = StoreProductIngestion::query()
                ->whereKey($ingestionId)
                ->where('intake_session_id', $lockedSession->id)
                ->whereNull('product_id')
                ->where('user_id', $request->user()->id)
                ->whereIn('status', ['inspected', 'uploaded'])
                ->lockForUpdate()
                ->firstOrFail();

            // Physical storage cannot participate in a database rollback.
            // First make cancellation durable, then delete bytes after commit.
            $ingestion->update([
                'status' => 'cleanup_pending',
                'supervisor_status' => 'cancelled',
            ]);

            $remainingStatuses = $lockedSession->ingestions()
                ->whereNull('product_id')
                ->whereNotIn('status', ['rejected', 'deleted', 'cleanup_pending'])
                ->pluck('supervisor_status');

            $nextSessionStatus = match (true) {
                $remainingStatuses->isEmpty() => 'selecting_files',
                $remainingStatuses->contains(fn ($value) => in_array($value, ['blocked', 'failed', 'manual_review_required'], true)) => 'review_attention',
                $remainingStatuses->every(fn ($value) => $value === 'completed') => 'files_reviewed',
                default => 'review_pending',
            };
            $lockedSession->update(['status' => $nextSessionStatus]);

            return $ingestion->fresh();
        }, 3);

        $cleanupPending = false;
        try {
            if ($ingestion->status === 'cleanup_pending' && filled($ingestion->storage_disk) && filled($ingestion->storage_path)) {
                $storage->delete((string) $ingestion->storage_disk, (string) $ingestion->storage_path);
            } elseif ($ingestion->status === 'cleanup_pending' && $ingestion->managed_file_id) {
                throw new \RuntimeException('intake_managed_file_reference_incomplete');
            } elseif (filled($ingestion->staging_path) && ! in_array($ingestion->staging_path, ['expired', 'cancelled'], true)) {
                $disk = Storage::disk($ingestion->staging_disk ?: 'private');
                if ($disk->exists($ingestion->staging_path) && ! $disk->delete($ingestion->staging_path)) {
                    throw new \RuntimeException('intake_file_cleanup_delete_failed');
                }
            }

            $ingestion->update([
                'status' => 'rejected',
                'staging_path' => 'cancelled',
                'storage_disk' => null,
                'storage_path' => null,
                'managed_file_id' => null,
                'supervisor_status' => 'cancelled',
            ]);
        } catch (Throwable $exception) {
            $cleanupPending = true;
            Log::warning('Cancelled product intake file cleanup is pending retry', [
                'ingestion_id' => $ingestion->id,
                'intake_session_id' => $session->id,
                'exception' => class_basename($exception),
            ]);
        }

        $session->refresh();

        return response()->json([
            'success' => true,
            'cleanup_pending' => $cleanupPending,
            'progress' => $intake->progress($session),
        ]);
    }

    public function preflightFile(Request $request, StoreProduct $product, UploadSecurityService $security)
    {
        abort_unless($product->type !== 'course', 422, 'برای دوره، فایل‌ها را در بخش منابع هر جلسه بارگذاری کنید.');
        $request->validate(['file' => 'required|file|max:51200', 'is_primary' => 'nullable|boolean']);

        $upload = $request->file('file');
        $originalNameLower = strtolower(str_replace('\\', '/', $upload->getClientOriginalName()));
        $extension = str_ends_with($originalNameLower, '.tar.gz')
            ? 'tar.gz'
            : (str_ends_with($originalNameLower, '.tar.bz2') ? 'tar.bz2' : strtolower($upload->getClientOriginalExtension()));
        $allowedExtensions = ['pdf','zip','tar','tar.gz','tar.bz2','jpg','jpeg','png','webp','gif','docx','xlsx','pptx','txt','csv','md','mp3','wav','ogg','flac','m4a','mp4','webm','mov'];
        abort_unless(in_array($extension, $allowedExtensions, true), 422, 'این پسوند در فهرست فرمت‌های مجاز فراست نیست.');

        // Remove expired staging records opportunistically; no cron or Redis dependency is required.
        $expired = StoreProductIngestion::query()
            ->where('product_id', $product->id)
            ->where('status', 'inspected')
            ->where('expires_at', '<', now())
            ->limit(30)
            ->get();
        foreach ($expired as $old) {
            Storage::disk($old->staging_disk ?: 'private')->delete($old->staging_path);
            $old->delete();
        }

        $safeName = mb_substr(basename(str_replace('\\', '/', $upload->getClientOriginalName())), 0, 255);
        $path = $upload->storeAs(
            'store/quarantine/product-ingestions/'.$product->id,
            (string) Str::uuid().'.'.$extension,
            'private'
        );
        if (! $path) {
            return response()->json(['message' => 'ذخیره موقت فایل در قرنطینه ممکن نشد.'], 503);
        }

        try {
            $inspection = $security->inspect($path, $upload->getMimeType(), 50 * 1024 * 1024, null, false);
            abort_unless($inspection['safe'] ?? false, 422, 'فایل از بررسی ایستای داخلی عبور نکرده است.');
            $ingestion = StoreProductIngestion::create([
                'id' => (string) Str::uuid(),
                'product_id' => $product->id,
                'user_id' => auth()->id(),
                'status' => 'inspected',
                'staging_disk' => 'private',
                'staging_path' => $path,
                'original_name' => $safeName,
                'mime' => $inspection['mime'],
                'size_bytes' => $inspection['size'],
                'sha256' => $inspection['checksum'],
                'inspection_json' => $inspection,
                'is_primary' => $request->boolean('is_primary', true),
                'expires_at' => now()->addMinutes(30),
            ]);
        } catch (Throwable $exception) {
            Storage::disk('private')->delete($path);
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            return response()->json([
                'message' => 'بررسی اولیه فایل کامل نشد؛ فایل ذخیره نشده است.',
                'code' => class_basename($exception) === 'RuntimeException' ? $exception->getMessage() : 'inspection_failed',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'ingestion_id' => $ingestion->id,
            'expires_at' => $ingestion->expires_at?->toISOString(),
            'file' => [
                'name' => $ingestion->original_name,
                'mime' => $ingestion->mime,
                'size_bytes' => $ingestion->size_bytes,
                'sha256' => $ingestion->sha256,
            ],
            'inspection' => $inspection,
        ], 201);
    }

    public function confirmFileUpload(Request $request, StoreProduct $product, string $ingestionId, UploadSecurityService $security, StorageManager $storage)
    {
        abort_unless($product->type !== 'course', 422, 'برای دوره، منابع را از مدیریت جلسات بارگذاری کنید.');
        $ingestion = StoreProductIngestion::query()
            ->whereKey($ingestionId)
            ->where('product_id', $product->id)
            ->where('user_id', auth()->id())
            ->where('status', 'inspected')
            ->where('expires_at', '>', now())
            ->firstOrFail();

        $disk = Storage::disk($ingestion->staging_disk ?: 'private');
        abort_unless($disk->exists($ingestion->staging_path), 410, 'مهلت نگهداری فایل موقت تمام شده است؛ فایل را دوباره انتخاب کنید.');

        $inspection = $security->inspect($ingestion->staging_path, $ingestion->mime, 50 * 1024 * 1024);
        if (! ($inspection['safe'] ?? false)) {
            $ingestion->update([
                'status' => 'cleanup_pending',
                'antivirus_status' => $inspection['antivirus_status'] ?? 'error',
                'antivirus_engine' => $inspection['antivirus_engine'] ?? null,
                'antivirus_scanned_at' => $inspection['antivirus_scanned_at'] ?? now(),
                'supervisor_status' => 'blocked',
                'supervisor_review_json' => ['status' => 'blocked', 'reason' => 'final_security_scan_rejected', 'automated_publication' => false],
            ]);
            try {
                $deleted = $disk->delete($ingestion->staging_path);
            } catch (Throwable) {
                $deleted = false;
            }
            if (! $deleted && $disk->exists($ingestion->staging_path)) {
                abort(503, 'فایل آلوده رد شد، اما پاک‌سازی قرنطینه در صف تلاش مجدد قرار گرفت.');
            }
            $ingestion->update(['status' => 'rejected', 'staging_path' => 'rejected']);
            abort(422, 'فایل در بررسی امنیتی نهایی رد شد و وارد محصول نمی‌شود.');
        }
        abort_unless(hash_equals((string) $ingestion->sha256, (string) $inspection['checksum']), 409, 'فایل پس از بررسی اولیه تغییر کرده است؛ دوباره آن را بارگذاری کنید.');

        $originalNameLower = strtolower($ingestion->original_name);
        $finalExtension = str_ends_with($originalNameLower, '.tar.gz')
            ? 'tar.gz'
            : (str_ends_with($originalNameLower, '.tar.bz2') ? 'tar.bz2' : strtolower(pathinfo($ingestion->original_name, PATHINFO_EXTENSION)));
        $finalPath = 'store/products/'.$product->id.'/'.Str::uuid().'.'.$finalExtension;
        if (! $disk->move($ingestion->staging_path, $finalPath)) {
            throw new \RuntimeException('product_file_storage_move_failed');
        }

        try {
            $managed = $storage->adoptExistingPrivate(
                $finalPath,
                $ingestion->original_name,
                (string) $inspection['mime'],
                (int) $inspection['size'],
                'products',
                StoreProductFile::class,
                null,
                (int) $product->id,
                $ingestion->is_primary ? StorageManager::CRITICAL : StorageManager::NON_CRITICAL
            );
        } catch (Throwable $exception) {
            $disk->delete($finalPath);
            throw $exception;
        }

        try {
            [$fileRecord, $productRequiresRepublish] = DB::transaction(function () use ($product, $ingestion, $inspection, $finalPath, $managed) {
                $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $lockedIngestion = StoreProductIngestion::query()->whereKey($ingestion->id)->lockForUpdate()->firstOrFail();
                abort_unless($lockedIngestion->status === 'inspected' && $lockedIngestion->expires_at?->isFuture(), 409, 'این مرحله قبلاً تأیید یا منقضی شده است.');

                $productRequiresRepublish = false;
                if ($lockedIngestion->is_primary) {
                    $supervisorSettings = (array) data_get($lockedProduct->metadata, 'ai_supervisor', []);
                    $reviewGateEnabled = (bool) ($supervisorSettings['enabled'] ?? false)
                        && ($supervisorSettings['mode'] ?? 'suggest') === 'review_gate';

                    $metadata = (array) ($lockedProduct->metadata ?? []);
                    if (isset($metadata['ai_supervisor']) && is_array($metadata['ai_supervisor'])) {
                        unset($metadata['ai_supervisor']['last_review'], $metadata['ai_supervisor']['last_reviewed_at']);
                        $lockedProduct->metadata = $metadata;
                    }

                    $productRequiresRepublish = $lockedProduct->status === 'published'
                        && (($lockedProduct->download_policy ?? 'signed') === 'reader_only' || $reviewGateEnabled);
                    if ($productRequiresRepublish) {
                        $lockedProduct->status = 'draft';
                        $lockedProduct->published_at = null;
                    }
                    if ($productRequiresRepublish || isset($metadata['ai_supervisor'])) {
                        $lockedProduct->save();
                    }
                    $lockedProduct->files()->where('purpose', 'product_download')->update(['is_primary' => false]);
                    StoreProductPreview::query()
                        ->where('product_id', $lockedProduct->id)
                        ->where('access_level', 'full')
                        ->update(['is_active' => false]);
                    StoreProductPreview::query()
                        ->where('product_id', $lockedProduct->id)
                        ->where('access_level', 'sample')
                        ->where('path', 'like', 'store/products/'.$lockedProduct->id.'/artifacts/%/sample-v1.pdf')
                        ->update(['is_active' => false]);
                }

                $record = StoreProductFile::create([
                    'product_id' => $lockedProduct->id,
                    'purpose' => 'product_download',
                    'version' => $lockedProduct->version,
                    'disk' => $managed['disk'],
                    'path' => $managed['path'],
                    'original_name' => $lockedIngestion->original_name,
                    'mime' => $inspection['mime'],
                    'size_bytes' => $inspection['size'],
                    'sha256' => $inspection['checksum'],
                    'is_primary' => $lockedIngestion->is_primary,
                    'is_active' => true,
                    'scan_status' => (($inspection['antivirus_status'] ?? null) === 'clean' && ($inspection['risk_level'] ?? 'low') !== 'warning') ? 'clean' : ((($inspection['risk_level'] ?? 'low') === 'warning') ? 'warning' : 'structural'),
                    'scan_engine' => (($inspection['antivirus_status'] ?? null) === 'clean' && ($inspection['risk_level'] ?? 'low') !== 'warning') ? ($inspection['antivirus_engine'] ?? 'clamav') : 'farast_static_v1',
                    'scanned_at' => now(),
                ]);

                \Illuminate\Support\Facades\DB::table('store_product_documents')->insert([
                    'product_id' => $lockedProduct->id,
                    'product_file_id' => $record->id,
                    'source_sha256' => $inspection['checksum'],
                    'processing_status' => (($inspection['antivirus_status'] ?? null) === 'clean' && ($inspection['risk_level'] ?? 'low') !== 'warning') ? 'pending' : 'awaiting_security_scan',
                    'failure_code' => (($inspection['antivirus_status'] ?? null) === 'clean' && ($inspection['risk_level'] ?? 'low') === 'warning') ? 'security_review_required' : ((($inspection['antivirus_status'] ?? null) === 'clean' && ($inspection['risk_level'] ?? 'low') !== 'warning') ? null : 'antivirus_scan_required'),
                    'detected_type' => $inspection['detected_type'] ?? null,
                    'page_count' => $inspection['page_count'] ?? null,
                    'character_count' => 0,
                    'word_count' => 0,
                    'structure_json' => json_encode(['preflight' => $inspection], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $lockedIngestion->update([
                    'status' => 'uploaded',
                    'confirmed_at' => now(),
                    'staging_path' => 'uploaded:'.$managed['managed_file_id'],
                    'antivirus_status' => $inspection['antivirus_status'] ?? 'not_configured',
                    'antivirus_engine' => $inspection['antivirus_engine'] ?? null,
                    'antivirus_scanned_at' => $inspection['antivirus_scanned_at'] ?? null,
                ]);
                $this->audit('store.product.file_uploaded', $lockedProduct, [
                    'file_id' => $record->id,
                    'mime' => $record->mime,
                    'size_bytes' => $record->size_bytes,
                    'sha256' => $record->sha256,
                    'security_engine' => 'farast_static_v1',
                ]);
                if ($productRequiresRepublish) {
                    $this->audit('store.product.unpublished_for_primary_file_replacement', $lockedProduct, [
                        'reason' => ($lockedProduct->download_policy ?? 'signed') === 'reader_only'
                            ? 'reader_rebuild_required'
                            : 'supervisor_review_required',
                        'file_id' => $record->id,
                    ]);
                }

                return [$record, $productRequiresRepublish];
            });
            $storage->bindReference((int) $managed['managed_file_id'], StoreProductFile::class, (int) $fileRecord->id, (int) $product->id);
            $disk->delete($finalPath);
        } catch (Throwable $exception) {
            $storage->delete($managed['disk'], $managed['path']);
            $disk->delete($finalPath);
            throw $exception;
        }

        $documentId = (int) DB::table('store_product_documents')
            ->where('product_file_id', $fileRecord->id)
            ->value('id');

        try {
            if ($documentId > 0) {
                $documentStatus = (string) DB::table('store_product_documents')->where('id', $documentId)->value('processing_status');
                if ($documentStatus === 'pending' && $fileRecord->size_bytes <= 25 * 1024 * 1024) {
                    ProcessProductDocument::dispatch($documentId);
                } elseif ($documentStatus === 'pending') {
                    DB::table('store_product_documents')->where('id', $documentId)->update([
                        'processing_status' => 'awaiting_provider',
                        'failure_code' => 'ai_processing_size_limit',
                        'updated_at' => now(),
                    ]);
                }
            }
        } catch (Throwable $exception) {
            DB::table('store_product_documents')->where('id', $documentId)->update([
                'processing_status' => 'awaiting_provider',
                'failure_code' => 'processing_dispatch_failed',
                'updated_at' => now(),
            ]);
            Log::warning('Product document processing could not be dispatched', [
                'document_id' => $documentId,
                'exception' => class_basename($exception),
            ]);
        }

        $processingStatus = $documentId > 0
            ? (DB::table('store_product_documents')->where('id', $documentId)->value('processing_status') ?: 'pending')
            : 'pending';

        return response()->json([
            'success' => true,
            'message' => $productRequiresRepublish
                ? 'فایل ذخیره شد؛ محصول برای آماده‌سازی دوباره خوانشگر یا بررسی ناظر به پیش‌نویس برگشت.'
                : 'فایل پس از تأیید شما در فضای خصوصی فروشگاه ذخیره شد.',
            'product' => [
                'status' => $product->fresh()->status,
                'requires_republish' => $productRequiresRepublish,
            ],
            'file' => [
                'id' => $fileRecord->id,
                'name' => $fileRecord->original_name,
                'size_bytes' => $fileRecord->size_bytes,
                'scan_status' => $fileRecord->scan_status,
                'processing_status' => $processingStatus,
            ],
        ]);
    }

    public function fileProcessingStatus(StoreProduct $product, StoreProductFile $file)
    {
        abort_unless(
            (int) $file->product_id === (int) $product->id
                && $file->purpose === 'product_download'
                && $file->is_active,
            404
        );

        $document = $file->document;
        if (! $document) {
            return response()->json([
                'file_id' => (int) $file->id,
                'processing_status' => 'pending',
                'sample_status' => 'pending',
                'audio_status' => 'pending',
            ])->header('Cache-Control', 'private, no-store');
        }

        $structure = (array) ($document->structure_json ?? []);
        $sample = (array) data_get($structure, 'sample', []);
        $audio = (array) data_get($structure, 'audio', []);
        $completeness = (array) data_get($structure, 'completeness', []);

        return response()->json([
            'file_id' => (int) $file->id,
            'processing_status' => (string) $document->processing_status,
            'failure_code' => $document->failure_code,
            'page_count' => $document->page_count,
            'word_count' => $document->word_count,
            'character_count' => $document->character_count,
            'completeness' => [
                'extraction_complete' => (bool) ($completeness['extraction_complete'] ?? false),
                'analysis_batches_complete' => (bool) ($completeness['analysis_batches_complete'] ?? false),
                'analysis_batch_count' => (int) ($completeness['analysis_batch_count'] ?? 0),
                'successful_analysis_batches' => (int) ($completeness['successful_analysis_batches'] ?? 0),
            ],
            'sample_status' => ! empty($sample['generated_once']) ? 'completed' : ($document->processing_status === 'completed' ? 'not_available' : 'pending'),
            'sample_pages' => array_values(array_filter((array) ($sample['selected_pages'] ?? []), 'is_int')),
            'audio_status' => (string) ($audio['status'] ?? ($document->processing_status === 'completed' ? 'pending' : 'not_started')),
            'audio_duration_ms' => (int) ($audio['duration_ms'] ?? 0),
            'audio_segment_count' => (int) ($audio['segment_count'] ?? 0),
            'fact_count' => $document->facts()->where('source_sha256', $document->source_sha256)->where('verification_status', 'evidence_backed')->count(),
            'reader_ready' => (bool) data_get($structure, 'reader.ready', false),
            'reader_page_count' => (int) data_get($structure, 'reader.page_count', 0),
            'updated_at' => $document->updated_at?->toISOString(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function cancelFilePreflight(Request $request, StoreProduct $product, string $ingestionId)
    {
        $ingestion = StoreProductIngestion::query()
            ->whereKey($ingestionId)
            ->where('product_id', $product->id)
            ->where('user_id', auth()->id())
            ->where('status', 'inspected')
            ->firstOrFail();

        Storage::disk($ingestion->staging_disk ?: 'private')->delete($ingestion->staging_path);
        $ingestion->update(['status' => 'rejected', 'staging_path' => 'cancelled']);

        return response()->json(['success' => true]);
    }

    public function uploadFile(Request $request, StoreProduct $product, UploadSecurityService $security)
    {
        abort(409, 'بارگذاری مستقیم غیرفعال است؛ ابتدا گزارش بررسی اولیه را مشاهده و سپس فایل را تأیید کنید.');
    }

    public function deleteFile(StoreProduct $product, StoreProductFile $file, StorageManager $storage)
    {
        abort_unless($file->product_id === $product->id && $file->purpose === 'product_download', 404);

        [$disk, $path] = DB::transaction(function () use ($product, $file) {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $lockedFile = StoreProductFile::query()
                ->whereKey($file->id)
                ->where('product_id', $lockedProduct->id)
                ->where('purpose', 'product_download')
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProduct->status === 'published' && $lockedFile->is_primary) {
                $hasReplacement = $lockedProduct->files()
                    ->where('purpose', 'product_download')
                    ->where('id', '!=', $lockedFile->id)
                    ->where('is_active', true)
                    ->where('is_primary', true)
                    ->whereIn('scan_status', ['clean', 'structural'])
                    ->exists();
                if (! $hasReplacement) {
                    throw ValidationException::withMessages([
                        'file' => 'این فایل، محتوای اصلی محصول منتشرشده است. ابتدا فایل اصلی جایگزین را بارگذاری و فعال کنید یا محصول را از انتشار خارج کنید.',
                    ]);
                }
            }

            $this->audit('store.product.file_deleted', $lockedProduct, [
                'file_id' => $lockedFile->id,
                'purpose' => $lockedFile->purpose,
            ]);
            $disk = $lockedFile->disk ?: 'private';
            $path = $lockedFile->path;
            $lockedFile->delete();

            return [$disk, $path];
        });

        $storage->delete($disk, $path);

        return back()->with('status', 'فایل حذف شد.');
    }

    public function uploadPreview(Request $request, StoreProduct $product, UploadSecurityService $security)
    {
        abort_unless($product->type !== 'course', 422, 'برای دوره، نمونه‌ها را در ساختار جلسات دوره تعریف کنید.');
        $request->validate([
            'preview' => 'required|file|mimes:jpg,jpeg,png,webp,gif,pdf,docx,xlsx|max:20480',
            'page_number' => 'nullable|integer|min:1|max:500',
            'access_level' => 'nullable|in:sample,full',
        ]);

        $upload = $request->file('preview');
        $extension = strtolower($upload->getClientOriginalExtension());
        $accessLevel = $request->input('access_level', 'sample');
        abort_if($accessLevel === 'full' && $product->download_policy !== 'reader_only', 422, 'محتوای کامل فقط برای محصول با سیاست فقط‌خواندنی قابل ثبت است.');
        $sourcePath = $upload->store('store/quarantine/previews/'.$product->id, 'private');
        $preparedPath = null;
        $sourcePageCount = null;
        $includedPageCount = null;

        try {
            $inspection = $security->inspect($sourcePath, $upload->getMimeType(), 20 * 1024 * 1024, [
                'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf', 'application/zip',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
            abort_unless($inspection['safe'] ?? false, 503, 'اسکن ضدبدافزار آماده نیست؛ پیش‌نمایش ذخیره نشد.');

            $kind = match ($extension) {
                'pdf', 'docx' => 'pdf',
                'xlsx' => 'html',
                default => 'image',
            };
            $mime = $kind === 'pdf' ? 'application/pdf' : ($kind === 'html' ? 'text/html' : $inspection['mime']);
            $sourceBytes = Storage::disk('private')->get($sourcePath);
            $preparedBytes = $sourceBytes;

            if ($extension === 'docx') {
                $preparedBytes = app(StoreController::class)->prepareDocxPreview($sourceBytes);
            }

            if (in_array($extension, ['pdf', 'docx'], true) && $accessLevel === 'sample') {
                $sample = app(\App\Services\StorePdfPreviewPreparer::class)->prepareSample(
                    $preparedBytes,
                    max(1, min(50, (int) ($product->preview_pages ?: 3)))
                );
                $preparedBytes = $sample['bytes'];
                $sourcePageCount = $sample['source_page_count'];
                $includedPageCount = $sample['included_page_count'];
            }

            if ($extension === 'xlsx') {
                $preparedBytes = app(\App\Services\StoreXlsxPreviewRenderer::class)->render(
                    $sourceBytes,
                    '__FARAST_READER_IDENTITY__',
                    $accessLevel === 'sample'
                );
            }

            $directory = 'store/previews/'.$product->id;
            $filename = Str::random(40).'.'.($kind === 'html' ? 'html' : ($kind === 'pdf' ? 'pdf' : $extension));
            $preparedPath = $directory.'/'.$filename;
            abort_unless(Storage::disk('private')->put($preparedPath, $preparedBytes), 503, 'ذخیره نسخه آماده پیش‌نمایش ممکن نشد.');

            Storage::disk('private')->delete($sourcePath);

            DB::transaction(function () use ($product, $preparedPath, $mime, $request, $kind, $accessLevel, $sourcePageCount, $includedPageCount) {
                $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $sort = (int) ($lockedProduct->previews()->max('sort_order') ?? 0) + 1;
                StoreProductPreview::create([
                    'product_id' => $lockedProduct->id,
                    'disk' => 'private',
                    'path' => $preparedPath,
                    'mime' => $mime,
                    'page_number' => $request->input('page_number') ?: $sort,
                    'source_page_count' => $sourcePageCount,
                    'included_page_count' => $includedPageCount,
                    'kind' => $kind,
                    'access_level' => $accessLevel,
                    'watermarked' => true,
                    'is_active' => true,
                    'sort_order' => $sort,
                ]);
                $this->audit('store.product.preview_uploaded', $lockedProduct, [
                    'mime' => $mime,
                    'kind' => $kind,
                    'access_level' => $accessLevel,
                    'source_page_count' => $sourcePageCount,
                    'included_page_count' => $includedPageCount,
                    'sort_order' => $sort,
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk('private')->delete($sourcePath);
            if ($preparedPath) {
                Storage::disk('private')->delete($preparedPath);
            }
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            report($exception);
            abort(503, 'آماده‌سازی امن پیش‌نمایش ناموفق بود؛ فایل اصلی در خوانشگر منتشر نشد.');
        }

        $message = $includedPageCount !== null
            ? 'پیش‌نمایش آماده شد؛ فقط '.$includedPageCount.' صفحه از '.$sourcePageCount.' صفحهٔ سند در نسخهٔ نمونه ذخیره شد.'
            : 'پیش‌نمایش آماده و خصوصی ذخیره شد؛ خوانشگر فقط نسخهٔ آماده را نمایش می‌دهد.';

        return back()->with('status', $message);
    }

    public function uploadPreviewAudio(Request $request, StoreProduct $product, StoreProductPreview $preview, UploadSecurityService $security)
    {
        abort_unless((int) $preview->product_id === (int) $product->id, 404);
        $data = $request->validate([
            'audio' => ['required', 'file', 'max:102400', 'mimes:mp3,m4a,wav,ogg,webm'],
            'timings' => ['required', 'file', 'max:2048', 'mimes:json,txt'],
        ]);

        $decoded = json_decode(file_get_contents($data['timings']->getRealPath()), true);
        abort_unless(is_array($decoded) && array_is_list($decoded) && count($decoded) > 0 && count($decoded) <= 100000, 422, 'فایل زمان‌بندی باید آرایه‌ای از قطعه‌های متنی باشد.');

        $timings = [];
        $previousStart = -1.0;
        foreach ($decoded as $index => $item) {
            abort_unless(is_array($item)
                && isset($item['text'], $item['start'], $item['end'])
                && is_string($item['text'])
                && trim($item['text']) !== ''
                && is_numeric($item['start'])
                && is_numeric($item['end']), 422, 'ساختار زمان‌بندی در ردیف '.($index + 1).' معتبر نیست.');
            $start = (float) $item['start'];
            $end = (float) $item['end'];
            abort_unless($start >= 0 && $end > $start && $start >= $previousStart, 422, 'زمان‌های شروع و پایان باید معتبر و مرتب باشند.');
            $timings[] = [
                'text' => trim($item['text']),
                'start' => round($start, 3),
                'end' => round($end, 3),
                'page' => max(1, (int) ($item['page'] ?? 1)),
            ];
            $previousStart = $start;
        }

        $audio = $data['audio'];
        $extension = strtolower($audio->getClientOriginalExtension());
        $mime = $audio->getMimeType() ?: 'application/octet-stream';
        $quarantinePath = $audio->store('store/quarantine/reader-audio/'.$product->id, 'private');
        $path = 'store/reader-audio/'.$product->id.'/'.Str::random(40).'.'.$extension;
        $databaseCommitted = false;
        try {
            $inspection = $security->inspect($quarantinePath, $mime, 100 * 1024 * 1024, [
                'audio/mpeg', 'audio/mp4', 'audio/wav', 'audio/x-wav',
                'audio/ogg', 'audio/webm', 'application/ogg',
            ]);
            abort_unless($inspection['safe'] ?? false, 503, 'اسکن امنیتی صوت آماده نیست؛ فایل ذخیره نشد.');
            abort_unless(
                hash_equals((string) $inspection['checksum'], (string) hash_file('sha256', $audio->getRealPath())),
                409,
                'محتوای صوت هنگام انتقال تغییر کرده است.'
            );
            abort_unless(Storage::disk('private')->copy($quarantinePath, $path), 503, 'ذخیره فایل صوتی ممکن نشد.');

            [$oldDisk, $oldPath] = DB::transaction(function () use ($product, $preview, $path, $mime, $timings) {
                $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $lockedPreview = StoreProductPreview::query()
                    ->whereKey($preview->id)
                    ->where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                $old = [$lockedPreview->audio_disk ?: 'private', $lockedPreview->audio_path];
                $lockedPreview->forceFill([
                    'audio_disk' => 'private',
                    'audio_path' => $path,
                    'audio_mime' => $mime,
                    'audio_timing' => $timings,
                ])->save();
                $this->audit('store.product.preview_audio_uploaded', $lockedProduct, [
                    'preview_id' => $lockedPreview->id,
                    'timing_segments' => count($timings),
                    'audio_mime' => $mime,
                ]);

                return $old;
            });
            $databaseCommitted = true;
            if ($oldPath) {
                Storage::disk($oldDisk)->delete($oldPath);
            }
        } catch (Throwable $exception) {
            if (! $databaseCommitted) {
                Storage::disk('private')->delete($path);
            }
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            throw $exception;
        } finally {
            Storage::disk('private')->delete($quarantinePath);
        }

        return back()->with('status', 'صوت و زمان‌بندی همگام‌سازی برای این پیش‌نمایش ذخیره شد.');
    }

    public function uploadCover(Request $request, StoreProduct $product, UploadSecurityService $security, StorageManager $storage)
    {
        $request->validate(['cover' => 'required|image|mimes:jpg,jpeg,png,webp|max:8192']);
        $upload = $request->file('cover');
        $temporaryPath = $upload->store('store/quarantine/covers/'.$product->id, 'private');
        $managed = null;

        try {
            $inspection = $security->inspect($temporaryPath, $upload->getMimeType(), 8 * 1024 * 1024, [
                'image/jpeg', 'image/png', 'image/webp',
            ]);
            abort_unless($inspection['safe'] ?? false, 503, 'اسکن امنیتی آماده نیست؛ کاور ذخیره نشد.');
            abort_unless(hash_equals($inspection['checksum'], (string) hash_file('sha256', $upload->getRealPath())), 409, 'محتوای کاور هنگام انتقال تغییر کرده است.');

            $managed = $storage->storeUploadedFile(
                $upload,
                StorageManager::NON_CRITICAL,
                'store-cover',
                StoreProduct::class,
                (int) $product->id,
                (int) $product->id,
                'public'
            );
            $publicPath = 'storage/managed/'.$managed['managed_file_id'];

            $oldPath = DB::transaction(function () use ($product, $publicPath, $inspection, $managed, $storage) {
                $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $oldPath = (string) $lockedProduct->cover_path;
                $metadata = $lockedProduct->metadata ?? [];
                $supervisorMeta = (array) data_get($metadata, 'ai_supervisor', []);
                $assetReviews = (array) data_get($supervisorMeta, 'asset_reviews', []);
                unset($assetReviews['cover']);
                if ($assetReviews === []) unset($supervisorMeta['asset_reviews']);
                else $supervisorMeta['asset_reviews'] = $assetReviews;
                $metadata['ai_supervisor'] = $supervisorMeta;
                $lockedProduct->update(['cover_path' => $publicPath, 'metadata' => $metadata]);
                $storage->bindReference((int) $managed['managed_file_id'], StoreProduct::class, (int) $lockedProduct->id, (int) $lockedProduct->id);
                $this->audit('store.product.cover_updated', $lockedProduct, ['mime' => $inspection['mime'], 'sha256' => $inspection['checksum'], 'managed_file_id' => $managed['managed_file_id']]);
                return $oldPath;
            });

            try {
                if (preg_match('#^storage/managed/([0-9]+)$#', $oldPath, $matches)) {
                    $oldManaged = StorageManagedFile::find((int) $matches[1]);
                    if ($oldManaged) {
                        $oldDisk = (string) data_get($oldManaged->metadata, 'disk', $oldManaged->storage_volume_id ? 'storage_volume:'.$oldManaged->storage_volume_id : 'private');
                        $storage->delete($oldDisk, $oldManaged->file_key);
                    }
                } elseif ($oldPath !== '' && Str::startsWith($oldPath, 'storage/store/covers/'.$product->id.'/')) {
                    Storage::disk('public')->delete(Str::after($oldPath, 'storage/'));
                }
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }
        } catch (Throwable $exception) {
            if ($managed) {
                try {
                    $disk = (string) ($managed['disk'] ?? 'private');
                    $storage->delete($disk, (string) $managed['path']);
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }
            Storage::disk('private')->delete($temporaryPath);
            if ($exception instanceof ValidationException) throw $exception;
            report($exception);
            abort(503, 'بارگذاری کاور به دلیل ناموفق بودن بررسی امنیتی یا ذخیره‌سازی متوقف شد.');
        }

        Storage::disk('private')->delete($temporaryPath);
        return back()->with('status', 'کاور محصول در فضای ذخیره‌سازی امن مرکزی ثبت شد.');
    }

    public function uploadImage(Request $request, StoreProduct $product, UploadSecurityService $security, StorageManager $storage)
    {
        $data = $request->validate([
            'image' => 'required|image|mimes:jpg,jpeg,png,webp|max:8192',
            'alt' => 'nullable|string|max:180',
        ]);
        $upload = $request->file('image');
        $temporaryPath = $upload->store('store/quarantine/product-images/'.$product->id, 'private');
        $managed = null;

        try {
            $inspection = $security->inspect($temporaryPath, $upload->getMimeType(), 8 * 1024 * 1024, [
                'image/jpeg', 'image/png', 'image/webp',
            ]);
            abort_unless($inspection['safe'] ?? false, 503, 'اسکن امنیتی آماده نیست؛ تصویر ذخیره نشد.');
            abort_unless(hash_equals($inspection['checksum'], (string) hash_file('sha256', $upload->getRealPath())), 409, 'محتوای تصویر هنگام انتقال تغییر کرده است.');

            $managed = $storage->storeUploadedFile(
                $upload,
                StorageManager::NON_CRITICAL,
                'store-product-image',
                StoreProductImage::class,
                null,
                (int) $product->id,
                'public'
            );
            $publicPath = 'storage/managed/'.$managed['managed_file_id'];

            DB::transaction(function () use ($product, $data, $publicPath, $inspection, $managed, $storage) {
                $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $sort = (int) ($lockedProduct->images()->max('sort_order') ?? 0) + 1;
                $image = $lockedProduct->images()->create([
                    'path' => $publicPath,
                    'alt' => $data['alt'] ?: $lockedProduct->title,
                    'kind' => 'image',
                    'sort_order' => $sort,
                    'is_active' => true,
                ]);
                $storage->bindReference((int) $managed['managed_file_id'], StoreProductImage::class, (int) $image->id, (int) $lockedProduct->id);
                $this->audit('store.product.image_uploaded', $lockedProduct, [
                    'image_id' => $image->id,
                    'managed_file_id' => $managed['managed_file_id'],
                    'mime' => $inspection['mime'],
                    'sha256' => $inspection['checksum'],
                ]);
            });
        } catch (Throwable $exception) {
            if ($managed) {
                try {
                    $storage->delete((string) ($managed['disk'] ?? 'private'), (string) $managed['path']);
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }
            Storage::disk('private')->delete($temporaryPath);
            if ($exception instanceof ValidationException) throw $exception;
            report($exception);
            abort(503, 'بارگذاری تصویر به دلیل ناموفق بودن بررسی امنیتی یا ذخیره‌سازی متوقف شد.');
        }

        Storage::disk('private')->delete($temporaryPath);
        return back()->with('status', 'تصویر گالری در فضای ذخیره‌سازی امن مرکزی ثبت شد.');
    }

    public function deleteImage(StoreProduct $product, StoreProductImage $image, StorageManager $storage)
    {
        abort_unless($image->product_id === $product->id, 404);

        $path = DB::transaction(function () use ($product, $image) {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $lockedImage = $lockedProduct->images()->whereKey($image->id)->lockForUpdate()->firstOrFail();
            $path = (string) $lockedImage->path;
            $this->audit('store.product.image_deleted', $lockedProduct, ['image_id' => $lockedImage->id]);
            $lockedImage->delete();
            return $path;
        });

        if (preg_match('#^storage/managed/([0-9]+)$#', $path, $matches)) {
            $managed = StorageManagedFile::find((int) $matches[1]);
            if ($managed) {
                $disk = (string) data_get($managed->metadata, 'disk', $managed->storage_volume_id ? 'storage_volume:'.$managed->storage_volume_id : 'private');
                $storage->delete($disk, $managed->file_key);
            }
        } else {
            $ownedPrefix = 'storage/store/product-images/'.$product->id.'/';
            if (Str::startsWith($path, $ownedPrefix)) Storage::disk('public')->delete(Str::after($path, 'storage/'));
        }

        return back()->with('status', 'تصویر گالری حذف شد.');
    }

    public function deletePreview(StoreProduct $product, StoreProductPreview $preview)
    {
        abort_unless($preview->product_id === $product->id, 404);
        [$disk, $path, $audioDisk, $audioPath] = DB::transaction(function () use ($product, $preview) {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $lockedPreview = $lockedProduct->previews()->whereKey($preview->id)->lockForUpdate()->firstOrFail();
            $this->audit('store.product.preview_deleted', $lockedProduct, ['preview_id' => $lockedPreview->id]);
            $disk = $lockedPreview->disk ?: 'private';
            $path = $lockedPreview->path;
            $audioDisk = $lockedPreview->audio_disk ?: 'private';
            $audioPath = $lockedPreview->audio_path;
            $lockedPreview->delete();

            return [$disk, $path, $audioDisk, $audioPath];
        });
        Storage::disk($disk)->delete($path);
        if ($audioPath) {
            Storage::disk($audioDisk)->delete($audioPath);
        }

        return back()->with('status', 'پیش‌نمایش حذف شد.');
    }

    public function storeTag(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'slug' => 'nullable|string|max:120',
        ]);
        $base = Str::slug($data['slug'] ?: $data['name']) ?: 'tag-'.Str::random(6);
        $slug = $base;
        $suffix = 1;
        while (StoreTag::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }
        $tag = StoreTag::firstOrCreate(
            ['slug' => $slug],
            ['name' => $data['name']]
        );

        if ($request->expectsJson()) {
            return response()->json(['id' => $tag->id, 'name' => $tag->name], 201);
        }

        return back()->with('status', 'برچسب ذخیره شد؛ اکنون می‌توانید آن را به محصول اختصاص دهید.');
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:160',
            'slug' => 'nullable|string|max:180',
        ]);
        $slug = Str::slug($data['slug'] ?: $data['name']) ?: 'cat-'.Str::random(6);
        $category = StoreCategory::firstOrCreate(
            ['slug' => $slug],
            ['name' => $data['name'], 'is_active' => true, 'sort_order' => 0]
        );

        if ($request->expectsJson()) {
            return response()->json(['id' => $category->id, 'name' => $category->name], 201);
        }

        return back()->with('status', 'دسته ذخیره شد.');
    }

    private function audit(string $eventType, StoreProduct $product, array $meta = []): void
    {
        app(\App\Services\AuditEventService::class)->record(
            $eventType,
            auth()->id(),
            null,
            'store_product',
            $product->id,
            $meta,
            'admin_console'
        );
    }

    private function validated(Request $request, ?StoreProduct $product = null): array
    {
        $data = $request->validate([
            'category_id' => 'required|exists:store_categories,id',
            'title' => 'required|string|max:220',
            'slug' => 'nullable|string|max:240',
            'sku' => 'nullable|string|max:80|unique:store_products,sku,'.($product?->id ?? 'NULL'),
            'type' => 'required|in:digital_file,course',
            'short_description' => 'nullable|string|max:2000',
            'description' => 'nullable|string|max:20000',
            'price_rials' => 'required|integer|min:0|max:999999999999',
            'cost_price_rials' => 'nullable|integer|min:0|lte:price_rials',
            'marketing_min_margin_rials' => 'nullable|integer|min:0|max:999999999999',
            'compare_at_price_rials' => 'nullable|integer|min:0|gt:price_rials',
            'status' => 'required|in:draft,published,archived',
            'featured' => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0|max:999999',
            'preview_pages' => 'nullable|integer|min:0|max:50',
            'license_type' => 'nullable|string|max:60',
            'download_policy' => 'sometimes|in:signed,reader_only',
            'version' => 'nullable|string|max:60',
            'seo_title' => 'nullable|string|max:220',
            'seo_description' => 'nullable|string|max:320',
            'seo_focus_keyword' => 'nullable|string|max:120',
            'seo_secondary_keywords' => 'nullable|string|max:1000',
            'ai_content_source_fingerprints' => 'nullable|string|max:12000',
            'ai_content_signature' => 'nullable|string|size:64',
            'ai_content_request_id' => 'nullable|string|max:64',
            'ai_content_model' => 'nullable|string|max:120',
            'ai_content_field_evidence' => 'nullable|string|max:12000',
            'tag_ids' => 'sometimes|array|max:30',
            'tag_ids.*' => 'integer|distinct|exists:store_tags,id',
            'ai_supervisor.enabled' => 'nullable|boolean',
            'ai_supervisor.mode' => 'nullable|in:suggest,review_gate',
            'ai_supervisor.checks.content' => 'nullable|boolean',
            'ai_supervisor.checks.pricing' => 'nullable|boolean',
            'ai_supervisor.checks.seo' => 'nullable|boolean',
            'ai_supervisor.checks.media' => 'nullable|boolean',
            'ai_supervisor.checks.policy' => 'nullable|boolean',
            'ai_supervisor.checks.course' => 'nullable|boolean',
            'ai_supervisor.instructions' => 'nullable|string|max:4000',
        ]);
        $existingMetadata = $product?->metadata ?? [];
        $data['metadata'] = $existingMetadata;
        if ($request->has('seo_focus_keyword') || $request->has('seo_secondary_keywords')) {
            $seo = (array) data_get($existingMetadata, 'seo', []);
            if ($request->has('seo_focus_keyword')) {
                $seo['focus_keyword'] = trim((string) $request->input('seo_focus_keyword', ''));
            }
            if ($request->has('seo_secondary_keywords')) {
                $seo['secondary_keywords'] = collect(preg_split('/[,،\\n]+/u', (string) $request->input('seo_secondary_keywords', '')) ?: [])
                    ->map(fn ($keyword) => trim($keyword))
                    ->filter()
                    ->unique(fn ($keyword) => mb_strtolower($keyword))
                    ->take(10)
                    ->values()
                    ->all();
            }
            $data['metadata'] = array_merge($existingMetadata, ['seo' => $seo]);
        }
        if ($request->has('ai_supervisor')) {
            $supervisorChecks = [
                'content' => $request->boolean('ai_supervisor.checks.content'),
                'pricing' => $request->boolean('ai_supervisor.checks.pricing'),
                'seo' => $request->boolean('ai_supervisor.checks.seo'),
                'media' => $request->boolean('ai_supervisor.checks.media'),
                'policy' => $request->boolean('ai_supervisor.checks.policy'),
                'course' => $request->boolean('ai_supervisor.checks.course'),
            ];
            $data['metadata'] = array_merge($data['metadata'] ?? $existingMetadata, [
                'ai_supervisor' => [
                    'enabled' => $request->boolean('ai_supervisor.enabled'),
                    'mode' => $request->input('ai_supervisor.mode', 'suggest'),
                    'checks' => $supervisorChecks,
                    'instructions' => trim((string) $request->input('ai_supervisor.instructions', '')),
                    'configuration_version' => 1,
                ],
            ]);
        }
        $data['tag_ids'] = $request->input('tag_ids', []);
        $data['featured'] = $request->boolean('featured');
        $data['sort_order'] = $data['sort_order'] ?? 0;
        $data['preview_pages'] = $data['preview_pages'] ?? 3;

        return $data;
    }

    private function uniqueSku(): string
    {
        do {
            $sku = 'PRD-'.Str::upper(Str::random(12));
        } while (StoreProduct::query()->where('sku', $sku)->exists());

        return $sku;
    }

    private function uniqueSlug(string $title, ?string $slug = null, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug ?: $title) ?: 'product-'.Str::random(6);
        $candidate = $base;
        $i = 1;
        while (StoreProduct::where('slug', $candidate)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $candidate = $base.'-'.$i++;
        }

        return $candidate;
    }
}
