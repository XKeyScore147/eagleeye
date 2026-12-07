<?php

namespace App\Services\Verification\Transport;

final class ProviderResponse
{
    public function __construct(
        public readonly ?int $status,
        public readonly ?string $body,
        public readonly array $headers = [],
        public readonly ?string $transportError = null, // timeout | connection | blocked_destination | response_too_large | redirect_blocked
        public readonly int $durationMs = 0,
        public readonly ?string $errorDetail = null,
    ) {}

    public static function failure(string $error, int $durationMs = 0, ?string $detail = null): self
    {
        return new self(null, null, [], $error, $durationMs, $detail);
    }

    /**
     * The body as an array, whatever shape the provider used:
     *  - JSON (the normal case);
     *  - XML, converted to the same nested structure (attributes under "@attributes");
     *  - JSON that a provider wrapped inside a string value ("data": "{\"name\":…}") is unwrapped,
     *    so paths like $.data.name work.
     */
    public function json(): mixed
    {
        if ($this->body === null || trim($this->body) === '') {
            return null;
        }
        $d = json_decode($this->body, true, 512, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $d = self::xml($this->body);
        }
        if (is_string($d)) {
            // The whole body is a JSON string that itself holds JSON.
            $inner = json_decode($d, true);
            $d = is_array($inner) ? $inner : $d;
        }

        return is_array($d) ? self::unwrapStrings($d) : $d;
    }

    private static function xml(string $body): ?array
    {
        $body = trim($body);
        // HTML (gateway error pages and the like) is not data.
        if (! str_starts_with($body, '<') || preg_match('/^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!doctype\s+html|<html[\s>])/is', $body)) {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        try {
            // LIBXML_NONET: never fetch anything referenced by the document. No entity substitution.
            $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
            if ($xml === false || strtolower($xml->getName()) === 'html') {
                return null;
            }
            $arr = json_decode(json_encode($xml), true);

            return is_array($arr) ? $arr : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private static function unwrapStrings(array $data, int $depth = 0): array
    {
        if ($depth > 20) {
            return $data;
        }
        foreach ($data as $k => $v) {
            if (is_string($v) && strlen($v) > 1 && strlen($v) < 2_000_000 && ($v[0] === '{' || $v[0] === '[')) {
                $inner = json_decode($v, true);
                if (is_array($inner)) {
                    $v = $inner;
                }
            }
            if (is_array($v)) {
                $data[$k] = self::unwrapStrings($v, $depth + 1);
            }
        }

        return $data;
    }
}
