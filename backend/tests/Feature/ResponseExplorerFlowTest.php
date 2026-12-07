<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\VerificationCheck;
use App\Services\Verification\ResultMapper;
use Tests\TestCase;

/** Test first, then choose what to show from the whole response (built for large bureau reports). */
class ResponseExplorerFlowTest extends TestCase
{
    private function draft(): \App\Models\VerificationCheckVersion
    {
        $this->withoutVite();
        $this->actingAsAdmin(Admin::ROLE_API_MANAGER);
        $this->post('/admin/api-builder', ['name' => 'Credit Report', 'slug' => 'credit-report', 'default_price_rupees' => 99, 'access_policy' => 'all', 'description' => 'Bureau report.', 'icon' => 'insights'])->assertRedirect();
        $draft = VerificationCheck::where('slug', 'credit-report')->firstOrFail()->versions()->first();
        $this->postJson("/admin/api-builder/versions/{$draft->id}/import-curl", [
            'curl' => "curl https://bureau.example/v1/report -H 'Content-Type: application/json' -d '{\"pan\":\"ABCDE1234F\"}'", 'environment' => 'test',
        ])->assertOk();

        return $draft->fresh();
    }

    private function report(int $accounts): array
    {
        $rows = [];
        for ($i = 1; $i <= $accounts; $i++) {
            $rows[] = ['lender' => "Bank $i", 'account_type' => 'Credit card', 'current_balance' => 1000 * $i, 'date_opened' => '2020-01-15', 'payment_history' => array_fill(0, 36, '000')];
        }

        return ['status' => 'success', 'data' => ['score' => ['value' => 742, 'version' => 'v3'], 'personal' => ['name' => 'Test Person', 'pan' => 'ABCDE1234F'], 'enquiry_purposes' => ['Credit card', 'Home loan'], 'accounts' => $rows]];
    }

    public function test_every_test_run_keeps_the_latest_response_for_exploring(): void
    {
        $draft = $this->draft();
        $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['sample_response' => ['status' => 200, 'body' => $this->report(3)]])->assertOk();
        $samples = $draft->fresh()->sample_responses;
        $this->assertSame(['latest'], array_keys($samples));
        $this->assertSame('sample', $samples['latest']['source']);
        $this->assertSame(742, $samples['latest']['body']['data']['score']['value']);
        $this->assertSame('ABCDE1234F', $samples['latest']['body']['data']['personal']['pan'], 'personal data is shown in full');

        $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['sample_response' => ['status' => 200, 'body' => $this->report(1)], 'save_as' => 'success'])->assertOk();
        $samples = $draft->fresh()->sample_responses;
        $this->assertEqualsCanonicalizing(['latest', 'success'], array_keys($samples));
        $this->assertCount(1, $samples['latest']['body']['data']['accounts']);
    }

    public function test_preview_shows_chosen_fields_before_rules_exist(): void
    {
        $draft = $this->draft();
        $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['sample_response' => ['status' => 200, 'body' => $this->report(2)]])->assertOk();
        $schema = ['fields' => [
            ['key' => 'score', 'path' => '$.data.score.value', 'label' => 'Score', 'section' => 'Score', 'format' => 'number', 'mask' => 'none', 'outcomes' => ['verified']],
            ['key' => 'purposes', 'path' => '$.data.enquiry_purposes', 'label' => 'Enquiry purposes', 'format' => 'list', 'mask' => 'none', 'outcomes' => ['verified']],
        ], 'repeatables' => [['path' => '$.data.accounts', 'label' => 'Accounts', 'max_rows' => 50, 'outcomes' => ['verified'], 'columns' => [['path' => '$.lender', 'label' => 'Lender', 'format' => 'text'], ['path' => '$.current_balance', 'label' => 'Balance', 'format' => 'currency_rupees']]]]];

        $res = $this->postJson("/admin/api-builder/versions/{$draft->id}/preview", ['response_schema' => $schema, 'outcome_rules' => [], 'sample' => 'latest'])->assertOk();
        $res->assertJsonPath('rules_missing', true)->assertJsonPath('outcome', 'verified')
            ->assertJsonPath('fields.0.section', 'Score')->assertJsonPath('fields.0.value', '742')
            ->assertJsonPath('fields.1.value', 'Credit card, Home loan')
            ->assertJsonPath('rows.0.label', 'Accounts')->assertJsonPath('rows.0.items.1.1.value', '₹2,000.00');
    }

    public function test_large_reports_fit_the_response_cap(): void
    {
        $this->assertGreaterThanOrEqual(5 * 1024 * 1024, config('eagleeye.provider_http.max_response_bytes'));
        $this->assertGreaterThanOrEqual(60, config('eagleeye.provider_http.max_timeout_seconds'));
        $body = $this->report(400); // ~10k lines when pretty-printed
        $this->assertGreaterThan(10000, substr_count(json_encode($body, JSON_PRETTY_PRINT), "\n"));

        $draft = $this->draft();
        $paths = $this->postJson("/admin/api-builder/versions/{$draft->id}/test", ['sample_response' => ['status' => 200, 'body' => $body]])->assertOk()->json('paths');
        $this->assertLessThanOrEqual(300, count($paths), 'lists contribute their first record only');
        $this->assertCount(400, $draft->fresh()->sample_responses['latest']['body']['data']['accounts']);
    }

    public function test_sections_and_lists_in_the_mapper(): void
    {
        $out = (new ResultMapper)->map(['a' => ['x', 'y'], 'b' => [['k' => 1]]], ['fields' => [
            ['path' => '$.a', 'label' => 'A', 'section' => 'Group', 'format' => 'list'],
            ['path' => '$.b', 'label' => 'B'],
        ]], 'verified');
        $this->assertSame([['key' => md5('$.a'), 'label' => 'A', 'value' => 'x, y', 'copyable' => false, 'section' => 'Group']], $out['fields'], 'records are not flattened into one field');
    }
}
