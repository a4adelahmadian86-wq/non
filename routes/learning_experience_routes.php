<?php

use App\Http\Controllers\StoreCourseLessonAnnotationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function (): void {
    Route::post('/my-courses/{product}/lessons/{lesson}/annotation', [StoreCourseLessonAnnotationController::class, 'update'])
        ->middleware('throttle:30,10')
        ->name('store.course.annotation.update');
});
