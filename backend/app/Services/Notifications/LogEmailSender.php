<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Log;

class LogEmailSender implements EmailSender
{
    public function send(string $to, string $subject, string $body): array
    {
        Log::channel(config('logging.notifications_channel', 'stack'))->info("[email] to $to: $subject\n$body");

        return ['ok' => true, 'id' => 'log-'.uniqid()];
    }

    public function name(): string { return 'log'; }
}
