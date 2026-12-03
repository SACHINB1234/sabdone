<?php

use App\Http\Controllers\PaymentController;
use App\Models\Destination;
use Illuminate\Support\Facades\Route;

Route::get('/destinations', fn () => Destination::query()
    ->where('is_published', true)
    ->orderBy('priority_rank')
    ->get(['id', 'name', 'slug', 'category', 'image_url', 'current_crowd_level', 'badge_text']));

Route::post('/webhooks/razorpay', [PaymentController::class, 'razorpayWebhook'])
    ->middleware('throttle:60,1')->name('webhooks.razorpay');
Route::post('/webhooks/phonepe', [PaymentController::class, 'phonePeWebhook'])
    ->middleware('throttle:60,1')->name('webhooks.phonepe');
Route::post('/webhooks/cashfree', [PaymentController::class, 'cashfreeWebhook'])
    ->middleware('throttle:60,1')->name('webhooks.cashfree');
