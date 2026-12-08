<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProviderCredential;
use App\Support\Audit;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Provider secrets are write-only: the panel shows key names, never values. */
class CredentialController extends Controller
{
    public function index()
    {
        return Inertia::render('Admin/Builder/Credentials', [
            'credentials' => ProviderCredential::orderBy('name')->get()->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'provider' => $c->provider, 'environment' => $c->environment,
                'keys' => $c->secretKeys(), 'allowed_hosts' => $c->allowed_hosts, 'active' => $c->active, 'updated_at' => $c->updated_at->toIso8601String(),
            ]),
        ]);
    }

    public function save(Request $request, ?ProviderCredential $credential = null)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', 'string', 'max:100'],
            'environment' => ['required', 'in:test,production'],
            'allowed_hosts' => ['required', 'array', 'min:1'],
            'allowed_hosts.*' => ['required', 'string', 'regex:/^(?!-)[a-z0-9-]+(\.[a-z0-9-]+)+$/'],
            'secrets' => ['nullable', 'array'],
            'secrets.*.key' => ['required', 'regex:/^[a-z0-9_]{1,60}$/'],
            'secrets.*.value' => ['nullable', 'string', 'max:4000'],
            'remove_keys' => ['nullable', 'array'],
            'active' => ['boolean'],
        ], ['allowed_hosts.*.regex' => 'Enter exact hostnames, e.g. api.provider.com (no scheme, path or IP).']);

        $secrets = $credential?->secrets() ?? [];
        foreach ($data['remove_keys'] ?? [] as $k) {
            unset($secrets[$k]);
        }
        foreach ($data['secrets'] ?? [] as $s) {
            if (($s['value'] ?? '') !== '') {
                $secrets[$s['key']] = $s['value']; // blank value keeps the stored secret
            }
        }
        $attrs = ['name' => $data['name'], 'provider' => $data['provider'], 'environment' => $data['environment'], 'allowed_hosts' => array_values(array_unique(array_map('strtolower', $data['allowed_hosts']))), 'secrets_encrypted' => $secrets, 'active' => $data['active'] ?? true];
        $credential ? $credential->update($attrs) : $credential = ProviderCredential::create($attrs);
        Audit::record('credential.saved', $credential, ['keys' => array_keys($secrets), 'hosts' => $attrs['allowed_hosts'], 'environment' => $attrs['environment']]);

        return back()->with('success', 'Credential saved.');
    }

    /** Delete a credential and its stored secrets. Refused while a check that isn't archived still uses it. */
    public function destroy(\App\Models\ProviderCredential $credential)
    {
        $users = \App\Models\VerificationCheckVersion::with('check')
            ->where(fn ($q) => $q->where('test_credential_id', $credential->id)->orWhere('production_credential_id', $credential->id))
            ->get()->pluck('check')->filter(fn ($c) => $c && ! $c->isArchived())->unique('id');
        if ($users->isNotEmpty()) {
            return back()->with('error', 'This credential is still used by: '.$users->pluck('name')->join(', ').'. Pick another credential in those checks (or delete them) first.');
        }
        Audit::record('credential.deleted', $credential, ['name' => $credential->name, 'provider' => $credential->provider]);
        $credential->delete();

        return back()->with('success', 'Credential and its stored secrets deleted.');
    }
}
