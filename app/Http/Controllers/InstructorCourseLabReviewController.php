<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseLabSubmission;
use App\Models\StoreCourseLabSubmissionReview;
use App\Models\StoreProduct;
use App\Models\StoreCourse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InstructorCourseLabReviewController extends Controller
{
    private function assertCourse(StoreProduct $product): int
    {
        abort_unless($product->type === 'course', 404);
        $courseId = StoreCourse::query()->where('product_id', $product->id)->value('id');
        abort_unless($courseId, 404);
        return (int) $courseId;
    }

    public function index(StoreProduct $product)
    {
        $courseId = $this->assertCourse($product);
        $submissions = StoreCourseLabSubmission::query()
            ->whereHas('activity', fn ($query) => $query->where('course_id', $courseId))
            ->whereDoesntHave('review')
            ->with(['user', 'activity.lesson'])
            ->orderBy('submitted_at')
            ->paginate(30);

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';

        return view('admin.store.course-lab-review', compact('product', 'submissions', 'routePrefix'));
    }

    public function review(Request $request, StoreProduct $product, StoreCourseLabSubmission $submission)
    {
        $courseId = $this->assertCourse($product);
        abort_unless($submission->activity()->where('course_id', $courseId)->exists(), 404);

        $data = $request->validate([
            'decision' => ['required', Rule::in(['accepted', 'changes_requested'])],
            'feedback' => 'nullable|string|max:5000',
        ]);
        if ($data['decision'] === 'changes_requested' && trim((string) ($data['feedback'] ?? '')) === '') {
            return back()->withErrors(['feedback' => 'برای درخواست اصلاح، توضیح روشن برای فراگیر الزامی است.']);
        }

        DB::transaction(function () use ($submission, $courseId, $request, $data): void {
            $locked = StoreCourseLabSubmission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->activity()->where('course_id', $courseId)->exists(), 404);
            abort_if($locked->review()->exists(), 409, 'این ارسال قبلاً بررسی شده است.');

            StoreCourseLabSubmissionReview::query()->create([
                'submission_id' => $locked->id,
                'reviewer_id' => $request->user()->id,
                'decision' => $data['decision'],
                'feedback' => trim((string) ($data['feedback'] ?? '')) ?: null,
                'reviewed_at' => now(),
            ]);
        }, 3);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.lab_submission_reviewed',
            $request->user()->id,
            null,
            'store_product',
            $product->id,
            ['submission_id' => $submission->id, 'decision' => $data['decision']],
            'instructor_portal'
        );

        $routePrefix = request()->routeIs('instructor.*') ? 'instructor' : 'admin';
        return redirect()->route($routePrefix.'.store.course.labs.review', $product)
            ->with('status', 'نتیجه بررسی تمرین ثبت شد و برای فراگیر قابل مشاهده است.');
    }
}
