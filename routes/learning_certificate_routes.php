<?php

use App\Http\Controllers\StoreCourseCertificateController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::post('/my-courses/{product}/certificate/request', [StoreCourseCertificateController::class, 'request'])
        ->middleware('throttle:10,10')
        ->name('store.course.certificate.request');
});

Route::get('/certificates/verify/{verification_code}', [StoreCourseCertificateController::class, 'verify'])
    ->where('verification_code', '[A-Za-z0-9]+')
    ->middleware('throttle:60,10')
    ->name('store.course.certificate.verify');
