<?php

use App\Http\Controllers\AdminCourseAssessmentController;
use App\Http\Controllers\AdminCourseController;
use App\Http\Controllers\AdminCourseInstructorController;
use App\Http\Controllers\AdminCourseLabController;
use App\Http\Controllers\AdminCourseLiveSessionController;
use App\Http\Controllers\InstructorCourseLabReviewController;
use App\Http\Controllers\AdminCoursePrerequisiteController;
use App\Http\Controllers\InstructorCourseController;
use App\Http\Controllers\InstructorCourseContentAccessController;
use App\Http\Controllers\InstructorCoursePricingController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'admin', 'admin.section:store'])
    ->prefix('admin')->name('admin.')
    ->group(function (): void {
        Route::put('/store/{product}/course/owner', [AdminCourseInstructorController::class, 'updateOwner'])
            ->name('store.course.owner.update');
        Route::post('/store/{product}/course/instructors', [AdminCourseInstructorController::class, 'store'])
            ->name('store.course.instructors.store');
        Route::delete('/store/{product}/course/instructors/{instructor}', [AdminCourseInstructorController::class, 'destroy'])
            ->name('store.course.instructors.destroy');
        Route::get('/store/{product}/course/lab-submissions/review', [InstructorCourseLabReviewController::class, 'index'])->name('store.course.labs.review');
        Route::post('/store/{product}/course/lab-submissions/review/{submission}', [InstructorCourseLabReviewController::class, 'review'])->middleware('throttle:30,10')->name('store.course.labs.review.submit');
        Route::get('/store/{product}/course/learners', [InstructorCourseController::class, 'learners'])
            ->name('store.course.learners.index');
        Route::get('/store/{product}/course/reports', [InstructorCourseController::class, 'reports'])
            ->name('store.course.reports');
        Route::get('/store/{product}/course/content-access', [InstructorCourseContentAccessController::class, 'index'])
            ->name('store.course.content-access');
        Route::get('/store/{product}/course/pricing', [InstructorCoursePricingController::class, 'edit'])
            ->name('store.course.pricing.edit');
        Route::put('/store/{product}/course/pricing', [InstructorCoursePricingController::class, 'update'])
            ->name('store.course.pricing.update');
        Route::get('/store/{product}/course/certificates/pending', [\App\Http\Controllers\StoreCourseCertificateController::class, 'pending'])
            ->name('store.course.certificates.pending');
        Route::post('/store/{product}/course/certificates/{certificate}/approve', [\App\Http\Controllers\StoreCourseCertificateController::class, 'approve'])
            ->name('store.course.certificates.approve');
        Route::post('/store/{product}/course/certificates/{certificate}/revoke', [\App\Http\Controllers\StoreCourseCertificateController::class, 'revoke'])
            ->middleware('throttle:20,10')
            ->name('store.course.certificates.revoke');

    });

