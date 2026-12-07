<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VerificationCheck;
use App\Models\VerificationRequest;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Profit and loss on checks: what clients were charged against what providers charged you.
 * Wallet top-ups are prepaid balance, not revenue, so only check charges count.
 */
class ProfitController extends Controller
{
    public function index(Request $request)
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $to = $request->query('to') ? Carbon::parse($request->query('to'))->endOfDay() : now()->endOfDay();
        $from = $request->query('from') ? Carbon::parse($request->query('from'))->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $base = fn () => VerificationRequest::query()->whereNotNull('completed_at')->whereBetween('completed_at', [$from, $to]);
        $sums = 'COUNT(*) as runs,
            SUM(CASE WHEN outcome = \'verified\' THEN 1 ELSE 0 END) as found,
            SUM(CASE WHEN outcome = \'no_match\' THEN 1 ELSE 0 END) as not_found,
            SUM(CASE WHEN outcome = \'failed\' THEN 1 ELSE 0 END) as failed,
            COALESCE(SUM(charged_paise), 0) as revenue,
            COALESCE(SUM(provider_cost_paise), 0) as cost,
            SUM(CASE WHEN provider_cost_paise IS NULL THEN 1 ELSE 0 END) as unknown_cost';

        $row = fn ($r) => [
            'runs' => (int) $r->runs, 'found' => (int) $r->found, 'not_found' => (int) $r->not_found, 'failed' => (int) $r->failed,
            'revenue' => Money::toArray((int) $r->revenue), 'cost' => Money::toArray((int) $r->cost),
            'profit' => Money::toArray((int) $r->revenue - (int) $r->cost),
            'margin' => (int) $r->revenue > 0 ? round(((int) $r->revenue - (int) $r->cost) * 100 / (int) $r->revenue, 1) : null,
            'unknown_cost' => (int) $r->unknown_cost,
        ];

        $total = $base()->selectRaw($sums)->first();
        $checks = VerificationCheck::get(['id', 'name', 'slug', 'default_price_paise', 'provider_cost_paise', 'provider_cost_basis'])->keyBy('id');
        $byCheck = $base()->selectRaw("verification_check_id, $sums")->groupBy('verification_check_id')->get()
            ->map(fn ($r) => ['id' => $r->verification_check_id, 'name' => $checks[$r->verification_check_id]->name ?? '—',
                'cost_per_call' => isset($checks[$r->verification_check_id]) && $checks[$r->verification_check_id]->provider_cost_paise !== null ? Money::format((int) $checks[$r->verification_check_id]->provider_cost_paise) : null] + $row($r))
            ->sortByDesc(fn ($r) => $r['profit']['paise'])->values();
        $byClient = $base()->selectRaw("user_id, $sums")->groupBy('user_id')->with('user:id,name,email')->get()
            ->map(fn ($r) => ['id' => $r->user_id, 'name' => $r->user?->name, 'email' => $r->user?->email] + $row($r))
            ->sortByDesc(fn ($r) => $r['revenue']['paise'])->values();
        $byDay = $base()->selectRaw("DATE(completed_at) as day, $sums")->groupBy(DB::raw('DATE(completed_at)'))->orderBy('day')->get()
            ->map(fn ($r) => ['day' => (string) $r->day] + $row($r))->values();

        return Inertia::render('Admin/Profit/Index', [
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'total' => $row($total),
            'by_check' => $byCheck,
            'by_client' => $byClient,
            'by_day' => $byDay,
            'checks_without_cost' => $checks->filter(fn ($c) => $c->provider_cost_paise === null)->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
        ]);
    }
}
