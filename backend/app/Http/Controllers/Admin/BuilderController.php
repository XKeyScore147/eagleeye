<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CheckCategory;
use App\Models\ProviderCredential;
use App\Models\User;
use App\Models\UserCheckRule;
use App\Models\VerificationCheck;
use App\Models\VerificationCheckVersion;
use App\Services\Builder\BuilderService;
use App\Services\Verification\FormSchema;
use App\Services\Verification\OutcomeEvaluator;
use App\Services\Verification\ResultMapper;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class BuilderController extends Controller
{
    public function __construct(private readonly BuilderService $builder) {}

    public function index()
    {
        return Inertia::render('Admin/Builder/Index', [
            'checks' => VerificationCheck::active()->with(['category', 'publishedVersion'])->withCount(['versions as draft_count' => fn ($q) => $q->where('status', 'draft')])->orderBy('name')->get()->map(fn ($c) => [
                'id' => $c->id, 'slug' => $c->slug, 'name' => $c->name, 'icon' => $c->icon, 'category' => $c->category?->name,
                'price' => Money::format((int) $c->default_price_paise), 'enabled' => $c->enabled, 'access_policy' => $c->access_policy,
                'published_version' => $c->publishedVersion?->version, 'has_draft' => $c->draft_count > 0, 'updated_at' => $c->updated_at->toIso8601String(),
            ]),
            'categories' => CheckCategory::orderBy('sort_order')->get(['id', 'name', 'slug', 'icon']),
            'archived' => VerificationCheck::whereNotNull('archived_at')->latest('archived_at')->get()->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'slug' => $c->archived_slug ?: $c->slug, 'archived_at' => $c->archived_at->toIso8601String(),
            ]),
        ]);
    }

    public function destroy(Request $request, VerificationCheck $check)
    {
        $request->validate(['confirm_name' => ['required', 'string']]);
        if (trim((string) $request->input('confirm_name')) !== $check->name) {
            return back()->withErrors(['confirm_name' => 'Type the check name exactly to confirm.']);
        }
        $result = $this->builder->deleteCheck($check, $request->user('admin'));

        return redirect()->route('admin.builder.index')->with('success', $result === 'deleted'
            ? "\"{$check->name}\" was deleted."
            : "\"{$check->name}\" was archived: customers had run it, so its history is kept. It's hidden and can't be run.");
    }

    public function restore(Request $request, VerificationCheck $check)
    {
        $this->builder->restoreCheck($check, $request->user('admin'));

        return redirect()->route('admin.builder.edit', $check)->with('success', 'Check restored. It stays disabled until you enable it.');
    }

    public function store(Request $request)
    {
        $data = $this->validateDetails($request, null);
        $check = $this->builder->createCheck($data, $request->user('admin'));

        return redirect()->route('admin.builder.edit', $check)->with('success', 'Check created. Import the provider cURL next.');
    }

    public function edit(Request $request, VerificationCheck $check)
    {
        abort_if($check->isArchived(), 404);
        $draft = $check->versions()->where('status', 'draft')->first();
        $version = $draft ?? $check->publishedVersion ?? $check->versions()->first();

        return Inertia::render('Admin/Builder/Edit', [
            'check' => [
                'id' => $check->id, 'slug' => $check->slug, 'name' => $check->name, 'category_id' => $check->category_id, 'icon' => $check->icon,
                'description' => $check->description, 'default_price_paise' => $check->default_price_paise, 'access_policy' => $check->access_policy,
                'provider_cost_paise' => $check->provider_cost_paise, 'provider_cost_basis' => $check->provider_cost_basis,
                'daily_limit_per_user' => $check->daily_limit_per_user, 'monthly_limit_per_user' => $check->monthly_limit_per_user,
                'enabled' => $check->enabled, 'published_version_id' => $check->published_version_id,
            ],
            'version' => $version ? $this->presentVersion($version) : null,
            'versions' => $check->versions()->with('publishedBy:id,name')->get()->map(fn ($v) => [
                'id' => $v->id, 'version' => $v->version, 'status' => $v->status, 'published_at' => $v->published_at?->toIso8601String(),
                'published_by' => $v->publishedBy?->name, 'price' => $v->price_paise_at_publish !== null ? Money::format((int) $v->price_paise_at_publish) : null,
                'requests' => \App\Models\VerificationRequest::where('verification_check_version_id', $v->id)->count(),
            ]),
            'problems' => $version && $version->status === 'draft' ? $this->builder->validate($version) : [],
            'categories' => CheckCategory::orderBy('sort_order')->get(['id', 'name']),
            'client_prices' => UserCheckRule::with('user:id,name,email')->where('verification_check_id', $check->id)->whereNotNull('price_override_paise')->get()
                ->map(fn ($r) => ['user_id' => $r->user_id, 'name' => $r->user?->name, 'email' => $r->user?->email, 'price' => Money::toArray((int) $r->price_override_paise), 'granted' => $r->granted])->values(),
            'can_price' => (bool) $request->user('admin')?->hasPermission('users.pricing'),
            'credentials' => ProviderCredential::orderBy('name')->get()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'environment' => $c->environment, 'keys' => $c->secretKeys(), 'allowed_hosts' => $c->allowed_hosts]),
            'meta' => [
                'field_types' => FormSchema::TYPES, 'formats' => ResultMapper::FORMATS, 'masks' => ResultMapper::MASKS, 'ops' => OutcomeEvaluator::OPS,
                'environment' => config('eagleeye.verification.environment'),
            ],
        ]);
    }

    public function updateDetails(Request $request, VerificationCheck $check)
    {
        $this->builder->updateDetails($check, $this->validateDetails($request, $check), $request->user('admin'));

        return back()->with('success', 'Check details saved.');
    }

    public function newDraft(Request $request, VerificationCheck $check)
    {
        $this->builder->newDraft($check, $request->user('admin'));

        return back()->with('success', 'Draft created from the latest version.');
    }

    public function importCurl(Request $request, VerificationCheckVersion $version)
    {
        $data = $request->validate([
            'curl' => ['required', 'string', 'max:20000'],
            'environment' => ['required', 'in:test,production'],
            'credential_id' => ['nullable', 'exists:provider_credentials,id'],
            'generate_form' => ['sometimes', 'boolean'],
        ]);
        try {
            $res = $this->builder->importCurl($version, $data['curl'], $data['environment'], $data['credential_id'] ?? null, $request->user('admin'), $request->boolean('generate_form', true));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => ['code' => 'curl_invalid', 'message' => $e->getMessage()]], 422);
        }

        return response()->json(['version' => $this->presentVersion($res['version']), 'warnings' => $res['warnings'], 'candidate_inputs' => $res['candidate_inputs'], 'generated' => $res['generated'], 'credential' => $res['credential']]);
    }

    public function saveDraft(Request $request, VerificationCheckVersion $version)
    {
        // Validate the shape, but keep the full nested arrays (validated() would drop unlisted keys).
        $request->validate([
            'request_config' => ['sometimes', 'array'],
            'request_config.method' => ['sometimes', 'in:GET,POST,PUT,PATCH'],
            'request_config.url' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'request_config.body_type' => ['sometimes', 'in:json,form,none'],
            'request_config.timeout_seconds' => ['sometimes', 'integer', 'min:1', 'max:'.config('eagleeye.provider_http.max_timeout_seconds')],
            'form_schema' => ['sometimes', 'array'],
            'form_schema.fields' => ['sometimes', 'array', 'max:20'],
            'response_schema' => ['sometimes', 'array'],
            'outcome_rules' => ['sometimes', 'array', 'max:20'],
            'consent' => ['sometimes', 'array'],
            'test_credential_id' => ['sometimes', 'nullable', 'exists:provider_credentials,id'],
            'production_credential_id' => ['sometimes', 'nullable', 'exists:provider_credentials,id'],
        ]);
        $data = $request->only(['request_config', 'form_schema', 'response_schema', 'outcome_rules', 'consent', 'test_credential_id', 'production_credential_id']);
        $v = $this->builder->saveDraft($version, $data);

        return response()->json(['version' => $this->presentVersion($v), 'problems' => $this->builder->validate($v)]);
    }

    /** Set or clear one client's price for this check (the same rule as Users → Checks). */
    public function saveClientPrice(Request $request, VerificationCheck $check)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'price_rupees' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);
        $user = User::where('email', $data['email'])->first();
        if (! $user) {
            return back()->withErrors(['email' => 'No client has that email address.']);
        }
        $rule = UserCheckRule::firstOrNew(['user_id' => $user->id, 'verification_check_id' => $check->id]);
        $before = $rule->exists ? $rule->only(['granted', 'price_override_paise', 'daily_limit']) : null;
        $price = $data['price_rupees'] === null || $data['price_rupees'] === '' ? null : (int) round($data['price_rupees'] * 100);
        if ($price === null && (! $rule->exists || ($rule->granted && $rule->daily_limit === null))) {
            $rule->exists && $rule->delete(); // nothing else on the rule: back to the default
        } else {
            $rule->fill(['granted' => $rule->exists ? $rule->granted : true, 'price_override_paise' => $price])->save();
        }
        Audit::record('pricing.user_rule_changed', $user, ['check' => $check->slug, 'before' => $before, 'after' => ['price_override_paise' => $price]]);

        return back()->with('success', $price === null ? "{$user->name} now pays the default price." : "{$user->name} now pays ".Money::format($price).' for this check.');
    }

    public function importSetup(Request $request, VerificationCheckVersion $version)
    {
        $request->validate(['setup' => ['required', 'array']]);
        $result = $this->builder->importSetup($version, $request->input('setup'), $request->user('admin'));

        return response()->json(['version' => $this->presentVersion($result['version']), 'applied' => $result['applied'], 'warnings' => $result['warnings'], 'problems' => $this->builder->validate($result['version']), 'price' => Money::format((int) $version->check->fresh()->default_price_paise)]);
    }

    public function exportSetup(VerificationCheckVersion $version)
    {
        $name = Str::slug($version->check->slug).'-v'.$version->version.'-setup.json';

        return response()->json($this->builder->exportSetup($version), 200, ['Content-Disposition' => 'attachment; filename="'.$name.'"'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function test(Request $request, VerificationCheckVersion $version)
    {
        $data = $request->validate([
            'inputs' => ['nullable', 'array'],
            'sample_response' => ['nullable', 'array'],
            'sample_response.status' => ['nullable', 'integer'],
            'environment' => ['nullable', 'in:mock,test,production'],
            'save_as' => ['nullable', 'in:success,no_match,failure'],
        ]);
        $env = $data['environment'] ?? config('eagleeye.verification.environment');
        if ($env === 'production' && ! $request->user('admin')->hasPermission('credentials.manage')) {
            abort(403);
        }
        $sample = $request->input('sample_response'); // full array; validated() keeps only listed keys
        $result = $this->builder->test($version, $request->input('inputs', []), $sample, $env, $data['save_as'] ?? null);
        Audit::record('check.tested', $version->check, ['version' => $version->version, 'environment' => $env, 'source' => $sample ? 'sample' : 'provider']);

        return response()->json($result);
    }

    public function preview(Request $request, VerificationCheckVersion $version)
    {
        $data = $request->validate(['response_schema' => ['required', 'array'], 'outcome_rules' => ['nullable', 'array'], 'sample' => ['required', 'in:latest,success,no_match,failure']]);
        $sample = ($version->sample_responses ?? [])[$data['sample']] ?? null;
        if (! $sample) {
            return response()->json(['fields' => [], 'rows' => [], 'outcome' => null, 'missing_sample' => true]);
        }

        return response()->json($this->builder->previewResult($data['response_schema'], $data['outcome_rules'] ?? $version->outcome_rules ?? [], $sample['body'], (int) ($sample['status'] ?? 200)));
    }

    public function publish(Request $request, VerificationCheckVersion $version)
    {
        $this->builder->publish($version, $request->user('admin'));

        return back()->with('success', "Version {$version->version} published. It is live for customers now.");
    }

    public function rollback(Request $request, VerificationCheck $check, VerificationCheckVersion $version)
    {
        $this->builder->rollback($check, $version, $request->user('admin'));

        return back()->with('success', "Rolled back to version {$version->version}.");
    }

    public function toggle(Request $request, VerificationCheck $check)
    {
        $this->builder->setEnabled($check, $request->boolean('enabled'), $request->user('admin'));

        return back()->with('success', $check->enabled ? 'Check enabled.' : 'Check disabled.');
    }

    public function saveCategory(Request $request, ?CheckCategory $category = null)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60'], 'slug' => ['required', 'alpha_dash', 'max:64', 'unique:check_categories,slug,'.($category?->id ?? 'NULL')], 'icon' => ['nullable', 'string', 'max:64'], 'sort_order' => ['nullable', 'integer']]);
        $category ? $category->update($data) : CheckCategory::create($data);

        return back()->with('success', 'Category saved.');
    }

    private function validateDetails(Request $request, ?VerificationCheck $check): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['required', 'regex:/^[a-z0-9][a-z0-9-]{1,62}$/', 'unique:verification_checks,slug,'.($check?->id ?? 'NULL')],
            'category_id' => ['nullable', 'exists:check_categories,id'],
            'icon' => ['nullable', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:500'],
            'default_price_rupees' => ['required', 'numeric', 'min:0', 'max:100000'],
            'provider_cost_rupees' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'provider_cost_basis' => ['nullable', 'in:every_call,completed,found'],
            'access_policy' => ['required', 'in:all,grant'],
            'daily_limit_per_user' => ['nullable', 'integer', 'min:1'],
            'monthly_limit_per_user' => ['nullable', 'integer', 'min:1'],
        ], ['slug.regex' => 'Use lowercase letters, digits and dashes.']);
        $data['default_price_paise'] = (int) round($data['default_price_rupees'] * 100);
        $data['provider_cost_paise'] = isset($data['provider_cost_rupees']) && $data['provider_cost_rupees'] !== '' ? (int) round($data['provider_cost_rupees'] * 100) : null;
        $data['provider_cost_basis'] ??= 'every_call';
        unset($data['default_price_rupees'], $data['provider_cost_rupees']);

        return $data;
    }

    private function presentVersion(VerificationCheckVersion $v): array
    {
        return [
            'id' => $v->id, 'version' => $v->version, 'status' => $v->status,
            'request_config' => $v->request_config, 'form_schema' => $v->form_schema, 'response_schema' => $v->response_schema,
            'outcome_rules' => $v->outcome_rules, 'consent' => $v->consent,
            'test_credential_id' => $v->test_credential_id, 'production_credential_id' => $v->production_credential_id,
            'sample_responses' => $v->sample_responses ?? (object) [],
            'import_source_redacted' => $v->import_source_redacted, 'import_warnings' => $v->import_warnings ?? [],
            'public_form' => (new FormSchema($v->form_schema ?? []))->publicFields(),
        ];
    }
}
