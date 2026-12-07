<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Mail;

/** Sends email the way the super admin chose under OTP & Email delivery. */
class ConfiguredEmailSender implements EmailSender
{
    private string $last = 'log';

    public function __construct(private readonly DeliverySettings $settings) {}

    public function send(string $to, string $subject, string $body): array
    {
        $s = $this->settings->all();
        $this->last = $s['email_driver'];

        return match ($s['email_driver']) {
            'env' => (new MailEmailSender)->send($to, $subject, $body),
            'smtp' => $this->smtp($s, $to, $subject, $body),
            default => (new LogEmailSender)->send($to, $subject, $body),
        };
    }

    private function smtp(array $s, string $to, string $subject, string $body): array
    {
        if ($s['smtp_host'] === '' || $s['from_address'] === '') {
            return ['ok' => false, 'error' => 'SMTP host and From address are not set'];
        }
        try {
            $mailer = Mail::build([
                'transport' => 'smtp',
                'host' => $s['smtp_host'],
                'port' => (int) $s['smtp_port'],
                // "ssl" means implicit TLS (usually port 465); "tls" upgrades with STARTTLS (587).
                'scheme' => $s['smtp_encryption'] === 'ssl' ? 'smtps' : 'smtp',
                'username' => $s['smtp_username'] ?: null,
                'password' => $this->settings->secret('smtp_password'),
                'timeout' => 15,
            ]);
            $mailer->raw($body, fn ($m) => $m->to($to)->from($s['from_address'], $s['from_name'] ?: 'EagleEye')->subject($subject));
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'SMTP: '.mb_substr($e->getMessage(), 0, 200)];
        }

        return ['ok' => true];
    }

    public function name(): string { return $this->last === 'env' ? 'mail' : $this->last; }
}
