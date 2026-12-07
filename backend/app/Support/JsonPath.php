<?php

namespace App\Support;

/**
 * Minimal JSON path resolver used by the response builder and outcome rules.
 * Supports "$.data.result.name", "data.items[0].code", "data.items[*].code".
 *
 * For providers whose responses change shape, a path can list alternatives separated by " | ":
 * "$.data.pan_number | $.result.pan | $.pan" resolves to the first one that is present and not null.
 */
final class JsonPath
{
    public const MISSING = "\0__missing__";

    public static function get(mixed $data, string $path): mixed
    {
        if (str_contains($path, '|')) {
            $found = self::MISSING;
            foreach (explode('|', $path) as $alt) {
                $v = self::get($data, trim($alt));
                if ($v !== self::MISSING && $v !== null) {
                    return $v;
                }
                $found = $v === null ? null : $found;
            }

            return $found;
        }
        $segments = self::segments($path);
        $current = [$data];
        $wildcard = false;

        foreach ($segments as $seg) {
            $next = [];
            foreach ($current as $node) {
                if ($seg === '*') {
                    $wildcard = true;
                    if (is_array($node)) {
                        foreach ($node as $v) {
                            $next[] = $v;
                        }
                    }
                } elseif (is_array($node) && array_key_exists($seg, $node)) {
                    $next[] = $node[$seg];
                } elseif (is_array($node) && ctype_digit((string) $seg) && array_key_exists((int) $seg, $node)) {
                    $next[] = $node[(int) $seg];
                }
            }
            $current = $next;
            if ($current === []) {
                return $wildcard ? [] : self::MISSING;
            }
        }

        return $wildcard ? $current : $current[0];
    }

    public static function exists(mixed $data, string $path): bool
    {
        return self::get($data, $path) !== self::MISSING;
    }

    /** @return list<string> */
    public static function segments(string $path): array
    {
        $path = trim($path);
        $path = preg_replace('/^\$\.?/', '', $path);
        $path = preg_replace('/\[(\d+|\*)\]/', '.$1', $path);
        $path = preg_replace('/\[[\'"]([^\'"]+)[\'"]\]/', '.$1', $path);

        return array_values(array_filter(explode('.', $path), fn ($s) => $s !== ''));
    }

    /** Set a value at a dot path inside an array (creating intermediate arrays). */
    public static function set(array &$data, string $path, mixed $value): void
    {
        $ref = &$data;
        foreach (self::segments($path) as $seg) {
            if (! isset($ref[$seg]) || ! is_array($ref[$seg])) {
                $ref[$seg] = $ref[$seg] ?? [];
            }
            $ref = &$ref[$seg];
        }
        $ref = $value;
    }

    /** List every leaf path in a payload (for the response builder's field picker). */
    public static function leafPaths(mixed $data, string $prefix = '$'): array
    {
        $out = [];
        if (is_array($data)) {
            $isList = array_is_list($data);
            foreach ($data as $k => $v) {
                $p = $isList ? "{$prefix}[{$k}]" : "{$prefix}.{$k}";
                if ($isList && $k > 0) {
                    break; // first element is representative
                }
                $out = array_merge($out, is_array($v) && $v !== [] ? self::leafPaths($v, $p) : [['path' => $p, 'sample' => is_scalar($v) || $v === null ? $v : json_encode($v)]]);
            }
        }

        return $out;
    }
}
