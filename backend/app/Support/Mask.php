<?php

namespace App\Support;

final class Mask
{
    public static function email(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $keep = mb_substr($local, 0, min(2, max(1, mb_strlen($local) - 1)));

        return $keep.str_repeat('•', max(2, mb_strlen($local) - mb_strlen($keep))).'@'.$domain;
    }

    public static function mobile(string $mobile): string
    {
        $digits = preg_replace('/\D/', '', $mobile);

        return '+'.substr($digits, 0, 2).' ••••• '.substr($digits, -4);
    }

    /** Apply a named mask strategy used by ID numbers and mapped result fields. */
    public static function apply(?string $value, ?string $strategy): ?string
    {
        if ($value === null || $value === '' || $strategy === null || $strategy === 'none') {
            return $value;
        }
        $len = mb_strlen($value);

        return match ($strategy) {
            'last4' => str_repeat('•', max(0, $len - 4)).mb_substr($value, -4),
            'first2last2' => $len <= 4 ? str_repeat('•', $len) : mb_substr($value, 0, 2).str_repeat('•', $len - 4).mb_substr($value, -2),
            'full' => str_repeat('•', min($len, 8)),
            'email' => self::email($value),
            default => $value,
        };
    }
}
