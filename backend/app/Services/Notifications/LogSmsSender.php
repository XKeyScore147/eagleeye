<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Log;

/** Development adapter: writes messages to the "notifications" log channel. */
class LogSmsSender implements SmsSender
{
    public function send(string $toE164, string $message, array $vars = []): array
    {
        Log::channel(config('logging.notifications_channel', 'stack'))->info('[sms] to '.$toE164.': '.$message);

        return ['ok' => true, 'id' => 'log-'.uniqid()];
    }

    public function name(): string { return 'log'; }
}
