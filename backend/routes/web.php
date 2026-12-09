<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Portal\PortalController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// ---------------------------------------------------------------- Super admin panel
Route::prefix('admin')->name('admin.')->group(function () {
    Route::middleware('guest:admin')->group(function () {
        Route::get('login', [Admin\AuthController::class, 'showLogin'])->name('login');
        Route::post('login', [Admin\AuthController::class, 'login'])->middleware('throttle:admin-login');
    });

    Route::middleware('auth:admin')->group(function () {
        Route::post('logout', [Admin\AuthController::class, 'logout'])->name('logout');
        Route::get('mfa/setup', [Admin\AuthController::class, 'showSetup'])->name('mfa.setup');
        Route::post('mfa/setup', [Admin\AuthController::class, 'confirmSetup'])->middleware('throttle:admin-login');
        Route::get('mfa', [Admin\AuthController::class, 'showChallenge'])->name('mfa.challenge');
        Route::post('mfa', [Admin\AuthController::class, 'challenge'])->middleware('throttle:admin-login');
        Route::post('mfa/send', [Admin\AuthController::class, 'sendCode'])->middleware('throttle:admin-login');
    });

    Route::middleware(['auth:admin', 'admin.mfa'])->group(function () {
        Route::get('/', Admin\DashboardController::class)->middleware('admin.can:dashboard.view')->name('dashboard');

        Route::middleware('admin.can:applications.review')->group(function () {
            Route::get('approvals', [Admin\ApprovalController::class, 'index'])->name('approvals.index');
            Route::get('approvals/id-types', [Admin\ApprovalController::class, 'idTypes'])->name('approvals.id-types');
            Route::post('approvals/id-types/{idType?}', [Admin\ApprovalController::class, 'saveIdType'])->name('approvals.id-types.save');
            Route::get('approvals/{user}', [Admin\ApprovalController::class, 'show'])->withTrashed()->name('approvals.show');
        });
        Route::post('approvals/{user}/decision', [Admin\ApprovalController::class, 'decide'])->middleware('admin.can:applications.review')->name('approvals.decide');
        Route::get('documents/{document}', [Admin\ApprovalController::class, 'document'])->middleware('admin.can:documents.view')->name('documents.show');

        Route::middleware('admin.can:users.manage')->group(function () {
            Route::post('users', [Admin\UserManageController::class, 'store'])->name('users.store');
            Route::get('users/export', [Admin\UserManageController::class, 'export'])->name('users.export');
            Route::put('users/{user}/profile', [Admin\UserManageController::class, 'updateProfile'])->name('users.profile');
            Route::post('users/{user}/password', [Admin\UserManageController::class, 'setPassword'])->name('users.password');
            Route::post('users/{user}/sign-out', [Admin\UserManageController::class, 'signOut'])->name('users.sign-out');
            Route::post('users/{user}/status', [Admin\UserManageController::class, 'forceStatus'])->name('users.status');
            Route::delete('users/{user}', [Admin\UserManageController::class, 'destroy'])->name('users.destroy');
            Route::post('users/{user}/restore', [Admin\UserManageController::class, 'restore'])->withTrashed()->name('users.restore');
        });
        Route::post('users/{user}/verify-contact', [Admin\UserManageController::class, 'verifyContact'])->middleware('admin.can:applications.review')->name('users.verify-contact');
        Route::middleware('admin.can:users.view')->group(function () {
            Route::get('users', [Admin\UserController::class, 'index'])->name('users.index');
            Route::get('users/{user}', [Admin\UserController::class, 'show'])->withTrashed()->name('users.show');
        });
        Route::put('users/{user}/checks/{check}', [Admin\UserController::class, 'saveCheckRule'])->middleware('admin.can:users.pricing')->name('users.check-rule');
        Route::post('api-builder/{check}/client-prices', [Admin\BuilderController::class, 'saveClientPrice'])->middleware('admin.can:users.pricing')->name('builder.client-prices');
        Route::post('users/{user}/wallet/credits', [Admin\UserController::class, 'addCredit'])->middleware('admin.can:wallet.adjust')->name('users.credit');
        Route::post('ledger/{entry}/reverse', [Admin\UserController::class, 'reverseCredit'])->middleware('admin.can:wallet.adjust')->name('ledger.reverse');

        Route::middleware('admin.can:checks.manage')->prefix('api-builder')->name('builder.')->group(function () {
            Route::get('/', [Admin\BuilderController::class, 'index'])->name('index');
            Route::post('/', [Admin\BuilderController::class, 'store'])->name('store');
            Route::post('categories/{category?}', [Admin\BuilderController::class, 'saveCategory'])->name('categories.save');
            Route::get('{check}', [Admin\BuilderController::class, 'edit'])->name('edit');
            Route::put('{check}', [Admin\BuilderController::class, 'updateDetails'])->name('update');
            Route::post('{check}/drafts', [Admin\BuilderController::class, 'newDraft'])->name('drafts');
            Route::post('{check}/toggle', [Admin\BuilderController::class, 'toggle'])->name('toggle');
            Route::delete('{check}', [Admin\BuilderController::class, 'destroy'])->name('destroy');
            Route::post('{check}/restore', [Admin\BuilderController::class, 'restore'])->name('restore');
            Route::post('{check}/rollback/{version}', [Admin\BuilderController::class, 'rollback'])->name('rollback');
            Route::post('versions/{version}/import-curl', [Admin\BuilderController::class, 'importCurl'])->name('import');
            Route::put('versions/{version}', [Admin\BuilderController::class, 'saveDraft'])->name('versions.save');
            Route::post('versions/{version}/setup', [Admin\BuilderController::class, 'importSetup'])->name('versions.setup.import');
            Route::get('versions/{version}/setup', [Admin\BuilderController::class, 'exportSetup'])->name('versions.setup.export');
            Route::post('versions/{version}/test', [Admin\BuilderController::class, 'test'])->name('versions.test');
            Route::post('versions/{version}/preview', [Admin\BuilderController::class, 'preview'])->name('versions.preview');
            Route::post('versions/{version}/publish', [Admin\BuilderController::class, 'publish'])->name('versions.publish');
        });
        Route::middleware('admin.can:credentials.manage')->group(function () {
            Route::get('credentials', [Admin\CredentialController::class, 'index'])->name('credentials.index');
            Route::post('credentials/{credential?}', [Admin\CredentialController::class, 'save'])->name('credentials.save');
            Route::delete('credentials/{credential}', [Admin\CredentialController::class, 'destroy'])->name('credentials.destroy');
        });

        Route::middleware('admin.can:verification.view')->group(function () {
            Route::get('activity', [Admin\ActivityController::class, 'index'])->name('activity.index');
            Route::get('activity/{run}', [Admin\ActivityController::class, 'show'])->name('activity.show');
        });
        Route::get('profit', [Admin\ProfitController::class, 'index'])->middleware('admin.can:payments.manage')->name('profit.index');

        Route::middleware('admin.can:payments.manage')->prefix('payments')->name('payments.')->group(function () {
            Route::get('/', [Admin\PaymentController::class, 'index'])->name('index');
            Route::post('orders/{order}/refund', [Admin\PaymentController::class, 'refund'])->name('refund');
            Route::post('reviews/{item}/resolve', [Admin\PaymentController::class, 'resolveReview'])->name('reviews.resolve');
            Route::post('reconcile', [Admin\PaymentController::class, 'reconcile'])->name('reconcile');
            Route::get('export', [Admin\PaymentController::class, 'export'])->name('export');
        });

        Route::middleware('admin.can:notifications.manage')->group(function () {
            Route::get('notifications', [Admin\NotificationController::class, 'index'])->name('notifications.index');
            Route::post('notifications', [Admin\NotificationController::class, 'save'])->name('notifications.save');
            Route::get('delivery', [Admin\DeliveryController::class, 'index'])->name('delivery.index');
            Route::post('delivery', [Admin\DeliveryController::class, 'save'])->name('delivery.save');
            Route::post('delivery/test', [Admin\DeliveryController::class, 'test'])->middleware('throttle:10,1')->name('delivery.test');
        });
        Route::middleware('admin.can:admins.manage')->prefix('team')->name('team.')->group(function () {
            Route::get('/', [Admin\TeamController::class, 'index'])->name('index');
            Route::post('/', [Admin\TeamController::class, 'store'])->name('store');
            Route::put('{admin}', [Admin\TeamController::class, 'update'])->name('update');
            Route::post('{admin}/password', [Admin\TeamController::class, 'resetPassword'])->name('password');
            Route::post('{admin}/mfa-reset', [Admin\TeamController::class, 'resetMfa'])->name('mfa');
            Route::put('{admin}/mobile', [Admin\TeamController::class, 'updateMobile'])->name('mobile');
            Route::post('two-factor/test', [Admin\TeamController::class, 'testTwoFactor'])->middleware('throttle:10,1')->name('two-factor.test');
            Route::post('two-factor', [Admin\TeamController::class, 'saveTwoFactor'])->name('two-factor');
        });
        Route::middleware('admin.can:settings.manage')->prefix('settings')->name('settings.')->group(function () {
            Route::get('general', [Admin\GeneralSettingsController::class, 'index'])->name('general');
            Route::post('general', [Admin\GeneralSettingsController::class, 'save'])->name('general.save');
            Route::get('payments', [Admin\PaymentSettingsController::class, 'index'])->name('payments');
            Route::post('payments', [Admin\PaymentSettingsController::class, 'save'])->name('payments.save');
            Route::post('payments/test', [Admin\PaymentSettingsController::class, 'test'])->middleware('throttle:10,1')->name('payments.test');
        });
        Route::get('audit', [Admin\AuditController::class, 'index'])->middleware('admin.can:audit.view')->name('audit.index');
    });
});

