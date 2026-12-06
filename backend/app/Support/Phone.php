<?php

namespace App\Support;

final class Phone
{
    /** Normalise an Indian mobile (default) or E.164 number. Returns null when invalid. */
    public static function normalize(?string $input, string $defaultCountry = '91'): ?string
    {
        if ($input === null) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $input);
        $hasPlus = str_starts_with(trim($input), '+');
        if (! $hasPlus) {
            $digits = ltrim($digits, '0');
            if (strlen($digits) === 10) {
                $digits = $defaultCountry.$digits;
            }
        }
        if (str_starts_with($digits, '91') && ! preg_match('/^91[6-9]\d{9}$/', $digits)) {
            return null;
        }
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        return '+'.$digits;
    }
}
