<?php

namespace App\Services\Notifications;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Crypt;

/**
 * How emails and mobile OTPs are sent, set by a super admin under OTP & Email delivery.
 * Stored in app_settings; passwords and tokens are encrypted and never sent back to the page.
 * Anything not set here falls back to the .env configuration.
 */
class DeliverySettings
{
    public const KEY = 'delivery';
    public const SECRETS = ['smtp_password', 'whatsapp_token', 'http_auth_value'];

    public const DEFAULTS = [
        // Email: log (writes to the log, for development), env (the .env mailer), smtp (the settings below)
        'email_driver' => null,
        'smtp_host' => '', 'smtp_port' => 587, 'smtp_encryption' => 'tls', 'smtp_username' => '',
        'from_address' => '', 'from_name' => 'EagleEye',
        // Mobile OTP: log, whatsapp_cloud (Meta WhatsApp Cloud API), whatsapp_http (any WhatsApp
        // provider with an HTTP API), sms_http (any SMS gateway with an HTTP API)
        'mobile_driver' => null,
        'whatsapp_phone_number_id' => '', 'whatsapp_template' => '', 'whatsapp_language' => 'en', 'whatsapp_api_version' => 'v21.0',
        'http_url' => '', 'http_method' => 'POST', 'http_auth_header' => 'Authorization',
        'http_body_template' => '{"to":"{{to}}","message":"{{message}}"}',
    ];

    public function all(): array
    {
        $stored = (array) (AppSetting::get(self::KEY) ?? []);
        $s = array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        $s['email_driver'] ??= config('eagleeye.notifications.email_driver') === 'mail' ? 'env' : 'log';
        $s['mobile_driver'] ??= config('eagleeye.notifications.sms_driver') === 'http' ? 'sms_http' : 'log';

        return $s;
    }

    public function secret(string $name): ?string
    {
        $enc = ((array) (AppSetting::get(self::KEY) ?? []))[$name.'_enc'] ?? null;
        if (! $enc) {
            return null;
        }
        try {
            return Crypt::decryptString($enc);
        } catch (\Throwable) {
            return null;
        }
    }

    /** For the settings page: values plus which secrets are saved (never the secrets). */
    public function forDisplay(): array
    {
        $stored = (array) (AppSetting::get(self::KEY) ?? []);

        return $this->all() + ['saved_secrets' => array_values(array_filter(self::SECRETS, fn ($k) => ! empty($stored[$k.'_enc'])))];
    }

    /** A blank secret keeps the saved one; $clear lists secrets to remove. */
    public function save(array $values, array $secrets, array $clear = []): void
    {
        $stored = (array) (AppSetting::get(self::KEY) ?? []);
        $next = array_merge($stored, array_intersect_key($values, self::DEFAULTS));
        foreach (self::SECRETS as $k) {
            if (in_array($k, $clear, true)) {
                unset($next[$k.'_enc']);
            } elseif (($secrets[$k] ?? '') !== '') {
                $next[$k.'_enc'] = Crypt::encryptString((string) $secrets[$k]);
            }
        }
        AppSetting::put(self::KEY, $next);
    }
}
