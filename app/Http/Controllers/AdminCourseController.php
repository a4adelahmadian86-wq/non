<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessProductDocument;
use App\Models\StoreCourse;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseSection;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Models\User;
use App\Models\StorageManagedFile;
use App\Services\UploadSecurityService;
use App\Services\Storage\StorageManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class AdminCourseController extends Controller
{
    private function assertCourse(StoreProduct $product): StoreCourse
    {
        abort_unless($product->type === 'course', 404, 'این محصول از نوع دوره آموزشی نیست.');

        return StoreCourse::firstOrCreate(['product_id' => $product->id]);
    }

    /**
     * Lock the canonical course row before checking enrollments. Enrollment
     * issuance takes the same course lock, so a learner cannot be enrolled
     * between this check and a curriculum mutation.
     */
    private function lockCourseWithoutEnrollments(StoreCourse $course): StoreCourse
    {
        $lockedCourse = StoreCourse::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
        abort_if(
            DB::table('store_course_enrollments')->where('course_id', $lockedCourse->id)->exists(),
            409,
            'این دوره ثبت‌نام فعال یا سابقه ثبت‌نام دارد. تا زمان پشتیبانی از نسخه‌بندی دوره، ساختار آموزشیِ تحویل‌شده قابل تغییر نیست.'
        );

        return $lockedCourse;
    }

    private function markCoursePublicationStaleIfPublished(StoreProduct $product, string $reason): void
    {
        if ($product->status !== 'published') {
            return;
        }

        $metadata = (array) ($product->metadata ?? []);
        $workflow = (array) data_get($metadata, 'publication_workflow', []);
        $workflow = array_replace($workflow, [
            'status' => 'stale',
            'publication_authorized' => false,
            'automated_publication' => false,
            'invalidated_at' => now()->toISOString(),
            'invalidation_reason' => $reason,
        ]);
        $metadata['publication_workflow'] = $workflow;

        $product->forceFill([
            'status' => 'draft',
            'published_at' => null,
            'metadata' => $metadata,
        ])->save();

        $this->audit('store.course.publication_invalidated_by_content_change', $product, [
            'reason' => $reason,
            'workflow_status' => 'stale',
        ]);
    }

    public function edit(StoreProduct $product)
    {
        $course = $this->assertCourse($product);
        $product->loadMissing('seller');
        $course->load([
            'sections.lessons.resources',
            'instructors',
            'owner',
            'instructorAssignments.instructor',
            'instructorAssignments.assigner',
            'instructorAssignments.revoker',
        ]);
        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        $availableInstructors = collect();
        $availableOwners = collect();
        if ($routePrefix === 'admin') {
            $availableOwners = User::query()->where('is_blocked', false)->orderBy('name')->get(['id', 'name', 'mobile']);
            $availableInstructors = User::query()
                ->where('is_blocked', false)
                ->whereIn('id', DB::table('role_assignments')
                    ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
                    ->where('roles.key', 'course_instructor')
                    ->where('roles.is_active', true)
                    ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                    ->where(fn ($query) => $query->whereNull('role_assignments.expires_at')->orWhere('role_assignments.expires_at', '>', now()))
                    ->select('role_assignments.user_id'))
                ->orderBy('name')
                ->get(['id', 'name', 'mobile']);
        }
        $courseLevelResources = $product->files()
            ->where('purpose', 'course_resource')
            ->whereNull('course_lesson_id')
            ->where('is_active', true)
            ->orderBy('created_at')
            ->get();

        return view('admin.store.course', compact('product', 'course', 'courseLevelResources', 'routePrefix', 'availableInstructors', 'availableOwners'));
    }

    public function update(Request $request, StoreProduct $product)
    {
        $course = $this->assertCourse($product);
        $data = $request->validate([
            'subtitle' => 'nullable|string|max:220',
            'instructor_name' => 'nullable|string|max:160',
            'level' => ['required', Rule::in(['beginner', 'intermediate', 'advanced', 'all'])],
            'language' => 'required|string|size:2',
            'duration_minutes' => 'nullable|integer|min:0|max:100000',
            'access_duration_days' => 'nullable|integer|min:1|max:36500',
            'certificate_enabled' => 'nullable|boolean',
            'certificate_min_completion_percent' => 'required|integer|min:1|max:100',
            'certificate_min_attendance_percent' => 'sometimes|required|integer|min:0|max:100',
            'certificate_requires_instructor_approval' => 'sometimes|boolean',
            'drip_enabled' => 'nullable|boolean',
            'default_media_delivery_policy' => ['sometimes', 'required', Rule::in(['legacy', 'stream_only', 'downloadable'])],
        ]);

        $data['certificate_enabled'] = $request->boolean('certificate_enabled');
        if ($request->has('certificate_requires_instructor_approval')) {
            $data['certificate_requires_instructor_approval'] = $request->boolean('certificate_requires_instructor_approval');
        }
        $data['drip_enabled'] = $request->boolean('drip_enabled');

        DB::transaction(function () use ($course, $product, $data): void {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $lockedCourse = StoreCourse::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $defaultMediaPolicyBefore = data_get($lockedCourse->settings, 'default_media_delivery_policy', 'stream_only');
            $defaultMediaPolicy = $data['default_media_delivery_policy'] ?? $defaultMediaPolicyBefore;
            $courseData = $data;
            unset($courseData['default_media_delivery_policy']);

            $lockedCourse->settings = array_merge((array) $lockedCourse->settings, [
                'default_media_delivery_policy' => $defaultMediaPolicy,
            ]);
            $lockedCourse->fill($courseData);

            $policyFields = [
                'certificate_enabled',
                'certificate_min_completion_percent',
                'certificate_min_attendance_percent',
                'certificate_requires_instructor_approval',
                'drip_enabled',
            ];
            $policyChanged = array_intersect($policyFields, array_keys($lockedCourse->getDirty())) !== []
                || $defaultMediaPolicy !== data_get($course->settings, 'default_media_delivery_policy', 'stream_only');
            $dirtyCourseFields = array_keys($lockedCourse->getDirty());
            $courseSettingsChanged = array_diff($dirtyCourseFields, ['settings']) !== []
                || $defaultMediaPolicy !== $defaultMediaPolicyBefore;

            if (
                $policyChanged
                && DB::table('store_course_enrollments')->where('course_id', $lockedCourse->id)->exists()
            ) {
                abort(409, 'سیاست‌های دسترسی، سهمیه زمانی و گواهی پس از ثبت‌نام فراگیران قابل تغییر نیستند؛ برای تغییر آن‌ها به نسخه جدید دوره نیاز است.');
            }

            $lockedCourse->save();
            if ($courseSettingsChanged) {
                $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_settings_updated');
                $this->audit('store.course.settings_updated', $lockedProduct, [
                    'course_id' => $lockedCourse->id,
                    'default_media_delivery_policy' => $defaultMediaPolicy,
                ]);
            }
        }, 3);

        return back()->with('status', 'تنظیمات دوره ذخیره شد. اگر دوره منتشرشده بود، برای انتشار دوباره باید بررسی شود.');
    }

    public function storeSection(Request $request, StoreProduct $product)
    {
        $course = $this->assertCourse($product);
        $data = $request->validate([
            'title' => 'required|string|max:180',
            'description' => 'nullable|string|max:2000',
            'sort_order' => 'nullable|integer|min:0|max:999999',
        ]);

        DB::transaction(function () use ($course, $product, $data): void {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $lockedCourse = $this->lockCourseWithoutEnrollments($course);
            $section = $lockedCourse->sections()->create($data + ['sort_order' => $data['sort_order'] ?? 0]);
            $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_section_created');
            $this->audit('store.course.section_created', $lockedProduct, ['section_id' => $section->id]);
        }, 3);

        return back()->with('status', 'فصل جدید اضافه شد.');
    }

    public function updateSection(Request $request, StoreProduct $product, StoreCourseSection $section)
    {
        $course = $this->assertCourse($product);
        abort_unless($section->course_id === $course->id, 404);
        $data = $request->validate([
            'title' => 'required|string|max:180',
            'description' => 'nullable|string|max:2000',
            'sort_order' => 'required|integer|min:0|max:999999',
        ]);

        DB::transaction(function () use ($course, $product, $section, $data): void {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->lockCourseWithoutEnrollments($course);
            $lockedSection = StoreCourseSection::query()->whereKey($section->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedSection->course_id === (int) $course->id, 404);
            $lockedSection->update($data);
            $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_section_updated');
            $this->audit('store.course.section_updated', $lockedProduct, ['section_id' => $lockedSection->id]);
        }, 3);

        return back()->with('status', 'فصل به‌روزرسانی شد.');
    }

    public function deleteSection(StoreProduct $product, StoreCourseSection $section)
    {
        $course = $this->assertCourse($product);
        abort_unless($section->course_id === $course->id, 404);

        $result = DB::transaction(function () use ($product, $course, $section): string {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->lockCourseWithoutEnrollments($course);
            $lockedSection = StoreCourseSection::query()->whereKey($section->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedSection->course_id === (int) $course->id, 404);
            $lessonIds = $lockedSection->lessons()->pluck('id');

            if ($this->lessonSetHasPreservedHistory($lockedProduct, $course, $lessonIds)) {
                StoreCourseLesson::query()->whereIn('id', $lessonIds)->update(['is_published' => false]);
                $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_section_archived');
                $this->audit('store.course.section_archived', $lockedProduct, [
                    'section_id' => $lockedSection->id,
                    'lesson_ids' => $lessonIds->all(),
                    'reason' => 'preserve_existing_dependencies',
                ]);

                return 'archived';
            }

            $this->audit('store.course.section_deleted', $lockedProduct, [
                'section_id' => $lockedSection->id,
                'lesson_ids' => $lessonIds->all(),
            ]);
            $this->deleteLessonFiles($lockedProduct, $lessonIds);
            $lockedSection->delete();
            $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_section_deleted');

            return 'deleted';
        }, 3);

        return back()->with('status', $result === 'archived'
            ? 'این فصل وابستگی تاریخی دارد؛ از مسیر انتشار خارج شد و سوابق آن حفظ شدند.'
            : 'فصل خالی و بدون سابقه حذف شد. انتشار دوره پس از تغییر محتوا نیازمند بررسی مجدد است.');
    }

    public function storeLesson(Request $request, StoreProduct $product, StoreCourseSection $section)
    {
        $course = $this->assertCourse($product);
        abort_unless($section->course_id === $course->id, 404);
        $data = $request->validate($this->lessonRules());
        $data['slug'] = $this->uniqueLessonSlug($data['title']);
        $data['is_preview'] = $request->boolean('is_preview');
        $data['is_published'] = $request->boolean('is_published');

        DB::transaction(function () use ($course, $product, $section, $data): void {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->lockCourseWithoutEnrollments($course);
            $lockedSection = StoreCourseSection::query()->whereKey($section->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $lockedSection->course_id === (int) $course->id, 404);
            $lesson = $lockedSection->lessons()->create($data);
            $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_lesson_created');
            $this->audit('store.course.lesson_created', $lockedProduct, ['section_id' => $lockedSection->id, 'lesson_id' => $lesson->id]);
        }, 3);

        return back()->with('status', 'جلسه جدید ایجاد شد.');
    }

    public function updateLesson(Request $request, StoreProduct $product, StoreCourseLesson $lesson)
    {
        $course = $this->assertCourse($product);
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);
        $data = $request->validate($this->lessonRules());
        $data['is_preview'] = $request->boolean('is_preview');
        $data['is_published'] = $request->boolean('is_published');

        DB::transaction(function () use ($course, $product, $lesson, $data): void {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->lockCourseWithoutEnrollments($course);
            $lockedLesson = StoreCourseLesson::query()->whereKey($lesson->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedLesson->section()->where('course_id', $course->id)->exists(), 404);
            $lockedLesson->update($data);
            $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_lesson_updated');
            $this->audit('store.course.lesson_updated', $lockedProduct, [
                'lesson_id' => $lockedLesson->id,
                'is_published' => $lockedLesson->is_published,
            ]);
        }, 3);

        return back()->with('status', 'جلسه به‌روزرسانی شد. انتشار دوره پس از تغییر محتوا نیازمند بررسی مجدد است.');
    }

    public function deleteLesson(StoreProduct $product, StoreCourseLesson $lesson)
    {
        $course = $this->assertCourse($product);
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);

        $result = DB::transaction(function () use ($product, $course, $lesson): string {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->lockCourseWithoutEnrollments($course);
            $lockedLesson = StoreCourseLesson::query()->whereKey($lesson->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedLesson->section()->where('course_id', $course->id)->exists(), 404);
            $lessonIds = collect([$lockedLesson->id]);

            if ($this->lessonSetHasPreservedHistory($lockedProduct, $course, $lessonIds)) {
                $lockedLesson->update(['is_published' => false]);
                $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_lesson_archived');
                $this->audit('store.course.lesson_archived', $lockedProduct, [
                    'lesson_id' => $lockedLesson->id,
                    'reason' => 'preserve_existing_dependencies',
                ]);

                return 'archived';
            }

            $this->audit('store.course.lesson_deleted', $lockedProduct, ['lesson_id' => $lockedLesson->id]);
            $this->deleteLessonFiles($lockedProduct, $lessonIds);
            $lockedLesson->delete();
            $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_lesson_deleted');

            return 'deleted';
        }, 3);

        return back()->with('status', $result === 'archived'
            ? 'این جلسه وابستگی تاریخی دارد؛ از مسیر انتشار خارج شد و برای حفظ سوابق حذف نشد.'
            : 'جلسه خالی و بدون سابقه حذف شد. انتشار دوره پس از تغییر محتوا نیازمند بررسی مجدد است.');
    }

    public function uploadResource(Request $request, StoreProduct $product, StoreCourseLesson $lesson, UploadSecurityService $security, StorageManager $storage)
    {
        $course = $this->assertCourse($product);
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);
        $request->validate([
            'file' => 'required|file|max:262144',
        ]);

        $upload = $request->file('file');
        $path = $upload->store('store/products/'.$product->id.'/lessons/'.$lesson->id, 'private');
        try {
            $inspection = $security->inspect($path, $upload->getMimeType(), 256 * 1024 * 1024);
            abort_unless($inspection['safe'] ?? false, 422, 'بررسی ساختاری داخلی فایل کامل نشد؛ فایل تا رفع مانع قابل استفاده نیست.');

            $managed = $storage->adoptExistingPrivate(
                $path,
                $upload->getClientOriginalName(),
                (string) $inspection['mime'],
                (int) $inspection['size'],
                'course-resources',
                StoreProductFile::class,
                null,
                (int) $product->id,
                StorageManager::CRITICAL
            );
            $documentId = null;
            $resourceRecord = null;
            $antivirusClean = ($inspection['antivirus_status'] ?? null) === 'clean';
            $scanStatus = $antivirusClean && ($inspection['risk_level'] ?? 'low') !== 'warning' ? 'clean' : (($inspection['risk_level'] ?? 'low') === 'warning' ? 'warning' : 'structural');
            $securityFailureCode = $antivirusClean ? 'security_review_required' : 'antivirus_scan_required';
            $processingStatus = $scanStatus !== 'clean'
                ? 'awaiting_security_scan'
                : (((int) $inspection['size'] <= 25 * 1024 * 1024) ? 'queued' : 'awaiting_provider');
            DB::transaction(function () use ($product, $lesson, $upload, $inspection, $path, $managed, &$documentId, &$resourceRecord, $processingStatus, $scanStatus, $securityFailureCode, $course) {
                $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
                $lockedCourse = $this->lockCourseWithoutEnrollments($course);
                $isMediaResource = str_starts_with((string) $inspection['mime'], 'video/') || str_starts_with((string) $inspection['mime'], 'audio/');
                $resource = StoreProductFile::create([
                    'product_id' => $lockedProduct->id,
                    'course_lesson_id' => $lesson->id,
                    'purpose' => 'lesson_resource',
                    'delivery_policy' => $isMediaResource ? data_get($lockedCourse->settings, 'default_media_delivery_policy', 'stream_only') : 'legacy',
                    'version' => $lockedProduct->version,
                    'disk' => $managed['disk'],
                    'path' => $managed['path'],
                    'original_name' => $upload->getClientOriginalName(),
                    'mime' => $inspection['mime'],
                    'size_bytes' => $inspection['size'],
                    'sha256' => $inspection['checksum'],
                    'is_primary' => false,
                    'is_active' => true,
                    'scan_status' => $scanStatus,
                    'scan_engine' => $scanStatus === 'clean' ? ($inspection['antivirus_engine'] ?? 'clamav') : ($inspection['scan'] ?? 'farast_static_v1'),
                    'scanned_at' => now(),
                ]);
                $resourceRecord = $resource;
                $documentId = DB::table('store_product_documents')->insertGetId([
                    'product_id' => $product->id,
                    'product_file_id' => $resource->id,
                    'source_sha256' => $resource->sha256,
                    'processing_status' => $processingStatus,
                    'failure_code' => $processingStatus === 'awaiting_security_scan' ? $securityFailureCode : ($processingStatus === 'awaiting_provider' ? 'ai_processing_size_limit' : null),
                    'detected_type' => null,
                    'page_count' => null,
                    'character_count' => 0,
                    'word_count' => 0,
                    'structure_json' => json_encode([
                        'preflight' => ['mime' => $resource->mime, 'size_bytes' => $resource->size_bytes],
                        'audio' => ['status' => 'not_applicable'],
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_lesson_resource_uploaded');
                $this->audit('store.course.resource_uploaded', $lockedProduct, [
                    'lesson_id' => $lesson->id,
                    'file_id' => $resource->id,
                    'document_id' => $documentId,
                    'mime' => $resource->mime,
                    'size_bytes' => $resource->size_bytes,
                    'sha256' => $resource->sha256,
                    'processing_status' => $processingStatus,
                ]);
            });
            $storage->bindReference((int) $managed['managed_file_id'], StoreProductFile::class, (int) $resourceRecord->id, (int) $product->id);
            Storage::disk('private')->delete($path);
        } catch (Throwable $exception) {
            if (isset($managed)) $storage->delete($managed['disk'], $managed['path']);
            Storage::disk('private')->delete($path);
            if (
                $exception instanceof \Illuminate\Validation\ValidationException
                || $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
            ) {
                throw $exception;
            }
            abort(503, 'بارگذاری به دلیل ناموفق بودن بررسی امنیتی متوقف شد.');
        }

        $dispatchFailed = false;
        if ($documentId && $processingStatus === 'queued') {
            try {
                ProcessProductDocument::dispatch((int) $documentId);
            } catch (Throwable $exception) {
                DB::table('store_product_documents')->where('id', $documentId)->update([
                    'processing_status' => 'failed',
                    'failure_code' => 'queue_dispatch_failed',
                    'updated_at' => now(),
                ]);
                report($exception);
                $dispatchFailed = true;
            }
        }

        return back()->with('status', $dispatchFailed
            ? 'منبع آموزشی ذخیره شد، اما صف پردازش در دسترس نبود؛ وضعیت پردازش برای بررسی ثبت شده است.'
            : ($processingStatus === 'queued'
                ? 'منبع آموزشی پس از تأیید آنتی‌ویروس ذخیره شد و پردازش دانش آن در صف قرار گرفت.'
                : ($processingStatus === 'awaiting_security_scan'
                    ? 'منبع آموزشی ذخیره شد، اما تا تکمیل بررسی امنیتی برای فراگیر قابل تحویل یا پردازش نیست.'
                    : 'منبع آموزشی ذخیره شد؛ به دلیل عبور از سقف پردازش فعلی، تحلیل کامل تا فراهم‌شدن مسیر مناسب فعال نیست.')));
    }

    public function attachIntakeResource(Request $request, StoreProduct $product, StoreCourseLesson $lesson, StoreProductFile $file)
    {
        $course = $this->assertCourse($product);
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);

        DB::transaction(function () use ($product, $lesson, $file, $course) {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $lockedCourse = $this->lockCourseWithoutEnrollments($course);
            $lockedFile = StoreProductFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            abort_unless(
                (int) $lockedFile->product_id === (int) $product->id
                    && $lockedFile->purpose === 'course_resource'
                    && $lockedFile->course_lesson_id === null
                    && $lockedFile->is_active
                    && in_array($lockedFile->scan_status, ['clean', 'structural'], true),
                409,
                'این فایل، منبع آزاد و قابل تخصیص این دوره نیست.'
            );

            $lockedFile->update([
                'purpose' => 'lesson_resource',
                'delivery_policy' => (str_starts_with((string) $lockedFile->mime, 'video/') || str_starts_with((string) $lockedFile->mime, 'audio/')) ? data_get($lockedCourse->settings, 'default_media_delivery_policy', 'stream_only') : 'legacy',
                'course_lesson_id' => $lesson->id,
            ]);
            $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_lesson_resource_attached');
            $this->audit('store.course.resource_attached', $lockedProduct, [
                'lesson_id' => $lesson->id,
                'file_id' => $lockedFile->id,
            ]);
        }, 3);

        return back()->with('status', 'منبع اولیه دوره به جلسه انتخاب‌شده متصل شد؛ فایل دوباره بارگذاری یا کپی نشد.');
    }

    public function updateResourceDeliveryPolicy(Request $request, StoreProduct $product, StoreCourseLesson $lesson, StoreProductFile $file)
    {
        $course = $this->assertCourse($product);
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);
        abort_unless(
            (int) $file->product_id === (int) $product->id
                && (int) $file->course_lesson_id === (int) $lesson->id
                && $file->purpose === 'lesson_resource'
                && $file->is_active,
            404
        );
        abort_unless(
            str_starts_with((string) $file->mime, 'video/') || str_starts_with((string) $file->mime, 'audio/'),
            422,
            'سیاست پخش/دریافت فقط برای منابع صوتی و ویدئویی قابل تنظیم است.'
        );

        $data = $request->validate([
            'delivery_policy' => ['required', Rule::in(['legacy', 'stream_only', 'downloadable'])],
        ]);

        DB::transaction(function () use ($file, $data, $product, $lesson, $course): void {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->lockCourseWithoutEnrollments($course);
            $lockedFile = StoreProductFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            abort_unless(
                (int) $lockedFile->product_id === (int) $product->id
                    && (int) $lockedFile->course_lesson_id === (int) $lesson->id
                    && $lockedFile->purpose === 'lesson_resource'
                    && $lockedFile->is_active,
                404
            );
            abort_unless(
                str_starts_with((string) $lockedFile->mime, 'video/') || str_starts_with((string) $lockedFile->mime, 'audio/'),
                422,
                'سیاست پخش/دریافت فقط برای منابع صوتی و ویدئویی قابل تنظیم است.'
            );
            $lockedFile->update($data);
            $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_resource_delivery_policy_updated');
            $this->audit('store.course.resource_delivery_policy_updated', $lockedProduct, [
            'lesson_id' => $lesson->id,
            'file_id' => $file->id,
            'delivery_policy' => $data['delivery_policy'],
            ]);
        }, 3);

        return back()->with('status', 'سیاست پخش و دریافت منبع ذخیره شد.');
    }

    public function deleteResource(StoreProduct $product, StoreCourseLesson $lesson, StoreProductFile $file, StorageManager $storage)
    {
        $course = $this->assertCourse($product);
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);

        DB::transaction(function () use ($product, $course, $lesson, $file, $storage): void {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->lockCourseWithoutEnrollments($course);
            $lockedLesson = StoreCourseLesson::query()->whereKey($lesson->id)->lockForUpdate()->firstOrFail();
            $lockedFile = StoreProductFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            abort_unless(
                (int) $lockedLesson->section()->value('course_id') === (int) $course->id
                    && (int) $lockedFile->product_id === (int) $product->id
                    && (int) $lockedFile->course_lesson_id === (int) $lockedLesson->id
                    && $lockedFile->purpose === 'lesson_resource',
                404
            );

            $this->audit('store.course.resource_deleted', $lockedProduct, [
                'lesson_id' => $lockedLesson->id,
                'file_id' => $lockedFile->id,
            ]);
            $this->deleteDocumentForFile($lockedFile);
            $storage->delete($lockedFile->disk ?: 'private', $lockedFile->path);
            $lockedFile->delete();
            $this->markCoursePublicationStaleIfPublished($lockedProduct, 'course_lesson_resource_deleted');
        }, 3);

        return back()->with('status', 'منبع آموزشی حذف شد. انتشار دوره پس از تغییر محتوا نیازمند بررسی مجدد است.');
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

    private function lessonRules(): array
    {
        return [
            'title' => 'required|string|max:180',
            'lesson_type' => ['required', Rule::in(['video', 'audio', 'article', 'file', 'live'])],
            'summary' => 'nullable|string|max:2000',
            'content' => 'nullable|string|max:50000',
            'video_url' => 'nullable|url|max:2048',
            'duration_seconds' => 'nullable|integer|min:0|max:86400',
            'drip_after_days' => 'nullable|integer|min:0|max:36500',
            'sort_order' => 'nullable|integer|min:0|max:999999',
        ];
    }

    private function uniqueLessonSlug(string $title): string
    {
        $base = Str::slug($title) ?: 'lesson';
        $slug = $base;
        $index = 1;
        while (StoreCourseLesson::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$index++;
        }

        return $slug;
    }


    private function lessonSetHasPreservedHistory(StoreProduct $product, StoreCourse $course, $lessonIds): bool
    {
        if ($lessonIds->isEmpty()) {
            return false;
        }

        return DB::table('store_course_enrollments')->where('course_id', $course->id)->exists()
            || DB::table('store_course_lesson_progress')->whereIn('lesson_id', $lessonIds)->exists()
            || DB::table('store_course_lesson_annotations')->whereIn('lesson_id', $lessonIds)->exists()
            || DB::table('store_course_assessments')->whereIn('lesson_id', $lessonIds)->exists()
            || DB::table('store_course_lessons')->whereIn('prerequisite_lesson_id', $lessonIds)->exists()
            || DB::table('store_course_live_sessions')->whereIn('lesson_id', $lessonIds)->exists()
            || (Schema::hasTable('store_course_lab_activities') && DB::table('store_course_lab_activities')->whereIn('lesson_id', $lessonIds)->exists())
            || (Schema::hasTable('content_discussions')
                && Schema::hasColumn('content_discussions', 'course_lesson_id')
                && DB::table('content_discussions')->whereIn('course_lesson_id', $lessonIds)->exists())
            || DB::table('store_product_files')
                ->where('product_id', $product->id)
                ->where('purpose', 'lesson_resource')
                ->whereIn('course_lesson_id', $lessonIds)
                ->exists();
    }

    private function deleteLessonFiles(StoreProduct $product, $lessonIds): void
    {
        $files = StoreProductFile::query()
            ->where('product_id', $product->id)
            ->where('purpose', 'lesson_resource')
            ->whereIn('course_lesson_id', $lessonIds)
            ->get();
        foreach ($files as $file) {
            $this->deleteDocumentForFile($file);
            app(StorageManager::class)->delete($file->disk ?: 'private', $file->path);
            $file->delete();
        }
    }

    private function deleteDocumentForFile(StoreProductFile $file): void
    {
        $document = $file->document()->with('artifacts')->first();
        if (! $document) return;

        foreach ($document->artifacts as $artifact) {
            if (filled($artifact->path)) {
                app(StorageManager::class)->delete($artifact->disk ?: 'private', $artifact->path);
            }
        }
        $document->chunks()->delete();
        $document->facts()->delete();
        $document->pages()->delete();
        $document->artifacts()->delete();
        $document->delete();
    }
}
