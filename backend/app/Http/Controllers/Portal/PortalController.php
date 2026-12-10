<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Api\V1\AuthController as ApiAuth;
use App\Http\Controllers\Controller;
use App\Models\IdType;
use App\Models\RechargeOrder;
use App\Models\User;
use App\Models\VerificationRequest;
use App\Models\WalletLedgerEntry;
use App\Services\Accounts\ApplicationService;
use App\Services\Accounts\OtpService;
use App\Services\Verification\CatalogService;
use App\Services\Verification\VerificationService;
use App\Services\Wallet\LedgerPresenter;
use App\Services\Wallet\WalletService;
use App\Support\GeneralSettings;
use App\Support\Money;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Customer web portal. Pages get initial props here; actions call /portal-api/v1 (the customer API on the session). */
class PortalController extends Controller
{
    public function __construct(
        private readonly CatalogService $catalog,
        private readonly VerificationService $verifications,
        private readonly WalletService $wallet,
        private readonly ApplicationService $applications,
    ) {}

    public function showLogin()
    {
        return Inertia::render('Portal/Login');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['identifier' => ['required', 'string'], 'password' => ['required', 'string']]);
        $field = str_contains($data['identifier'], '@') ? 'email' : 'mobile';
        $value = $field === 'email' ? mb_strtolower(trim($data['identifier'])) : Phone::normalize($data['identifier']);
        if (! $value || ! Auth::guard('web')->attempt([$field => $value, 'password' => $data['password']], $request->boolean('remember'))) {
            throw ValidationException::withMessages(['identifier' => 'The email, mobile or password is incorrect.']);
        }
        $request->session()->regenerate();
        $request->session()->put('signed_in_at', now()->getTimestamp());

        $user = Auth::guard('web')->user();

