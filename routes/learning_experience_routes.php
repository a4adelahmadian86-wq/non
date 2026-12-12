<?php

use App\Http\Controllers\StoreCourseLessonAnnotationController;
use App\Http\Controllers\StoreCourseLabController;
use App\Http\Controllers\AdminCourseLabController;
use App\Http\Controllers\AdminCoursePrerequisiteController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function (): void {
    Route::post('/my-courses/{product}/lessons/{lesson}/lab/start', [StoreCourseLabController::class, 'start'])
        ->middleware('throttle:10,10')
        ->name('store.course.lab.start');
    Route::post('/my-courses/{product}/lessons/{lesson}/lab/attempts/{attempt}/submit', [StoreCourseLabController::class, 'submit'])
        ->middleware('throttle:20,10')
        ->whereNumber('attempt')
        ->name('store.course.lab.submit');
    Route::post('/my-courses/{product}/lessons/{lesson}/annotation', [StoreCourseLessonAnnotationController::class, 'update'])
        ->middleware('throttle:30,10')
        ->name('store.course.annotation.update');
});

Route::middleware(['auth', 'admin', 'admin.section:store'])
    ->prefix('admin')->name('admin.')
    ->group(function (): void {
        Route::get('/store/{product}/course/labs', [AdminCourseLabController::class, 'index'])
            ->name('store.course.labs.index');
        Route::get('/store/{product}/course/lessons/{lesson}/lab', [AdminCourseLabController::class, 'edit'])
            ->name('store.course.labs.edit');
        Route::put('/store/{product}/course/lessons/{lesson}/lab', [AdminCourseLabController::class, 'update'])
            ->name('store.course.labs.update');
        Route::post('/store/{product}/course/lessons/{lesson}/lab/attempts/{attempt}/grade', [AdminCourseLabController::class, 'grade'])
            ->middleware('throttle:30,10')
            ->whereNumber('attempt')
            ->name('store.course.labs.grade');
        Route::get('/store/{product}/course/prerequisites', [AdminCoursePrerequisiteController::class, 'index'])
            ->name('store.course.prerequisites.index');
        Route::post('/store/{product}/course/prerequisites/{lesson}', [AdminCoursePrerequisiteController::class, 'update'])
            ->name('store.course.prerequisites.update');
    });
