<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\WebhookController;
use Illuminate\Support\Facades\Route;

/*
 * Public endpoints only. Signed-in customers use the portal's session API at /portal-api/v1
 * (routes/web.php + routes/customer.php).
 */
Route::prefix('v1')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('auth/password/forgot', [AuthController::class, 'forgotPassword']);
        Route::post('auth/password/reset', [AuthController::class, 'resetPassword']);
    });

    Route::post('webhooks/razorpay', [WebhookController::class, 'razorpay']);
});

// Roxmint collection webhooks (signed; see RoxmintRecharges::handleWebhook).
Route::post('webhooks/roxmint/collections', [WebhookController::class, 'roxmint'])->middleware('throttle:120,1');
