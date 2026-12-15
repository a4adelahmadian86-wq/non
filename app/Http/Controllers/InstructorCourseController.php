<?php

namespace App\Http\Controllers;

use App\Models\StoreCategory;
use App\Models\StoreCourse;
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
}
