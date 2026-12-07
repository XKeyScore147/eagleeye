<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\VerificationCheck;
use App\Services\Verification\Transport\ProviderResponse;
use App\Support\JsonPath;
use Tests\TestCase;

/** Setup files (import / export a check's setup as JSON) and responses that don't keep one shape. */
class SetupFileAndResponseShapesTest extends TestCase
{
    private function draft(): \App\Models\VerificationCheckVersion
    {
        $this->withoutVite();
        $this->actingAsAdmin(Admin::ROLE_API_MANAGER);
        $this->post('/admin/api-builder', ['name' => 'Mobile To PAN', 'slug' => 'mobile-to-pan', 'default_price_rupees' => 10, 'access_policy' => 'all', 'description' => 'PAN from mobile.', 'icon' => 'badge'])->assertRedirect();
        $draft = VerificationCheck::where('slug', 'mobile-to-pan')->firstOrFail()->versions()->first();
        $this->postJson("/admin/api-builder/versions/{$draft->id}/import-curl", [
            'curl' => "curl https://api.provider.example/pan -H 'Authorization: Bearer dummy-secret-123' -H 'Content-Type: application/json' -d '{\"reference\":\"r1\",\"mobile\":\"9000000001\"}'", 'environment' => 'test',
        ])->assertOk();

        return $draft->fresh();
    }

    private function setupFile(): array
    {
        return [
            'price_rupees' => 7.5,
            'response_schema' => ['fields' => [
                ['path' => '$.data.name', 'label' => 'Name'],
                ['path' => '$.data.pan_number | $.result.pan', 'label' => 'PAN', 'format' => 'uppercase', 'mask' => 'first2last2'],
            ]],
            'outcome_rules' => [
                ['outcome' => 'verified', 'conditions' => [['path' => '$.status', 'op' => 'equals', 'value' => true], ['path' => '$.data.pan_number | $.result.pan', 'op' => 'exists']]],
                ['outcome' => 'no_match', 'conditions' => [['path' => '$.status', 'op' => 'equals', 'value' => true], ['path' => '$.data.pan_number | $.result.pan', 'op' => 'missing']]],
            ],
        ];
    }

