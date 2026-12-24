<?php

namespace App\\Services;

use App\\Models\\StoreCourseEnrollment;
use App\\Models\\User;
use Illuminate\\Support\\Str;
use LogicException;

class CourseContentProtectionService
{
    /**
     * Build a stable, enrollment-specific visual attribution label.
     *
     * The short reference is an HMAC, not a database identifier. It can be
     * used to correlate a leaked recording with the enrolled learner without
     * exposing the learner's phone number or internal user/enrollment IDs.
     *
     * This watermark is deterrence and attribution, not DRM or a guarantee
     * against screen recording or browser-level extraction.
     *
     * @return array{label:string,reference:string}
     */
    public function watermarkFor(User $user, StoreCourseEnrollment $enrollment): array
    {
        if ((int) $enrollment->user_id !== (int) $user->id) {
            throw new LogicException('course_watermark_enrollment_owner_mismatch');
        }

        $name = Str::limit(Str::squish((string) $user->name), 40, '…');
        $name = $name !== '' ? $name : 'فراگیر';
        $reference = strtoupper(substr(hash_hmac(
            'sha256',
            'course-content-watermark|'.$enrollment->id.'|'.$user->id,
            (string) config('app.key')
        ), 0, 12));

        return [
            'label' => $name.' · FARAST · '.$reference,
            'reference' => $reference,
        ];
    }
}
