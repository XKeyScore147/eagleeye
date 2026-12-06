<?php

namespace App\Services\Notifications;

use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\User;
use App\Support\Mask;

class NotificationService
{
    /** Built-in templates; admins can override any of them in Notifications. */
    public const DEFAULTS = [
        'otp_signup' => [
            'email' => ['subject' => 'Your EagleEye verification code', 'body' => "Your EagleEye email verification code is {{code}}. It expires in {{minutes}} minutes. Never share this code."],
            'sms' => ['body' => 'EagleEye code {{code}} to verify your mobile. Valid {{minutes}} min. Do not share.'],
        ],
        'otp_contact_change' => [
            'email' => ['subject' => 'Confirm your new EagleEye email', 'body' => 'Your code to confirm this email address is {{code}}. It expires in {{minutes}} minutes.'],
            'sms' => ['body' => 'EagleEye code {{code}} to confirm your new mobile. Valid {{minutes}} min.'],
        ],
        'otp_password_reset' => [
            'email' => ['subject' => 'Reset your EagleEye password', 'body' => 'Your password reset code is {{code}}. It expires in {{minutes}} minutes. If you did not ask for this, ignore this email.'],
            'sms' => ['body' => 'EagleEye password reset code {{code}}. Valid {{minutes}} min.'],
        ],
        'application_approved' => [
            'email' => ['subject' => 'Your EagleEye account is approved', 'body' => "Hi {{name}},\n\nYour EagleEye account is approved. Fund your wallet and run your first check.\n\n— EagleEye"],
            'sms' => ['body' => 'EagleEye: your account is approved. Fund your wallet to start running checks.'],
        ],
        'application_more_info' => [
            'email' => ['subject' => 'EagleEye needs more information', 'body' => "Hi {{name}},\n\nOur reviewer needs a few updates before approving your account:\n\n{{message}}\n\nOpen the EagleEye app to update your application.\n\n— EagleEye"],
            'sms' => ['body' => 'EagleEye: we need more information to approve your account. Open the app to update your application.'],
        ],
        'application_rejected' => [
            'email' => ['subject' => 'Update on your EagleEye application', 'body' => "Hi {{name}},\n\nWe could not approve your EagleEye account.\n\n{{message}}\n\n— EagleEye"],
            'sms' => ['body' => 'EagleEye: we could not approve your account. Check your email or the app for details.'],
        ],
        'account_suspended' => [
            'email' => ['subject' => 'Your EagleEye account is suspended', 'body' => "Hi {{name}},\n\nYour EagleEye account has been suspended. New checks and recharges are blocked.\n\n{{message}}\n\n— EagleEye"],
        ],
        'wallet_credited' => [
            'email' => ['subject' => 'EagleEye wallet credited', 'body' => "Hi {{name}},\n\n{{amount}} was added to your EagleEye wallet ({{label}}). Reference: {{reference}}.\n\n— EagleEye"],
        ],
    ];

    public function __construct(private readonly SmsSender $sms, private readonly EmailSender $email) {}

    /** @param list<string> $channels */
    public function notify(?User $user, string $key, array $channels, array $vars = [], ?string $emailTo = null, ?string $smsTo = null): void
    {
        foreach ($channels as $channel) {
            $template = $this->template($key, $channel);
            if (! $template) {
                continue;
            }
            $to = $channel === 'email' ? ($emailTo ?? $user?->email) : ($smsTo ?? $user?->mobile);
            if (! $to) {
                continue;
            }
            $vars = array_merge(['name' => $user?->name ?? ''], $vars);
            $render = fn (?string $s) => $s === null ? null : preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => (string) ($vars[$m[1]] ?? ''), $s);

            if (! $template['enabled']) {
                $this->record($user, $key, $channel, $to, 'skipped', null, 'Template disabled');
                continue;
            }
            $result = $channel === 'email'
                ? $this->email->send($to, $render($template['subject']) ?? 'EagleEye', $render($template['body']))
                : $this->sms->send($to, $render($template['body']));
            $this->record($user, $key, $channel, $to, $result['ok'] ? 'sent' : 'failed', $result['id'] ?? null, $result['error'] ?? null);
        }
    }

    public function template(string $key, string $channel): ?array
    {
        $row = NotificationTemplate::where('key', $key)->where('channel', $channel)->first();
        if ($row) {
            return ['subject' => $row->subject, 'body' => $row->body, 'enabled' => $row->enabled];
        }
        $d = self::DEFAULTS[$key][$channel] ?? null;

        return $d ? ['subject' => $d['subject'] ?? null, 'body' => $d['body'], 'enabled' => true] : null;
    }

    private function record(?User $user, string $key, string $channel, string $to, string $status, ?string $id, ?string $error): void
    {
        NotificationDelivery::create([
            'user_id' => $user?->id,
            'template_key' => $key,
            'channel' => $channel,
            'destination_masked' => $channel === 'email' ? Mask::email($to) : Mask::mobile($to),
            'driver' => $channel === 'email' ? $this->email->name() : $this->sms->name(),
            'status' => $status,
            'provider_message_id' => $id,
            'error' => $error,
        ]);
    }
}
