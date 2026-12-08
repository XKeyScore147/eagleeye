<?php

namespace App\Services\Builder;

use App\Models\Admin;
use App\Models\ProviderCredential;
use App\Models\VerificationCheck;
use App\Models\VerificationCheckVersion;
use App\Services\Verification\FormSchema;
use App\Services\Verification\OutcomeEvaluator;
use App\Services\Verification\RequestBuilder;
use App\Services\Verification\ResultMapper;
use App\Services\Verification\Transport\DestinationGuard;
use App\Services\Verification\Transport\ProviderResponse;
use App\Services\Verification\VerificationService;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\JsonPath;
use App\Support\Redactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Create Check → Import cURL → Build Form → Map Response → Test → Publish. */
class BuilderService
{
    public function __construct(
        private readonly CurlImporter $importer,
        private readonly OutcomeEvaluator $evaluator,
        private readonly ResultMapper $mapper,
        private readonly VerificationService $verifications,
        private readonly FieldInference $inference,
    ) {}

    public function createCheck(array $data, Admin $admin): VerificationCheck
    {
        return DB::transaction(function () use ($data, $admin) {
            $check = VerificationCheck::create([
                'slug' => $data['slug'], 'name' => $data['name'], 'category_id' => $data['category_id'] ?? null,
                'icon' => $data['icon'] ?? 'verified', 'description' => $data['description'] ?? null,
                'default_price_paise' => (int) $data['default_price_paise'], 'access_policy' => $data['access_policy'] ?? 'all',
                'provider_cost_paise' => $data['provider_cost_paise'] ?? null, 'provider_cost_basis' => $data['provider_cost_basis'] ?? 'every_call',
                'daily_limit_per_user' => $data['daily_limit_per_user'] ?? null, 'monthly_limit_per_user' => $data['monthly_limit_per_user'] ?? null,
                'enabled' => false,
            ]);
            $this->newDraft($check, $admin);
            Audit::record('check.created', $check, ['slug' => $check->slug], $admin);

            return $check;
        });
    }

    public function updateDetails(VerificationCheck $check, array $data, Admin $admin): VerificationCheck
    {
        $before = $check->only(['default_price_paise', 'access_policy', 'enabled']);
        $check->update($data);
        if ($before['default_price_paise'] !== $check->default_price_paise) {
            Audit::record('pricing.default_changed', $check, ['from_paise' => $before['default_price_paise'], 'to_paise' => $check->default_price_paise], $admin);
        }
        Audit::record('check.updated', $check, array_keys($data), $admin);

        return $check;
    }

    /** The editable draft: an existing draft, or a copy of the latest version. */
    public function newDraft(VerificationCheck $check, Admin $admin): VerificationCheckVersion
    {
        if ($draft = $check->versions()->where('status', 'draft')->first()) {
            return $draft;
        }
        $base = $check->publishedVersion ?? $check->versions()->first();
        $next = ((int) $check->versions()->max('version')) + 1;

        return VerificationCheckVersion::create([
            'verification_check_id' => $check->id,
            'version' => $next,
            'status' => 'draft',
            'test_credential_id' => $base?->test_credential_id,
            'production_credential_id' => $base?->production_credential_id,
            'request_config' => $base?->request_config ?? ['method' => 'POST', 'url' => '', 'query' => [], 'headers' => [], 'body_type' => 'json', 'body' => [], 'timeout_seconds' => 15, 'allow_redirects' => false],
            'form_schema' => $base?->form_schema ?? ['fields' => []],
            'response_schema' => $base?->response_schema ?? ['reference_path' => null, 'fields' => [], 'repeatables' => []],
            'outcome_rules' => $base?->outcome_rules ?? [],
            'consent' => $base?->consent ?? ['required' => false, 'text' => '', 'version' => '1', 'purpose_required' => false],
            'sample_responses' => $base?->sample_responses,
            'created_by' => $admin->id,
        ]);
    }

