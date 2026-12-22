<?php

namespace App\Http\Controllers;

use App\Models\ContentDiscussion;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLesson;
use App\Models\StoreCourseLessonProgress;
use App\Models\StoreCourseLessonAnnotation;
use App\Models\StoreCourseLabActivity;
use App\Models\StoreCourseLabSubmission;
use App\Models\StoreLibraryItem;
use App\Models\StoreProduct;
use App\Models\StoreProductFile;
use App\Services\StoreCourseEnrollmentService;
use App\Services\StoreCourseProgressService;
use App\Services\Storage\StorageManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class StoreCourseLearningController extends Controller
{
    private function enrollment(Request $request, StoreProduct $product): StoreCourseEnrollment
    {
        abort_unless($product->type === 'course' && $product->course, 404);

        $hasActiveLibraryEntitlement = StoreLibraryItem::query()
            ->where('user_id', $request->user()->id)
            ->where('product_id', $product->id)
            ->whereNull('revoked_at')
            ->exists();
        abort_unless($hasActiveLibraryEntitlement, 404);

        $enrollment = app(StoreCourseEnrollmentService::class)
            ->activeEnrollmentFor($request->user(), $product);

        abort_if(! $enrollment, 403, 'ثبت‌نام معتبر و فعال برای این دوره پیدا نشد.');

        return $enrollment;
    }

    public function show(Request $request, StoreProduct $product, StoreCourseProgressService $courseProgress)
    {
        $enrollment = $this->enrollment($request, $product);
        $enrollment->load(['course.sections.lessons.resources', 'course.liveSessions.lesson', 'progress', 'certificate']);
        $sections = $enrollment->course->sections->map(function ($section) use ($enrollment, $courseProgress) {
            $section->setRelation('lessons', $section->lessons->filter(fn ($lesson) => $lesson->is_published && $courseProgress->lessonAvailable($enrollment, $lesson))->values());
            return $section;
        })->filter(fn ($section) => $section->lessons->isNotEmpty())->values();

        $liveSessions = $enrollment->course->liveSessions
            ->filter(fn ($session) => ! $session->lesson_id || (
                $session->lesson?->is_published && $courseProgress->lessonAvailable($enrollment, $session->lesson)
            ))
            ->values();

        $assessments = $enrollment->course->assessments()->where('is_published', true)->withCount('questions')->orderBy('sort_order')->get();
        $bookmarkedLessons = StoreCourseLessonAnnotation::query()
            ->with('lesson')
            ->where('enrollment_id', $enrollment->id)
            ->where('is_bookmarked', true)
            ->get()
            ->filter(fn ($annotation) => $annotation->lesson && $annotation->lesson->is_published && $courseProgress->lessonAvailable($enrollment, $annotation->lesson))
            ->values();
        $summary = $courseProgress->summarize($enrollment);
        $total = $summary['total'];
        $completed = $summary['completed'];
        $progressPercent = $summary['progress_percent'];

        return view('store.course-learning', compact('product', 'enrollment', 'sections', 'liveSessions', 'assessments', 'bookmarkedLessons', 'total', 'completed', 'progressPercent'));
    }

    public function lesson(Request $request, StoreProduct $product, StoreCourseLesson $lesson, StoreCourseProgressService $courseProgress)
    {
        $enrollment = $this->enrollment($request, $product);
        abort_unless($lesson->section()->where('course_id', $enrollment->course_id)->exists() && $lesson->is_published, 404);
        abort_unless($courseProgress->lessonAvailable($enrollment, $lesson), 403, 'این جلسه طبق برنامه انتشار تدریجی هنوز در دسترس نیست.');
        $lesson->load(['resources' => fn ($query) => $query->where('is_active', true)->where('scan_status', 'clean')]);
        $labActivity = StoreCourseLabActivity::query()->where('lesson_id', $lesson->id)->where('is_active', true)->first();
        $labVersion = $labActivity?->currentVersionRecord();
        $labSubmissions = $labActivity
            ? StoreCourseLabSubmission::query()->where('activity_id', $labActivity->id)->where('enrollment_id', $enrollment->id)->orderByDesc('revision')->limit(10)->get()
            : collect();
        $progress = StoreCourseLessonProgress::firstOrNew([
            'enrollment_id' => $enrollment->id,
            'lesson_id' => $lesson->id,
        ]);
        $annotation = StoreCourseLessonAnnotation::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('lesson_id', $lesson->id)
            ->first();

        // The lesson text now renders inside the shared reader, so its anchored
        // discussions render there too (same query/visibility as the store reader).
        $readerDiscussions = collect();
        if (Schema::hasTable('content_discussions')) {
            $user = $request->user();
            $readerDiscussions = ContentDiscussion::query()
                ->where('target_type', 'reader')
                ->where('target_key', (string) $product->id)
                ->where('course_lesson_id', $lesson->id)
                ->whereNull('parent_id')
                ->where(function ($visibility) use ($user) {
                    $visibility->where('status', 'approved');
                    if ($user) {
                        $visibility->orWhere(fn ($pending) => $pending->where('status', 'pending')->where('user_id', $user->id));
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

        $readerPreviewSections = collect([(object) ['page_label' => 'متن جلسه']]);

        return view('store.course-lesson', compact('product', 'enrollment', 'lesson', 'progress', 'annotation', 'labActivity', 'labVersion', 'labSubmissions', 'readerDiscussions', 'readerPreviewSections'));
    }

    public function progress(Request $request, StoreProduct $product, StoreCourseLesson $lesson, StoreCourseProgressService $courseProgress)
    {
        $enrollment = $this->enrollment($request, $product);
        abort_unless($lesson->section()->where('course_id', $enrollment->course_id)->exists() && $lesson->is_published, 404);
        abort_unless($courseProgress->lessonAvailable($enrollment, $lesson), 403, 'این جلسه طبق برنامه انتشار تدریجی هنوز در دسترس نیست.');

        $data = $request->validate([
            'last_position_seconds' => 'sometimes|integer|min:0|max:86400',
            'completed' => 'sometimes|boolean',
        ]);

        $current = StoreCourseLessonProgress::query()
            ->where('enrollment_id', $enrollment->id)
            ->where('lesson_id', $lesson->id)
            ->first();

        $attributes = [];
        if (array_key_exists('last_position_seconds', $data)) {
            $attributes['last_position_seconds'] = $data['last_position_seconds'];
        }
        if (array_key_exists('completed', $data)) {
            $attributes['completed_at'] = $request->boolean('completed') ? now() : null;
        }

        $progress = $attributes
            ? StoreCourseLessonProgress::updateOrCreate(
                ['enrollment_id' => $enrollment->id, 'lesson_id' => $lesson->id],
                $attributes
            )
            : ($current ?? StoreCourseLessonProgress::firstOrCreate([
                'enrollment_id' => $enrollment->id,
                'lesson_id' => $lesson->id,
            ]));

        $enrollment->update(['last_lesson_id' => $lesson->id]);

        if (array_key_exists('completed', $data)) {
            $courseProgress->syncCompletion($enrollment->fresh(['course.sections.lessons', 'progress']));
        }

        return response()->json(['ok' => true, 'completed' => (bool) $progress->completed_at]);
    }

    public function resource(Request $request, StoreProduct $product, StoreCourseLesson $lesson, StoreProductFile $file, StorageManager $storage, StoreCourseProgressService $courseProgress)
    {
        $enrollment = $this->enrollment($request, $product);
        abort_unless($lesson->section()->where('course_id', $enrollment->course_id)->exists() && $lesson->is_published, 404);
        abort_unless($courseProgress->lessonAvailable($enrollment, $lesson), 403, 'این جلسه طبق برنامه انتشار تدریجی هنوز در دسترس نیست.');
        abort_unless(
            $file->product_id === $product->id
                && $file->course_lesson_id === $lesson->id
                && $file->purpose === 'lesson_resource'
                && $file->is_active
                && $file->scan_status === 'clean',
            404
        );

        $disk = $file->disk ?: 'private';
        abort_unless($storage->exists($disk, $file->path), 404);
        $temporary = tempnam(sys_get_temp_dir(), 'farast-course-resource');
        try {
            $storage->downloadTo($disk, $file->path, $temporary);
            if ($file->sha256) {
                $actualHash = hash_file('sha256', $temporary);
                abort_unless(is_string($actualHash) && hash_equals((string) $file->sha256, $actualHash), 409, 'محتوای منبع آموزشی پس از اسکن امنیتی تغییر کرده است.');
            }
        } catch (\Throwable $exception) {
            @unlink($temporary);
            throw $exception;
        }

        $inline = str_starts_with((string) $file->mime, 'video/') || str_starts_with((string) $file->mime, 'audio/');
        return response()->stream(function () use ($temporary) {
            $stream = fopen($temporary, 'rb');
            try {
                if (is_resource($stream)) fpassthru($stream);
            } finally {
                if (is_resource($stream)) fclose($stream);
                @unlink($temporary);
            }
        }, 200, [
            'Content-Type' => $file->mime ?: 'application/octet-stream',
            'Content-Length' => (string) filesize($temporary),
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => $inline ? 'inline' : 'attachment',
        ]);
    }
}
