<?php

namespace App\Services\Accounts;

use App\Models\OtpChallenge;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Support\ApiError;
use App\Support\Mask;
use Illuminate\Support\Facades\DB;

/**
 * Independent email and SMS one-time codes. A code only verifies the channel it was sent on;
 * codes are stored as keyed hashes and expire, with attempt limits and resend cooldowns.
 */
class OtpService
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function send(User $user, string $channel, string $purpose = 'signup', ?string $destination = null): array
    {
        $this->assertChannel($channel);
        $destination ??= $channel === 'email' ? $user->email : $user->mobile;
        if ($purpose === 'signup' && $this->isVerified($user, $channel)) {
            throw new ApiError('already_verified', ucfirst($this->label($channel)).' is already verified.', 409);
        }

        $cfg = config('eagleeye.otp');
        $latest = OtpChallenge::where('user_id', $user->id)->where('channel', $channel)->where('purpose', $purpose)->latest('id')->first();
        if ($latest && $latest->last_sent_at->diffInSeconds(now()) < $cfg['resend_cooldown_seconds']) {
            $wait = $cfg['resend_cooldown_seconds'] - (int) $latest->last_sent_at->diffInSeconds(now());
            throw new ApiError('otp_cooldown', "Wait {$wait}s before requesting another code.", 429, ['retry_after_seconds' => $wait]);
        }
        $sentLastHour = OtpChallenge::where('user_id', $user->id)->where('channel', $channel)->where('created_at', '>=', now()->subHour())->sum('send_count');
        if ($sentLastHour >= $cfg['max_sends_per_hour']) {
            throw new ApiError('otp_rate_limited', 'Too many codes requested. Try again in an hour.', 429, ['retry_after_seconds' => 3600]);
        }

        $code = $this->generateCode();
        DB::transaction(function () use ($user, $channel, $purpose, $destination, $code, $cfg) {
            OtpChallenge::where('user_id', $user->id)->where('channel', $channel)->where('purpose', $purpose)
                ->whereNull('verified_at')->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
            OtpChallenge::create([
                'user_id' => $user->id,
                'channel' => $channel,
                'purpose' => $purpose,
                'destination' => $destination,
                'code_hash' => $this->hash($code, $destination),
                'max_attempts' => $cfg['max_attempts'],
                'last_sent_at' => now(),
                'expires_at' => now()->addMinutes($cfg['ttl_minutes']),
            ]);
        });

        $this->notifications->notify($user, 'otp_'.$purpose, [$channel], ['code' => $code, 'minutes' => $cfg['ttl_minutes']],
            emailTo: $channel === 'email' ? $destination : null, smsTo: $channel === 'sms' ? $destination : null);

        return [
            'channel' => $channel,
            'destination' => $channel === 'email' ? Mask::email($destination) : Mask::mobile($destination),
            'expires_in_seconds' => $cfg['ttl_minutes'] * 60,
            'resend_after_seconds' => $cfg['resend_cooldown_seconds'],
        ];
    }

    /** Verify a code. Returns the destination it proved control of. */
    public function verify(User $user, string $channel, string $code, string $purpose = 'signup'): string
    {
        $this->assertChannel($channel);

        // The transaction returns an error instead of throwing it, so that a failed attempt's
        // counter increment is committed (throwing inside would roll it back).
        $outcome = DB::transaction(function () use ($user, $channel, $code, $purpose) {
            $challenge = OtpChallenge::where('user_id', $user->id)->where('channel', $channel)->where('purpose', $purpose)
                ->whereNull('verified_at')->whereNull('invalidated_at')->latest('id')->lockForUpdate()->first();

            if (! $challenge) {
                return new ApiError('otp_not_found', 'Request a new code to continue.', 422);
            }
            if ($challenge->expires_at->isPast()) {
                return new ApiError('otp_expired', 'This code has expired. Request a new one.', 422);
            }
            if ($challenge->attempts >= $challenge->max_attempts) {
                return new ApiError('otp_attempts_exceeded', 'Too many incorrect attempts. Request a new code.', 429);
            }
            if ($purpose === 'signup' && $challenge->destination !== ($channel === 'email' ? $user->email : $user->mobile)) {
                $challenge->update(['invalidated_at' => now()]);

                return new ApiError('otp_destination_changed', 'Your contact details changed. Request a new code.', 422);
            }

            if (! hash_equals($challenge->code_hash, $this->hash(preg_replace('/\D/', '', $code), $challenge->destination))) {
                $challenge->increment('attempts');
                $left = $challenge->max_attempts - $challenge->attempts;

                return new ApiError('otp_invalid', $left > 0 ? "Incorrect code. $left attempt(s) left." : 'Too many incorrect attempts. Request a new code.', 422, ['attempts_left' => max(0, $left)]);
            }

            $challenge->update(['verified_at' => now()]);
            if ($purpose === 'signup') {
                $user->forceFill([$channel === 'email' ? 'email_verified_at' : 'mobile_verified_at' => now()])->save();
            }

            return $challenge->destination;
        });

        if ($outcome instanceof ApiError) {
            throw $outcome;
        }

        return $outcome;
    }

    /** A destination change invalidates the existing verification for that channel. */
    public function invalidateChannel(User $user, string $channel): void
    {
        $user->forceFill([$channel === 'email' ? 'email_verified_at' : 'mobile_verified_at' => null])->save();
        OtpChallenge::where('user_id', $user->id)->where('channel', $channel)->whereNull('verified_at')->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
    }

    public function status(User $user): array
    {
        $out = [];
        foreach (['email', 'sms'] as $channel) {
            $latest = OtpChallenge::where('user_id', $user->id)->where('channel', $channel)->where('purpose', 'signup')->latest('id')->first();
            $cooldown = $latest ? max(0, config('eagleeye.otp.resend_cooldown_seconds') - (int) $latest->last_sent_at->diffInSeconds(now())) : 0;
            $out[$channel] = [
                'verified' => $this->isVerified($user, $channel),
                'destination' => $channel === 'email' ? $user->maskedEmail() : $user->maskedMobile(),
                'code_sent' => (bool) $latest?->isOpen(),
                'resend_after_seconds' => $cooldown,
            ];
        }

        return $out;
    }

    private function isVerified(User $user, string $channel): bool
    {
        return $channel === 'email' ? $user->email_verified_at !== null : $user->mobile_verified_at !== null;
    }

    private function generateCode(): string
    {
        $fixed = config('eagleeye.otp.fixed_code_for_local');
        if ($fixed && app()->environment(['local', 'testing'])) {
            return (string) $fixed;
        }

        return str_pad((string) random_int(0, 10 ** config('eagleeye.otp.length') - 1), config('eagleeye.otp.length'), '0', STR_PAD_LEFT);
    }

    private function hash(string $code, string $destination): string
    {
        return hash_hmac('sha256', $code.'|'.mb_strtolower($destination), config('app.key'));
    }

    private function assertChannel(string $channel): void
    {
        if (! in_array($channel, ['email', 'sms'], true)) {
            throw new ApiError('invalid_channel', 'Channel must be email or sms.', 422);
        }
    }

    private function label(string $channel): string
    {
        return $channel === 'email' ? 'email' : 'mobile number';
    }
}
