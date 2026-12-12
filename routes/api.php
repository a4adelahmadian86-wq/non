<?php

use App\Http\Controllers\Api\Internal\ProductAiBrokerController;
use Illuminate\Support\Facades\Route;

Route::post('/internal/product-ai/lease', [ProductAiBrokerController::class, 'lease'])->middleware('throttle:600,1');
Route::post('/internal/product-ai/report', [ProductAiBrokerController::class, 'report'])->middleware('throttle:1200,1');
