<?php

namespace App\Support;

/** Masks personal data before it is written to logs outside local development. */
class Redact
{
    public static function enabled(): bool
    {
        return ! app()->environment(['local', 'testing']);
    }

    public static function email(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'•••@'.$domain;
    }

    public static function phone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return strlen($digits) > 4 ? '•••'.substr($digits, -4) : '•••';
    }

    /** Hides one-time codes, PAN/Aadhaar-style identifiers and long digit runs in free text. */
    public static function text(string $text): string
    {
        $text = preg_replace('/\b[A-Z]{5}\d{4}[A-Z]\b/i', '[ID]', $text);              // PAN
        $text = preg_replace('/\b\d{4}\s?\d{4}\s?\d{4}\b/', '[ID]', $text);             // Aadhaar
        $text = preg_replace('/(?<![\w])\d{4,8}(?![\w])/', '••••', $text);              // OTPs and other codes
        $text = preg_replace_callback('/[\w.+-]+@[\w-]+\.[\w.-]+/', fn ($m) => self::email($m[0]), $text);

        return $text;
    }
}
