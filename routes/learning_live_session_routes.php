<?php

use App\Http\Controllers\AdminCourseLiveSessionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'admin', 'admin.section:store', 'throttle:120,1'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/store/{product}/course/live-sessions', [AdminCourseLiveSessionController::class, 'index'])
            ->name('store.course.live-sessions.index');
        Route::post('/store/{product}/course/live-sessions', [AdminCourseLiveSessionController::class, 'store'])
            ->middleware('throttle:20,10')->name('store.course.live-sessions.store');
        Route::put('/store/{product}/course/live-sessions/{session}', [AdminCourseLiveSessionController::class, 'update'])
            ->middleware('throttle:20,10')->name('store.course.live-sessions.update');
        Route::post('/store/{product}/course/live-sessions/{session}/attendance', [AdminCourseLiveSessionController::class, 'attendance'])
            ->middleware('throttle:60,10')->name('store.course.live-sessions.attendance');
    });

// Learner join is bound to the existing paid/active course enrollment.
Route::middleware(['auth', 'throttle:10,1'])
    ->post('/store/{product}/course/live-sessions/{session}/join', \\App\\Http\\Controllers\\StoreCourseLiveSessionJoinController::class)
    ->name('store.course.live-sessions.join');
