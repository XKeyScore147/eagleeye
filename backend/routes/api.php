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

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::post('me/password', [AuthController::class, 'changePassword']);
        Route::get('me/sessions', [AuthController::class, 'sessions']);
        Route::delete('me/sessions/{id}', [AuthController::class, 'revokeSession'])->whereNumber('id');
        Route::post('me/sessions/revoke-others', [AuthController::class, 'revokeOtherSessions']);
        Route::post('me/contact-change', [AuthController::class, 'requestContactChange'])->middleware('throttle:otp');
        Route::post('me/contact-change/verify', [AuthController::class, 'verifyContactChange'])->middleware('throttle:otp');
        Route::post('me/delete', [AuthController::class, 'deleteAccount']);

        Route::get('auth/otp/status', [OtpController::class, 'status']);
        Route::post('auth/otp/send', [OtpController::class, 'send'])->middleware('throttle:otp');
        Route::post('auth/otp/verify', [OtpController::class, 'verify'])->middleware('throttle:otp');

        Route::get('me/application', [ApplicationController::class, 'show']);
        Route::patch('me/application', [ApplicationController::class, 'update']);
        Route::post('me/application/documents', [ApplicationController::class, 'uploadDocument']);
        Route::delete('me/application/documents/{id}', [ApplicationController::class, 'deleteDocument'])->whereNumber('id');
        Route::post('me/application/submit', [ApplicationController::class, 'submit']);

        Route::get('checks', [CheckController::class, 'index']);
        Route::get('checks/{slug}', [CheckController::class, 'show']);
        Route::post('checks/{slug}/runs', [CheckController::class, 'run'])->middleware('throttle:runs');
        Route::get('runs', [CheckController::class, 'runs']);
        Route::get('runs/{reference}', [CheckController::class, 'showRun']);

        Route::post('web-login-link', [\App\Http\Controllers\WebLinkController::class, 'issue'])->middleware('throttle:otp');
        Route::get('wallet', [WalletController::class, 'show']);
        Route::get('wallet/transactions', [WalletController::class, 'transactions']);
        Route::get('wallet/transactions/export', [WalletController::class, 'export']);

        Route::get('web/recharges', [RechargeController::class, 'index']);
        Route::post('web/recharges', [RechargeController::class, 'store']);
        Route::get('web/recharges/{id}', [RechargeController::class, 'show'])->whereNumber('id');
        Route::post('web/recharges/{id}/confirm', [RechargeController::class, 'confirm'])->whereNumber('id');
        Route::post('web/recharges/{id}/simulate', [RechargeController::class, 'simulate'])->whereNumber('id');
        Route::get('web/recharges/{id}/receipt', [RechargeController::class, 'receipt'])->whereNumber('id');
    });
});
