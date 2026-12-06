<?php

namespace App\Services\Verification;

use App\Support\JsonPath;

/**
 * Turns a version's request_config + validated inputs + credential secrets into a concrete
 * request. Placeholders: {{input.key}}, {{credential.key}}, {{credential.key|base64}},
 * {{meta.reference}}. Fields may also declare maps_to (body.path / query.name / header.Name).
 */
class RequestBuilder
{
    public function build(array $config, array $formFields, array $inputs, array $secrets, array $meta = []): array
    {
        $ctx = ['input' => $inputs, 'credential' => $secrets, 'meta' => $meta];

        $query = $this->resolve($config['query'] ?? [], $ctx);
        $headers = $this->resolve($config['headers'] ?? [], $ctx);
        $body = $this->resolve($config['body'] ?? null, $ctx);
        $url = $this->resolveString($config['url'] ?? '', $ctx, urlencode: true);

        foreach ($formFields as $f) {
            $target = $f['maps_to'] ?? null;
            if (! $target || ! array_key_exists($f['key'], $inputs)) {
                continue;
            }
            [$loc, $path] = array_pad(explode('.', $target, 2), 2, '');
            $value = $inputs[$f['key']];
            match ($loc) {
                'query' => $query[$path] = $value,
                'header' => $headers[$path] = (string) $value,
                'body' => $body = $this->setBody($body, $path, $value),
                default => null,
            };
        }

        return [
            'method' => strtoupper($config['method'] ?? 'POST'),
            'url' => $url,
            'query' => $query,
            'headers' => $headers,
            'body_type' => $config['body_type'] ?? 'none',
            'body' => $body,
            'timeout_seconds' => min((int) ($config['timeout_seconds'] ?? 15), (int) config('eagleeye.provider_http.max_timeout_seconds')),
            'allow_redirects' => (bool) ($config['allow_redirects'] ?? false),
        ];
    }

    private function setBody(mixed $body, string $path, mixed $value): array
    {
        $body = is_array($body) ? $body : [];
        JsonPath::set($body, $path, $value);

        return $body;
    }

    private function resolve(mixed $node, array $ctx): mixed
    {
        if (is_array($node)) {
            return array_map(fn ($v) => $this->resolve($v, $ctx), $node);
        }
        if (is_string($node)) {
            // A value that is exactly one placeholder keeps the input's type (bool, etc).
            if (preg_match('/^\{\{\s*([a-z]+)\.([A-Za-z0-9_]+)(\|[a-z0-9]+)?\s*\}\}$/', $node, $m) && empty($m[3])) {
                return $ctx[$m[1]][$m[2]] ?? null;
            }

            return $this->resolveString($node, $ctx);
        }

        return $node;
    }

    public function resolveString(string $s, array $ctx, bool $urlencode = false): string
    {
        return preg_replace_callback('/\{\{\s*([a-z]+)\.([A-Za-z0-9_]+)(?:\|([a-z0-9]+))?\s*\}\}/', function ($m) use ($ctx, $urlencode) {
            $v = $ctx[$m[1]][$m[2]] ?? '';
            $v = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
            if (($m[3] ?? '') === 'base64') {
                $v = base64_encode($v);
            }

            return $urlencode ? rawurlencode($v) : $v;
        }, $s);
    }

    /** Names of placeholders used, for builder validation. */
    public static function placeholders(array $config): array
    {
        preg_match_all('/\{\{\s*([a-z]+)\.([A-Za-z0-9_]+)/', json_encode($config), $m, PREG_SET_ORDER);
        $out = ['input' => [], 'credential' => []];
        foreach ($m as $x) {
            if (isset($out[$x[1]])) {
                $out[$x[1]][] = $x[2];
            }
        }

        return array_map(fn ($v) => array_values(array_unique($v)), $out);
    }
}