    /**
     * Import a cURL command into the draft. Secrets found in it are stored in an encrypted
     * credential record (new, or merged into the chosen one) and replaced by placeholders.
     */
    public function importCurl(VerificationCheckVersion $draft, string $command, string $environment, ?int $credentialId, Admin $admin, bool $generateForm = true): array
    {
        $this->assertDraft($draft);
        $parsed = $this->importer->parse($command);
        $host = parse_url($parsed['request']['url'], PHP_URL_HOST);

        $credential = $credentialId ? ProviderCredential::findOrFail($credentialId) : null;
        if ($parsed['secrets'] !== [] || ! $credential) {
            $credential ??= ProviderCredential::create([
                'name' => $draft->check->name.' ('.$environment.')',
                'provider' => $host,
                'environment' => $environment,
                'secrets_encrypted' => [],
                'allowed_hosts' => [$host],
            ]);
            $credential->update([
                'secrets_encrypted' => array_merge($credential->secrets(), $parsed['secrets']),
                'allowed_hosts' => array_values(array_unique(array_merge($credential->allowed_hosts ?? [], [$host]))),
            ]);
            Audit::record('credential.secrets_imported', $credential, ['keys' => array_keys($parsed['secrets'])], $admin);
        }

        $request = $parsed['request'];
        $formSchema = $draft->form_schema ?? ['fields' => []];
        $generated = [];
        if ($generateForm) {
            [$request, $formSchema, $generated] = $this->generateForm($request, $formSchema, $parsed['candidate_inputs']);
        }

        $draft->update([
            'request_config' => $request + ['mock_fixture' => $draft->request_config['mock_fixture'] ?? 'generic'],
            'form_schema' => $formSchema,
            $environment === 'production' ? 'production_credential_id' : 'test_credential_id' => $credential->id,
            'import_source_redacted' => $parsed['redacted_source'],
            'import_warnings' => $parsed['warnings'],
        ]);

        return [
            'version' => $draft->fresh(),
            'warnings' => $parsed['warnings'],
            'candidate_inputs' => $parsed['candidate_inputs'],
            'generated' => $generated,
            'credential' => ['id' => $credential->id, 'name' => $credential->name, 'keys' => $credential->secretKeys()],
        ];
    }

    /**
     * Turn the sample's literal values into form fields: each becomes {{input.key}} in the request,
     * per-request ids become {{meta.reference}}, and fixed settings are left untouched.
     * Existing fields with the same key are reused, never duplicated or overwritten.
     *
     * @return array{0: array, 1: array, 2: list<array{location: string, action: string, key?: string, label?: string}>}
     */
    private function generateForm(array $request, array $formSchema, array $candidates): array
    {
        $fields = $formSchema['fields'] ?? [];
        $byKey = array_column($fields, null, 'key');
        $summary = [];

        foreach ($candidates as $c) {
            [$where, $path] = explode('.', $c['location'], 2);
            $leaf = str_contains($path, '.') ? substr($path, strrpos($path, '.') + 1) : $path;
            $sample = $where === 'query' ? ($request['query'][$path] ?? $c['sample']) : data_get($request['body'], $path, $c['sample']);
            $decision = $this->inference->infer($leaf, $sample);

            if ($decision['kind'] === 'constant') {
                $summary[] = ['location' => $c['location'], 'action' => 'constant'];

                continue;
            }
            if ($decision['kind'] === 'reference') {
                $placeholder = '{{meta.reference}}';
                $summary[] = ['location' => $c['location'], 'action' => 'reference'];
            } else {
                $key = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($leaf)), '_') ?: 'value';
                if (is_numeric($key[0])) {
                    $key = 'field_'.$key;
                }
                if (! isset($byKey[$key])) {
                    $byKey[$key] = array_filter(['key' => $key] + $decision['field'], fn ($v) => $v !== null);
                    $fields[] = $byKey[$key];
                    $summary[] = ['location' => $c['location'], 'action' => 'field', 'key' => $key, 'label' => $byKey[$key]['label'] ?? $key];
                } else {
                    $summary[] = ['location' => $c['location'], 'action' => 'existing_field', 'key' => $key, 'label' => $byKey[$key]['label'] ?? $key];
                }
                $placeholder = '{{input.'.$key.'}}';
            }

