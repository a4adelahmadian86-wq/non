<?php

namespace App\\Http\\Controllers;

use App\\Models\\StoreProduct;
use App\\Services\\AuthorizationService;
use Illuminate\\Http\\Request;

class InstructorCourseController extends Controller
{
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
