<?php

namespace Tests\Unit;

use App\Services\Verification\Transport\HttpProviderTransport;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real cURL handler (no HTTP fakes) so Guzzle validates our request options.
 * Guzzle 8.6+ rejects some raw CURLOPT_* values; this would have caught CURLOPT_PROTOCOLS.
 */
class HttpProviderTransportOptionsTest extends TestCase
{
    public function test_guzzle_accepts_the_provider_request_options(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new CurlHandler)]);
        $options = HttpProviderTransport::guzzleOptions('provider.invalid', '127.0.0.1', 1_000_000)
            + ['connect_timeout' => 2, 'timeout' => 2, 'proxy' => ''];

        try {
            // Nothing listens on loopback port 443 here, so the connection is refused: reaching the connect step proves the options passed validation.
            $client->request('POST', 'https://provider.invalid/check', $options + ['json' => ['a' => 1]]);
            $this->fail('Expected a connection error.');
        } catch (ConnectException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_ipv6_addresses_are_bracketed_for_pinning(): void
    {
        $options = HttpProviderTransport::guzzleOptions('api.example.com', '2001:db8::1', 10);
        $this->assertSame(['api.example.com:443:[2001:db8::1]'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(['https'], $options['protocols']);
    }
}