    public function test_a_setup_file_replaces_only_the_sections_it_holds(): void
    {
        $draft = $this->draft();
        $request = $draft->request_config;

        $res = $this->postJson("/admin/api-builder/versions/{$draft->id}/setup", ['setup' => $this->setupFile()])->assertOk();
        $this->assertEqualsCanonicalizing(['response_schema', 'outcome_rules', 'price_rupees'], $res->json('applied'));

        $draft->refresh();
        $this->assertSame($request, $draft->request_config, 'the imported cURL request is kept');
        $this->assertSame(750, $draft->check->fresh()->default_price_paise);
        $this->assertSame('all', $draft->outcome_rules[0]['match'], 'defaults filled in');
        $this->assertSame('text', $draft->response_schema['fields'][0]['format']);
        $this->assertNotEmpty($draft->response_schema['fields'][0]['key']);

        // The imported rules work on both response shapes the provider uses.
        $a = ['status' => true, 'statusCode' => 200, 'data' => ['name' => 'Test Person', 'pan_number' => 'ABCDE1234F'], 'message' => ''];
        $b = ['status' => true, 'result' => ['pan' => 'abcde1234f']];
        $c = ['status' => true, 'data' => ['reference' => 'x'], 'message' => 'No record'];
        foreach ([[$a, 'verified'], [$b, 'verified'], [$c, 'no_match'], [['status' => false, 'error' => 'bad'], 'failed']] as [$body, $outcome]) {
            $t = $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['sample_response' => ['status' => 200, 'body' => $body]])->assertOk();
            $this->assertSame($outcome, $t->json('evaluation.outcome'), json_encode($body));
        }
        $this->assertSame('AB••••••4F', collect($t = $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['sample_response' => ['status' => 200, 'body' => $b]])->json('result_preview.fields'))->firstWhere('label', 'PAN')['value']);
    }

    public function test_a_bad_setup_file_changes_nothing_and_says_why(): void
    {
        $draft = $this->draft();
        $before = $draft->outcome_rules;

        $bad = $this->setupFile();
        $bad['outcome_rules'][0]['conditions'][0]['op'] = 'is';
        $bad['response_schema']['fields'][1]['format'] = 'shiny';
        $bad['request_config'] = ['method' => 'POST', 'url' => 'https://api.provider.example/pan', 'headers' => ['Authorization' => 'Bearer literal-secret'], 'body' => ['mobile' => '{{input.mobile}}']];
        $res = $this->postJson("/admin/api-builder/versions/{$draft->id}/setup", ['setup' => $bad])->assertStatus(422);
        $problems = implode("\n", $res->json('error.details.problems'));
        $this->assertStringContainsString('Rule #1', $problems);
        $this->assertStringContainsString('shiny', $problems);
        $this->assertStringContainsString('headers.Authorization', $problems);
        $this->assertSame($before, $draft->fresh()->outcome_rules);
        $this->assertSame(1000, $draft->check->fresh()->default_price_paise);
    }

    public function test_export_holds_no_secrets_and_imports_back(): void
    {
        $draft = $this->draft();
        $this->postJson("/admin/api-builder/versions/{$draft->id}/setup", ['setup' => $this->setupFile()])->assertOk();

        $res = $this->get("/admin/api-builder/versions/{$draft->id}/setup")->assertOk();
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('dummy-secret-123', $res->getContent());
        $file = json_decode($res->getContent(), true);
        $this->assertSame(7.5, $file['price_rupees']);
        $this->assertStringContainsString('{{credential.', $file['request_config']['headers']['Authorization']);

        unset($file['eagleeye_setup'], $file['check']);
        $this->postJson("/admin/api-builder/versions/{$draft->id}/setup", ['setup' => $file])->assertOk();
    }

    public function test_xml_and_json_inside_strings_are_read_like_json(): void
    {
        $xml = new ProviderResponse(200, '<?xml version="1.0"?><response><status>SUCCESS</status><data><name>Test Person</name><score type="v3">742</score></data></response>');
        $this->assertSame('SUCCESS', JsonPath::get($xml->json(), '$.status'));
        $this->assertSame('742', JsonPath::get($xml->json(), '$.data.score'));

        $wrapped = new ProviderResponse(200, json_encode(['code' => 0, 'data' => json_encode(['name' => 'Test Person', 'pan' => 'ABCDE1234F'])]));
        $this->assertSame('Test Person', JsonPath::get($wrapped->json(), '$.data.name'));

        $entity = new ProviderResponse(200, '<!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><r><a>&x;</a></r>');
        $this->assertStringNotContainsString('root:', json_encode($entity->json()));
    }

    public function test_paths_can_list_alternatives(): void
    {
        $this->assertSame('B', JsonPath::get(['b' => 'B'], '$.a | $.b'));
        $this->assertSame('A', JsonPath::get(['a' => 'A', 'b' => 'B'], '$.a | $.b'));
        $this->assertSame('B', JsonPath::get(['a' => null, 'b' => 'B'], '$.a | $.b'));
        $this->assertSame(JsonPath::MISSING, JsonPath::get(['c' => 1], '$.a | $.b'));
    }

    public function test_an_xml_sample_can_be_pasted_in_the_builder(): void
    {
        $draft = $this->draft();
        $this->postJson("/admin/api-builder/versions/{$draft->id}/setup", ['setup' => ['outcome_rules' => [['outcome' => 'verified', 'conditions' => [['path' => '$.status', 'op' => 'equals', 'value' => 'success']]]]]])->assertOk();
        $t = $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['sample_response' => ['status' => 200, 'body' => '<response><status>SUCCESS</status><name>Test Person</name></response>']])->assertOk();
        $this->assertSame('verified', $t->json('evaluation.outcome'));
        $this->assertSame('Test Person', $draft->fresh()->sample_responses['latest']['body']['name']);
    }
}
