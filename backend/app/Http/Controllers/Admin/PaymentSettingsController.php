<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentEvent;
use App\Services\Payments\PaymentSettings;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;

/** Super admin: Razorpay keys, webhook secret and recharge limits. */
class PaymentSettingsController extends Controller
{
    public function index()
    {
        return Inertia::render('Admin/Settings/Payments', [
            'settings' => PaymentSettings::forDisplay(),
            'events' => PaymentEvent::latest('id')->limit(15)->get(['id', 'provider', 'merchant_reference', 'source', 'event_type', 'status', 'result', 'razorpay_order_id', 'razorpay_payment_id', 'created_at']),
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'provider' => ['nullable', 'in:razorpay,roxmint'],
            'mode' => ['required', 'in:fake,live'],
            'key_id' => ['nullable', 'required_if:mode,live', 'string', 'max:60', 'regex:/^rzp_(test|live)_[A-Za-z0-9]+$/'],
            'min_rupees' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'max_rupees' => ['required', 'numeric', 'gte:min_rupees', 'max:10000000'],
            'presets_rupees' => ['nullable', 'string', 'max:200', 'regex:/^\s*\d+(\s*,\s*\d+)*\s*$/'],
            'pending_expiry_hours' => ['required', 'integer', 'min:1', 'max:168'],
            'secrets' => ['array'],
            'secrets.key_secret' => ['nullable', 'string', 'max:200'],
            'secrets.webhook_secret' => ['nullable', 'string', 'max:200'],
            'clear' => ['array'],
            'clear.*' => ['in:'.implode(',', PaymentSettings::SECRETS)],
        ], [
            'key_id.regex' => 'A Razorpay key ID starts with rzp_test_ or rzp_live_.',
            'presets_rupees.regex' => 'Enter amounts in rupees separated by commas, e.g. 500, 1000, 2500.',
        ]);
        $data['provider'] ??= \App\Services\Payments\RechargeService::activeProvider();
        if ($data['provider'] === 'roxmint' && ! PaymentSettings::roxmintStatus()['ready']) {
            return back()->withErrors(['provider' => PaymentSettings::roxmintStatus()['problem'] ?? 'Roxmint is not configured.']);
        }
        $clearing = in_array('key_secret', $data['clear'] ?? [], true);
        $hasSecret = ($data['secrets']['key_secret'] ?? '') !== ''
            || (! $clearing && (string) config('services.razorpay.key_secret') !== '')
            || ($clearing && config('services.razorpay._env_has_key_secret'));
        if ($data['mode'] === 'live' && ! $hasSecret && $data['provider'] === 'razorpay') {
            return back()->withErrors(['secrets.key_secret' => 'Enter the key secret to use Razorpay.']);
        }
        $presets = array_values(array_unique(array_filter(array_map(fn ($v) => (int) round(((float) trim($v)) * 100), explode(',', (string) ($data['presets_rupees'] ?? ''))))));
        $min = (int) round($data['min_rupees'] * 100);
        $max = (int) round($data['max_rupees'] * 100);
        $presets = array_values(array_filter($presets, fn ($p) => $p >= $min && $p <= $max));
        sort($presets);

        PaymentSettings::save([
            'provider' => $data['provider'], 'mode' => $data['mode'], 'key_id' => $data['key_id'] ?? '', 'min_paise' => $min, 'max_paise' => $max,
            'presets_paise' => $presets ?: [$min], 'pending_expiry_hours' => (int) $data['pending_expiry_hours'],
        ], $data['secrets'] ?? [], $data['clear'] ?? []);
        Audit::record('settings.payments_saved', null, [
            'provider' => $data['provider'], 'mode' => $data['mode'], 'key_id' => $data['key_id'] ?? null, 'min_paise' => $min, 'max_paise' => $max,
            'secrets_changed' => array_keys(array_filter($data['secrets'] ?? [], fn ($v) => $v !== null && $v !== '')), 'secrets_removed' => $data['clear'] ?? [],
        ]);

        return back()->with('success', 'Payment settings saved.');
    }

    /** Checks the saved key ID and secret against Razorpay (reads one order; changes nothing). */
    public function test()
    {
        if (config('services.razorpay.mode') !== 'live') {
            return back()->with('success', 'Simulator mode: no Razorpay call needed. Switch to Razorpay and save to test your keys.');
        }
        try {
            $res = Http::baseUrl(config('services.razorpay.base_url'))->timeout(15)->acceptJson()
                ->withBasicAuth((string) config('services.razorpay.key_id'), (string) config('services.razorpay.key_secret'))
                ->get('/orders', ['count' => 1]);
        } catch (\Throwable) {
            return back()->withErrors(['test' => 'Could not reach Razorpay. Check the server\'s internet connection.']);
        }
        Audit::record('settings.payments_tested', null, ['ok' => $res->successful()]);
        if ($res->status() === 401) {
            return back()->withErrors(['test' => 'Razorpay rejected the key ID or secret. Copy them again from Razorpay Dashboard → Account & Settings → API Keys.']);
        }
        if (! $res->successful()) {
            return back()->withErrors(['test' => 'Razorpay answered HTTP '.$res->status().'.']);
        }
        $kind = str_starts_with((string) config('services.razorpay.key_id'), 'rzp_live_') ? 'LIVE keys: real payments' : 'TEST keys: Razorpay test mode, no real money';
        $webhook = config('services.razorpay.webhook_secret') ? '' : ' Webhook secret is not set yet.';

        return back()->with('success', "Keys work ($kind).$webhook");
    }
}
