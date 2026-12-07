<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Http;

/** Sends mobile OTPs and messages by WhatsApp or SMS, as chosen under OTP & Email delivery. */
class ConfiguredMobileSender implements SmsSender
{
    private string $last = 'log';

    public function __construct(private readonly DeliverySettings $settings) {}

    public function send(string $toE164, string $message, array $vars = []): array
    {
        $s = $this->settings->all();
        $this->last = $s['mobile_driver'];

        return match ($s['mobile_driver']) {
            'whatsapp_cloud' => $this->whatsappCloud($s, $toE164, $message, $vars),
            'whatsapp_http', 'sms_http' => $this->http($s, $toE164, $message, $vars),
            default => (new LogSmsSender)->send($toE164, $message),
        };
    }

    /**
     * Meta's WhatsApp Cloud API. OTPs need an approved "Authentication" template whose code is {{1}}
     * (with a copy-code button). Other messages go as plain text, which WhatsApp only delivers if
     * the person messaged your number in the last 24 hours.
     */
    private function whatsappCloud(array $s, string $to, string $message, array $vars): array
    {
        $token = $this->settings->secret('whatsapp_token');
        if ($s['whatsapp_phone_number_id'] === '' || ! $token) {
            return ['ok' => false, 'error' => 'WhatsApp phone number ID and access token are not set'];
        }
        $digits = ltrim($to, '+');
        $code = $vars['code'] ?? null;
        $payload = ['messaging_product' => 'whatsapp', 'to' => $digits];
        if ($code !== null && $s['whatsapp_template'] !== '') {
            $payload += ['type' => 'template', 'template' => [
                'name' => $s['whatsapp_template'],
                'language' => ['code' => $s['whatsapp_language'] ?: 'en'],
                'components' => [
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => (string) $code]]],
                    ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => (string) $code]]],
                ],
            ]];
        } else {
            $payload += ['type' => 'text', 'text' => ['body' => $message]];
        }
        $version = preg_match('/^v\d+\.\d+$/', $s['whatsapp_api_version']) ? $s['whatsapp_api_version'] : 'v21.0';
        try {
            $res = Http::timeout(15)->withToken($token)
                ->post("https://graph.facebook.com/{$version}/".rawurlencode($s['whatsapp_phone_number_id']).'/messages', $payload);
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'WhatsApp API unreachable'];
        }
        if ($res->successful()) {
            return ['ok' => true, 'id' => (string) ($res->json('messages.0.id') ?? '')];
        }

        return ['ok' => false, 'error' => 'WhatsApp HTTP '.$res->status().': '.mb_substr((string) ($res->json('error.message') ?? ''), 0, 160)];
    }

    /** Any provider with an HTTP API: the body template gets {{to}}, {{to_digits}}, {{message}} and {{code}}. */
    private function http(array $s, string $to, string $message, array $vars): array
    {
        if ($s['http_url'] === '' || ! str_starts_with($s['http_url'], 'https://')) {
            return ['ok' => false, 'error' => 'Provider URL is not set (it must start with https://)'];
        }
        $esc = fn (string $v) => substr(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
        $body = strtr($s['http_body_template'], [
            '{{to}}' => $esc($to), '{{to_digits}}' => $esc(ltrim($to, '+')),
            '{{message}}' => $esc($message), '{{code}}' => $esc((string) ($vars['code'] ?? '')),
        ]);
        $auth = $this->settings->secret('http_auth_value');
        try {
            $res = Http::timeout(15)
                ->withHeaders(array_filter([$s['http_auth_header'] ?: 'Authorization' => $auth]))
                ->withBody($body, 'application/json')
                ->send(in_array($s['http_method'], ['POST', 'PUT', 'GET'], true) ? $s['http_method'] : 'POST', $s['http_url']);
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'Provider unreachable'];
        }

        return $res->successful()
            ? ['ok' => true, 'id' => (string) ($res->json('id') ?? $res->json('message_id') ?? $res->json('data.id') ?? '')]
            : ['ok' => false, 'error' => 'Provider HTTP '.$res->status()];
    }

    public function name(): string { return $this->last; }
}
