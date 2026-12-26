<?php

namespace App\Http\Controllers;

use App\Models\StoreCourseLiveSession;
use App\Models\StoreProduct;
use App\Services\AuthorizationService;
use App\Services\Live\LiveKitTokenService;
use App\Services\StoreCourseEnrollmentService;
use Illuminate\Http\Request;
use RuntimeException;

class StoreCourseLiveSessionJoinController extends Controller
{
    public function __invoke(
        Request $request,
        StoreProduct $product,
        StoreCourseLiveSession $session,
        StoreCourseEnrollmentService $enrollments,
        AuthorizationService $authorization,
        LiveKitTokenService $tokens
    ) {
        abort_unless($product->type === 'course' && $product->course, 404);
        abort_unless((int) $session->course_id === (int) $product->course->id, 404);

        $user = $request->user();
        $course = $product->course;
        $isAssignedInstructor = $course->instructors()
            ->whereKey($user->id)
            ->exists()
            && $authorization->hasActiveRole($user, 'course_instructor')
            && $authorization->allows($user, 'courses.live.manage');

        if (! $isAssignedInstructor) {
            $enrollment = $enrollments->activeEnrollmentFor($user, $product);
            abort_unless($enrollment && (int) $enrollment->course_id === (int) $session->course_id, 403);
        }
        abort_unless($session->status === StoreCourseLiveSession::STATUS_SCHEDULED, 409);

        $joinOpens = $session->starts_at->copy()->subMinutes(max(0, (int) config('services.livekit.join_early_minutes', 15)));
        $joinCloses = $session->ends_at->copy()->addMinutes(max(0, (int) config('services.livekit.join_late_minutes', 30)));
        abort_unless(now()->gte($joinOpens) && now()->lte($joinCloses), 403, 'زمان ورود به این کلاس فعال نیست.');

        try {
            $credentials = $tokens->issue($session, $user, $isAssignedInstructor);
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() === 'live_video_provider_unavailable') {
                return response()->json(['message' => 'سرویس کلاس زنده در حال حاضر فعال نیست.'], 503);
            }
            throw $exception;
        }

        return response()->json([
            'provider' => 'livekit',
            'url' => $credentials['url'],
            'token' => $credentials['token'],
            'room' => $credentials['room'],
            'expires_at' => $credentials['expires_at'],
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
