<?php

namespace App\Services\Verification\Transport;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;

/**
 * Issues provider requests through Laravel's HTTP client: HTTPS only, approved hosts only,
 * resolved IP pinned (prevents DNS rebinding), redirects validated hop by hop, response size
 * capped and timeouts enforced.
 */
class HttpProviderTransport implements ProviderTransport
{
    public function __construct(private readonly DestinationGuard $guard) {}

    public function send(array $request, array $allowedHosts): ProviderResponse
    {
        $started = hrtime(true);
        $maxBytes = (int) config('eagleeye.provider_http.max_response_bytes');
        $url = $request['url'].($request['query'] ? (str_contains($request['url'], '?') ? '&' : '?').http_build_query($request['query']) : '');
        $hops = $request['allow_redirects'] ? (int) config('eagleeye.provider_http.max_redirects') : 0;
        $method = $request['method'];

        for ($hop = 0; $hop <= $hops; $hop++) {
            $check = $this->guard->check($url, $allowedHosts);
            if (! $check['ok']) {
                return ProviderResponse::failure('blocked_destination', $this->ms($started), $check['reason']);
            }

            $pending = Http::withHeaders($request['headers'])
                ->timeout($request['timeout_seconds'])
                ->connectTimeout(min(5, $request['timeout_seconds']))
                ->withOptions(self::guzzleOptions($check['host'], $check['ips'][0], $maxBytes));

            try {
                $options = match ($hop === 0 ? $request['body_type'] : 'none') {
                    'json' => ['json' => $request['body'] ?? []],
                    'form' => ['form_params' => $request['body'] ?? []],
                    default => [],
                };
                $response = $pending->send($method, $url, $options);
            } catch (ConnectionException|ConnectException $e) {
                $timeout = str_contains(strtolower($e->getMessage()), 'timed out') || str_contains($e->getMessage(), 'cURL error 28');

                return ProviderResponse::failure($timeout ? 'timeout' : 'connection', $this->ms($started), $timeout ? 'Provider did not respond in time.' : 'Could not connect to the provider.');
            } catch (RequestException $e) {
                if ($e->getPrevious() instanceof \OverflowException) {
                    return ProviderResponse::failure('response_too_large', $this->ms($started), 'Provider response exceeded the size limit.');
                }

                return ProviderResponse::failure('connection', $this->ms($started), 'Provider request failed.');
            } catch (\OverflowException) {
                return ProviderResponse::failure('response_too_large', $this->ms($started), 'Provider response exceeded the size limit.');
            } catch (\Throwable $e) {
                // Never let a client-side error surface as a 500: report it as a failed, uncharged attempt.
                report($e);

                return ProviderResponse::failure('connection', $this->ms($started), 'Provider request could not be sent.');
            }

            if (in_array($response->status(), [301, 302, 303, 307, 308], true) && $hop < $hops) {
                $location = $response->header('Location');
                if (! $location) {
                    break;
                }
                $url = str_starts_with($location, 'http') ? $location : 'https://'.$check['host'].'/'.ltrim($location, '/');
                if (in_array($response->status(), [301, 302, 303], true)) {
                    $method = 'GET';
                }

                continue;
            }

            $body = $response->body();
            if (strlen($body) > $maxBytes) {
                return ProviderResponse::failure('response_too_large', $this->ms($started), 'Provider response exceeded the size limit.');
            }

            return new ProviderResponse($response->status(), $body, $response->headers(), null, $this->ms($started));
        }

        return ProviderResponse::failure('redirect_blocked', $this->ms($started), 'Too many redirects.');
    }

    /**
     * Guzzle request options: HTTPS only, connection pinned to the checked IP address, size-capped.
     * Uses Guzzle's own "protocols" option; Guzzle 8.6+ rejects raw CURLOPT_PROTOCOLS.
     */
    public static function guzzleOptions(string $host, string $ip, int $maxBytes): array
    {
        $pinned = str_contains($ip, ':') ? '['.$ip.']' : $ip;

        return [
            'allow_redirects' => false,
            'verify' => true,
            'protocols' => ['https'],
            'curl' => [CURLOPT_RESOLVE => [$host.':443:'.$pinned]],
            'on_headers' => function (ResponseInterface $r) use ($maxBytes) {
                if ((int) $r->getHeaderLine('Content-Length') > $maxBytes) {
                    throw new \OverflowException('response_too_large');
                }
            },
            'progress' => function ($dlTotal, $dlNow) use ($maxBytes) {
                if ($dlNow > $maxBytes) {
                    throw new \OverflowException('response_too_large');
                }
            },
        ];
    }

    private function ms(int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