Route::middleware(['auth'])->prefix('instructor')->name('instructor.')->group(function (): void {
    Route::get('/courses', [InstructorCourseController::class, 'index'])
        ->middleware('permission:courses.manage_assigned')
        ->name('courses.index');

    Route::get('/courses/create', [InstructorCourseController::class, 'create'])
        ->middleware('permission:courses.create')
        ->name('courses.create');
    Route::post('/courses', [InstructorCourseController::class, 'store'])
        ->middleware('permission:courses.create')
        ->name('courses.store');

    Route::middleware('course.instructor:courses.manage_assigned')->group(function (): void {
        Route::get('/courses/{product}/course', [AdminCourseController::class, 'edit'])->name('store.course.edit');
        Route::post('/courses/{product}/course/submit-for-review', [InstructorCourseController::class, 'submitForReview'])->middleware('throttle:10,10')->name('store.course.submit-review');
        Route::put('/courses/{product}/course', [AdminCourseController::class, 'update'])->name('store.course.update');
        Route::post('/courses/{product}/course/sections', [AdminCourseController::class, 'storeSection'])->name('store.course.sections.store');
        Route::put('/courses/{product}/course/sections/{section}', [AdminCourseController::class, 'updateSection'])->name('store.course.sections.update');
        Route::delete('/courses/{product}/course/sections/{section}', [AdminCourseController::class, 'deleteSection'])->name('store.course.sections.delete');
        Route::post('/courses/{product}/course/sections/{section}/lessons', [AdminCourseController::class, 'storeLesson'])->name('store.course.lessons.store');
        Route::put('/courses/{product}/course/lessons/{lesson}', [AdminCourseController::class, 'updateLesson'])->name('store.course.lessons.update');
        Route::delete('/courses/{product}/course/lessons/{lesson}', [AdminCourseController::class, 'deleteLesson'])->name('store.course.lessons.delete');
        Route::post('/courses/{product}/course/lessons/{lesson}/resources', [AdminCourseController::class, 'uploadResource'])->middleware('throttle:10,10')->name('store.course.resources.upload');
        Route::post('/courses/{product}/course/lessons/{lesson}/resources/{file}/attach-intake', [AdminCourseController::class, 'attachIntakeResource'])->middleware('throttle:20,10')->name('store.course.resources.attach-intake');
        Route::delete('/courses/{product}/course/lessons/{lesson}/resources/{file}', [AdminCourseController::class, 'deleteResource'])->name('store.course.resources.delete');
        Route::put('/courses/{product}/course/lessons/{lesson}/resources/{file}/delivery-policy', [AdminCourseController::class, 'updateResourceDeliveryPolicy'])->name('store.course.resources.delivery-policy');

        Route::get('/courses/{product}/course/labs/{lesson}', [AdminCourseLabController::class, 'edit'])->name('store.course.labs.edit');
        Route::put('/courses/{product}/course/labs/{lesson}', [AdminCourseLabController::class, 'update'])->middleware('throttle:20,10')->name('store.course.labs.update');
        Route::get('/courses/{product}/course/prerequisites', [AdminCoursePrerequisiteController::class, 'index'])->name('store.course.prerequisites.index');
        Route::post('/courses/{product}/course/prerequisites/{lesson}', [AdminCoursePrerequisiteController::class, 'update'])->name('store.course.prerequisites.update');
    });

    Route::middleware('course.instructor:courses.manage_learners')->group(function (): void {
        Route::get('/courses/{product}/course/learners', [InstructorCourseController::class, 'learners'])->name('store.course.learners.index');
    });

    Route::middleware('course.instructor:courses.reports.view')->group(function (): void {
        Route::get('/courses/{product}/course/reports', [InstructorCourseController::class, 'reports'])->name('store.course.reports');
        Route::get('/courses/{product}/course/content-access', [InstructorCourseContentAccessController::class, 'index'])->name('store.course.content-access');
    });

    Route::middleware('course.instructor:courses.certificates.approve')->group(function (): void {
        Route::get('/courses/{product}/course/certificates/pending', [\App\Http\Controllers\StoreCourseCertificateController::class, 'pending'])
            ->name('store.course.certificates.pending');
        Route::post('/courses/{product}/course/certificates/{certificate}/approve', [\App\Http\Controllers\StoreCourseCertificateController::class, 'approve'])
            ->name('store.course.certificates.approve');
    });

    Route::middleware('course.instructor:courses.pricing.manage')->group(function (): void {
        Route::get('/courses/{product}/course/pricing', [InstructorCoursePricingController::class, 'edit'])->name('store.course.pricing.edit');
        Route::put('/courses/{product}/course/pricing', [InstructorCoursePricingController::class, 'update'])->name('store.course.pricing.update');
        Route::post('/courses/{product}/price-proposal', [\App\Http\Controllers\StorePriceProposalController::class, 'create'])
            ->middleware('throttle:20,10')
            ->name('store.price-proposals.create');
    });

    Route::middleware('course.instructor:courses.assess')->group(function (): void {
        Route::get('/courses/{product}/course/lab-submissions/review', [InstructorCourseLabReviewController::class, 'index'])->name('store.course.labs.review');
        Route::post('/courses/{product}/course/lab-submissions/review/{submission}', [InstructorCourseLabReviewController::class, 'review'])->middleware('throttle:30,10')->name('store.course.labs.review.submit');
        Route::get('/courses/{product}/course/assessments', [AdminCourseAssessmentController::class, 'index'])->name('store.course.assessments.index');
        Route::get('/courses/{product}/course/assessments/review', [AdminCourseAssessmentController::class, 'reviewIndex'])->name('store.course.assessments.review');
        Route::post('/courses/{product}/course/assessments/review/{attempt}', [AdminCourseAssessmentController::class, 'grade'])->name('store.course.assessments.grade');
        Route::post('/courses/{product}/course/assessments', [AdminCourseAssessmentController::class, 'store'])->name('store.course.assessments.store');
        Route::post('/courses/{product}/course/assessments/{assessment}/questions', [AdminCourseAssessmentController::class, 'storeQuestion'])->name('store.course.assessments.questions.store');
        Route::patch('/courses/{product}/course/assessments/{assessment}/certificate-policy', [AdminCourseAssessmentController::class, 'updateCertificatePolicy'])->name('store.course.assessments.certificate-policy');
        Route::post('/courses/{product}/course/assessments/{assessment}/publish', [AdminCourseAssessmentController::class, 'publish'])->name('store.course.assessments.publish');
    });

    Route::middleware('course.instructor:courses.live.manage')->group(function (): void {
        Route::get('/courses/{product}/course/live-sessions', [AdminCourseLiveSessionController::class, 'index'])->name('store.course.live-sessions.index');
        Route::post('/courses/{product}/course/live-sessions', [AdminCourseLiveSessionController::class, 'store'])->middleware('throttle:20,10')->name('store.course.live-sessions.store');
        Route::put('/courses/{product}/course/live-sessions/{session}', [AdminCourseLiveSessionController::class, 'update'])->middleware('throttle:20,10')->name('store.course.live-sessions.update');
        Route::post('/courses/{product}/course/live-sessions/{session}/attendance', [AdminCourseLiveSessionController::class, 'attendance'])->middleware('throttle:60,10')->name('store.course.live-sessions.attendance');
    });
});
