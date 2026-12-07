<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserCheckRule;
use App\Models\VerificationCheck;
use App\Models\VerificationRequest;
use App\Models\WalletLedgerEntry;
use App\Services\Accounts\ApplicationService;
use App\Services\Wallet\LedgerPresenter;
use App\Services\Wallet\WalletService;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class UserController extends Controller
{
    public function __construct(private readonly WalletService $wallet) {}

    public function index(Request $request)
    {
        $deleted = $request->query('status') === 'deleted';
        $users = User::with('wallet')
            ->when($deleted, fn ($q) => $q->onlyTrashed())
            ->when(! $deleted && $request->query('status'), fn ($q, $s) => $q->where('status', $request->query('status')))
            ->when($request->query('verified') === 'unverified', fn ($q) => $q->where(fn ($w) => $w->whereNull('email_verified_at')->orWhereNull('mobile_verified_at')))
            ->when($request->query('q'), fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%$s%")->orWhere('email', 'like', "%$s%")->orWhere('mobile', 'like', "%$s%")->orWhere('deleted_email', 'like', "%$s%")->orWhere('deleted_mobile', 'like', "%$s%")->orWhere('id', $s)))
            ->latest('id')->paginate(25)->withQueryString();

        return Inertia::render('Admin/Users/Index', [
            'filters' => $request->only(['q', 'status', 'verified']),
            'counts' => User::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->put('deleted', User::onlyTrashed()->count()),
            'can_manage' => $request->user('admin')->hasPermission('users.manage'),
            'users' => $users->through(fn ($u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->deleted_email ?? $u->email, 'mobile' => $u->deleted_mobile ?? $u->mobile, 'status' => $u->status,
                'status_label' => ApplicationService::statusLabel($u->status), 'deleted_at' => $u->deleted_at?->toIso8601String(),
                'available' => Money::format($u->wallet?->availablePaise() ?? 0), 'created_at' => $u->created_at->toIso8601String(),
                'email_verified' => (bool) $u->email_verified_at, 'mobile_verified' => (bool) $u->mobile_verified_at,
            ]),
        ]);
    }

    public function show(Request $request, User $user)
    {
        $rules = UserCheckRule::where('user_id', $user->id)->get()->keyBy('verification_check_id');
        $admin = $request->user('admin');
        $events = \App\Models\AuditEvent::where('user_id', $user->id)->latest('id')->limit(25)->get();
        $names = \App\Models\Admin::whereIn('id', $events->where('actor_type', 'admin')->pluck('actor_id'))->pluck('name', 'id');

        return Inertia::render('Admin/Users/Show', [
            'profile' => [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'mobile' => $user->mobile, 'status' => $user->status,
                'status_label' => ApplicationService::statusLabel($user->status), 'status_reason' => $user->status_reason,
                'created_at' => $user->created_at->toIso8601String(), 'email_verified' => (bool) $user->email_verified_at, 'mobile_verified' => (bool) $user->mobile_verified_at,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(), 'mobile_verified_at' => $user->mobile_verified_at?->toIso8601String(),
                'deleted' => $user->trashed() ? [
                    'at' => $user->deleted_at->toIso8601String(), 'email' => $user->deleted_email, 'mobile' => $user->deleted_mobile, 'reason' => $user->deletion_reason,
                    'by' => match (true) {
                        $user->deleted_by === 'customer' => 'The customer (from the app)',
                        str_starts_with((string) $user->deleted_by, 'admin:') => 'Staff: '.(\App\Models\Admin::find((int) substr($user->deleted_by, 6))?->name ?? 'admin'),
                        default => 'Unknown',
                    },
                ] : null,
            ],
            'wallet' => $this->wallet->summary($user),
            'ledger' => WalletLedgerEntry::with('admin')->where('user_id', $user->id)->latest('id')->limit(50)->get()->map(fn ($e) => LedgerPresenter::forAdmin($e)),
            'checks' => VerificationCheck::orderBy('name')->get()->map(fn ($c) => [
                'id' => $c->id, 'slug' => $c->slug, 'name' => $c->name, 'access_policy' => $c->access_policy, 'live' => $c->isLive(),
                'default_price' => Money::toArray((int) $c->default_price_paise),
                'rule' => ($r = $rules->get($c->id)) ? ['granted' => $r->granted, 'price_override_paise' => $r->price_override_paise, 'daily_limit' => $r->daily_limit] : null,
                'effective_access' => app(\App\Services\Verification\CatalogService::class)->allowed($c, $rules->get($c->id)),
                'effective_price' => Money::toArray(app(\App\Services\Verification\CatalogService::class)->price($c, $rules->get($c->id))),
            ]),
            'runs' => VerificationRequest::with('check')->where('user_id', $user->id)->latest('id')->limit(15)->get()->map(fn ($r) => [
                'reference' => $r->reference, 'check' => $r->check->name, 'outcome' => $r->outcome, 'status' => $r->status,
                'charged' => Money::format((int) $r->charged_paise), 'failure_code' => $r->failure_code, 'at' => $r->created_at->toIso8601String(),
            ]),
            'credit_methods' => config('eagleeye.manual_credit.methods'),
            'can' => [
                'adjust_wallet' => $admin->hasPermission('wallet.adjust'),
                'pricing' => $admin->hasPermission('users.pricing'),
                'suspend' => $admin->hasPermission('users.suspend'),
                'review' => $admin->hasPermission('applications.review'),
                'manage' => $admin->hasPermission('users.manage'),
            ],
            'sessions' => \App\Models\UserSession::where('user_id', $user->id)->latest()->limit(10)->get()->map(fn ($x) => [
                'id' => $x->id, 'client' => $x->client, 'device_name' => $x->device_name, 'ip_address' => $x->ip_address,
                'created_at' => $x->created_at?->toIso8601String(), 'last_seen_at' => $x->last_seen_at?->toIso8601String(), 'revoked' => (bool) $x->revoked_at,
            ]),
            'history' => $events->map(fn ($e) => [
                'id' => $e->id, 'action' => $e->action, 'at' => $e->created_at?->toIso8601String(),
                'actor' => match ($e->actor_type) { 'admin' => $names[$e->actor_id] ?? 'Admin', 'user' => 'Customer', default => 'System' },
            ]),
            'request_key' => (string) Str::uuid(),
        ]);
    }

    public function saveCheckRule(Request $request, User $user, VerificationCheck $check)
    {
        $data = $request->validate([
            'mode' => ['required', 'in:default,grant,deny'],
            'price_override_paise' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'daily_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $rule = UserCheckRule::firstOrNew(['user_id' => $user->id, 'verification_check_id' => $check->id]);
        $before = $rule->exists ? $rule->only(['granted', 'price_override_paise', 'daily_limit']) : null;
        if ($data['mode'] === 'default' && $data['price_override_paise'] === null && $data['daily_limit'] === null) {
            $rule->exists && $rule->delete();
        } else {
            $rule->fill(['granted' => $data['mode'] !== 'deny', 'price_override_paise' => $data['price_override_paise'], 'daily_limit' => $data['daily_limit']])->save();
        }
        Audit::record('pricing.user_rule_changed', $user, ['check' => $check->slug, 'before' => $before, 'after' => $data]);

        return back()->with('success', 'Access and pricing updated.');
    }

    public function addCredit(Request $request, User $user)
    {
        $data = $request->validate([
            'amount_rupees' => ['required', 'numeric', 'min:0.01', 'max:'.(config('eagleeye.manual_credit.max_paise') / 100)],
            'method' => ['required', 'in:'.implode(',', array_keys(config('eagleeye.manual_credit.methods')))],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'external_reference' => ['nullable', 'string', 'max:120', 'required_if:method,bank_transfer'],
            'request_key' => ['required', 'uuid'],
            'confirmed' => ['accepted'],
        ], ['external_reference.required_if' => 'Enter the bank transfer reference (UTR).']);
        $amount = (int) round($data['amount_rupees'] * 100);
        $this->wallet->manualCredit($user, $request->user('admin'), $amount, $data['method'], $data['reason'], $data['external_reference'] ?? null, $data['request_key']);

        return back()->with('success', Money::format($amount).' credited.');
    }

    public function reverseCredit(Request $request, WalletLedgerEntry $entry)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500'], 'confirmed' => ['accepted']]);
        $res = $this->wallet->reverseManualCredit($entry, $request->user('admin'), $data['reason']);

        return back()->with($res['shortfall_paise'] > 0 ? 'error' : 'success', $res['shortfall_paise'] > 0
            ? 'Reversed '.Money::format((int) ($res['entry']?->amount_paise ?? 0)).'. '.Money::format($res['shortfall_paise']).' was already spent and is flagged for billing review.'
            : 'Credit reversed.');
    }
}
