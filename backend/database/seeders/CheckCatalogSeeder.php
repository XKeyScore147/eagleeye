<?php

namespace Database\Seeders;

use App\Models\CheckCategory;
use App\Models\ProviderCredential;
use App\Models\VerificationCheck;
use App\Models\VerificationCheckVersion;
use Illuminate\Database\Seeder;

/**
 * PAN, DIN and RC checks wired to the mock provider. Switch VERIFICATION_ENVIRONMENT to
 * "test" or "production" and attach real credentials once request flows are confirmed.
 */
class CheckCatalogSeeder extends Seeder
{
    public const PROVIDER_HOST = 'sandbox.provider.example';

    public function run(): void
    {
        $identity = CheckCategory::updateOrCreate(['slug' => 'identity'], ['name' => 'Identity', 'icon' => 'badge', 'sort_order' => 1]);
        $business = CheckCategory::updateOrCreate(['slug' => 'business'], ['name' => 'Business', 'icon' => 'domain', 'sort_order' => 2]);
        $vehicle = CheckCategory::updateOrCreate(['slug' => 'vehicle'], ['name' => 'Vehicle', 'icon' => 'directions_car', 'sort_order' => 3]);

        $credential = ProviderCredential::firstOrCreate(['name' => 'Sandbox provider (test)'], [
            'provider' => 'Sandbox provider',
            'environment' => 'test',
            'secrets_encrypted' => ['x_api_key' => 'replace-with-test-key'],
            'allowed_hosts' => [self::PROVIDER_HOST],
        ]);

        foreach (self::definitions() as $def) {
            $category = ['identity' => $identity, 'business' => $business, 'vehicle' => $vehicle][$def['category']];
            $check = VerificationCheck::updateOrCreate(['slug' => $def['slug']], [
                'name' => $def['name'], 'category_id' => $category->id, 'icon' => $def['icon'],
                'description' => $def['description'], 'default_price_paise' => $def['price'], 'access_policy' => 'all', 'enabled' => true,
            ]);
            if ($check->versions()->exists()) {
                continue;
            }
            $version = VerificationCheckVersion::create([
                'verification_check_id' => $check->id,
                'version' => 1,
                'status' => 'published',
                'test_credential_id' => $credential->id,
                'request_config' => $def['request'],
                'form_schema' => ['fields' => $def['fields']],
                'response_schema' => $def['response'],
                'outcome_rules' => self::standardRules(),
                'consent' => $def['consent'],
                'sample_responses' => self::mockSamples($def['request'], $def['fields'][0]['key']),
                'price_paise_at_publish' => $def['price'],
                'published_at' => now(),
            ]);
            $check->update(['published_version_id' => $version->id]);
        }
    }

    /** Builder previews need example responses; take them from the mock provider so they match the fixtures. */
    public static function mockSamples(array $request, string $inputKey): array
    {
        $mock = new \App\Services\Verification\Transport\MockProviderTransport;
        $out = [];
        $valid = ['pan' => 'ABCDE1234F', 'din' => '01234567', 'rc' => 'MH12AB1234'][$request['mock_fixture'] ?? ''] ?? 'SAMPLE123';
        foreach (['success' => $valid, 'no_match' => 'NOMAT00000000', 'failure' => 'ERROR99999200'] as $kind => $value) {
            $req = $request;
            $req['body'] = [$inputKey => $value];
            $res = $mock->send($req, [self::PROVIDER_HOST]);
            $out[$kind] = ['status' => $res->status, 'body' => $res->json(), 'saved_at' => now()->toIso8601String()];
        }

        return $out;
    }

    public static function standardRules(): array
    {
        return [
            ['outcome' => 'failed', 'match' => 'any', 'conditions' => [['path' => '$.status', 'op' => 'equals', 'value' => 'error']]],
            ['outcome' => 'verified', 'match' => 'all', 'conditions' => [['path' => '$.status', 'op' => 'equals', 'value' => 'success'], ['path' => '$.data.result', 'op' => 'equals', 'value' => 'FOUND']]],
            ['outcome' => 'no_match', 'match' => 'all', 'conditions' => [['path' => '$.status', 'op' => 'equals', 'value' => 'success'], ['path' => '$.data.result', 'op' => 'equals', 'value' => 'NOT_FOUND']]],
        ];
    }

