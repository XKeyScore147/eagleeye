<?php

namespace App\Support;

/**
 * Removes credentials, OTPs, full identifiers and raw values from anything that
 * may reach logs, diagnostics, error tracking or the admin test panel.
 */
final class Redactor
{
    /** Matched anywhere inside a key. */
    private const STRONG = ['password', 'passwd', 'secret', 'token', 'apikey', 'authorization', 'signature', 'credential', 'cookie', 'otp', 'cvv', 'privatekey', 'accesskey'];

    /** Matched only as a whole word of the key (so "company" does not match "pan"). */
    private const WORDS = ['pan', 'auth', 'key', 'email', 'mobile', 'phone', 'dob', 'aadhaar', 'aadhar', 'session', 'pin', 'din', 'password'];

    /** Sensitive only alone or as a number ("account", "accountNumber", "card_no"), not "accountType" or "cardStatus". */
    private const NUMBERED = ['account', 'acct', 'card'];

    public static function keyIsSensitive(string $key): bool
    {
        $flat = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $key));
        foreach (self::STRONG as $needle) {
            if (str_contains($flat, $needle)) {
                return true;
            }
        }
        $words = preg_split('/[^a-z0-9]+/', strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', $key)));
        foreach ($words as $w) {
            if (in_array($w, self::WORDS, true) || ($w === 'id' && count($words) > 1 && in_array('number', $words, true))) {
                return true;
            }
        }
        if (array_intersect($words, self::NUMBERED) !== [] && (count($words) === 1 || array_intersect($words, ['number', 'no', 'num', 'id']) !== [])) {
            return true;
        }
        if (preg_match('/(account|acct|card)(number|no|num)$/', $flat)) {
            return true;
        }

        return false;
    }

    /** Recursively redact values under sensitive keys, and identifier-like strings everywhere. */
    public static function payload(mixed $data, int $depth = 0): mixed
    {
        if ($depth > 12) {
            return '[depth-limit]';
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                if (is_string($k) && self::keyIsSensitive($k) && ! is_array($v)) {
                    $out[$k] = self::shape($v);
                } else {
                    $out[$k] = self::payload($v, $depth + 1);
                }
            }

            return $out;
        }
        if (is_string($data)) {
            return self::scrubString($data);
        }

        return $data;
    }

    /** Keep only the type/length of a value so diagnostics stay useful. */
    public static function shape(mixed $v): string
    {
        return match (true) {
            is_string($v) => '[redacted:'.mb_strlen($v).' chars]',
            is_int($v), is_float($v) => '[redacted:number]',
            is_bool($v) => '[redacted:bool]',
            $v === null => '[null]',
            default => '[redacted]',
        };
    }

    public static function scrubString(string $s): string
    {
        $patterns = [
            '/\b[A-Z]{5}[0-9]{4}[A-Z]\b/' => '[PAN]',                  // PAN
            '/\b\d{4}\s?\d{4}\s?\d{4}\b/' => '[ID-12]',                  // Aadhaar-like
            '/\b[\w.+-]+@[\w-]+\.[\w.-]+\b/' => '[EMAIL]',
            '/(\+?91[\s-]?)?\b[6-9]\d{9}\b/' => '[MOBILE]',
            '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i' => '$1 [redacted]',
            '/\b(sk|rzp|key|tok)_(live|test)_[A-Za-z0-9]+/i' => '[KEY]',
        ];

        return preg_replace(array_keys($patterns), array_values($patterns), $s);
    }

    /** Header map with sensitive values removed. */
    public static function headers(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[$k] = self::keyIsSensitive((string) $k) || preg_match('/key|token|secret|client-id|auth/i', (string) $k)
                ? '[redacted]'
                : (is_array($v) ? implode(', ', $v) : $v);
        }

        return $out;
    }
}
