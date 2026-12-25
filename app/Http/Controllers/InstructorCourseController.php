<?php

namespace App\Http\Controllers;

use App\Models\StoreCategory;
use App\Models\StoreCourse;
use App\Models\StoreCourseEnrollment;
use App\Models\StoreCourseInstructor;
use App\Models\StoreProduct;
use App\Services\AuthorizationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InstructorCourseController extends Controller
{
    public function create(Request $request, AuthorizationService $authorization)
    {
        abort_unless($authorization->allows($request->user(), 'courses.create'), 403);
        $categories = StoreCategory::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('instructor.courses.create', compact('categories'));
    }

    public function store(Request $request, AuthorizationService $authorization)
    {
        abort_unless($authorization->allows($request->user(), 'courses.create'), 403);
        $data = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('store_categories', 'id')->where('is_active', true)],
            'title' => 'required|string|max:220',
            'subtitle' => 'nullable|string|max:220',
            'short_description' => 'nullable|string|max:2000',
            'description' => 'nullable|string|max:30000',
            'level' => ['required', Rule::in(['beginner', 'intermediate', 'advanced', 'all'])],
            'language' => ['required', Rule::in(['fa', 'en', 'ar'])],
        ]);

        $product = DB::transaction(function () use ($data, $request): StoreProduct {
            $slug = (Str::slug($data['title']) ?: 'course').'-'.Str::lower(Str::random(8));
            $sku = 'COURSE-'.Str::upper(Str::random(12));
            $product = StoreProduct::query()->create([
                'category_id' => $data['category_id'],
                'seller_id' => $request->user()->id,
                'title' => $data['title'],
                'slug' => $slug,
                'sku' => $sku,
                'type' => 'course',
                'short_description' => $data['short_description'] ?? null,
                'description' => $data['description'] ?? null,
                'price_rials' => 0,
                'status' => 'draft',
                'published_at' => null,
                'featured' => false,
                'metadata' => [
                    'publication_workflow' => [
                        'status' => 'draft',
                        'publication_authorized' => false,
                        'automated_publication' => false,
                    ],
                ],
            ]);

            $course = StoreCourse::query()->create([
                'product_id' => $product->id,
                'owner_user_id' => null,
                'subtitle' => $data['subtitle'] ?? null,
                'instructor_name' => $request->user()->name,
                'level' => $data['level'],
                'language' => $data['language'],
            ]);

            StoreCourseInstructor::query()->create([
                'course_id' => $course->id,
                'user_id' => $request->user()->id,
                'assigned_by' => $request->user()->id,
            ]);

            app(\App\Services\AuditEventService::class)->record(
                'store.course.created_by_instructor',
                $request->user()->id,
                null,
                'store_course',
                $course->id,
                ['product_id' => $product->id, 'status' => 'draft'],
                'instructor_workspace'
            );

            return $product;
        }, 3);

        return redirect()->route('instructor.store.course.edit', $product)
            ->with('status', 'پیش‌نویس دوره ایجاد شد؛ انتشار آن نیازمند بررسی و تأیید مدیریت مجاز FARAST است.');
    }

    public function submitForReview(
        Request $request,
        StoreProduct $product,
        \App\Services\InstructorCoursePublicationService $publication,
        \App\Services\ProductPublicationReadiness $readiness
    ) {
        $updated = $publication->submit($product, $request->user(), $readiness, app(AuthorizationService::class));
        $workflowStatus = (string) data_get($updated->metadata, 'publication_workflow.status', 'queued');

        $message = match ($workflowStatus) {
            'awaiting_admin_approval' => 'بررسی انجام شد و دوره برای تأیید نهایی مدیریت ارسال شد.',
            'awaiting_manual_approval' => 'بررسی انجام شد؛ تصمیم یا بازبینی دستی مدیریت لازم است.',
            'awaiting_supervisor' => 'درخواست ثبت شد، اما اجرای بررسی خودکار در دسترس نبود؛ می‌توانید پس از رفع اختلال دوباره تلاش کنید.',
            'blocked' => 'درخواست ثبت شد، اما بررسی موانع انتشار را شناسایی کرد.',
            default => 'دوره با موفقیت به صف بررسی انتشار ارسال شد.',
        };

        return redirect()->route('instructor.store.course.edit', $updated)->with('status', $message);
    }

    public function index(Request $request, AuthorizationService $authorization)
    {
        abort_unless($authorization->allows($request->user(), 'courses.manage_assigned'), 403);

        $courses = StoreProduct::query()
            ->where('type', 'course')
            ->whereHas('course.instructors', fn ($query) => $query->where('users.id', $request->user()->id))
            ->with(['course.instructors'])
            ->orderByDesc('updated_at')
            ->paginate(20);

        return view('instructor.courses.index', compact('courses'));
    }

    public function learners(Request $request, StoreProduct $product)
    {
        abort_unless($product->type === 'course' && $product->course, 404);
        $course = $product->course;
        $search = trim((string) $request->query('q', ''));
        $totalLessons = DB::table('store_course_lessons')
            ->join('store_course_sections', 'store_course_sections.id', '=', 'store_course_lessons.section_id')
            ->where('store_course_sections.course_id', $course->id)
            ->where('store_course_lessons.is_published', true)
            ->count();

        $enrollments = StoreCourseEnrollment::query()
            ->where('course_id', $course->id)
            ->with(['user', 'libraryItem'])
            ->withCount(['progress as completed_lessons_count' => fn ($query) => $query->whereNotNull('completed_at')->whereHas('lesson', fn ($lessons) => $lessons->where('is_published', true))])
            ->when($search !== '', fn ($query) => $query->whereHas('user', fn ($users) => $users
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('mobile', 'like', '%'.$search.'%')))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        foreach ($enrollments as $enrollment) {
            $enrollment->setAttribute('progress_percent', $totalLessons > 0
                ? min(100, (int) round(((int) $enrollment->completed_lessons_count / $totalLessons) * 100))
                : 0);
        }

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return view('instructor.courses.learners', compact('product', 'course', 'enrollments', 'search', 'totalLessons', 'routePrefix'));
    }

    public function reports(StoreProduct $product)
    {
        abort_unless($product->type === 'course' && $product->course, 404);
        $course = $product->course;
        $totalLessons = DB::table('store_course_lessons')
            ->join('store_course_sections', 'store_course_sections.id', '=', 'store_course_lessons.section_id')
            ->where('store_course_sections.course_id', $course->id)
            ->where('store_course_lessons.is_published', true)
            ->count();

        $enrollments = StoreCourseEnrollment::query()
            ->where('course_id', $course->id)
            ->withCount(['progress as completed_lessons_count' => fn ($query) => $query->whereNotNull('completed_at')])
            ->get(['id', 'completed_at', 'starts_at', 'expires_at']);

        $now = now();
        $activeCount = StoreCourseEnrollment::query()
            ->where('course_id', $course->id)
            ->where('starts_at', '<=', $now)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->whereHas('libraryItem', fn ($query) => $query->whereNull('revoked_at'))
            ->count();
        $completedCount = $enrollments->filter(fn ($enrollment) => $enrollment->completed_at !== null)->count();
        $averageProgress = $totalLessons > 0
            ? (int) round($enrollments->avg(fn ($enrollment) => min(100, ((int) $enrollment->completed_lessons_count / $totalLessons) * 100)))
            : 0;

        $report = [
            'enrollments_total' => $enrollments->count(),
            'enrollments_active' => $activeCount,
            'enrollments_completed' => $completedCount,
            'published_lessons' => $totalLessons,
            'average_progress_percent' => $averageProgress,
        ];

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return view('instructor.courses.reports', compact('product', 'course', 'report', 'routePrefix'));
    }
}
