<?php

namespace App\Http\Controllers;

use App\Models\StoreProduct;
use App\Models\StoreCourseContentAccessEvent;
use Illuminate\Support\Facades\DB;

class InstructorCourseContentAccessController extends Controller
{
    public function index(StoreProduct $product)
    {
        abort_unless($product->type === 'course' && $product->course, 404);

        $course = $product->course;
        $windowStart = now()->subMinutes(15);
        $historyStart = now()->subDays(30);

        $signals = DB::table('store_course_content_access_events as access')
            ->where('access.product_id', $product->id)
            ->where('access.accessed_at', '>=', $windowStart)
            ->whereNotNull('access.device_key_hash')
            ->select([
                'access.enrollment_id',
            ])
            ->selectRaw('COUNT(DISTINCT access.device_key_hash) as distinct_devices')
            ->selectRaw('COUNT(*) as access_count')
            ->selectRaw('MAX(access.accessed_at) as last_accessed_at')
            ->groupBy('access.enrollment_id')
            ->havingRaw('COUNT(DISTINCT access.device_key_hash) > 1')
            ->orderByDesc('last_accessed_at')
            ->limit(50)
            ->get();

        $events = StoreCourseContentAccessEvent::query()
            ->where('product_id', $product->id)
            ->where('accessed_at', '>=', $historyStart)
            ->with([
                'lesson:id,title',
                'resource:id,original_name',
            ])
            ->orderByDesc('accessed_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $summary = [
            'events_30d' => StoreCourseContentAccessEvent::query()
                ->where('product_id', $product->id)
                ->where('accessed_at', '>=', $historyStart)
                ->count(),
            'learners_30d' => DB::table('store_course_content_access_events as access')
                ->join('store_course_enrollments as enrollment', 'enrollment.id', '=', 'access.enrollment_id')
                ->where('access.product_id', $product->id)
                ->where('access.accessed_at', '>=', $historyStart)
                ->distinct()
                ->count('enrollment.user_id'),
            'multi_device_signals' => $signals->count(),
        ];

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';

        return view('instructor.courses.content-access', compact(
            'product',
            'course',
            'events',
            'signals',
            'summary',
            'routePrefix',
            'windowStart',
            'historyStart',
        ));
    }
}
