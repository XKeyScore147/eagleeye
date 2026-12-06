<?php

namespace App\Support;

final class Money
{
    /** 1050 => "₹10.50". All amounts are integer paise. */
    public static function format(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $paise = abs($paise);
        $rupees = intdiv($paise, 100);
        $fraction = str_pad((string) ($paise % 100), 2, '0', STR_PAD_LEFT);

        return $sign.'₹'.self::indianGrouping($rupees).'.'.$fraction;
    }

    private static function indianGrouping(int $n): string
    {
        $s = (string) $n;
        if (strlen($s) <= 3) {
            return $s;
        }
        $last3 = substr($s, -3);
        $rest = substr($s, 0, -3);

        return preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest).','.$last3;
    }

    public static function toArray(int $paise): array
    {
        return ['paise' => $paise, 'formatted' => self::format($paise)];
    }
}
