<?php

namespace Tests\Unit;

use App\Services\Builder\CurlImporter;
use Tests\TestCase;

class CurlImporterTest extends TestCase
{
    protected bool $seed = false;

    public function test_parses_method_headers_query_and_json_body(): void
    {
        $r = (new CurlImporter)->parse("curl -X POST 'https://api.rc.example/v1/rc?state=MH' -H 'x-api-key: abc123' -H 'Content-Type: application/json' -d '{\"rc_number\":\"MH12AB1234\"}'");
        $this->assertSame('POST', $r['request']['method']);
        $this->assertSame('https://api.rc.example/v1/rc', $r['request']['url']);
        $this->assertSame(['state' => 'MH'], $r['request']['query']);
        $this->assertSame('{{credential.x_api_key}}', $r['request']['headers']['x-api-key']);
        $this->assertSame(['x_api_key' => 'abc123'], $r['secrets']);
        $this->assertSame('json', $r['request']['body_type']);
        $this->assertSame('MH12AB1234', $r['request']['body']['rc_number']);
        $this->assertStringNotContainsString('abc123', $r['redacted_source']);
    }

    public function test_form_encoded_get_and_flags(): void
    {
        $r = (new CurlImporter)->parse("curl -G https://api.din.example/lookup --data-urlencode 'din=01234567' -d token=SECRET -k --compressed");
        $this->assertSame('GET', $r['request']['method']);
        $this->assertSame('none', $r['request']['body_type']);
        $this->assertEqualsCanonicalizing(['din' => '01234567', 'token' => '{{credential.token}}'], $r['request']['query']);
        $this->assertTrue(collect($r['warnings'])->contains(fn ($w) => str_contains($w, '-k')));
    }

    public function test_line_continuations_double_quotes_and_basic_auth(): void
    {
        $cmd = "curl \\\n  --request PUT \\\n  --url \"https://api.x.example/v1/check\" \\\n  -u 'user:pa\$\$' \\\n  --header \"Accept: application/json\" \\\n  --data 'a=1&b=two'";
        $r = (new CurlImporter)->parse($cmd);
        $this->assertSame('PUT', $r['request']['method']);
        $this->assertSame('form', $r['request']['body_type']);
        $this->assertSame(['a' => '1', 'b' => 'two'], $r['request']['body']);
        $this->assertSame('Basic {{credential.basic_auth|base64}}', $r['request']['headers']['Authorization']);
        $this->assertSame('user:pa$$', $r['secrets']['basic_auth']);
    }

    public function test_rejects_non_curl_and_flags_http(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new CurlImporter)->parse('wget https://example.com');
    }

    public function test_http_is_upgraded_with_a_warning_and_files_are_refused(): void
    {
        $r = (new CurlImporter)->parse("curl http://api.example.com/x -F file=@id.png -d @body.json");
        $this->assertSame('https://api.example.com/x', $r['request']['url']);
        $this->assertNotEmpty(array_filter($r['warnings'], fn ($w) => str_contains($w, 'HTTPS')));
        $this->assertNotEmpty(array_filter($r['warnings'], fn ($w) => str_contains($w, '-F')));
        $this->assertNotEmpty(array_filter($r['warnings'], fn ($w) => str_contains($w, '@file')));
    }
}
