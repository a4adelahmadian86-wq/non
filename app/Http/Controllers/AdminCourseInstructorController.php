<?php

namespace App\Http\Controllers;

use App\Models\StoreCourse;
use App\Models\StoreCourseInstructor;
use App\Models\StoreProduct;
use App\Models\User;
use App\Services\AuthorizationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminCourseInstructorController extends Controller
{
    public function store(Request $request, StoreProduct $product, AuthorizationService $authorization)
    {
        abort_unless($product->type === 'course', 404);
        $data = $request->validate(['instructor_id' => ['required', 'integer', 'exists:users,id']]);
        $instructor = User::query()->whereKey($data['instructor_id'])->where('is_blocked', false)->firstOrFail();
        $hasInstructorRole = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $instructor->id)
            ->where('roles.key', 'course_instructor')
            ->where('roles.is_active', true)
            ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('role_assignments.expires_at')->orWhere('role_assignments.expires_at', '>', now()))
            ->exists();
        abort_unless($hasInstructorRole && $authorization->allows($instructor, 'courses.manage_assigned'), 422, 'این کاربر نقش فعال مدرس دوره را ندارد.');

        $assignment = DB::transaction(function () use ($product, $instructor, $request): StoreCourseInstructor {
            $course = StoreCourse::query()->where('product_id', $product->id)->lockForUpdate()->firstOrFail();
            $this->stabilizeCourseLockForSqlite($course);
            $assignment = StoreCourseInstructor::query()
                ->where('course_id', $course->id)
                ->where('user_id', $instructor->id)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->first();

            if (! $assignment) {
                $assignment = StoreCourseInstructor::query()->create([
                    'course_id' => $course->id,
                    'user_id' => $instructor->id,
                    'assigned_by' => $request->user()->id,
                ]);
            }

            return $assignment;
        }, 3);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.instructor_assigned',
            $request->user()->id,
            null,
            'store_course',
            $assignment->course_id,
            ['instructor_user_id' => $instructor->id],
            'admin_console'
        );

        return back()->with('status', 'مدرس به دوره منتسب شد.');
    }

    public function updateOwner(Request $request, StoreProduct $product)
    {
        abort_unless($product->type === 'course', 404);
        $data = $request->validate([
            'owner_user_id' => ['required', 'integer', 'exists:users,id'],
        ]);
        $owner = User::query()->whereKey($data['owner_user_id'])->where('is_blocked', false)->firstOrFail();

        $course = DB::transaction(function () use ($product, $owner): StoreCourse {
            $course = StoreCourse::query()->where('product_id', $product->id)->lockForUpdate()->firstOrFail();
            $this->stabilizeCourseLockForSqlite($course);
            $previousOwnerId = $course->owner_user_id;
            $course->update(['owner_user_id' => $owner->id]);
            $course->setAttribute('previous_owner_user_id', $previousOwnerId);
            return $course;
        }, 3);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.owner_assigned',
            $request->user()->id,
            null,
            'store_course',
            $course->id,
            ['owner_user_id' => $owner->id, 'previous_owner_user_id' => $course->getAttribute('previous_owner_user_id')],
            'admin_console'
        );

        return back()->with('status', 'مالک دوره ثبت شد؛ مالکیت تجاری محصول و مسئولیت مدرس‌ها همچنان مستقل باقی می‌مانند.');
    }

    private function stabilizeCourseLockForSqlite(StoreCourse $course): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('store_courses')
                ->where('id', $course->id)
                ->update(['updated_at' => DB::raw('updated_at')]);
        }
    }

    public function destroy(Request $request, StoreProduct $product, User $instructor)
    {
        abort_unless($product->type === 'course', 404);

        $assignment = DB::transaction(function () use ($product, $instructor, $request): StoreCourseInstructor {
            $lockedProduct = StoreProduct::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $course = StoreCourse::query()
                ->where('product_id', $lockedProduct->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->stabilizeCourseLockForSqlite($course);

            $locked = StoreCourseInstructor::query()
                ->where('course_id', $course->id)
                ->where('user_id', $instructor->id)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProduct->status === 'published') {
                $activeApprovedInstructorCount = DB::table('store_course_instructors as assignments')
                    ->join('users', 'users.id', '=', 'assignments.user_id')
                    ->join('role_assignments', 'role_assignments.user_id', '=', 'users.id')
                    ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
                    ->where('assignments.course_id', $course->id)
                    ->whereNull('assignments.revoked_at')
                    ->where('users.is_blocked', false)
                    ->where('roles.key', 'course_instructor')
                    ->where('roles.is_active', true)
                    ->where(fn ($query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
                    ->where(fn ($query) => $query->whereNull('role_assignments.expires_at')->orWhere('role_assignments.expires_at', '>', now()))
                    ->distinct()
                    ->count('users.id');
                abort_if($activeApprovedInstructorCount <= 1, 409, 'برای حفظ مسئولیت آموزشی دوره منتشرشده، ابتدا مدرس جایگزینِ دارای نقش فعال را منتسب کنید.');
            }

            $locked->update([
                'revoked_at' => now(),
                'revoked_by' => $request->user()->id,
            ]);

            return $locked;
        }, 3);

        app(\App\Services\AuditEventService::class)->record(
            'store.course.instructor_revoked',
            $request->user()->id,
            null,
            'store_course',
            $assignment->course_id,
            ['instructor_user_id' => $instructor->id],
            'admin_console'
        );

        return back()->with('status', 'مسئولیت مدرس از این دوره برداشته شد؛ سابقه انتساب حفظ شده است.');
    }
}
