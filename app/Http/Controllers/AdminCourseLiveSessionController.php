<?php

namespace App\Http\Controllers;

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
        $session = $course->liveSessions()->create($data);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.live_session_created', $request->user()->id, null, 'store_course_live_session',
            $session->id, ['course_id' => $course->id, 'lesson_id' => $session->lesson_id], 'admin_console'
        );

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
        ]);
        $data['starts_at'] = Carbon::createFromFormat('Y-m-d\\TH:i', $data['starts_at'], $data['timezone'])->utc();
        $data['ends_at'] = Carbon::createFromFormat('Y-m-d\\TH:i', $data['ends_at'], $data['timezone'])->utc();
        $updatedSession = DB::transaction(function () use ($session, $course, $data): StoreCourseLiveSession {
            $locked = StoreCourseLiveSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->course_id === (int) $course->id, 404);

            $locked->fill($data);
            if ($locked->attendance()->exists()) {
                $dirty = array_keys($locked->getDirty());
                abort_if(
                    array_diff($dirty, ['recording_url', 'status', 'updated_at']),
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

            return $locked->fresh();
        }, 3);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.live_session_updated', $request->user()->id, null, 'store_course_live_session',
            $updatedSession->id, ['course_id' => $course->id, 'status' => $updatedSession->status], 'admin_console'
        );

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
        app(\App\Services\AuditEventService::class)->record(
            'store.course.live_attendance_marked', $request->user()->id, null, 'store_course_live_attendance',
            $record->id, [
                'course_id' => $course->id,
                'session_id' => $session->id,
                'enrollment_id' => $enrollment->id,
                'status' => $record->status,
                'duration_seconds' => $record->duration_seconds,
            ], 'admin_console'
        );

        return redirect()->route((request()->routeIs('instructor.*') ? 'instructor' : 'admin').'.store.course.live-sessions.index', $product)->with('status', 'وضعیت حضور فراگیر ثبت شد.');
    }
}
