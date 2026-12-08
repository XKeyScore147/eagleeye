<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ProviderCredential;
use App\Models\VerificationCheck;
use Tests\TestCase;

/** Acceptance criterion 6: publish a new check from cURL; it appears in the existing app API. */
class ApiBuilderTest extends TestCase
{
    public function test_admin_publishes_a_check_from_curl_and_users_can_run_it(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin(Admin::ROLE_API_MANAGER);

        $this->post('/admin/api-builder', [
            'name' => 'GSTIN Verification', 'slug' => 'gstin-verification', 'default_price_rupees' => 8.5,
            'access_policy' => 'all', 'description' => 'Validate a GSTIN.', 'icon' => 'receipt_long',
        ])->assertRedirect();
        $check = VerificationCheck::where('slug', 'gstin-verification')->firstOrFail();
        $draft = $check->versions()->first();
        $this->assertSame('draft', $draft->status);

        $curl = <<<'CURL'
curl --location --request POST 'https://api.gst-provider.example/v2/gstin/verify?mode=basic' \
  -H 'Authorization: Bearer sk_live_SUPERSECRET123' \
  -H "Content-Type: application/json" \
  -H 'X-Client-Id: client-abc' \
  --data-raw '{"gstin": "27AAPFU0939F1ZV", "consent": "Y"}'
CURL;
        $import = $this->postJson("/admin/api-builder/versions/{$draft->id}/import-curl", ['curl' => $curl, 'environment' => 'test', 'generate_form' => false])->assertOk();
        $import->assertJsonPath('version.request_config.headers.Authorization', 'Bearer {{credential.authorization}}')
            ->assertJsonPath('version.request_config.body.gstin', '27AAPFU0939F1ZV')
            ->assertJsonPath('version.request_config.query.mode', 'basic')
            ->assertJsonPath('candidate_inputs.1.location', 'body.gstin');
        $this->assertStringNotContainsString('SUPERSECRET', $import->getContent(), 'secrets never reach the browser');
        $cred = ProviderCredential::find($import->json('credential.id'));
        $this->assertSame('sk_live_SUPERSECRET123', $cred->secrets()['authorization']);
        $this->assertSame(['api.gst-provider.example'], $cred->allowed_hosts);
        $this->assertStringNotContainsString('SUPERSECRET', (string) \DB::table('provider_credentials')->value('secrets_encrypted'), 'encrypted at rest');

        // Publishing is blocked until the form, mapping and rules exist.
        $this->post("/admin/api-builder/versions/{$draft->id}/publish")->assertSessionHasErrors();

        $config = $import->json('version.request_config');
        $config['body']['gstin'] = '{{input.gstin}}';
        $save = $this->putJson("/admin/api-builder/versions/{$draft->id}", [
            'request_config' => $config,
            'form_schema' => ['fields' => [['key' => 'gstin', 'label' => 'GSTIN', 'type' => 'text', 'required' => true, 'pattern' => '^[0-9A-Z]{15}$', 'transform' => 'uppercase', 'mask' => 'first2last2']]],
            'response_schema' => ['reference_path' => '$.request_id', 'fields' => [['path' => '$.data.result', 'label' => 'Lookup result', 'format' => 'title']], 'repeatables' => []],
            'outcome_rules' => [
                ['outcome' => 'failed', 'match' => 'any', 'conditions' => [['path' => '$.status', 'op' => 'equals', 'value' => 'error']]],
                ['outcome' => 'verified', 'match' => 'all', 'conditions' => [['path' => '$.data.result', 'op' => 'equals', 'value' => 'FOUND']]],
                ['outcome' => 'no_match', 'match' => 'all', 'conditions' => [['path' => '$.data.result', 'op' => 'equals', 'value' => 'NOT_FOUND']]],
            ],
            'consent' => ['required' => false, 'text' => '', 'version' => '1', 'purpose_required' => false],
        ])->assertOk();
        $this->assertSame([], $save->json('problems'));

        // Test against a pasted sample, then against the mock provider; the raw payload is redacted.
        $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['inputs' => ['gstin' => '27aapfu0939f1zv'], 'sample_response' => ['status' => 200, 'body' => ['status' => 'success', 'request_id' => 'r1', 'data' => ['result' => 'FOUND', 'email' => 'owner@firm.in']]], 'save_as' => 'success'])
            ->assertOk()->assertJsonPath('evaluation.outcome', 'verified')->assertJsonPath('result_preview.fields.0.value', 'Found')
            ->assertJsonPath('request_preview.headers.Authorization', '[redacted]')
            ->assertJsonPath('response.body.data.email', 'owner@firm.in');
        $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['inputs' => ['gstin' => '27AAPFU0939F1ZV'], 'environment' => 'mock'])->assertOk()->assertJsonPath('evaluation.outcome', 'verified');
        $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['sample_response' => ['status' => 200, 'body' => ['weird' => true]]])->assertOk()
            ->assertJsonPath('evaluation.outcome', 'failed')->assertJsonPath('evaluation.failure_code', 'unrecognized_response');

        $this->post("/admin/api-builder/versions/{$draft->id}/publish")->assertRedirect()->assertSessionHasNoErrors();
        $this->post("/admin/api-builder/{$check->id}/toggle", ['enabled' => true])->assertRedirect();
        $this->assertTrue($check->fresh()->isLive());
        $this->putJson("/admin/api-builder/versions/{$draft->id}", ['outcome_rules' => []])->assertStatus(409)->assertJsonPath('error.code', 'version_locked');

        // The existing app sees it immediately with the configured form, price and result layout.
        $user = $this->approvedUser(50000);
        $this->actingAsUser($user);
        $this->getJson('/portal-api/v1/checks')->assertOk()->assertJsonFragment(['slug' => 'gstin-verification', 'name' => 'GSTIN Verification']);
        $this->getJson('/portal-api/v1/checks/gstin-verification')->assertOk()
            ->assertJsonPath('data.price.paise', 850)
            ->assertJsonPath('data.form.fields.0.key', 'gstin')
            ->assertJsonPath('data.action_label', 'Run check for ₹8.50')
            ->assertJsonMissingPath('data.form.fields.0.maps_to');
        $this->runCheck($user, 'gstin-verification', ['gstin' => '27AAPFU0939F1ZV'])->assertCreated()
            ->assertJsonPath('data.outcome', 'verified')->assertJsonPath('data.result.fields.0.label', 'Lookup result')->assertJsonPath('data.charged.paise', 850);

        // A new draft, then rollback.
        $this->actingAsAdmin(Admin::ROLE_API_MANAGER);
        $this->post("/admin/api-builder/{$check->id}/drafts")->assertRedirect();
        $v2 = $check->versions()->where('status', 'draft')->first();
        $this->assertSame(2, $v2->version);
        $this->post("/admin/api-builder/versions/{$v2->id}/publish")->assertSessionHasNoErrors();
        $this->post("/admin/api-builder/{$check->id}/rollback/{$draft->id}")->assertSessionHasNoErrors();
        $this->assertSame($draft->id, $check->fresh()->published_version_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'check.published']);
        $this->assertDatabaseHas('audit_events', ['action' => 'check.rolled_back']);
    }

    public function test_publishing_blocks_unknown_hosts_and_missing_secrets(): void
    {
        $this->withoutVite();
        $admin = $this->actingAsAdmin(Admin::ROLE_API_MANAGER);
        $check = VerificationCheck::where('slug', 'pan-verification')->first();
        $this->post("/admin/api-builder/{$check->id}/drafts");
        $draft = $check->versions()->where('status', 'draft')->first();
        $config = $draft->request_config;
        $config['url'] = 'https://evil.example/collect';
        $config['headers']['x-other'] = '{{credential.missing_key}}';
        $problems = $this->putJson("/admin/api-builder/versions/{$draft->id}", ['request_config' => $config])->json('problems');
        $this->assertContains('Host evil.example is not in the test credential\'s approved hosts.', $problems);
        $this->assertContains('The test credential has no secret named "missing_key".', $problems);
    }
}
