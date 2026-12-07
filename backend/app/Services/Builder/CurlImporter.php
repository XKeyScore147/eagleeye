<?php

namespace App\Services\Builder;

use App\Support\Redactor;

/**
 * Parses a provider's cURL command into request configuration. The command is never
 * executed: it is data that becomes a request issued by the backend HTTP client.
 */
class CurlImporter
{
    private const IGNORED = ['--compressed', '-s', '--silent', '-S', '--show-error', '-v', '--verbose', '-i', '--include', '--location-trusted'];
    private const UNSUPPORTED_WITH_ARG = ['-F', '--form', '-T', '--upload-file', '--cert', '-E', '--key', '--cacert', '--proxy', '-x', '--resolve', '--connect-to', '-o', '--output', '-b', '--cookie', '-c', '--cookie-jar', '-e', '--referer'];
    private const UNSUPPORTED_FLAGS = ['-k', '--insecure', '--http0.9', '-0', '--http1.0', '-j'];

    /**
     * @return array{request: array, secrets: array<string,string>, warnings: list<string>, redacted_source: string}
     */
    public function parse(string $command): array
    {
        $tokens = $this->tokenize($command);
        if ($tokens === [] || strtolower(basename($tokens[0])) !== 'curl') {
            throw new \InvalidArgumentException('Paste a command that starts with "curl".');
        }
        array_shift($tokens);

        $method = null;
        $url = null;
        $headers = [];
        $dataParts = [];
        $urlEncodeParts = [];
        $forceGet = false;
        $allowRedirects = false;
        $warnings = [];
        $basicAuth = null;

        for ($i = 0; $i < count($tokens); $i++) {
            $t = $tokens[$i];
            $next = function () use (&$i, &$tokens, &$t) {
                $i++;
                if (! array_key_exists($i, $tokens)) {
                    throw new \InvalidArgumentException("Option $t needs a value.");
                }

                return $tokens[$i];
            };

            // --opt=value form
            if (str_starts_with($t, '--') && str_contains($t, '=')) {
                [$t, $inline] = explode('=', $t, 2);
                array_splice($tokens, $i + 1, 0, [$inline]);
            }

            switch (true) {
                case in_array($t, ['-X', '--request'], true):
                    $method = strtoupper($next());
                    break;
                case in_array($t, ['-H', '--header'], true):
                    $h = $next();
                    if (str_contains($h, ':')) {
                        [$name, $value] = explode(':', $h, 2);
                        $headers[trim($name)] = trim($value);
                    } else {
                        $warnings[] = "Ignored malformed header \"$h\".";
                    }
                    break;
                case in_array($t, ['-d', '--data', '--data-raw', '--data-binary', '--data-ascii'], true):
                    $d = $next();
                    if (str_starts_with($d, '@')) {
                        $warnings[] = 'Request bodies read from files (@file) are not supported. Paste the body inline.';
                    } else {
                        $dataParts[] = $d;
                    }
                    break;
                case $t === '--data-urlencode':
                    $urlEncodeParts[] = $next();
                    break;
                case $t === '--json':
                    $dataParts[] = $next();
                    $headers['Content-Type'] ??= 'application/json';
                    $headers['Accept'] ??= 'application/json';
                    break;
                case in_array($t, ['-G', '--get'], true):
                    $forceGet = true;
                    break;
                case $t === '--url':
                    $url = $next();
                    break;
                case in_array($t, ['-u', '--user'], true):
                    $basicAuth = $next();
                    break;
                case in_array($t, ['-L', '--location'], true):
                    $allowRedirects = true;
                    $warnings[] = 'Redirects (-L) will only be followed to approved provider hosts.';
                    break;
                case in_array($t, ['-A', '--user-agent'], true):
                    $headers['User-Agent'] = $next();
                    break;
                case in_array($t, ['-m', '--max-time', '--connect-timeout'], true):
                    $next();
                    $warnings[] = 'Timeouts from the command are ignored; set the timeout in the builder.';
                    break;
                case in_array($t, self::UNSUPPORTED_WITH_ARG, true):
                    $next();
                    $warnings[] = "Option $t is not supported and was ignored.";
                    break;
                case in_array($t, self::UNSUPPORTED_FLAGS, true):
                    $warnings[] = "Option $t is not supported and was ignored. TLS verification is always on.";
                    break;
                case in_array($t, self::IGNORED, true):
                    break;
                case str_starts_with($t, '-'):
                    $warnings[] = "Unknown option $t was ignored.";
                    break;
                default:
                    $url ??= $t;
            }
        }

        if (! $url) {
            throw new \InvalidArgumentException('No URL found in the cURL command.');
        }
        if (! preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https') {
            $warnings[] = 'Only HTTPS provider URLs are allowed. The scheme was changed to https.';
        }
        $query = [];
        if (! empty($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        $baseUrl = 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '');

        // Body
        $contentType = $this->headerValue($headers, 'Content-Type');
        $rawBody = implode('&', $dataParts);
        $bodyType = 'none';
        $body = null;
        if ($dataParts !== [] || $urlEncodeParts !== []) {
            $decoded = json_decode($rawBody, true);
            if ($urlEncodeParts === [] && (str_contains((string) $contentType, 'json') || (is_array($decoded) && json_last_error() === JSON_ERROR_NONE))) {
                $bodyType = 'json';
                $body = is_array($decoded) ? $decoded : null;
                if ($body === null) {
                    $warnings[] = 'The JSON body could not be parsed. Fix it in the request preview.';
                    $body = [];
                }
            } else {
                $bodyType = 'form';
                parse_str($rawBody, $body);
                foreach ($urlEncodeParts as $p) {
                    [$k, $v] = array_pad(explode('=', $p, 2), 2, '');
                    $body[$k] = $v;
                }
            }
        }
        if ($forceGet && $bodyType === 'form') {
            $query = array_merge($query, $body);
            $bodyType = 'none';
            $body = null;
        }
        $method ??= ($bodyType !== 'none' ? 'POST' : 'GET');
        if (! in_array($method, ['GET', 'POST', 'PUT', 'PATCH'], true)) {
            $warnings[] = "Method $method is not supported for checks; using POST.";
            $method = 'POST';
        }
        unset($headers['Content-Length'], $headers['content-length'], $headers['Host'], $headers['host']);

        // Move secrets out of the request into a credential record.
        $secrets = [];
        foreach ($headers as $name => $value) {
            if ($this->looksSecretHeader($name)) {
                [$prefix, $secret] = preg_match('/^(Bearer|Basic|Token|ApiKey|Key)\s+(.+)$/i', $value, $m) ? [$m[1].' ', $m[2]] : ['', $value];
                $key = $this->secretKey($name);
                $secrets[$key] = $secret;
                $headers[$name] = $prefix.'{{credential.'.$key.'}}';
            }
        }
        foreach ($query as $name => $value) {
            if (is_string($value) && $this->looksSecretField((string) $name)) {
                $key = $this->secretKey((string) $name);
                $secrets[$key] = $value;
                $query[$name] = '{{credential.'.$key.'}}';
            }
        }
        if (is_array($body)) {
            array_walk_recursive($body, function (&$v, $k) use (&$secrets) {
                if (is_string($v) && is_string($k) && $this->looksSecretField($k)) {
                    $key = $this->secretKey($k);
                    $secrets[$key] = $v;
                    $v = '{{credential.'.$key.'}}';
                }
            });
        }
        if ($basicAuth !== null) {
            $secrets['basic_auth'] = $basicAuth;
            $headers['Authorization'] = 'Basic {{credential.basic_auth|base64}}';
        }
        if ($secrets !== []) {
            $warnings[] = count($secrets).' secret value(s) were moved to a credential record: '.implode(', ', array_keys($secrets)).'.';
        }

        $request = [
            'method' => $method,
            'url' => $baseUrl,
            'query' => $query,
            'headers' => $headers,
            'body_type' => $bodyType,
            'body' => $body,
            'timeout_seconds' => (int) config('eagleeye.provider_http.default_timeout_seconds'),
            'allow_redirects' => $allowRedirects,
        ];

        return [
            'request' => $request,
            'secrets' => $secrets,
            'warnings' => array_values(array_unique($warnings)),
            'redacted_source' => $this->redactSource($command, $secrets),
            'candidate_inputs' => $this->candidateInputs($query, $body),
        ];
    }

    /** Suggest which literal values in the sample look like user inputs (e.g. a sample RC number). */
    private function candidateInputs(array $query, mixed $body): array
    {
        $out = [];
        foreach ($query as $k => $v) {
            if (is_scalar($v) && ! str_contains((string) $v, '{{')) {
                $out[] = ['location' => 'query.'.$k, 'sample' => (string) $v];
            }
        }
        $walk = function ($node, $prefix) use (&$walk, &$out) {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $k => $v) {
                $p = $prefix === '' ? (string) $k : $prefix.'.'.$k;
                if (is_array($v)) {
                    $walk($v, $p);
                } elseif (is_scalar($v) && ! str_contains((string) $v, '{{')) {
                    $out[] = ['location' => 'body.'.$p, 'sample' => (string) $v];
                }
            }
        };
        $walk($body, '');

        return $out;
    }

    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return $v;
            }
        }

        return null;
    }

    private function looksSecretHeader(string $name): bool
    {
        return (bool) preg_match('/^(authorization|proxy-authorization|cookie)$|api[-_]?key|token|secret|client[-_]?id|access[-_]?key|x-auth|signature|password/i', $name);
    }

    private function looksSecretField(string $name): bool
    {
        return (bool) preg_match('/^(api[-_]?key|apikey|key|token|access[-_]?token|secret|client[-_]?secret|client[-_]?id|password|signature)$/i', $name);
    }

    private function secretKey(string $name): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($name)), '_') ?: 'secret';
    }

    private function redactSource(string $command, array $secrets): string
    {
        $out = $command;
        foreach ($secrets as $value) {
            if ($value !== '') {
                $out = str_replace($value, '••••••', $out);
            }
        }

        return Redactor::scrubSecrets($out);
    }

    /** POSIX-ish shell word splitting: quotes, escapes and line continuations. */
    public function tokenize(string $s): array
    {
        $s = preg_replace("/\\\\\r?\n/", ' ', trim($s));
        $s = preg_replace('/\^\r?\n/', ' ', $s); // Windows cmd continuations
        $tokens = [];
        $buf = '';
        $inToken = false;
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === "'") {
                $inToken = true;
                $end = strpos($s, "'", $i + 1);
                if ($end === false) {
                    throw new \InvalidArgumentException('Unclosed single quote in the cURL command.');
                }
                $buf .= substr($s, $i + 1, $end - $i - 1);
                $i = $end;
            } elseif ($c === '"') {
                $inToken = true;
                for ($i++; $i < $len && $s[$i] !== '"'; $i++) {
                    if ($s[$i] === '\\' && $i + 1 < $len && in_array($s[$i + 1], ['"', '\\', '$', '`'], true)) {
                        $i++;
                    }
                    $buf .= $s[$i];
                }
                if ($i >= $len) {
                    throw new \InvalidArgumentException('Unclosed double quote in the cURL command.');
                }
            } elseif ($c === '\\' && $i + 1 < $len) {
                $inToken = true;
                $buf .= $s[++$i];
            } elseif (ctype_space($c)) {
                if ($inToken) {
                    $tokens[] = $buf;
                    $buf = '';
                    $inToken = false;
                }
            } else {
                $inToken = true;
                $buf .= $c;
            }
        }
        if ($inToken) {
            $tokens[] = $buf;
        }

        return $tokens;
    }
}