            if ($where === 'query') {
                $request['query'][$path] = $placeholder;
            } else {
                data_set($request['body'], $path, $placeholder);
            }
        }

        return [$request, ['fields' => array_values($fields)] + $formSchema, $summary];
    }

    public function saveDraft(VerificationCheckVersion $draft, array $data): VerificationCheckVersion
    {
        $this->assertDraft($draft);
        $draft->update(array_intersect_key($data, array_flip([
            'request_config', 'form_schema', 'response_schema', 'outcome_rules', 'consent', 'test_credential_id', 'production_credential_id', 'notes',
        ])));

        return $draft->fresh();
    }

    /** Every section a setup file may hold, in the draft's own field names. */
    public const SETUP_SECTIONS = ['request_config', 'form_schema', 'response_schema', 'outcome_rules', 'consent'];

    /**
     * Apply a setup file to a draft. Sections present replace the draft's; sections left out are kept,
     * so a file with only "response_schema" and "outcome_rules" leaves the imported cURL request alone.
     * Secrets never travel in a setup file: they stay in the credential, referenced as {{credential.key}}.
     *
     * @return array{version: VerificationCheckVersion, applied: list<string>, warnings: list<string>}
     */
    public function importSetup(VerificationCheckVersion $draft, array $setup, Admin $admin): array
    {
        $this->assertDraft($draft);
        $errors = [];
        $data = [];
        foreach (self::SETUP_SECTIONS as $section) {
            if (array_key_exists($section, $setup)) {
                if (! is_array($setup[$section])) {
                    $errors[] = "\"$section\" must be an object or a list.";

                    continue;
                }
                $data[$section] = $setup[$section];
            }
        }
        $price = $setup['price_rupees'] ?? null;
        $cost = $setup['cost_rupees'] ?? null;
        $basis = $setup['cost_basis'] ?? null;
        if ($cost !== null && (! is_numeric($cost) || $cost < 0 || $cost > 100000)) {
            $errors[] = '"cost_rupees" must be a number from 0 to 100000.';
        }
        if ($basis !== null && ! in_array($basis, ['every_call', 'completed', 'found'], true)) {
            $errors[] = '"cost_basis" must be every_call, completed or found.';
        }
        if ($price !== null && (! is_numeric($price) || $price < 0 || $price > 100000)) {
            $errors[] = '"price_rupees" must be a number from 0 to 100000.';
        }
        if ($data === [] && $price === null && $cost === null && $basis === null) {
            $errors[] = 'The file has none of: '.implode(', ', self::SETUP_SECTIONS).', price_rupees, cost_rupees.';
        }

        if (isset($data['request_config'])) {
            $cfg = $data['request_config'];
            if (! in_array($cfg['method'] ?? 'POST', ['GET', 'POST', 'PUT', 'PATCH'], true)) {
                $errors[] = 'request_config.method must be GET, POST, PUT or PATCH.';
            }
            if (! empty($cfg['url']) && ! str_starts_with((string) $cfg['url'], 'https://')) {
                $errors[] = 'request_config.url must start with https://.';
            }
            if (isset($cfg['timeout_seconds']) && (! is_int($cfg['timeout_seconds']) || $cfg['timeout_seconds'] < 1 || $cfg['timeout_seconds'] > config('eagleeye.provider_http.max_timeout_seconds'))) {
                $errors[] = 'request_config.timeout_seconds must be 1 to '.config('eagleeye.provider_http.max_timeout_seconds').'.';
            }
            foreach ($this->literalSecrets($cfg) as $where) {
                $errors[] = "request_config $where holds a literal value. Put secrets in the credential and write {{credential.name}}, and customer data as {{input.key}}.";
            }
        }
        foreach ($data['outcome_rules'] ?? [] as $i => $rule) {
            $n = $i + 1;
            if (! is_array($rule) || ! in_array($rule['outcome'] ?? null, ['verified', 'no_match', 'failed'], true)) {
                $errors[] = "Rule #$n: outcome must be verified, no_match or failed.";

                continue;
            }
            if (! in_array($rule['match'] ?? 'all', ['all', 'any'], true)) {
                $errors[] = "Rule #$n: match must be all or any.";
            }
            if (empty($rule['conditions']) || ! is_array($rule['conditions'])) {
                $errors[] = "Rule #$n has no conditions.";

                continue;
            }
            foreach ($rule['conditions'] as $c) {
                if (! is_array($c) || ! is_string($c['path'] ?? null) || ! in_array($c['op'] ?? '', OutcomeEvaluator::OPS, true)) {
                    $errors[] = "Rule #$n: each condition needs a path and an op (".implode(', ', OutcomeEvaluator::OPS).').';
                    break;
                }
            }
        }
        if (isset($data['outcome_rules']) && count($data['outcome_rules']) > 20) {
            $errors[] = 'At most 20 outcome rules.';
        }
        foreach ([...($data['response_schema']['fields'] ?? []), ...array_merge(...array_map(fn ($r) => $r['columns'] ?? [], $data['response_schema']['repeatables'] ?? []))] as $f) {
            if (! is_array($f) || ! is_string($f['path'] ?? null) || $f['path'] === '') {
                $errors[] = 'Every field to show needs a "path".';
                break;
            }
            if (isset($f['format']) && ! in_array($f['format'], ResultMapper::FORMATS, true)) {
                $errors[] = "Unknown format \"{$f['format']}\" (use ".implode(', ', ResultMapper::FORMATS).').';
            }
            if (isset($f['mask']) && ! in_array($f['mask'], ResultMapper::MASKS, true)) {
                $errors[] = "Unknown mask \"{$f['mask']}\" (use ".implode(', ', ResultMapper::MASKS).').';
            }
        }
        if (isset($data['form_schema'])) {
            if (count($data['form_schema']['fields'] ?? []) > 20) {
                $errors[] = 'At most 20 form fields.';
            }
            $errors = [...$errors, ...(new FormSchema($data['form_schema']))->validateDefinition()];
        }
        if ($errors !== []) {
            throw new ApiError('invalid_setup', 'The setup file has problems. Nothing was changed.', 422, ['problems' => array_values(array_unique($errors))]);
        }

        // Keys this draft's own fields need get sensible defaults.
        if (isset($data['response_schema'])) {
            $data['response_schema'] += ['reference_path' => null, 'fields' => [], 'repeatables' => []];
            foreach ($data['response_schema']['fields'] as $i => $f) {
                $data['response_schema']['fields'][$i] = $f + ['key' => Str::slug(Str::afterLast(str_replace(['[', ']', "'"], '.', $f['path']), '.'), '_') ?: 'field_'.$i, 'label' => Str::headline(Str::afterLast($f['path'], '.')), 'format' => 'text', 'mask' => 'none'];
            }
        }
        foreach ($data['outcome_rules'] ?? [] as $i => $rule) {
            $data['outcome_rules'][$i] = $rule + ['match' => 'all'];
        }

        DB::transaction(function () use ($draft, $data, $price, $cost, $basis) {
            if ($data !== []) {
                $draft->update($data);
            }
            $check = array_filter([
                'default_price_paise' => $price !== null ? (int) round((float) $price * 100) : null,
                'provider_cost_paise' => $cost !== null ? (int) round((float) $cost * 100) : null,
                'provider_cost_basis' => $basis,
            ], fn ($v) => $v !== null);
            if ($check !== []) {
                $draft->check->update($check);
            }
        });
        $applied = array_keys($data);
        foreach (['price_rupees' => $price, 'cost_rupees' => $cost, 'cost_basis' => $basis] as $k => $v) {
            if ($v !== null) {
                $applied[] = $k;
            }
        }
        Audit::record('check.setup_imported', $draft->check, ['version' => $draft->version, 'sections' => $applied]);

        $warnings = [];
        foreach (array_diff(self::SETUP_SECTIONS, $applied) as $kept) {
            $warnings[] = "$kept was not in the file and was left as it was.";
        }

        return ['version' => $draft->fresh(), 'applied' => $applied, 'warnings' => $warnings];
    }

    /** The draft as a setup file: everything except secrets, which stay in the credential. */
    public function exportSetup(VerificationCheckVersion $v): array
    {
        return [
            'eagleeye_setup' => 1,
            'check' => $v->check->name,
            'price_rupees' => round($v->check->default_price_paise / 100, 2),
            'cost_rupees' => $v->check->provider_cost_paise !== null ? round($v->check->provider_cost_paise / 100, 2) : null,
            'cost_basis' => $v->check->provider_cost_basis,
        ] + array_map(fn ($s) => $v->{$s} ?? [], array_combine(self::SETUP_SECTIONS, self::SETUP_SECTIONS));
    }

    /** Places in a request config where a secret-looking key has a literal value instead of a placeholder. */
    private function literalSecrets(array $cfg): array
    {
        $found = [];
        $walk = function (mixed $node, string $where) use (&$walk, &$found) {
            if (! is_array($node)) {
                return;
            }
            foreach ($node as $k => $v) {
                $here = "$where.$k";
                if (is_array($v)) {
                    $walk($v, $here);
                } elseif (is_string($k) && is_string($v) && trim($v) !== '' && ! str_contains($v, '{{') && Redactor::keyIsSensitive($k)) {
                    $found[] = $here;
                }
            }
        };
        foreach (['headers', 'query', 'body'] as $part) {
            $walk($cfg[$part] ?? [], $part);
        }

        return $found;
    }

    /**
     * Run the draft against a pasted sample response or a live/mock provider call.
     * Everything returned to the browser is redacted.
     */
    public function test(VerificationCheckVersion $version, array $sampleInputs, ?array $pastedResponse, string $environment, ?string $saveAs = null): array
    {
        $inputs = $sampleInputs;
        $inputErrors = null;
        try {
            $inputs = (new FormSchema($version->form_schema))->validate($sampleInputs);
        } catch (ApiError $e) {
            $inputErrors = $e->details['fields'] ?? [];
        }

        $credential = $environment === 'mock' ? null : $version->credentialFor($environment);
        // Each test run gets its own reference: providers often reject a reference they have already seen.
        $reference = 'EE-TEST-'.strtoupper(Str::random(8));
        $built = app(RequestBuilder::class)->build($version->request_config, $version->form_schema['fields'] ?? [], $inputs, $credential?->secrets() ?? [], ['reference' => $reference]);
        $preview = [
            'method' => $built['method'],
            'url' => $built['url'],
            'query' => Redactor::secrets($this->maskSecrets($built['query'], $credential)),
            'headers' => Redactor::headers($this->maskSecrets($built['headers'], $credential)),
            'body_type' => $built['body_type'],
            'body' => $this->maskSecrets($built['body'], $credential),
        ];

        if ($pastedResponse !== null) {
            $response = new ProviderResponse((int) ($pastedResponse['status'] ?? 200), is_string($pastedResponse['body'] ?? null) ? $pastedResponse['body'] : json_encode($pastedResponse['body'] ?? null), ['Content-Type' => ['application/json']]);
            $source = 'sample';
        } else {
            if ($inputErrors) {
                return ['ok' => false, 'input_errors' => $inputErrors, 'request_preview' => $preview];
            }
            [$response] = $this->verifications->callProvider($version, $inputs, $environment, ['reference' => $reference]);
            $source = $environment;
        }

        $evaluation = $this->evaluator->evaluate($response, $version->outcome_rules ?? []);
        $json = $response->json();
        $mapped = $this->mapper->map($json, $version->response_schema ?? [], $evaluation['outcome']);
        $redactedBody = is_array($json) ? Redactor::secrets($json) : ($response->body !== null ? mb_substr(Redactor::scrubSecrets($response->body), 0, 2000) : null);

        if (is_array($json) && $version->status === 'draft') {
            // The latest response is always kept so "Choose what to show" can explore it.
            $samples = $version->sample_responses ?? [];
            $entry = ['status' => $response->status, 'body' => $redactedBody, 'saved_at' => now()->toIso8601String(), 'source' => $source];
            $samples['latest'] = $entry;
            if ($saveAs) {
                $samples[$saveAs] = $entry;
            }
            $version->update(['sample_responses' => $samples]);
        }

        return [
            'ok' => true,
            'source' => $source,
            'request_preview' => $preview,
            'response' => ['status' => $response->status, 'transport_error' => $response->transportError, 'duration_ms' => $response->durationMs, 'body' => $redactedBody],
            'paths' => is_array($json) ? array_slice(JsonPath::leafPaths(Redactor::secrets($json)), 0, 300) : [],
            'evaluation' => ['outcome' => $evaluation['outcome'], 'failure_code' => $evaluation['failure_code'], 'chargeable' => $evaluation['chargeable'], 'matched_rule' => $evaluation['matched_rule'], 'diagnostic' => $evaluation['diagnostic']],
            'result_preview' => $mapped + ['outcome' => $evaluation['outcome']],
            'input_errors' => $inputErrors,
        ];
    }

    /** Preview a result layout against a stored or pasted sample without calling anything. */
    public function previewResult(array $responseSchema, array $outcomeRules, mixed $body, int $status = 200): array
    {
        $response = new ProviderResponse($status, is_string($body) ? $body : json_encode($body));
        if ($outcomeRules === []) {
            // No rules yet: preview the chosen fields as a Found result so the layout can be built first.
            return $this->mapper->map($response->json(), $responseSchema, 'verified') + ['outcome' => 'verified', 'failure_code' => null, 'rules_missing' => true];
        }
        $evaluation = $this->evaluator->evaluate($response, $outcomeRules);

        return $this->mapper->map($response->json(), $responseSchema, $evaluation['outcome']) + ['outcome' => $evaluation['outcome'], 'failure_code' => $evaluation['failure_code']];
    }

    /** @return list<string> problems that block publishing */
    public function validate(VerificationCheckVersion $v): array
    {
        $errors = (new FormSchema($v->form_schema))->validateDefinition();
        $cfg = $v->request_config ?? [];
        $fieldKeys = array_column($v->form_schema['fields'] ?? [], 'key');

        if (empty($cfg['url']) || ! str_starts_with($cfg['url'], 'https://')) {
            $errors[] = 'The request URL must start with https://.';
        }
        if ($fieldKeys === []) {
            $errors[] = 'Add at least one input field.';
        }
        $placeholders = RequestBuilder::placeholders($cfg);
        foreach (array_diff($placeholders['input'], $fieldKeys) as $missing) {
            $errors[] = "The request uses {{input.$missing}} but no form field has that key.";
        }
        foreach ($v->form_schema['fields'] ?? [] as $f) {
            $mapped = ! empty($f['maps_to']) || in_array($f['key'], $placeholders['input'], true);
            if (! $mapped) {
                $errors[] = "Field \"{$f['key']}\" is not mapped to the request.";
            }
            if (! empty($f['maps_to']) && ! preg_match('/^(body|query|header)\.[A-Za-z0-9_.\-\[\]]+$/', $f['maps_to'])) {
                $errors[] = "Field \"{$f['key']}\" maps to an invalid location.";
            }
        }
        foreach (['test' => $v->testCredential, 'production' => $v->productionCredential] as $env => $cred) {
            if (! $cred) {
                continue;
            }
            foreach (array_diff($placeholders['credential'], $cred->secretKeys()) as $missing) {
                $errors[] = "The $env credential has no secret named \"$missing\".";
            }
            $host = parse_url($cfg['url'] ?? '', PHP_URL_HOST);
            if ($host && ! in_array($host, array_merge($cred->allowed_hosts ?? [], config('eagleeye.provider_http.approved_hosts', [])), true)) {
                $errors[] = "Host $host is not in the $env credential's approved hosts.";
            }
        }
        $outcomes = array_column($v->outcome_rules ?? [], 'outcome');
        if (! in_array('verified', $outcomes, true)) {
            $errors[] = 'Add an outcome rule that identifies a Found response.';
        }
        foreach ($v->outcome_rules ?? [] as $i => $rule) {
            if (empty($rule['conditions'])) {
                $errors[] = 'Outcome rule #'.($i + 1).' has no conditions.';
            }
            foreach ($rule['conditions'] ?? [] as $c) {
                if (! in_array($c['op'] ?? '', OutcomeEvaluator::OPS, true)) {
                    $errors[] = 'Outcome rule #'.($i + 1).' uses an unknown operator.';
                }
            }
        }
        if (empty($v->response_schema['fields']) && empty($v->response_schema['repeatables'])) {
            $errors[] = 'Map at least one response field for the result screen.';
        }
        if (! empty($v->consent['required']) && blank($v->consent['text'] ?? null)) {
            $errors[] = 'Consent is required but no consent text is set.';
        }
        if ($v->check->default_price_paise < 0) {
            $errors[] = 'Set a price.';
        }

        return $errors;
    }

    public function publish(VerificationCheckVersion $draft, Admin $admin): VerificationCheckVersion
    {
        $this->assertDraft($draft);
        if ($errors = $this->validate($draft)) {
            throw new ApiError('publish_blocked', 'Fix these problems before publishing.', 422, ['problems' => $errors]);
        }

        DB::transaction(function () use ($draft, $admin) {
            $check = $draft->check;
            VerificationCheckVersion::where('verification_check_id', $check->id)->where('status', 'published')->update(['status' => 'archived']);
            $draft->update(['status' => 'published', 'published_by' => $admin->id, 'published_at' => now(), 'price_paise_at_publish' => $check->default_price_paise]);
            $check->update(['published_version_id' => $draft->id]);
        });
        Audit::record('check.published', $draft->check, ['version' => $draft->version, 'price_paise' => $draft->check->default_price_paise], $admin);

        return $draft->fresh();
    }

    public function rollback(VerificationCheck $check, VerificationCheckVersion $target, Admin $admin): void
    {
        if ($target->verification_check_id !== $check->id || $target->status === 'draft') {
            throw new ApiError('invalid_version', 'Choose a previously published version.', 422);
        }
        DB::transaction(function () use ($check, $target) {
            VerificationCheckVersion::where('verification_check_id', $check->id)->where('status', 'published')->update(['status' => 'archived']);
            $target->update(['status' => 'published']);
            $check->update(['published_version_id' => $target->id]);
        });
        Audit::record('check.rolled_back', $check, ['to_version' => $target->version], $admin);
    }

    /**
     * Delete a check. One that customers never ran is removed with its versions and per-client rules.
     * One with runs is archived instead: hidden everywhere and disabled, while results, charges and
     * receipts that point at it stay readable. Returns "deleted" or "archived".
     */
    public function deleteCheck(VerificationCheck $check, Admin $admin): string
    {
        return DB::transaction(function () use ($check, $admin) {
            $context = ['name' => $check->name, 'slug' => $check->slug];
            if (\App\Models\VerificationRequest::where('verification_check_id', $check->id)->exists()) {
                $check->update([
                    'enabled' => false,
                    'archived_at' => now(),
                    'archived_slug' => $check->slug,
                    'slug' => Str::limit($check->slug, 40, '').'-archived-'.$check->id,
                ]);
                Audit::record('check.archived', $check, $context, $admin);

                return 'archived';
            }
            Audit::record('check.deleted', $check, $context, $admin);
            $check->update(['published_version_id' => null]);
            $check->delete(); // versions and per-client rules cascade

            return 'deleted';
        });
    }

    public function restoreCheck(VerificationCheck $check, Admin $admin): VerificationCheck
    {
        if (! $check->isArchived()) {
            return $check;
        }
        $slug = $check->archived_slug ?: $check->slug;
        if (VerificationCheck::where('slug', $slug)->whereKeyNot($check->id)->exists()) {
            $slug = Str::limit($slug, 50, '').'-'.$check->id;
        }
        $check->update(['archived_at' => null, 'archived_slug' => null, 'slug' => $slug, 'enabled' => false]);
        Audit::record('check.restored', $check, ['slug' => $slug], $admin);

        return $check;
    }

    public function setEnabled(VerificationCheck $check, bool $enabled, Admin $admin): void
    {
        if ($enabled && $check->isArchived()) {
            throw new ApiError('archived', 'Restore this check before enabling it.', 422);
        }
        if ($enabled && ! $check->published_version_id) {
            throw new ApiError('not_published', 'Publish a version before enabling this check.', 422);
        }
        $check->update(['enabled' => $enabled]);
        Audit::record($enabled ? 'check.enabled' : 'check.disabled', $check, [], $admin);
    }

    private function maskSecrets(mixed $data, ?ProviderCredential $cred): mixed
    {
        if (! $cred) {
            return $data;
        }
        $json = json_encode($data);
        foreach ($cred->secrets() as $k => $value) {
            if (is_string($value) && $value !== '') {
                $json = str_replace([json_encode($value, JSON_UNESCAPED_SLASHES) === false ? '' : trim(json_encode($value), '"'), base64_encode($value)], '[credential.'.$k.']', $json);
            }
        }

        return json_decode($json, true);
    }

    private function assertDraft(VerificationCheckVersion $v): void
    {
        if ($v->status !== 'draft') {
            throw new ApiError('version_locked', 'Published versions cannot be edited. Create a new draft.', 409);
        }
    }

    public function destinationCheck(string $url, array $hosts): array
    {
        return app(DestinationGuard::class)->check($url, $hosts);
    }
}