// ---------------------------------------------------------------- Customer web portal
Route::middleware('guest:web')->group(function () {
    Route::get('login', [PortalController::class, 'showLogin'])->name('portal.login');
    Route::post('login', [PortalController::class, 'login'])->middleware('throttle:auth');
    Route::get('register', [PortalController::class, 'showRegister'])->name('portal.register');
    Route::post('register', [PortalController::class, 'register'])->middleware('throttle:auth');
    Route::get('forgot-password', [PortalController::class, 'showForgotPassword'])->name('portal.forgot');
});
Route::get('legal/{page}', fn (string $page) => Inertia::render('Portal/Legal', ['page' => $page]))->whereIn('page', ['terms', 'privacy'])->name('legal');

Route::prefix('portal-api/v1')->middleware(['auth:web', \App\Http\Middleware\EnsureSessionNotRevoked::class, 'throttle:api'])->group(base_path('routes/customer.php'));

Route::middleware(['auth:web', \App\Http\Middleware\EnsureSessionNotRevoked::class])->group(function () {
    Route::post('logout', [PortalController::class, 'logout'])->name('portal.logout');
    Route::get('/', [PortalController::class, 'home'])->name('portal.home');
    Route::get('checks', [PortalController::class, 'checks'])->name('portal.checks');
    Route::get('checks/{slug}', [PortalController::class, 'check'])->name('portal.check');
    Route::get('runs/{reference}', [PortalController::class, 'run'])->name('portal.run');
    Route::get('wallet', [PortalController::class, 'wallet'])->name('portal.wallet');
    Route::get('wallet/receipts/{id}', [PortalController::class, 'receipt'])->whereNumber('id')->name('portal.receipt');
    Route::get('wallet/recharge/return', [PortalController::class, 'rechargeReturn'])->name('portal.recharge.return');
    Route::get('wallet/recharge/simulate', [PortalController::class, 'rechargeSimulator'])->name('portal.recharge.simulate');
    Route::get('activity', [PortalController::class, 'activity'])->name('portal.activity');
    Route::get('account', [PortalController::class, 'account'])->name('portal.account');
    Route::get('onboarding', [PortalController::class, 'onboarding'])->name('portal.onboarding');
});