    public static function definitions(): array
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'x-api-key' => '{{credential.x_api_key}}'];
        $base = 'https://'.self::PROVIDER_HOST.'/v1';

        return [
            [
                'slug' => 'pan-verification', 'name' => 'PAN Verification', 'category' => 'identity', 'icon' => 'credit_card', 'price' => 1000,
                'description' => 'Confirm a PAN is valid and see the name registered with the Income Tax Department.',
                'request' => ['method' => 'POST', 'url' => $base.'/pan/verify', 'query' => [], 'headers' => $headers, 'body_type' => 'json', 'body' => ['pan' => '{{input.pan}}', 'consent' => 'Y', 'reference_id' => '{{meta.reference}}'], 'timeout_seconds' => 15, 'allow_redirects' => false, 'mock_fixture' => 'pan'],
                'fields' => [['key' => 'pan', 'label' => 'PAN', 'type' => 'text', 'required' => true, 'placeholder' => 'ABCDE1234F', 'hint' => '10 characters: 5 letters, 4 digits, 1 letter', 'pattern' => '^[A-Z]{5}[0-9]{4}[A-Z]$', 'pattern_message' => 'Enter a valid 10-character PAN, for example ABCDE1234F.', 'max_length' => 10, 'transform' => 'uppercase', 'mask' => 'first2last2']],
                'response' => [
                    'reference_path' => '$.request_id',
                    'fields' => [
                        ['key' => 'name', 'path' => '$.data.name_on_card', 'label' => 'Name on PAN', 'format' => 'text', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'pan', 'path' => '$.data.pan', 'label' => 'PAN', 'format' => 'uppercase', 'mask' => 'first2last2', 'outcomes' => ['verified']],
                        ['key' => 'status', 'path' => '$.data.pan_status', 'label' => 'PAN status', 'format' => 'title', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'category', 'path' => '$.data.category', 'label' => 'Holder type', 'format' => 'text', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'aadhaar', 'path' => '$.data.aadhaar_seeding_status', 'label' => 'Aadhaar linked', 'format' => 'boolean', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'updated', 'path' => '$.data.last_updated', 'label' => 'Last updated', 'format' => 'date', 'mask' => 'none', 'outcomes' => ['verified']],
                    ],
                    'repeatables' => [],
                ],
                'consent' => ['required' => true, 'version' => '1', 'text' => 'I confirm that I have the PAN holder\'s consent to verify these details for the purpose stated.', 'purpose_required' => false],
            ],
            [
                'slug' => 'din-verification', 'name' => 'DIN Verification', 'category' => 'business', 'icon' => 'domain', 'price' => 1500,
                'description' => 'Check a Director Identification Number and list the companies the director is linked to.',
                'request' => ['method' => 'POST', 'url' => $base.'/din/lookup', 'query' => [], 'headers' => $headers, 'body_type' => 'json', 'body' => ['din' => '{{input.din}}'], 'timeout_seconds' => 15, 'allow_redirects' => false, 'mock_fixture' => 'din'],
                'fields' => [['key' => 'din', 'label' => 'DIN', 'type' => 'number_text', 'required' => true, 'placeholder' => '01234567', 'hint' => '8-digit Director Identification Number', 'pattern' => '^[0-9]{8}$', 'pattern_message' => 'A DIN has exactly 8 digits.', 'max_length' => 8, 'mask' => 'none']],
                'response' => [
                    'reference_path' => '$.request_id',
                    'fields' => [
                        ['key' => 'name', 'path' => '$.data.director_name', 'label' => 'Director name', 'format' => 'text', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'din', 'path' => '$.data.din', 'label' => 'DIN', 'format' => 'text', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'status', 'path' => '$.data.din_status', 'label' => 'DIN status', 'format' => 'text', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'appointed', 'path' => '$.data.date_of_appointment', 'label' => 'First appointment', 'format' => 'date', 'mask' => 'none', 'outcomes' => ['verified']],
                    ],
                    'repeatables' => [[
                        'path' => '$.data.companies', 'label' => 'Linked companies', 'max_rows' => 25, 'outcomes' => ['verified'],
                        'columns' => [
                            ['path' => 'company_name', 'label' => 'Company', 'format' => 'title'],
                            ['path' => 'cin', 'label' => 'CIN', 'format' => 'text'],
                            ['path' => 'designation', 'label' => 'Designation', 'format' => 'text'],
                            ['path' => 'appointed_on', 'label' => 'Appointed', 'format' => 'date'],
                        ],
                    ]],
                ],
                'consent' => ['required' => false, 'version' => '1', 'text' => '', 'purpose_required' => false],
            ],
            [
                'slug' => 'rc-verification', 'name' => 'RC Verification', 'category' => 'vehicle', 'icon' => 'directions_car', 'price' => 1200,
                'description' => 'Look up a vehicle registration certificate: status, class, model and validity dates.',
                'request' => ['method' => 'POST', 'url' => $base.'/rc/details', 'query' => [], 'headers' => $headers, 'body_type' => 'json', 'body' => ['rc_number' => '{{input.rc_number}}'], 'timeout_seconds' => 20, 'allow_redirects' => false, 'mock_fixture' => 'rc'],
                'fields' => [['key' => 'rc_number', 'label' => 'Vehicle Registration Number', 'type' => 'text', 'required' => true, 'placeholder' => 'MH12AB1234', 'hint' => 'As printed on the RC, without spaces', 'pattern' => '^[A-Z0-9]{6,12}$', 'pattern_message' => 'Enter 6–12 letters and digits, for example MH12AB1234.', 'max_length' => 14, 'transform' => 'uppercase', 'strip_spaces' => true, 'mask' => 'none']],
                'response' => [
                    'reference_path' => '$.request_id',
                    'fields' => [
                        ['key' => 'rc', 'path' => '$.data.rc_number', 'label' => 'Registration number', 'format' => 'uppercase', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'status', 'path' => '$.data.registration_status', 'label' => 'Registration Status', 'format' => 'title', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'class', 'path' => '$.data.vehicle_class', 'label' => 'Vehicle Class', 'format' => 'text', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'model', 'path' => '$.data.maker_model', 'label' => 'Maker / model', 'format' => 'title', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'fuel', 'path' => '$.data.fuel_type', 'label' => 'Fuel', 'format' => 'title', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'owner', 'path' => '$.data.owner_name', 'label' => 'Owner', 'format' => 'text', 'mask' => 'first2last2', 'outcomes' => ['verified']],
                        ['key' => 'registered', 'path' => '$.data.registration_date', 'label' => 'Registered on', 'format' => 'date', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'insurance', 'path' => '$.data.insurance_upto', 'label' => 'Insurance valid until', 'format' => 'date', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'fitness', 'path' => '$.data.fitness_upto', 'label' => 'Fitness valid until', 'format' => 'date', 'mask' => 'none', 'outcomes' => ['verified']],
                        ['key' => 'rto', 'path' => '$.data.rto', 'label' => 'RTO', 'format' => 'title', 'mask' => 'none', 'outcomes' => ['verified']],
                    ],
                    'repeatables' => [],
                ],
                'consent' => ['required' => false, 'version' => '1', 'text' => '', 'purpose_required' => true],
            ],
        ];
    }
}
