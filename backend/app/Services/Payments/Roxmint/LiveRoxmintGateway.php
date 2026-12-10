<?php

namespace App\Services\Payments\Roxmint;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Roxmint API v2 over HTTPS. Bounded retries with backoff for timeouts, 5xx and 429.
 * Never logs the Authorization header or the API secret.
 */
class LiveRoxmintGateway implements RoxmintGateway
{
    public const MAX_TRIES = 3;

    private function client()
    {
        return Http::baseUrl(rtrim((string) config('services.roxmint.base_url'), '/'))
            ->withToken((string) config('services.roxmint.api_secret'))
            ->acceptJson()
            ->timeout(max(3, (int) config('services.roxmint.timeout_seconds', 15)))
            ->connectTimeout(5);
    }

    public function createCollection(string $body, string $idempotencyKey): array
    {
        $res = $this->withRetries('create', fn () => $this->client()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->withBody($body, 'application/json')
            ->post('/collections'));

        return $this->decode($res, 'create');
    }

    public function getCollection(string $attemptId): array
    {
        $res = $this->withRetries('status', fn () => $this->client()->get('/collections/'.rawurlencode($attemptId)));

        return $this->decode($res, 'status');
    }

    public function mode(): string
    {
        return 'live';
    }

    /** @param callable(): Response $send */
    private function withRetries(string $what, callable $send): Response
    {
        $last = 'no response';
        for ($try = 1; $try <= self::MAX_TRIES; $try++) {
            try {
                $res = $send();
            } catch (ConnectionException $e) {
                $last = 'timeout or connection error';
                $this->backoff($try, null);
                continue;
            }
            if ($res->successful()) {
                return $res;
            }
            $status = $res->status();
            if ($status === 409 && $this->isNoSource($res)) {
                // A definite answer, not a conflict: no Roxmint source can take this payment (e.g. amount below minimum).
                $detail = mb_substr(preg_replace('/\s+/', ' ', $res->body()), 0, 200);
                Log::warning('Roxmint has no source for this payment', ['what' => $what, 'detail' => $detail]);
                throw new RoxmintRejected("Roxmint refused the $what request (HTTP 409, no_compatible_collection_source: $detail)", 409, 'no_compatible_collection_source');
            }
            if ($status === 409) {
                // Same key still being processed, or reused with a different body. Either way: don't guess.
                throw new RoxmintUncertain("Roxmint $what conflict (HTTP 409".($this->code($res) ? ', '.$this->code($res) : '').')');
            }
            if ($status === 429 || $status >= 500) {
                $last = "HTTP $status";
                $this->backoff($try, $status === 429 ? $res->header('Retry-After') : null);
                continue;
            }
            $reason = $this->reason($res);
            Log::warning('Roxmint refused a request', ['what' => $what, 'status' => $status, 'code' => $this->code($res), 'reason' => $reason]);
            throw new RoxmintRejected("Roxmint refused the $what request (HTTP $status".($this->code($res) ? ', '.$this->code($res) : '').($reason ? ': '.$reason : '').')', $status, $this->code($res));
        }

        throw new RoxmintUncertain("Roxmint $what did not answer cleanly after ".self::MAX_TRIES." tries ($last)");
    }

    private function backoff(int $try, ?string $retryAfter): void
    {
        if ($try >= self::MAX_TRIES) {
            return;
        }
        $wait = is_numeric($retryAfter) ? min(5.0, max(0.5, (float) $retryAfter)) : min(4.0, 0.5 * (2 ** ($try - 1)));
        Sleep::for((int) round($wait * 1000))->milliseconds();
    }

    private function decode(Response $res, string $what): array
    {
        $json = $res->json();
        if (! is_array($json)) {
            throw new RoxmintUncertain("Roxmint $what answer was not JSON");
        }

        return isset($json['data']) && is_array($json['data']) && ! isset($json['attempt_id']) ? $json['data'] : $json;
    }

    private function isNoSource(Response $res): bool
    {
        return in_array('no_compatible_collection_source', array_filter([$this->code($res), $this->reason($res)]), true)
            || str_contains($res->body(), 'no_compatible_collection_source');
    }

    /** Roxmint's own error text, shortened. Never includes our request or headers. */
    private function reason(Response $res): ?string
    {
        $m = $res->json('error.message') ?? $res->json('message') ?? $res->json('error');
        if (! is_scalar($m)) {
            $m = mb_substr(trim(strip_tags($res->body())), 0, 160);
        }

        return $m === '' ? null : mb_substr((string) $m, 0, 160);
    }

    private function code(Response $res): ?string
    {
        $c = $res->json('error.code') ?? $res->json('code');

        return is_scalar($c) ? mb_substr((string) $c, 0, 60) : null;
    }
}
