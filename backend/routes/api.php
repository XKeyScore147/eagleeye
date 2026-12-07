<?php

use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CheckController;
use App\Http\Controllers\Api\V1\OtpController;
use App\Http\Controllers\Api\V1\RechargeController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\WebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('config', [AuthController::class, 'config']);

    Route::middleware('throttle:auth')->group(function () {
        Route::post('auth/register', [AuthController::class, 'register']);
        Route::post('auth/login', [AuthController::class, 'login']);
        Route::post('auth/password/forgot', [AuthController::class, 'forgotPassword']);
        Route::post('auth/password/reset', [AuthController::class, 'resetPassword']);
    });

    Route::post('webhooks/razorpay', [WebhookController::class, 'razorpay']);

    // The signed-in customer API. The web portal uses the same routes on its browser session
    // under /portal-api/v1 (routes/web.php), so it works on any host name, LAN IPs included.
    Route::middleware(['auth:sanctum', 'throttle:api'])->group(base_path('routes/customer.php'));
});
