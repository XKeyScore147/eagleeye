<?php

/* Customer API for the web portal, mounted at /portal-api/v1 on the browser session (routes/web.php). */

use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CheckController;
use App\Http\Controllers\Api\V1\OtpController;
use App\Http\Controllers\Api\V1\RechargeController;
use App\Http\Controllers\Api\V1\WalletController;
use Illuminate\Support\Facades\Route;

Route::post('me/password', [AuthController::class, 'changePassword']);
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

Route::get('wallet', [WalletController::class, 'show']);
Route::get('wallet/transactions', [WalletController::class, 'transactions']);
Route::get('wallet/transactions/export', [WalletController::class, 'export']);

Route::get('web/recharges', [RechargeController::class, 'index']);
Route::post('web/recharges', [RechargeController::class, 'store']);
Route::get('web/recharges/{id}', [RechargeController::class, 'show'])->whereNumber('id');
Route::post('web/recharges/{id}/confirm', [RechargeController::class, 'confirm'])->whereNumber('id');
Route::post('web/recharges/{id}/simulate', [RechargeController::class, 'simulate'])->whereNumber('id');
Route::get('web/recharges/{id}/status', [RechargeController::class, 'status'])->whereNumber('id')->middleware('throttle:60,1');
Route::post('web/recharges/roxmint-simulate', [RechargeController::class, 'simulateRoxmint']);
Route::get('web/recharges/{id}/receipt', [RechargeController::class, 'receipt'])->whereNumber('id');
