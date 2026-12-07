<?php

namespace Tests\Unit;

use App\Services\Verification\OutcomeEvaluator;
use App\Services\Verification\RequestBuilder;
use App\Services\Verification\ResultMapper;
use App\Services\Verification\Transport\ProviderResponse;
use App\Support\Money;
use App\Support\Redactor;
use App\Support\Totp;
use Database\Seeders\CheckCatalogSeeder;
use Tests\TestCase;

class EngineTest extends TestCase
{
    protected bool $seed = false;

    public function test_outcome_rules_default_to_failure(): void
    {
        $e = new OutcomeEvaluator;
        $rules = CheckCatalogSeeder::standardRules();
        $ok = fn ($body, $status = 200) => $e->evaluate(new ProviderResponse($status, is_string($body) ? $body : json_encode($body)), $rules);

        $this->assertSame('verified', $ok(['status' => 'success', 'data' => ['result' => 'FOUND']])['outcome']);
        $this->assertSame('no_match', $ok(['status' => 'success', 'data' => ['result' => 'NOT_FOUND']])['outcome']);
        $this->assertSame('provider_error', $ok(['status' => 'error', 'message' => 'x'])['failure_code']);
        $this->assertSame('unrecognized_response', $ok(['status' => 'success', 'data' => ['result' => 'MAYBE']])['failure_code']);
        $this->assertSame('malformed_response', $ok('')['failure_code']);
        $this->assertSame('malformed_response', $ok('[]')['failure_code']);
        $this->assertSame('http_201', $ok(['status' => 'success', 'data' => ['result' => 'FOUND']], 201)['failure_code']);
        $this->assertFalse($e->evaluate(ProviderResponse::failure('timeout'), $rules)['chargeable']);
        $this->assertSame('failed', $e->evaluate(new ProviderResponse(200, '{"a":1}'), [['outcome' => 'verified', 'conditions' => []]])['outcome'], 'an empty rule never matches');
    }

    public function test_result_mapper_formats_masks_conditions_and_rows(): void
    {
        $schema = [
            'reference_path' => 'ref',
            'fields' => [
                ['path' => 'd.name', 'label' => 'Name', 'format' => 'title'],
                ['path' => 'd.pan', 'label' => 'PAN', 'mask' => 'first2last2'],
                ['path' => 'd.dob', 'label' => 'DOB', 'format' => 'date'],
                ['path' => 'd.flag', 'label' => 'Flagged', 'format' => 'boolean', 'show_when' => ['path' => 'd.flag', 'op' => 'truthy']],
                ['path' => 'd.missing', 'label' => 'Missing'],
            ],
            'repeatables' => [['path' => 'd.items', 'label' => 'Items', 'columns' => [['path' => 'n', 'label' => 'N'], ['path' => 'amt', 'label' => 'Amount', 'format' => 'currency_rupees']]]],
        ];
        $m = (new ResultMapper)->map(['ref' => 'R-1', 'd' => ['name' => 'ANIL VERMA', 'pan' => 'ABCDE1234F', 'dob' => '1990-01-31', 'flag' => false, 'items' => [['n' => 'a', 'amt' => 12.5], ['n' => 'b']]]], $schema, 'verified');
        $this->assertSame(['Anil Verma', 'AB••••••4F', '31 Jan 1990'], array_column($m['fields'], 'value'));
        $this->assertSame('R-1', $m['provider_reference']);
        $this->assertSame('₹12.50', $m['rows'][0]['items'][0][1]['value']);
        $this->assertSame('—', $m['rows'][0]['items'][1][1]['value']);
    }

    public function test_request_builder_placeholders_and_maps_to(): void
    {
        $b = (new RequestBuilder)->build(
            ['method' => 'post', 'url' => 'https://x.example/v/{{input.id}}', 'query' => ['k' => '{{credential.key}}'], 'headers' => ['Authorization' => 'Basic {{credential.basic|base64}}'], 'body_type' => 'json', 'body' => ['consent' => '{{input.ok}}']],
            [['key' => 'name', 'maps_to' => 'body.person.name'], ['key' => 'state', 'maps_to' => 'query.state']],
            ['id' => 'A/B', 'ok' => true, 'name' => 'Ravi', 'state' => 'KA'],
            ['key' => 'S1', 'basic' => 'u:p'],
        );
        $this->assertSame('POST', $b['method']);
        $this->assertSame('https://x.example/v/A%2FB', $b['url']);
        $this->assertSame(['k' => 'S1', 'state' => 'KA'], $b['query']);
        $this->assertSame('Basic '.base64_encode('u:p'), $b['headers']['Authorization']);
        $this->assertSame(['consent' => true, 'person' => ['name' => 'Ravi']], $b['body']);
    }

    public function test_redactor_and_money_and_totp(): void
    {
        $r = Redactor::payload(['company_name' => 'Acme', 'pan' => 'ABCDE1234F', 'note' => 'call 9876543210 or a@b.co', 'nested' => ['api_key' => 'k', 'apiKey' => 'z']]);
        $this->assertSame('Acme', $r['company_name']);
        $this->assertSame('[redacted:10 chars]', $r['pan']);
        $this->assertSame('call [MOBILE] or [EMAIL]', $r['note']);
        $this->assertSame('[redacted:1 chars]', $r['nested']['api_key']);
        $this->assertSame('[redacted:1 chars]', $r['nested']['apiKey']);

        // Admin builder view: secrets hidden, personal data in full.
        $a = Redactor::secrets(['pan' => 'ABCDE1234F', 'mobile_no' => '9876543210', 'access_token' => 'abc', 'apiKey' => 'z', 'note' => 'Bearer abc.def call 9876543210']);
        $this->assertSame('ABCDE1234F', $a['pan']);
        $this->assertSame('9876543210', $a['mobile_no']);
        $this->assertSame('[redacted:3 chars]', $a['access_token']);
        $this->assertSame('[redacted:1 chars]', $a['apiKey']);
        $this->assertSame('Bearer [redacted] call 9876543210', $a['note']);

        $this->assertSame('₹1,23,456.05', Money::format(12345605));
        $this->assertSame('-₹10.00', Money::format(-1000));

        $secret = Totp::generateSecret();
        $this->assertTrue(Totp::verify($secret, Totp::code($secret)));
        $this->assertFalse(Totp::verify($secret, '000000') && Totp::code($secret) !== '000000');
        $this->assertSame('287082', Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59)); // RFC 6238 vector
    }
}
