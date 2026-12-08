<?php

namespace App\Services\Accounts;

use App\Models\Admin;
use App\Models\AppSetting;
use App\Services\Notifications\DeliverySettings;
use App\Services\Notifications\EmailSender;
use App\Services\Notifications\SmsSender;
use App\Support\ApiError;
use App\Support\Mask;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Two-factor sign-in for staff, chosen by a super admin:
 *   off            password only
 *   email          a 6-digit code emailed at each sign-in
 *   whatsapp       a 6-digit code on WhatsApp (falls back to email for staff with no mobile)
 *   authenticator  a code from an authenticator app (TOTP)
 * Codes are stored hashed in the cache, expire after 10 minutes and allow 5 attempts.
 */
class StaffTwoFactor
{
    public const MODES = ['off', 'email', 'whatsapp', 'authenticator'];
    private const TTL_MINUTES = 10;
    private const MAX_ATTEMPTS = 5;
    private const COOLDOWN_SECONDS = 45;
    private const MAX_SENDS_PER_HOUR = 8;

    public function __construct(private readonly EmailSender $email, private readonly SmsSender $sms, private readonly DeliverySettings $delivery) {}

    /** Null when codes can be delivered on this channel, else the reason they can't. */
    public function deliveryProblem(string $channel): ?string
    {
        if (app()->environment('local', 'testing')) {
            return null; // codes go to the log on a developer machine
        }
        $s = $this->delivery->all();
        if ($channel === 'email' && $s['email_driver'] === 'log') {
            return 'Email sending is not set up. Configure SMTP in Settings → Notifications first.';
        }
        if ($channel === 'whatsapp' && $s['mobile_driver'] === 'log') {
            return 'WhatsApp sending is not set up. Configure it in Settings → Notifications first.';
        }

        return null;
    }

    public function mode(): string
    {
        $mode = AppSetting::get('admin_2fa_mode', config('eagleeye.admin.two_factor_default', 'off'));

        return in_array($mode, self::MODES, true) ? $mode : 'off';
    }

    public function setMode(string $mode): void
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException("Unknown two-factor mode $mode");
        }
        AppSetting::put('admin_2fa_mode', $mode);
    }

    public function usesCodes(?string $mode = null): bool
    {
        return in_array($mode ?? $this->mode(), ['email', 'whatsapp'], true);
    }

    /** Where this admin's code goes under a mode: [channel, destination]. */
    public function route(Admin $admin, ?string $mode = null): array
    {
        $mode ??= $this->mode();

        return $mode === 'whatsapp' && $admin->mobile ? ['whatsapp', $admin->mobile] : ['email', $admin->email];
    }

    /** @return array{channel: string, destination: string, expires_in_seconds: int, resend_after_seconds: int} */
    public function send(Admin $admin, ?string $mode = null): array
    {
        [$channel, $to] = $this->route($admin, $mode);
        if ($problem = $this->deliveryProblem($channel)) {
            throw new ApiError('otp_channel_unavailable', $problem, 422);
        }
        $key = "admin2fa:{$admin->id}";
        $state = Cache::get($key);
        if ($state && now()->getTimestamp() - $state['sent_at'] < self::COOLDOWN_SECONDS) {
            $wait = self::COOLDOWN_SECONDS - (now()->getTimestamp() - $state['sent_at']);
            throw new ApiError('otp_cooldown', "Wait {$wait}s before requesting another code.", 429, ['retry_after_seconds' => $wait]);
        }
        $hourKey = "admin2fa:sends:{$admin->id}:".now()->format('YmdH');
        if (Cache::increment($hourKey) > self::MAX_SENDS_PER_HOUR) {
            throw new ApiError('otp_rate_limited', 'Too many codes requested. Try again in an hour.', 429);
        }
        Cache::put($hourKey, Cache::get($hourKey), 3600);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $message = "Your EagleEye staff sign-in code is $code. It expires in ".self::TTL_MINUTES.' minutes. Never share it.';
        $result = $channel === 'whatsapp'
            ? $this->sms->send($to, $message, ['code' => $code, 'minutes' => self::TTL_MINUTES])
            : $this->email->send($to, 'Your EagleEye sign-in code', $message);
        if (! ($result['ok'] ?? false)) {
            Log::warning('Staff sign-in code could not be sent', ['admin_id' => $admin->id, 'channel' => $channel, 'error' => $result['error'] ?? null]);
            throw new ApiError('otp_send_failed', 'The code could not be sent ('.($result['error'] ?? 'delivery failed').'). Check Settings → Notifications.', 502);
        }

        Cache::put($key, ['hash' => $this->hash($admin, $code), 'attempts' => 0, 'sent_at' => now()->getTimestamp()], now()->addMinutes(self::TTL_MINUTES));

        return [
            'channel' => $channel,
            'destination' => $channel === 'email' ? Mask::email($to) : Mask::mobile($to),
            'expires_in_seconds' => self::TTL_MINUTES * 60,
            'resend_after_seconds' => self::COOLDOWN_SECONDS,
        ];
    }

    /** Check a code; a correct code is used up. Throws with a readable message when wrong. */
    public function verify(Admin $admin, string $code): void
    {
        $key = "admin2fa:{$admin->id}";
        $state = Cache::get($key);
        if (! $state) {
            throw new ApiError('otp_not_found', 'Request a new code to continue.', 422);
        }
        if ($state['attempts'] >= self::MAX_ATTEMPTS) {
            throw new ApiError('otp_attempts_exceeded', 'Too many incorrect attempts. Request a new code.', 429);
        }
        if (! hash_equals($state['hash'], $this->hash($admin, preg_replace('/\D/', '', $code)))) {
            $state['attempts']++;
            Cache::put($key, $state, now()->addMinutes(self::TTL_MINUTES));
            $left = self::MAX_ATTEMPTS - $state['attempts'];
            throw new ApiError('otp_invalid', $left > 0 ? "Incorrect code. $left attempt(s) left." : 'Too many incorrect attempts. Request a new code.', 422);
        }
        Cache::forget($key);
    }

    private function hash(Admin $admin, string $code): string
    {
        return hash_hmac('sha256', $admin->id.'|'.$code, (string) config('app.key'));
    }
}
