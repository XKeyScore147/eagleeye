<?php

use App\Models\Admin;
use App\Models\UserIdDocument;
use App\Models\VerificationRequest;
use App\Models\VerificationResult;
use App\Services\Payments\RechargeService;
use App\Services\Verification\VerificationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('eagleeye:recover-stale', function (VerificationService $svc) {
    $stats = $svc->recoverStale();
    $this->info("Re-dispatched {$stats['redispatched']} pending, failed {$stats['failed']} stalled verifications (holds released).");
})->purpose('Recover verification reservations left behind by worker failures');

Artisan::command('eagleeye:reconcile-payments', function (RechargeService $svc) {
    $s = $svc->reconcile();
    $this->info("Razorpay: checked {$s['checked']} pending, {$s['credited']} credited, {$s['expired']} expired. Roxmint: checked {$s['roxmint_checked']}, {$s['roxmint_credited']} credited, {$s['roxmint_events_retried']} stored webhook events retried.");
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

Artisan::command('eagleeye:staff-2fa {mode? : off, email, whatsapp or authenticator}', function (?string $mode = null) {
    $tf = app(\App\Services\Accounts\StaffTwoFactor::class);
    if ($mode === null) {
        $this->line('Staff two-factor sign-in: '.$tf->mode());

        return 0;
    }
    if (! in_array($mode, \App\Services\Accounts\StaffTwoFactor::MODES, true)) {
        $this->error('Use one of: '.implode(', ', \App\Services\Accounts\StaffTwoFactor::MODES));

        return 1;
    }
    $before = $tf->mode();
    $tf->setMode($mode);
    \App\Support\Audit::record('admin.two_factor_changed', null, ['from' => $before, 'to' => $mode, 'via' => 'server command']);
    $this->info("Staff two-factor sign-in: $before -> $mode");
})->purpose('Show or set staff two-factor sign-in (emergency switch if codes stop arriving)');

Artisan::command('eagleeye:admin-count', function () {
    $this->line((string) Admin::count());
})->purpose('Print the number of staff accounts (used by the installer)');

Artisan::command('eagleeye:health {--json : Machine-readable output}', function () {
    $checks = [];
    $run = function (string $name, callable $fn) use (&$checks) {
        try {
            $detail = $fn();
            $checks[$name] = ['ok' => $detail !== false, 'detail' => is_string($detail) ? $detail : ''];
        } catch (\Throwable $e) {
            $checks[$name] = ['ok' => false, 'detail' => mb_substr($e->getMessage(), 0, 160)];
        }
    };
    $run('database', fn () => DB::select('select 1 as ok')[0]->ok == 1 ? DB::connection()->getDriverName() : false);
    $run('migrations', function () {
        $files = count(glob(database_path('migrations/*.php')));
        $ran = DB::table('migrations')->count();

        return $ran >= $files ? "$ran ran" : "pending: ".($files - $ran);
    });
    $run('cache', function () {
        $key = 'eagleeye:health:'.bin2hex(random_bytes(4));
        Cache::put($key, 'ok', 10);
        $ok = Cache::get($key) === 'ok';
        Cache::forget($key);

        return $ok ? config('cache.default') : false;
    });
    $run('storage', function () {
        $disk = Storage::disk(config('eagleeye.documents.disk', 'private'));
        $path = '.health-'.bin2hex(random_bytes(4));
        $disk->put($path, 'ok');
        $ok = $disk->get($path) === 'ok';
        $disk->delete($path);

        return $ok ? $disk->path('') : false;
    });
    $run('scheduler', function () {
        $beat = (int) Cache::get('eagleeye:scheduler_heartbeat', 0);

        return $beat && now()->getTimestamp() - $beat < 180 ? 'last beat '.(now()->getTimestamp() - $beat).'s ago' : false;
    });
    $run('queue', function () {
        if (config('eagleeye.verification.dispatch') !== 'queue') {
            return 'sync dispatch';
        }
        $beat = (int) Cache::get('eagleeye:worker_heartbeat', 0);

        return $beat && now()->getTimestamp() - $beat < 180 ? 'worker beat '.(now()->getTimestamp() - $beat).'s ago' : false;
    });
    $run('failed_jobs_24h', fn () => ($n = DB::table('failed_jobs')->where('failed_at', '>', now()->subDay())->count()) === 0 ? 'none' : false);
    if (app()->environment('production')) {
        $run('production_settings', function () {
            $problems = array_keys(array_filter([
                'APP_DEBUG is on' => config('app.debug'),
                'OTP_FIXED_CODE is set' => (bool) config('eagleeye.otp.fixed_code_for_local'),
                'APP_URL is not https' => ! str_starts_with((string) config('app.url'), 'https://'),
                'SESSION_SECURE_COOKIE is off' => ! config('session.secure'),
                'VERIFICATION_ENVIRONMENT must be test or production' => ! in_array(config('eagleeye.verification.environment'), ['test', 'production'], true),
                'Roxmint is the active gateway but ROXMINT_MODE/secrets are not set' => \App\Services\Payments\RechargeService::activeProvider() === 'roxmint'
                    && ! \App\Services\Payments\PaymentSettings::roxmintStatus()['ready'],
            ]));

            return $problems ? throw new RuntimeException(implode('; ', $problems)) : 'ok';
        });
    }

    $healthy = ! in_array(false, array_column($checks, 'ok'), true);
    if ($this->option('json')) {
        $this->line(json_encode(['healthy' => $healthy, 'checks' => $checks]));
    } else {
        foreach ($checks as $name => $c) {
            $this->line(sprintf('%s %-20s %s', $c['ok'] ? '<info>OK  </info>' : '<error>FAIL</error>', $name, $c['detail']));
        }
    }

    return $healthy ? 0 : 1;
})->purpose('Check database, cache, storage, scheduler, queue worker and production settings');

// Heartbeats read by eagleeye:health. The worker beat runs on the verifications queue, so it proves a worker is consuming it.
Schedule::call(fn () => Cache::put('eagleeye:scheduler_heartbeat', now()->getTimestamp(), 600))->everyMinute()->name('scheduler-heartbeat');
Schedule::job(new \App\Jobs\WorkerHeartbeat, 'verifications')->everyMinute()->when(fn () => config('eagleeye.verification.dispatch') === 'queue');

Schedule::command('eagleeye:recover-stale')->everyMinute()->withoutOverlapping();
Schedule::command('eagleeye:reconcile-payments')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('eagleeye:purge-retention')->dailyAt('02:30');
