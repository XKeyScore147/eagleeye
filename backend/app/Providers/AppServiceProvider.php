<?php

namespace App\Providers;

use App\Models\Admin;
use App\Services\Notifications\EmailSender;
use App\Services\Notifications\HttpSmsSender;
use App\Services\Notifications\LogEmailSender;
use App\Services\Notifications\LogSmsSender;
use App\Services\Notifications\MailEmailSender;
use App\Services\Notifications\SmsSender;
use App\Services\Payments\FakeRazorpayGateway;
use App\Services\Payments\LiveRazorpayGateway;
use App\Services\Payments\RazorpayGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SmsSender::class, fn () => match (config('eagleeye.notifications.sms_driver')) {
            'http' => new HttpSmsSender,
            default => new LogSmsSender,
        });
        $this->app->singleton(EmailSender::class, fn () => match (config('eagleeye.notifications.email_driver')) {
            'mail' => new MailEmailSender,
            default => new LogEmailSender,
        });
        $this->app->singleton(RazorpayGateway::class, fn () => config('services.razorpay.mode') === 'live'
            ? new LiveRazorpayGateway
            : new FakeRazorpayGateway);
    }

    public function boot(): void
    {
        Relation::enforceMorphMap([
            'user' => \App\Models\User::class,
            'admin' => \App\Models\Admin::class,
            'ledger_entry' => \App\Models\WalletLedgerEntry::class,
            'recharge_order' => \App\Models\RechargeOrder::class,
            'payment_refund' => \App\Models\PaymentRefund::class,
            'verification_request' => \App\Models\VerificationRequest::class,
            'verification_check' => \App\Models\VerificationCheck::class,
            'check_version' => \App\Models\VerificationCheckVersion::class,
            'provider_credential' => \App\Models\ProviderCredential::class,
            'id_document' => \App\Models\UserIdDocument::class,
            'user_check_rule' => \App\Models\UserCheckRule::class,
            'billing_review_item' => \App\Models\BillingReviewItem::class,
            'notification_template' => \App\Models\NotificationTemplate::class,
        ]);

        // Admin permissions ("checks.manage", ...) resolve through the role matrix.
        Gate::before(function ($actor, string $ability) {
            if ($actor instanceof Admin && str_contains($ability, '.')) {
                return $actor->hasPermission($ability);
            }

            return null;
        });

        RateLimiter::for('auth', fn (Request $r) => Limit::perMinute(10)->by('auth:'.$r->ip()));
        RateLimiter::for('otp', fn (Request $r) => Limit::perMinute(12)->by('otp:'.($r->user()?->id ?? $r->ip())));
        RateLimiter::for('runs', fn (Request $r) => Limit::perMinute(30)->by('runs:'.($r->user()?->id ?? $r->ip())));
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by('api:'.($r->user()?->id ?? $r->ip())));
        RateLimiter::for('admin-login', fn (Request $r) => Limit::perMinute(5)->by('admin-login:'.$r->ip()));
    }
}
