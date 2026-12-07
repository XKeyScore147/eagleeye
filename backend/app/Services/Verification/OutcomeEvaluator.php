<?php

namespace App\Services\Verification;

use App\Services\Verification\Transport\ProviderResponse;
use App\Support\JsonPath;
use App\Support\Redactor;

/**
 * Decides Verified / No Match / Failed. Only an HTTP 200 whose body matches a configured
 * verified or no_match rule is chargeable. Everything else — provider errors, malformed or
 * unrecognised payloads, non-200 statuses, timeouts — is Failed.
 *
 * Rule shape: {outcome: verified|no_match|failed, match: all|any, conditions:[{path, op, value}]}
 */
class OutcomeEvaluator
{
    public const OPS = ['equals', 'not_equals', 'in', 'not_in', 'exists', 'missing', 'truthy', 'falsy', 'contains', 'matches'];

    /** @return array{outcome: string, failure_code: ?string, chargeable: bool, matched_rule: ?int, diagnostic: ?array} */
    public function evaluate(ProviderResponse $response, array $rules): array
    {
        if ($response->transportError) {
            return $this->failed($response->transportError, ['transport_error' => $response->transportError, 'detail' => $response->errorDetail]);
        }
        if ($response->status !== 200) {
            return $this->failed('http_'.$response->status, ['http_status' => $response->status, 'body_shape' => $this->shape($response)]);
        }
        $json = $response->json();
        if (! is_array($json) || $json === []) {
            return $this->failed('malformed_response', [
                'reason' => $response->body === null || trim($response->body) === '' ? 'Empty body' : 'Body is not a JSON object',
                'content_type' => $response->headers['Content-Type'][0] ?? $response->headers['content-type'][0] ?? null,
                'body_length' => strlen((string) $response->body),
            ]);
        }

        foreach ($rules as $i => $rule) {
            if ($this->matches($json, $rule)) {
                $outcome = $rule['outcome'] ?? 'failed';
                if ($outcome === 'failed') {
                    return $this->failed('provider_error', ['matched_rule' => $i, 'provider_message' => Redactor::secrets($this->providerMessage($json))]) + ['matched_rule' => $i];
                }
                if (! in_array($outcome, ['verified', 'no_match'], true)) {
                    break;
                }

                return ['outcome' => $outcome, 'failure_code' => null, 'chargeable' => true, 'matched_rule' => $i, 'diagnostic' => null];
            }
        }

        return $this->failed('unrecognized_response', [
            'reason' => 'HTTP 200 body did not match any outcome rule',
            'paths' => array_slice(array_column(JsonPath::leafPaths(Redactor::secrets($json)), 'path'), 0, 40),
            'redacted_body' => Redactor::secrets($json),
        ]);
    }

    public function matches(array $json, array $rule): bool
    {
        $conditions = $rule['conditions'] ?? [];
        if ($conditions === []) {
            return false; // a rule must say something about the payload
        }
        $results = array_map(fn ($c) => $this->condition($json, $c), $conditions);

        return ($rule['match'] ?? 'all') === 'any' ? in_array(true, $results, true) : ! in_array(false, $results, true);
    }

    private function condition(array $json, array $c): bool
    {
        $actual = JsonPath::get($json, $c['path'] ?? '');
        $missing = $actual === JsonPath::MISSING;
        $expected = $c['value'] ?? null;
        $norm = fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : mb_strtolower(trim((string) (is_scalar($v) ? $v : json_encode($v))));
        $list = is_array($expected) ? $expected : array_map('trim', explode(',', (string) $expected));

        return match ($c['op'] ?? 'equals') {
            'exists' => ! $missing && $actual !== null,
            'missing' => $missing || $actual === null,
            'equals' => ! $missing && $norm($actual) === $norm($expected),
            'not_equals' => ! $missing && $norm($actual) !== $norm($expected),
            'in' => ! $missing && in_array($norm($actual), array_map($norm, $list), true),
            'not_in' => ! $missing && ! in_array($norm($actual), array_map($norm, $list), true),
            'truthy' => ! $missing && in_array($norm($actual), ['true', '1', 'yes', 'y'], true),
            'falsy' => ! $missing && in_array($norm($actual), ['false', '0', 'no', 'n', ''], true),
            'contains' => ! $missing && str_contains($norm($actual), $norm($expected)),
            'matches' => ! $missing && is_scalar($actual) && @preg_match('/'.str_replace('/', '\/', (string) $expected).'/i', (string) $actual) === 1,
            default => false,
        };
    }

    private function providerMessage(array $json): array
    {
        return array_intersect_key($json, array_flip(['code', 'message', 'error', 'error_code', 'status', 'message_code']));
    }

    private function shape(ProviderResponse $r): array
    {
        $json = $r->json();

        return is_array($json) ? ['keys' => array_slice(array_keys($json), 0, 20)] : ['length' => strlen((string) $r->body)];
    }

    private function failed(string $code, array $diagnostic): array
    {
        return ['outcome' => 'failed', 'failure_code' => $code, 'chargeable' => false, 'matched_rule' => null, 'diagnostic' => $diagnostic];
    }

    public static function failureMessage(?string $code): string
    {
        return match (true) {
            $code === null => '',
            $code === 'timeout' => 'The provider did not respond in time. You were not charged.',
            $code === 'provider_error' => 'The provider reported an error. You were not charged.',
            $code === 'worker_lost' => 'The check could not be completed. You were not charged.',
            $code === 'blocked_destination' => 'This check is temporarily unavailable. You were not charged.',
            str_starts_with($code, 'http_') => 'The provider returned an error. You were not charged.',
            default => 'The provider returned an unexpected response. You were not charged.',
        };
    }
}
