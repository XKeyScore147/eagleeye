<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Http;

/**
 * Generic HTTP SMS gateway adapter. Configure SMS_HTTP_URL, auth header and a JSON body
 * template with {{to}}, {{message}} and {{sender}} to fit the gateway you use.
 */
class HttpSmsSender implements SmsSender
{
    public function send(string $toE164, string $message, array $vars = []): array
    {
        $cfg = config('eagleeye.notifications.sms_http');
        if (empty($cfg['url'])) {
            return ['ok' => false, 'error' => 'SMS_HTTP_URL is not configured'];
        }
        $body = strtr($cfg['body_template'], [
            '{{to}}' => addslashes($toE164),
            '{{message}}' => addcslashes($message, "\"\\\n"),
            '{{sender}}' => addslashes((string) $cfg['sender_id']),
        ]);
        try {
            $res = Http::timeout(10)
                ->withHeaders(array_filter([$cfg['auth_header'] => $cfg['auth_value']]))
                ->withBody($body, 'application/json')
                ->send($cfg['method'], $cfg['url']);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'SMS gateway unreachable'];
        }

        return $res->successful()
            ? ['ok' => true, 'id' => (string) ($res->json('id') ?? $res->json('message_id') ?? $res->json('data.id') ?? '')]
            : ['ok' => false, 'error' => 'SMS gateway HTTP '.$res->status()];
    }

    public function name(): string { return 'http'; }
}
