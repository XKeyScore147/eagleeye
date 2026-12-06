<?php

use App\Models\Admin;
use App\Models\UserIdDocument;
use App\Models\VerificationRequest;
use App\Models\VerificationResult;
use App\Services\Payments\RechargeService;
use App\Services\Verification\VerificationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('eagleeye:recover-stale', function (VerificationService $svc) {
    $stats = $svc->recoverStale();
    $this->info("Re-dispatched {$stats['redispatched']} pending, failed {$stats['failed']} stalled verifications (holds released).");
})->purpose('Recover verification reservations left behind by worker failures');

Artisan::command('eagleeye:reconcile-payments', function (RechargeService $svc) {
    $s = $svc->reconcile();
    $this->info("Checked {$s['checked']} pending recharges: {$s['credited']} credited, {$s['expired']} expired.");
})->purpose('Credit captured Razorpay payments whose webhook or checkout confirmation was missed');

Artisan::command('eagleeye:purge-retention', function () {
    $results = VerificationResult::where('expires_at', '<', now())->count();
    VerificationResult::where('expires_at', '<', now())->delete();
    // Inputs of old requests are replaced; masked inputs and financial fields stay for history.
    $inputs = 0;
    VerificationRequest::where('completed_at', '<', now()->subDays(config('eagleeye.verification.result_retention_days')))
        ->whereNotNull('inputs_encrypted')->chunkById(200, function ($rows) use (&$inputs) {
            foreach ($rows as $r) {
                $r->update(['inputs_encrypted' => ['purged' => true]]);
                $inputs++;
            }
        });
    $docs = 0;
    UserIdDocument::whereNotNull('purge_after')->where('purge_after', '<', now())->each(function ($d) use (&$docs) {
        Storage::disk($d->disk)->delete($d->path);
        $d->delete();
        $docs++;
    });
    $this->info("Purged $results results, $inputs request inputs, $docs ID documents.");
})->purpose('Apply data retention to verification results and signup documents');

Artisan::command('eagleeye:create-admin {email} {name} {role}', function (string $email, string $name, string $role) {
    if (! in_array($role, [Admin::ROLE_SUPER, Admin::ROLE_REVIEWER, Admin::ROLE_API_MANAGER, Admin::ROLE_BILLING], true)) {
        return $this->error('Role must be super_admin, account_reviewer, api_manager or billing_admin.');
    }
    $password = $this->secret('Password (min 12 characters)');
    if (strlen((string) $password) < 12) {
        return $this->error('Password too short.');
    }
    Admin::updateOrCreate(['email' => $email], ['name' => $name, 'role' => $role, 'password' => $password, 'active' => true]);
    $this->info("Staff account $email ready. MFA enrolment is required at first sign-in.");
})->purpose('Create or update a staff account');

Schedule::command('eagleeye:recover-stale')->everyMinute()->withoutOverlapping();
Schedule::command('eagleeye:reconcile-payments')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('eagleeye:purge-retention')->dailyAt('02:30');
