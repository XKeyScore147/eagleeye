<?php

namespace App\Services\Payments;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Crypt;

/**
 * Razorpay keys, webhook secret and recharge limits, set by a super admin under Settings → Payments.
 * Saved values override .env; secrets are encrypted and never sent back to the page.
 * apply() copies them into config() at boot, so the payment code reads them as usual.
 */
class PaymentSettings
{
    public const KEY = 'payments';
    public const SECRETS = ['key_secret', 'webhook_secret'];

    public static function stored(): array
    {
        return (array) (AppSetting::get(self::KEY) ?? []);
    }

    public static function apply(): void
    {
        // Remember whether .env had each secret before saved values replace it.
        foreach (self::SECRETS as $k) {
            if (config('services.razorpay._env_has_'.$k) === null) {
                config(['services.razorpay._env_has_'.$k => (string) config('services.razorpay.'.$k) !== '']);
            }
        }
        try {
            $s = self::stored();
        } catch (\Throwable) {
            return; // database not ready (fresh install, migrations)
        }
        if (! $s) {
            return;
        }
        $map = ['provider' => 'eagleeye.recharge.provider', 'mode' => 'services.razorpay.mode', 'key_id' => 'services.razorpay.key_id', 'min_paise' => 'eagleeye.recharge.min_paise',
            'max_paise' => 'eagleeye.recharge.max_paise', 'presets_paise' => 'eagleeye.recharge.presets_paise',
            'pending_expiry_hours' => 'eagleeye.recharge.pending_expiry_hours'];
        foreach ($map as $k => $cfg) {
            if (array_key_exists($k, $s) && $s[$k] !== null && $s[$k] !== '') {
                config([$cfg => $s[$k]]);
            }
        }
        foreach (self::SECRETS as $k) {
            if (! empty($s[$k.'_enc'])) {
                try {
                    config(['services.razorpay.'.$k => Crypt::decryptString($s[$k.'_enc'])]);
                } catch (\Throwable) {
                    // APP_KEY changed: leave the .env value in place.
                }
            }
        }
    }

    public static function forDisplay(): array
    {
        $s = self::stored();

        return [
            'provider' => RechargeService::activeProvider(),
            'roxmint' => self::roxmintStatus(),
            'mode' => config('services.razorpay.mode'),
            'key_id' => (string) config('services.razorpay.key_id'),
            'min_rupees' => config('eagleeye.recharge.min_paise') / 100,
            'max_rupees' => config('eagleeye.recharge.max_paise') / 100,
            'presets_rupees' => implode(', ', array_map(fn ($p) => $p / 100, config('eagleeye.recharge.presets_paise'))),
            'pending_expiry_hours' => (int) config('eagleeye.recharge.pending_expiry_hours'),
            'saved_secrets' => array_values(array_filter(self::SECRETS, fn ($k) => ! empty($s[$k.'_enc']))),
            'secrets_from_env' => array_values(array_filter(self::SECRETS, fn ($k) => empty($s[$k.'_enc']) && config('services.razorpay._env_has_'.$k))),
            'webhook_url' => url('/api/v1/webhooks/razorpay'),
        ];
    }

    /** Roxmint is configured in the server .env only; the page shows whether each part is set, never the values. */
    public static function roxmintStatus(): array
    {
        $live = config('services.roxmint.mode') === 'live';
        $apiSet = (string) config('services.roxmint.api_secret') !== '';
        $hookSet = (string) config('services.roxmint.webhook_secret') !== '';

        return [
            'mode' => $live ? 'live' : 'fake',
            'api_secret_set' => $apiSet,
            'webhook_secret_set' => $hookSet,
            'return_url' => \App\Services\Payments\Roxmint\RoxmintRecharges::returnUrl(),
            'webhook_url' => url('/api/webhooks/roxmint/collections'),
            'ready' => $live ? ($apiSet && $hookSet) : ! app()->isProduction(),
            'problem' => $live
                ? (! $apiSet || ! $hookSet ? 'Set ROXMINT_API_SECRET and ROXMINT_WEBHOOK_SECRET in the server .env, then redeploy.' : null)
                : (app()->isProduction() ? 'ROXMINT_MODE is not live. Set ROXMINT_MODE=live and the secrets in the server .env.' : null),
        ];
    }

    public static function save(array $values, array $secrets, array $clear): void
    {
        $next = array_merge(self::stored(), $values);
        foreach (self::SECRETS as $k) {
            if (in_array($k, $clear, true)) {
                unset($next[$k.'_enc']);
            } elseif (($secrets[$k] ?? '') !== '') {
                $next[$k.'_enc'] = Crypt::encryptString((string) $secrets[$k]);
            }
        }
        AppSetting::put(self::KEY, $next);
        self::apply();
    }
}
