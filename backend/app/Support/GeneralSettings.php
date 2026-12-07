<?php

namespace App\Support;

use App\Models\AppSetting;

/** Sign-up and app-wide settings a super admin controls under Settings → Sign-up & app. */
class GeneralSettings
{
    public const KEY = 'general';
    public const DEFAULTS = [
        'registrations_open' => true,
        'registrations_closed_message' => 'New sign-ups are paused. Please try again later.',
        'customer_notice' => '',
        'support_email' => '',
        'support_phone' => '',
    ];

    public static function all(): array
    {
        return array_merge(self::DEFAULTS, array_intersect_key((array) (AppSetting::get(self::KEY) ?? []), self::DEFAULTS));
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key];
    }

    public static function save(array $values): void
    {
        AppSetting::put(self::KEY, array_merge(self::all(), array_intersect_key($values, self::DEFAULTS)));
    }
}
