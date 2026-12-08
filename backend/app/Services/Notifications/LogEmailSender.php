<?php

namespace App\Services\Notifications;

use App\Support\Redact;
use Illuminate\Support\Facades\Log;

class LogEmailSender implements EmailSender
{
    public function send(string $to, string $subject, string $body): array
    {
        $line = Redact::enabled() ? '[email] to '.Redact::email($to).': '.Redact::text($subject)."\n".Redact::text($body) : "[email] to $to: $subject\n$body";
        Log::channel(config('logging.notifications_channel', 'stack'))->info($line);

        return ['ok' => true, 'id' => 'log-'.uniqid()];
    }

    public function name(): string { return 'log'; }
}
