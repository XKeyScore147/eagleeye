<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VerificationCheck;
use App\Models\VerificationRequest;
use App\Services\Verification\VerificationService;
use App\Support\Money;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ActivityController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->only(['user', 'check', 'provider', 'http_status', 'outcome', 'from', 'to', 'charged']);
        $q = VerificationRequest::with(['user:id,name,email', 'check:id,name,slug', 'attempts'])->latest('id')
            ->when($f['user'] ?? null, fn ($q, $u) => $q->whereHas('user', fn ($w) => $w->where('email', 'like', "%$u%")->orWhere('name', 'like', "%$u%")->orWhere('id', $u)))
            ->when($f['check'] ?? null, fn ($q, $c) => $q->whereHas('check', fn ($w) => $w->where('slug', $c)))
            ->when($f['provider'] ?? null, fn ($q, $p) => $q->whereHas('attempts', fn ($w) => $w->where('host', 'like', "%$p%")))
            ->when($f['http_status'] ?? null, fn ($q, $s) => $s === 'none' ? $q->whereHas('attempts', fn ($w) => $w->whereNull('http_status')) : $q->whereHas('attempts', fn ($w) => $w->where('http_status', (int) $s)))
            ->when($f['outcome'] ?? null, fn ($q, $o) => $o === 'pending' ? $q->whereNull('outcome') : $q->where('outcome', $o))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', \Carbon\Carbon::parse($d)->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', \Carbon\Carbon::parse($d)->endOfDay()))
            ->when(($f['charged'] ?? null) !== null && $f['charged'] !== '', fn ($q) => $f['charged'] === 'yes' ? $q->where('charged_paise', '>', 0) : $q->where('charged_paise', 0));

        return Inertia::render('Admin/Activity/Index', [
            'filters' => $f,
            'checks' => VerificationCheck::orderBy('name')->get(['slug', 'name']),
            'runs' => $q->paginate(30)->withQueryString()->through(fn ($r) => [
                'reference' => $r->reference, 'user' => ['id' => $r->user_id, 'name' => $r->user?->name], 'check' => $r->check->name,
                'status' => $r->status, 'outcome' => $r->outcome, 'failure_code' => $r->failure_code,
                'http_status' => $r->attempts->last()?->http_status, 'transport_error' => $r->attempts->last()?->transport_error,
                'host' => $r->attempts->last()?->host, 'duration_ms' => $r->attempts->last()?->duration_ms,
                'price' => Money::format((int) $r->price_paise), 'charged' => Money::format((int) $r->charged_paise), 'at' => $r->created_at->toIso8601String(),
            ]),
        ]);
    }

    public function show(VerificationRequest $run, VerificationService $service)
    {
        $run->load(['attempts', 'user', 'reservation', 'version']);

        return Inertia::render('Admin/Activity/Show', [
            'run' => $service->present($run, audience: 'admin') + [
                'user' => ['id' => $run->user_id, 'name' => $run->user?->name, 'email' => $run->user?->email],
                'client' => $run->client, 'purpose' => $run->purpose, 'consent_version' => $run->consent_version,
                'reservation' => $run->reservation ? ['status' => $run->reservation->status, 'amount' => Money::format((int) $run->reservation->amount_paise), 'release_reason' => $run->reservation->release_reason, 'settlement_reference' => $run->reservation->settlement_reference] : null,
                'attempts' => $run->attempts->map(fn ($a) => ['environment' => $a->environment, 'method' => $a->method, 'host' => $a->host, 'http_status' => $a->http_status, 'transport_error' => $a->transport_error, 'duration_ms' => $a->duration_ms, 'mapped_outcome' => $a->mapped_outcome, 'diagnostic' => $a->diagnostic, 'at' => $a->created_at->toIso8601String()]),
            ],
        ]);
    }
}