        return in_array($user->status, [User::STATUS_INCOMPLETE, User::STATUS_MORE_INFO], true) ? redirect('/onboarding') : redirect()->intended('/');
    }

    public function showRegister()
    {
        return Inertia::render('Portal/Register', [
            'open' => (bool) GeneralSettings::get('registrations_open'),
            'closed_message' => (string) GeneralSettings::get('registrations_closed_message'),
            'policies' => ['terms_version' => config('eagleeye.policies.terms_version'), 'privacy_version' => config('eagleeye.policies.privacy_version')],
        ]);
    }

    public function register(Request $request)
    {
        if (! GeneralSettings::get('registrations_open')) {
            throw ValidationException::withMessages(['name' => (string) GeneralSettings::get('registrations_closed_message')]);
        }
        $user = app(ApiAuth::class)->createAccount($request);
        Auth::guard('web')->login($user, true);
        $request->session()->regenerate();
        $request->session()->put('signed_in_at', now()->getTimestamp());

        return redirect('/onboarding');
    }

    public function showForgotPassword()
    {
        return Inertia::render('Portal/ForgotPassword');
    }

    /** Sign-up steps after the account exists: verify contacts, ID proof, intended use, then the review status. */
    public function onboarding(Request $request)
    {
        $user = $request->user();
        if ($user->isApproved()) {
            return redirect('/');
        }

        return Inertia::render('Portal/Onboarding', [
            'application' => $this->applications->presentForUser($user),
            'contacts' => app(OtpService::class)->status($user),
            'id_types' => IdType::where('active', true)->orderBy('sort_order')->get()->map(fn ($t) => [
                'code' => $t->code, 'name' => $t->name, 'document_requirement' => $t->document_requirement,
            ]),
            'otp' => ['length' => config('eagleeye.otp.length')],
            'documents' => ['max_kb' => config('eagleeye.documents.max_kb')],
        ]);
    }

    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    public function home(Request $request)
    {
        $user = $request->user();
        $runs = VerificationRequest::with(['check', 'result', 'version'])->where('user_id', $user->id)->latest('id')->limit(5)->get();

        return Inertia::render('Portal/Home', [
            'wallet' => $this->wallet->summary($user),
            'application' => $user->isApproved() ? null : $this->applications->presentForUser($user),
            'recent_checks' => $user->isApproved() ? $this->catalog->eligibleChecks($user)->filter(fn ($x) => $runs->pluck('verification_check_id')->contains($x['check']->id))->take(4)->map(fn ($x) => $this->catalog->summary($x['check'], $x['price_paise']))->values() : [],
            'recent_runs' => $runs->map(fn ($r) => $this->verifications->present($r)),
        ]);
    }

    public function checks(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Portal/Checks', [
            'checks' => $this->catalog->eligibleChecks($user)->map(fn ($x) => $this->catalog->summary($x['check'], $x['price_paise']))->values(),
            'approved' => $user->isApproved(),
            'status_label' => ApplicationService::statusLabel($user->status),
        ]);
    }

    public function check(Request $request, string $slug)
    {
        ['check' => $check, 'price_paise' => $price] = $this->catalog->resolve($request->user(), $slug);

        return Inertia::render('Portal/RunCheck', [
            'check' => $this->catalog->detail($check, $price),
            'wallet' => $this->wallet->summary($request->user()),
        ]);
    }

    public function run(Request $request, string $reference)
    {
        $run = VerificationRequest::where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail();

        return Inertia::render('Portal/Result', ['run' => $this->verifications->present($run, deliver: true)]);
    }

    public function wallet(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Portal/Wallet', [
            'wallet' => $this->wallet->summary($user),
            'can_recharge' => $user->isApproved(),
            'status' => $user->status,
            'recharge' => [
                'min' => Money::toArray(config('eagleeye.recharge.min_paise')),
                'max' => Money::toArray(config('eagleeye.recharge.max_paise')),
                'presets' => array_map(fn ($p) => Money::toArray($p), config('eagleeye.recharge.presets_paise')),
                'mode' => config('services.razorpay.mode'),
                'provider' => \App\Services\Payments\RechargeService::activeProvider(),
            ],
            'transactions' => WalletLedgerEntry::where('user_id', $user->id)->latest('id')->paginate(20)->through(fn ($e) => LedgerPresenter::forCustomer($e)),
            'recharges' => RechargeOrder::where('user_id', $user->id)->latest('id')->limit(10)->get()->map(fn ($o) => [
                'id' => $o->id, 'receipt' => strtoupper($o->receipt), 'amount' => Money::toArray((int) $o->amount_paise), 'status' => $o->status,
                'provider' => $o->provider, 'created_at' => $o->created_at->toIso8601String(), 'paid_at' => $o->paid_at?->toIso8601String(),
            ]),
        ]);
    }

    public function activity(Request $request)
    {
        $user = $request->user();

        return Inertia::render('Portal/Activity', [
            'checks' => $this->catalog->eligibleChecks($user)->map(fn ($x) => ['slug' => $x['check']->slug, 'name' => $x['check']->name])->values(),
            'retention_days' => config('eagleeye.verification.result_retention_days'),
        ]);
    }

    public function account(Request $request)
    {
        return Inertia::render('Portal/Account', [
            'profile' => app(ApiAuth::class)->presentUser($request->user()),
            'application' => $this->applications->presentForUser($request->user()),
        ]);
    }

    public function receipt(Request $request, int $id)
    {
        $order = RechargeOrder::where('user_id', $request->user()->id)->where('status', 'paid')->findOrFail($id);

        return Inertia::render('Portal/Receipt', ['receipt' => [
            'number' => strtoupper($order->receipt), 'name' => $request->user()->name, 'email' => $request->user()->email,
            'amount' => Money::format((int) $order->amount_paise), 'payment_reference' => $order->paymentReference(),
            'order_reference' => $order->orderReference(), 'utr' => $order->provider_utr, 'method' => $order->providerLabel(), 'paid_at' => $order->paid_at?->toIso8601String(),
        ]]);
    }

    /**
     * Roxmint sends the customer back here. Query values are only hints for which of the customer's own
     * recharges to show; the page then asks our backend for the real status.
     */
    public function rechargeReturn(Request $request)
    {
        $mine = RechargeOrder::where('user_id', $request->user()->id)->where('provider', 'roxmint');
        $hint = collect(['attempt_id', 'attemptId', 'attempt', 'merchant_reference', 'merchantReference'])
            ->map(fn ($k) => $request->query($k))->first(fn ($v) => is_string($v) && $v !== '' && strlen($v) <= 80);
        $order = (ctype_digit((string) $request->query('recharge', '')) ? (clone $mine)->find((int) $request->query('recharge')) : null)
            ?? ($hint ? (clone $mine)->where(fn ($q) => $q->where('provider_attempt_id', $hint)->orWhere('merchant_reference', $hint))->first() : null)
            ?? (($id = $request->session()->get('roxmint_recharge_id')) ? (clone $mine)->find($id) : null)
            ?? (clone $mine)->latest('id')->first();

        return Inertia::render('Portal/RechargeReturn', [
            'recharge' => $order ? ['id' => $order->id, 'receipt' => strtoupper($order->receipt), 'amount' => Money::toArray((int) $order->amount_paise), 'state' => $order->state()] : null,
        ]);
    }

    /** Local simulator for Roxmint's hosted checkout (never in production or live mode). */
    public function rechargeSimulator(Request $request)
    {
        abort_if(app()->isProduction() || config('services.roxmint.mode') === 'live', 404);
        $attempt = (string) $request->query('attempt', '');
        $order = RechargeOrder::where('user_id', $request->user()->id)->where('provider_attempt_id', $attempt)->firstOrFail();

        return Inertia::render('Portal/RoxmintSimulator', [
            'attempt' => $attempt, 'amount' => Money::toArray((int) $order->amount_paise), 'reference' => $order->merchant_reference,
        ]);
    }
}
