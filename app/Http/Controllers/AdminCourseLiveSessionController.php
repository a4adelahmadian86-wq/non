<?php

namespace App\Http\Controllers;

use App\Models\StoreCourse;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseLiveSession;
use App\Models\StoreProduct;
use App\Services\StoreCourseLiveSessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AdminCourseLiveSessionController extends Controller
{
    public function index(Request $request, StoreProduct $product)
    {
        abort_unless($product->type === 'course' && $product->course, 404);
        $course = $product->course;
        $course->load(['sections.lessons']);
        $learnerQuery = trim((string) $request->query('learner', ''));
        $enrollmentQuery = StoreCourseEnrollment::query()
            ->where('course_id', $course->id)
            ->with('user')
            ->orderByDesc('id');
        if ($learnerQuery !== '') {
            $enrollmentQuery->whereHas('user', fn ($query) => $query
                ->where('name', 'like', '%'.$learnerQuery.'%')
                ->orWhere('mobile', 'like', '%'.$learnerQuery.'%'));
        }
        $course->setRelation('enrollments', $enrollmentQuery->limit(100)->get());

        $sessions = StoreCourseLiveSession::query()
            ->where('course_id', $course->id)
            ->withCount([
                'attendance',
                'attendance as present_attendance_count' => fn ($query) => $query->whereIn('status', ['present', 'late']),
            ])
            ->with([
                'lesson',
                'attendance' => fn ($query) => $query->with('user')->orderByDesc('id')->limit(50),
            ])
            ->orderByDesc('starts_at')
            ->paginate(25);

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return view('admin.store.course-live-sessions', compact('product', 'course', 'sessions', 'learnerQuery', 'routePrefix'));
    }

    public function store(Request $request, StoreProduct $product)
    {
        abort_unless($product->type === 'course' && $product->course, 404);
        $course = $product->course;
        $data = $request->validate([
            'lesson_id' => ['nullable', 'integer', Rule::exists('store_course_lessons', 'id')->where(fn ($q) => $q->where('lesson_type', 'live')->whereIn('section_id', $course->sections()->select('id')))],
            'title' => 'required|string|max:180',
            'description' => 'nullable|string|max:4000',
            'starts_at' => 'required|date_format:Y-m-d\\TH:i',
            'ends_at' => 'required|date_format:Y-m-d\\TH:i|after:starts_at',
            'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
            'meeting_url' => 'nullable|url:https|max:2048',
            'recording_url' => 'nullable|url:https|max:2048',
            'capacity' => 'nullable|integer|min:1|max:1000000',
        ]);
        $data['starts_at'] = Carbon::createFromFormat('Y-m-d\\TH:i', $data['starts_at'], $data['timezone'])->utc();
        $data['ends_at'] = Carbon::createFromFormat('Y-m-d\\TH:i', $data['ends_at'], $data['timezone'])->utc();
        $data['created_by'] = $request->user()->id;
        $data['status'] = StoreCourseLiveSession::STATUS_SCHEDULED;
        $actorId = (int) $request->user()->id;
        $session = DB::transaction(function () use ($course, $data, $product, $actorId): StoreCourseLiveSession {
            $lockedCourse = StoreCourse::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            abort_if(
                DB::table('store_course_enrollments')->where('course_id', $lockedCourse->id)->exists(),
                409,
                'پس از نخستین ثبت‌نام، برنامه جلسات زنده این دوره قفل است؛ برای افزودن جلسات به نسخه جدید دوره نیاز است.'
            );
            $session = $lockedCourse->liveSessions()->create($data);
            app(\App\Services\AuditEventService::class)->record(
                'store.course.live_session_created',
                $actorId,
                null,
                'store_course_live_session',
                $session->id,
                ['course_id' => $lockedCourse->id, 'lesson_id' => $session->lesson_id],
                'admin_console'
            );

            return $session;
        }, 3);

        return redirect()->route((request()->routeIs('instructor.*') ? 'instructor' : 'admin').'.store.course.live-sessions.index', $product)->with('status', 'جلسه زنده زمان‌بندی شد.');
    }

    public function update(Request $request, StoreProduct $product, StoreCourseLiveSession $session)
    {
        $course = $product->course;
        abort_unless($product->type === 'course' && $course && $session->course_id === $course->id, 404);
        $data = $request->validate([
            'lesson_id' => ['nullable', 'integer', Rule::exists('store_course_lessons', 'id')->where(fn ($q) => $q->where('lesson_type', 'live')->whereIn('section_id', $course->sections()->select('id')))],
            'title' => 'required|string|max:180',
            'description' => 'nullable|string|max:4000',
            'starts_at' => 'required|date_format:Y-m-d\\TH:i',
            'ends_at' => 'required|date_format:Y-m-d\\TH:i|after:starts_at',
            'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
            'meeting_url' => 'nullable|url:https|max:2048',
            'recording_url' => 'nullable|url:https|max:2048',
            'capacity' => 'nullable|integer|min:1|max:1000000',
            'status' => ['required', Rule::in(['scheduled', 'cancelled', 'completed'])],
            'cancellation_reason' => 'nullable|required_if:status,cancelled|string|min:10|max:500',
        ]);
        $data['starts_at'] = Carbon::createFromFormat('Y-m-d\\TH:i', $data['starts_at'], $data['timezone'])->utc();
        $data['ends_at'] = Carbon::createFromFormat('Y-m-d\\TH:i', $data['ends_at'], $data['timezone'])->utc();
        $cancellationReason = trim((string) ($data['cancellation_reason'] ?? ''));
        unset($data['cancellation_reason']);
        $actorId = (int) $request->user()->id;

        $updatedSession = DB::transaction(function () use ($session, $course, $data, $product, $actorId, $cancellationReason): StoreCourseLiveSession {
            $lockedCourse = StoreCourse::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $locked = StoreCourseLiveSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->course_id === (int) $lockedCourse->id, 404);

            $previous = [
                'lesson_id' => $locked->lesson_id ? (int) $locked->lesson_id : null,
                'title' => $locked->title,
                'starts_at' => $locked->starts_at?->toISOString(),
                'ends_at' => $locked->ends_at?->toISOString(),
                'timezone' => $locked->timezone,
                'meeting_url' => $locked->meeting_url,
                'recording_url' => $locked->recording_url,
                'capacity' => $locked->capacity,
                'status' => $locked->status,
            ];
            $hasAttendance = $locked->attendance()->exists();
            $hasEnrollmentHistory = DB::table('store_course_enrollments')
                ->where('course_id', $lockedCourse->id)
                ->exists();

            if ($hasEnrollmentHistory) {
                $requestedLessonId = array_key_exists('lesson_id', $data)
                    ? ($data['lesson_id'] !== null ? (int) $data['lesson_id'] : null)
                    : ($locked->lesson_id !== null ? (int) $locked->lesson_id : null);
                $requestedDescription = array_key_exists('description', $data) ? $data['description'] : $locked->description;
                $requestedCapacity = array_key_exists('capacity', $data)
                    ? ($data['capacity'] !== null ? (int) $data['capacity'] : null)
                    : ($locked->capacity !== null ? (int) $locked->capacity : null);
                $scheduleChanged = $requestedLessonId !== ($locked->lesson_id !== null ? (int) $locked->lesson_id : null)
                    || (string) $data['title'] !== (string) $locked->title
                    || $requestedDescription !== $locked->description
                    || ! ($locked->starts_at?->equalTo($data['starts_at']) ?? $data['starts_at'] === null)
                    || ! ($locked->ends_at?->equalTo($data['ends_at']) ?? $data['ends_at'] === null)
                    || (string) $data['timezone'] !== (string) $locked->timezone
                    || $requestedCapacity !== ($locked->capacity !== null ? (int) $locked->capacity : null);

                abort_if(
                    $scheduleChanged,
                    409,
                    'پس از نخستین ثبت‌نام، زمان‌بندی و مشخصات آموزشی جلسه برای حفظ تعهد فراگیران قفل است.'
                );

                unset(
                    $data['lesson_id'],
                    $data['title'],
                    $data['description'],
                    $data['starts_at'],
                    $data['ends_at'],
                    $data['timezone'],
                    $data['capacity']
                );
            }

            $locked->fill($data);
            $dirty = array_keys($locked->getDirty());

            if ($hasEnrollmentHistory) {
                $allowed = $hasAttendance
                    ? ['recording_url', 'status', 'updated_at']
                    : ['meeting_url', 'recording_url', 'status', 'updated_at'];
                abort_if(
                    array_diff($dirty, $allowed),
                    409,
                    'پس از نخستین ثبت‌نام، زمان‌بندی و مشخصات آموزشی جلسه برای حفظ تعهد فراگیران قفل است.'
                );

                if ($locked->isDirty('status')) {
                    $previousStatus = (string) $locked->getOriginal('status');
                    $nextStatus = (string) $locked->status;
                    $validCompletion = $previousStatus === StoreCourseLiveSession::STATUS_SCHEDULED
                        && $nextStatus === StoreCourseLiveSession::STATUS_COMPLETED;
                    $validCancellation = ! $hasAttendance
                        && $previousStatus === StoreCourseLiveSession::STATUS_SCHEDULED
                        && $nextStatus === StoreCourseLiveSession::STATUS_CANCELLED
                        && $cancellationReason !== '';
                    abort_unless(
                        $validCompletion || $validCancellation,
                        409,
                        'پس از ثبت‌نام فقط تکمیل جلسه زمان‌بندی‌شده یا لغو مستدل جلسه بدون سابقه حضور مجاز است.'
                    );
                }
            }

            if ($hasAttendance) {
                $allowed = ['recording_url', 'status', 'updated_at'];
                abort_if(
                    array_diff($dirty, $allowed),
                    409,
                    'پس از ثبت حضور، مشخصات و زمان‌بندی جلسه برای حفظ سوابق قفل می‌شود.'
                );

                if ($locked->isDirty('status')) {
                    abort_unless(
                        $locked->getOriginal('status') === StoreCourseLiveSession::STATUS_SCHEDULED
                            && $locked->status === StoreCourseLiveSession::STATUS_COMPLETED,
                        409,
                        'پس از ثبت حضور، تنها تبدیل جلسه زمان‌بندی‌شده به تکمیل‌شده مجاز است.'
                    );
                }
            }

            $locked->save();
            app(\App\Services\AuditEventService::class)->record(
                'store.course.live_session_updated',
                $actorId,
                null,
                'store_course_live_session',
                $locked->id,
                [
                    'course_id' => $lockedCourse->id,
                    'previous' => $previous,
                    'current' => [
                        'lesson_id' => $locked->lesson_id ? (int) $locked->lesson_id : null,
                        'title' => $locked->title,
                        'starts_at' => $locked->starts_at?->toISOString(),
                        'ends_at' => $locked->ends_at?->toISOString(),
                        'timezone' => $locked->timezone,
                        'meeting_url' => $locked->meeting_url,
                        'recording_url' => $locked->recording_url,
                        'capacity' => $locked->capacity,
                        'status' => $locked->status,
                    ],
                    'cancellation_reason' => $cancellationReason !== '' ? $cancellationReason : null,
                ],
                'admin_console'
            );

            return $locked->fresh();
        }, 3);

        return redirect()->route((request()->routeIs('instructor.*') ? 'instructor' : 'admin').'.store.course.live-sessions.index', $product)->with('status', 'اطلاعات جلسه زنده به‌روزرسانی شد.');
    }

    public function attendance(Request $request, StoreProduct $product, StoreCourseLiveSession $session, StoreCourseLiveSessionService $attendance)
    {
        $course = $product->course;
        abort_unless($product->type === 'course' && $course && $session->course_id === $course->id, 404);
        $data = $request->validate([
            'enrollment_id' => ['required', 'integer', Rule::exists('store_course_enrollments', 'id')->where('course_id', $course->id)],
            'status' => ['required', Rule::in(['present', 'late', 'absent', 'excused'])],
            'duration_seconds' => 'nullable|integer|min:0|max:86400',
            'note' => 'nullable|string|max:500',
        ]);
        $enrollment = StoreCourseEnrollment::query()
            ->where('course_id', $course->id)
            ->whereKey($data['enrollment_id'])
            ->firstOrFail();

        $record = $attendance->markAttendance(
            $session, $enrollment, $data['status'], $request->user()->id,
            $data['note'] ?? null, $data['duration_seconds'] ?? null
        );

        return redirect()->route((request()->routeIs('instructor.*') ? 'instructor' : 'admin').'.store.course.live-sessions.index', $product)->with('status', 'وضعیت حضور فراگیر ثبت شد.');
    }
}
