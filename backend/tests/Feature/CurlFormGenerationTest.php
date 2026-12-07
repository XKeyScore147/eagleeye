<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\VerificationCheck;
use App\Services\Builder\FieldInference;
use Tests\TestCase;

/** Pasting a provider cURL builds the request, the credential and the customer form in one step. */
class CurlFormGenerationTest extends TestCase
{
    private function draft(): \App\Models\VerificationCheckVersion
    {
        $this->withoutVite();
        $this->actingAsAdmin(Admin::ROLE_API_MANAGER);
        $this->post('/admin/api-builder', [
            'name' => 'Mobile To PAN', 'slug' => 'mobile-to-pan', 'default_price_rupees' => 50,
            'access_policy' => 'all', 'description' => 'Find the PAN linked to a mobile number.', 'icon' => 'badge',
        ])->assertRedirect();

        return VerificationCheck::where('slug', 'mobile-to-pan')->firstOrFail()->versions()->first();
    }

    public function test_import_generates_the_form_and_placeholders(): void
    {
        $draft = $this->draft();
        $curl = <<<'CURL'
curl --location 'https://api.provider.example/client/fetchpanfrommobile' \
--header 'Content-Type: application/json' \
--header 'Authorization: Bearer dummy+TOKEN/abc==' \
--data '{
    "reference": "sample-ref-123",
    "name": "Asha Verma",
    "mobile": "9000000001",
    "consent": "Y",
    "details": {"dob": "01-02-1990"}
}'
CURL;
        $res = $this->postJson("/admin/api-builder/versions/{$draft->id}/import-curl", ['curl' => $curl, 'environment' => 'production'])->assertOk();

        $res->assertJsonPath('version.request_config.headers.Authorization', 'Bearer {{credential.authorization}}')
            ->assertJsonPath('version.request_config.body.reference', '{{meta.reference}}')
            ->assertJsonPath('version.request_config.body.name', '{{input.name}}')
            ->assertJsonPath('version.request_config.body.mobile', '{{input.mobile}}')
            ->assertJsonPath('version.request_config.body.consent', 'Y')
            ->assertJsonPath('version.request_config.body.details.dob', '{{input.dob}}');

        $fields = collect($res->json('version.form_schema.fields'))->keyBy('key');
        $this->assertSame(['name', 'mobile', 'dob'], $fields->keys()->all());
        $this->assertSame('number_text', $fields['mobile']['type']);
        $this->assertSame('^[6-9][0-9]{9}$', $fields['mobile']['pattern']);
        $this->assertSame('last4', $fields['mobile']['mask']);
        $this->assertSame('Full name', $fields['name']['label']);
        $this->assertSame(['type' => 'date', 'format' => 'd-m-Y'], array_intersect_key($fields['dob'], ['type' => 1, 'format' => 1]));
        $this->assertTrue($fields->every(fn ($f) => $f['required'] === true));

        // Sample values (often real people's details) are not copied into the form.
        $this->assertStringNotContainsString('Asha', json_encode($res->json('version.form_schema')));
        $this->assertStringNotContainsString('9000000001', json_encode($res->json('version.form_schema')));
        $this->assertStringNotContainsString('dummy+TOKEN', $res->getContent());

        $this->assertSame(
            ['body.reference' => 'reference', 'body.name' => 'field', 'body.mobile' => 'field', 'body.consent' => 'constant', 'body.details.dob' => 'field'],
            collect($res->json('generated'))->pluck('action', 'location')->all()
        );

        // The only things left before publishing are the response mapping and outcome rules.
        $problems = $this->putJson("/admin/api-builder/versions/{$draft->id}", ['notes' => 'x'])->assertOk()->json('problems');
        $this->assertSame([], array_values(array_filter($problems, fn ($p) => str_contains($p, 'input') || str_contains($p, 'form field') || str_contains($p, 'not mapped') || str_contains($p, 'credential') || str_contains($p, 'Host'))));

