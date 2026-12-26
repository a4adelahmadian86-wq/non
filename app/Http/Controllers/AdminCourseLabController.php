<?php

namespace App\Http\Controllers;

use App\Models\StoreCourse;
use App\Models\StoreCourseLabActivity;
use App\Models\StoreCourseLabActivityVersion;
use App\Models\StoreCourseLesson;
use App\Models\StoreProduct;
use App\Services\CourseLabFileSet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminCourseLabController extends Controller
{
    private function assertLesson(StoreProduct $product, StoreCourseLesson $lesson): StoreCourse
    {
        abort_unless($product->type === 'course' && $product->course, 404);
        $course = $product->course;
        abort_unless($lesson->section()->where('course_id', $course->id)->exists(), 404);

        return $course;
    }

    public function edit(StoreProduct $product, StoreCourseLesson $lesson)
    {
        $course = $this->assertLesson($product, $lesson);
        $activity = StoreCourseLabActivity::query()->where('lesson_id', $lesson->id)->first();
        $version = $activity?->currentVersionRecord();

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return view('admin.store.course-lab', compact('product', 'course', 'lesson', 'activity', 'version', 'routePrefix'));
    }

    public function update(Request $request, StoreProduct $product, StoreCourseLesson $lesson, ?CourseLabFileSet $fileSet = null)
    {
        $fileSet ??= app(CourseLabFileSet::class);
        $course = $this->assertLesson($product, $lesson);
        $existingActivity = StoreCourseLabActivity::query()->where('lesson_id', $lesson->id)->first();
        $existingVersion = $existingActivity?->currentVersionRecord();
        $data = $request->validate([
            'title' => 'required|string|max:180',
            'device_requirement' => ['required', Rule::in(['any', 'tablet_or_larger', 'desktop_recommended', 'desktop_required'])],
            'runtime' => ['nullable', Rule::in(array_keys(CourseLabFileSet::ENTRYPOINTS))],
            'instructions' => 'nullable|string|max:10000',
            'starter_html' => 'required|string|max:50000',
            'starter_files_json' => 'nullable|string|max:'.CourseLabFileSet::MAX_JSON_BYTES,
            'is_active' => 'nullable|boolean',
        ]);
        $runtime = $data['runtime'] ?? $existingVersion?->runtime ?? 'web';
        $entrypoint = CourseLabFileSet::entrypointForRuntime($runtime);
        $starterFiles = $fileSet->normalize($data['starter_files_json'] ?? null, $data['starter_html'], 'starter_files_json', $runtime);
        $starterHtml = $starterFiles[$entrypoint];
        $active = $request->boolean('is_active');

        $activity = DB::transaction(function () use ($data, $starterFiles, $starterHtml, $runtime, $active, $course, $lesson, $product, $request): StoreCourseLabActivity {
            // Use the canonical course lock first, matching enrollment issuance.
            // This serializes first enrollment against changes to learner-facing
            // lab content, including first-time activity creation.
            $lockedCourse = StoreCourse::query()
                ->whereKey($course->id)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedLesson = StoreCourseLesson::query()
                ->whereKey($lesson->id)
                ->lockForUpdate()
                ->firstOrFail();
            abort_unless($lockedLesson->section()->where('course_id', $lockedCourse->id)->exists(), 404);

            $hasEnrollmentHistory = DB::table('store_course_enrollments')
                ->where('course_id', $lockedCourse->id)
                ->exists();

            $recordAudit = function (StoreCourseLabActivity $activity) use ($request, $product, $course, $lesson, $runtime, $starterFiles): void {
                app(\App\Services\AuditEventService::class)->record(
                    'store.course.lab_activity_saved',
                    $request->user()->id,
                    null,
                    'store_product',
                    $product->id,
                    ['course_id' => $course->id, 'lesson_id' => $lesson->id, 'activity_id' => $activity->id, 'version' => $activity->current_version, 'runtime' => $runtime, 'is_active' => $activity->is_active, 'file_count' => count($starterFiles)],
                    'admin_console'
                );
            };

            $activity = StoreCourseLabActivity::query()
                ->where('lesson_id', $lockedLesson->id)
                ->lockForUpdate()
                ->first();

            if (! $activity) {
                abort_if(
                    $hasEnrollmentHistory,
                    409,
                    'پس از نخستین ثبت‌نام، افزودن یا تغییر تمرین مرورگر برای حفظ نسخه آموزشی فراگیران قفل است.'
                );
                $activity = StoreCourseLabActivity::create([
                    'course_id' => $course->id,
                    'lesson_id' => $lockedLesson->id,
                    'current_version' => 1,
                    'is_active' => $active,
                ]);
                $version = 1;
            } else {
                abort_unless((int) $activity->course_id === (int) $course->id, 409);

                $current = $activity->currentVersionRecord();
                $currentRuntime = $current?->runtime ?? 'web';
                $currentEntrypoint = CourseLabFileSet::entrypointForRuntime($currentRuntime);
                $currentFiles = $current?->starter_files ?: [$currentEntrypoint => ($current?->starter_html ?? '')];
                $changed = ! $current
                    || $current->title !== $data['title']
                    || $current->device_requirement !== $data['device_requirement']
                    || $currentRuntime !== $runtime
                    || $current->instructions !== ($data['instructions'] ?? null)
                    || $currentFiles !== $starterFiles
                    || $activity->is_active !== $active;

                if (! $changed) {
                    $recordAudit($activity);

                    return $activity;
                }

                abort_if(
                    $hasEnrollmentHistory,
                    409,
                    'پس از نخستین ثبت‌نام، افزودن یا تغییر تمرین مرورگر برای حفظ نسخه آموزشی فراگیران قفل است.'
                );

                $version = (int) $activity->current_version + 1;
                $activity->update(['current_version' => $version, 'is_active' => $active]);
            }

            StoreCourseLabActivityVersion::create([
                'activity_id' => $activity->id,
                'version' => $version,
                'title' => $data['title'],
                'device_requirement' => $data['device_requirement'],
                'runtime' => $runtime,
                'instructions' => $data['instructions'] ?? null,
                'starter_html' => $starterHtml,
                'starter_files' => $starterFiles,
                'created_by' => $request->user()->id,
            ]);

            $activity = $activity->fresh();
            $recordAudit($activity);

            return $activity;
        }, 3);

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return redirect()->route($routePrefix.'.store.course.labs.edit', [$product, $lesson])->with('status', 'نسخه تمرین و فایل‌های آن ذخیره شد.');
    }
}
