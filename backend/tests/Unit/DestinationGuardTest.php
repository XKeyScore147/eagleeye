<?php

namespace Tests\Unit;

use App\Services\Verification\Transport\DestinationGuard;
use App\Services\Verification\Transport\HttpProviderTransport;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DestinationGuardTest extends TestCase
{
    protected bool $seed = false;

    private function guard(array $map): DestinationGuard
    {
        return new DestinationGuard(fn (string $h) => $map[$h] ?? []);
    }

    public function test_only_https_approved_public_hosts_pass(): void
    {
        $g = $this->guard(['api.ok.example' => ['93.184.216.34'], 'rebind.example' => ['127.0.0.1'], 'meta.example' => ['169.254.169.254'], 'v6.example' => ['::1'], 'cgnat.example' => ['100.64.1.1'], 'mapped.example' => ['::ffff:10.0.0.1']]);
        $hosts = ['api.ok.example', 'rebind.example', 'meta.example', 'v6.example', 'cgnat.example', 'mapped.example'];

        $this->assertTrue($g->check('https://api.ok.example/v1', $hosts)['ok']);
        $this->assertFalse($g->check('http://api.ok.example/v1', $hosts)['ok']);
        $this->assertFalse($g->check('https://api.ok.example:8443/v1', $hosts)['ok']);
        $this->assertFalse($g->check('https://user:pw@api.ok.example/v1', $hosts)['ok']);
        $this->assertFalse($g->check('https://not-approved.example/v1', $hosts)['ok']);
        $this->assertFalse($g->check('https://127.0.0.1/v1', ['127.0.0.1'])['ok']);
        foreach (['rebind.example', 'meta.example', 'v6.example', 'cgnat.example', 'mapped.example'] as $h) {
            $this->assertFalse($g->check("https://$h/", $hosts)['ok'], "$h must be blocked");
        }
    }

    public function test_transport_refuses_blocked_destinations_without_sending(): void
    {
        Http::fake();
        $t = new HttpProviderTransport($this->guard(['internal.example' => ['10.0.0.5']]));
        $r = $t->send(['method' => 'GET', 'url' => 'https://internal.example/x', 'query' => [], 'headers' => [], 'body_type' => 'none', 'body' => null, 'timeout_seconds' => 5, 'allow_redirects' => false], ['internal.example']);
        $this->assertSame('blocked_destination', $r->transportError);
        Http::assertNothingSent();
    }

    public function test_redirects_are_revalidated_per_hop(): void
    {
        Http::fake([
            'https://api.ok.example/*' => Http::response('', 302, ['Location' => 'https://evil.example/steal']),
        ]);
        $t = new HttpProviderTransport($this->guard(['api.ok.example' => ['93.184.216.34'], 'evil.example' => ['93.184.216.35']]));
        $r = $t->send(['method' => 'GET', 'url' => 'https://api.ok.example/x', 'query' => [], 'headers' => [], 'body_type' => 'none', 'body' => null, 'timeout_seconds' => 5, 'allow_redirects' => true], ['api.ok.example']);
        $this->assertSame('blocked_destination', $r->transportError);
    }

    public function test_successful_call_and_oversized_response(): void
    {
        config(['eagleeye.provider_http.max_response_bytes' => 100]);
        Http::fake(['https://api.ok.example/small' => Http::response(['ok' => true]), 'https://api.ok.example/big' => Http::response(str_repeat('x', 500))]);
        $t = new HttpProviderTransport($this->guard(['api.ok.example' => ['93.184.216.34']]));
        $req = fn ($p) => ['method' => 'POST', 'url' => "https://api.ok.example/$p", 'query' => [], 'headers' => ['x-api-key' => 'k'], 'body_type' => 'json', 'body' => ['a' => 1], 'timeout_seconds' => 5, 'allow_redirects' => false];
        $this->assertSame(200, $t->send($req('small'), ['api.ok.example'])->status);
        $this->assertSame('response_too_large', $t->send($req('big'), ['api.ok.example'])->transportError);
    }
}
