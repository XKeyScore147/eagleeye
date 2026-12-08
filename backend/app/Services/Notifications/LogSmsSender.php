<?php

namespace App\Services\Notifications;

use App\Support\Redact;
use Illuminate\Support\Facades\Log;

/** Development adapter: writes messages to the "notifications" log channel (masked outside local). */
class LogSmsSender implements SmsSender
{
    public function send(string $toE164, string $message, array $vars = []): array
    {
        $line = Redact::enabled() ? '[sms] to '.Redact::phone($toE164).': '.Redact::text($message) : '[sms] to '.$toE164.': '.$message;
        Log::channel(config('logging.notifications_channel', 'stack'))->info($line);

        return ['ok' => true, 'id' => 'log-'.uniqid()];
    }

    public function name(): string { return 'log'; }
}
