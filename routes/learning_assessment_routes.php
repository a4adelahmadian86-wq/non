<?php

use App\Http\Controllers\AdminCourseAssessmentController;
use App\Http\Controllers\StoreCourseAssessmentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function (): void {
    Route::get('/my-courses/{product}/assessments/{assessment}', [StoreCourseAssessmentController::class, 'show'])
        ->name('store.course.assessment.show');
    Route::post('/my-courses/{product}/assessments/{assessment}/start', [StoreCourseAssessmentController::class, 'start'])
        ->middleware('throttle:10,10')
        ->name('store.course.assessment.start');
    Route::post('/my-courses/{product}/assessments/{assessment}/submit', [StoreCourseAssessmentController::class, 'submit'])
        ->middleware('throttle:10,10')
        ->name('store.course.assessment.submit');
});

Route::middleware(['auth', 'admin', 'admin.section:store', 'throttle:120,1'])
    ->prefix('admin')->name('admin.')
    ->group(function (): void {
        Route::get('/store/{product}/course/assessments', [AdminCourseAssessmentController::class, 'index'])
            ->name('store.course.assessments.index');
        Route::get('/store/{product}/course/assessments/review', [AdminCourseAssessmentController::class, 'reviewIndex'])
            ->name('store.course.assessments.review');
        Route::post('/store/{product}/course/assessments/review/{attempt}', [AdminCourseAssessmentController::class, 'grade'])
            ->name('store.course.assessments.grade');
        Route::post('/store/{product}/course/assessments', [AdminCourseAssessmentController::class, 'store'])
            ->name('store.course.assessments.store');
        Route::post('/store/{product}/course/assessments/{assessment}/questions', [AdminCourseAssessmentController::class, 'storeQuestion'])
            ->name('store.course.assessments.questions.store');
        Route::patch('/store/{product}/course/assessments/{assessment}/certificate-policy', [AdminCourseAssessmentController::class, 'updateCertificatePolicy'])
            ->name('store.course.assessments.certificate-policy');
        Route::post('/store/{product}/course/assessments/{assessment}/publish', [AdminCourseAssessmentController::class, 'publish'])
            ->name('store.course.assessments.publish');
    });
