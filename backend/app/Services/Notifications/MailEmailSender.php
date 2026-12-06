<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Mail;

/** Sends through Laravel's configured mailer (SMTP, SES, Postmark, ...). */
class MailEmailSender implements EmailSender
{
    public function send(string $to, string $subject, string $body): array
    {
        try {
            Mail::raw($body, fn ($m) => $m->to($to)->subject($subject));
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Mailer error: '.class_basename($e)];
        }

        return ['ok' => true];
    }

    public function name(): string { return 'mail'; }
}