        // Re-importing keeps existing fields (and any edits) instead of duplicating them.
        $fieldsAfterEdit = $res->json('version.form_schema');
        $fieldsAfterEdit['fields'][0]['label'] = 'Name as per PAN';
        $this->putJson("/admin/api-builder/versions/{$draft->id}", ['form_schema' => $fieldsAfterEdit])->assertOk();
        $again = $this->postJson("/admin/api-builder/versions/{$draft->id}/import-curl", ['curl' => $curl, 'environment' => 'production'])->assertOk();
        $this->assertCount(3, $again->json('version.form_schema.fields'));
        $this->assertSame('Name as per PAN', $again->json('version.form_schema.fields.0.label'));
        $this->assertSame('existing_field', $again->json('generated.1.action'));

        // The generated form validates real input the way the app expects.
        $schema = new \App\Services\Verification\FormSchema($again->json('version.form_schema'));
        $this->assertSame(['name' => 'Asha', 'mobile' => '9876543210', 'dob' => '05-06-1991'], $schema->validate(['name' => 'Asha', 'mobile' => '98765 43210', 'dob' => '05-06-1991']));
        $this->expectException(\App\Support\ApiError::class);
        $schema->validate(['name' => 'Asha', 'mobile' => '12345', 'dob' => '05-06-1991']);
    }

    public function test_generation_can_be_turned_off(): void
    {
        $draft = $this->draft();
        $res = $this->postJson("/admin/api-builder/versions/{$draft->id}/import-curl", [
            'curl' => "curl -X POST https://api.provider.example/v1/pan -H 'Content-Type: application/json' -d '{\"pan\":\"ABCDE1234F\"}'",
            'environment' => 'test', 'generate_form' => false,
        ])->assertOk();
        $res->assertJsonPath('version.request_config.body.pan', 'ABCDE1234F')->assertJsonPath('generated', []);
        $this->assertSame([], $res->json('version.form_schema.fields') ?? []);
    }

    public function test_inference_recognises_common_inputs(): void
    {
        $i = new FieldInference;
        $type = fn ($k, $v) => ($r = $i->infer($k, $v))['kind'] === 'field' ? $r['field']['label'].'|'.$r['field']['type'] : $r['kind'];

        $this->assertSame('PAN|text', $type('pan_number', 'ABCDE1234F'));
        $this->assertSame('PAN|text', $type('id_number', 'ABCDE1234F'));
        $this->assertSame('Mobile number|number_text', $type('mobileNumber', '9876543210'));
        $this->assertSame('Mobile number|number_text', $type('value', '+919876543210'));
        $this->assertSame('GSTIN|text', $type('gstin', '27AAPFU0939F1ZV'));
        $this->assertSame('Vehicle registration number|text', $type('rc_number', 'MH12AB1234'));
        $this->assertSame('Email address|text', $type('email', 'a@b.co'));
        $this->assertSame('Date of birth|date', $type('dateOfBirth', '1990-01-31'));
        $this->assertSame('Company name|text', $type('company_name', 'Acme'));
        $this->assertSame('reference', $type('client_ref_id', 'abc'));
        $this->assertSame('reference', $type('requestId', 'abc'));
        $this->assertSame('constant', $type('consent', 'Y'));
        $this->assertSame('constant', $type('include_history', true));
        $this->assertSame('constant', $type('page_size', 10));
        $this->assertSame('Username|text', $type('username', 'asha'));
    }

    public function test_each_admin_test_run_sends_a_new_reference(): void
    {
        $draft = $this->draft();
        $this->postJson("/admin/api-builder/versions/{$draft->id}/import-curl", [
            'curl' => "curl https://api.provider.example/v1/lookup -H 'Content-Type: application/json' -d '{\"reference\":\"x\",\"mobile\":\"9000000001\"}'",
            'environment' => 'test',
        ])->assertOk();

        $run = fn () => $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['inputs' => ['mobile' => '9876543210'], 'sample_response' => ['status' => 200, 'body' => ['ok' => true]]])
            ->assertOk()->json('request_preview.body.reference');
        $first = $run();
        $second = $run();
        $this->assertMatchesRegularExpression('/^EE-TEST-[A-Z0-9]{8}$/', $first);
        $this->assertNotSame($first, $second);
    }
}
