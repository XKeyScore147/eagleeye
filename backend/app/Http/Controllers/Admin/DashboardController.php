<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\ApplicationDecision;
use App\Models\AuditEvent;
use App\Models\BillingReviewItem;
use App\Models\PaymentEvent;
use App\Models\RechargeOrder;
use App\Models\User;
use App\Models\VerificationAttempt;
use App\Models\VerificationCheck;
use App\Models\VerificationRequest;
use App\Models\Wallet;
use App\Models\WalletLedgerEntry;
use App\Services\Notifications\DeliverySettings;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Admin dashboard: what needs doing now, how the business is doing over a chosen period
 * (compared with the period before it), and how each check and provider is performing.
 */
class DashboardController extends Controller
{
    private const RANGES = ['today' => 'Today', '7d' => '7 days', '30d' => '30 days', '90d' => '90 days'];

    public function __invoke(Request $request)
    {
        $range = array_key_exists($request->query('range'), self::RANGES) ? $request->query('range') : '30d';
        $now = CarbonImmutable::now();
        $from = match ($range) { 'today' => $now->startOfDay(), '7d' => $now->subDays(6)->startOfDay(), '90d' => $now->subDays(89)->startOfDay(), default => $now->subDays(29)->startOfDay() };
        $prevFrom = $from->sub($from->diff($now));
        $admin = $request->user('admin');
        $money = $admin->hasPermission('payments.manage');

        $cur = $this->totals($from, $now);
        $prev = $this->totals($prevFrom, $from);

        return Inertia::render('Admin/Dashboard', [
            'range' => $range,
            'ranges' => self::RANGES,
            'show_money' => $money,
            'kpis' => [
                'revenue' => $this->kpi($cur['revenue'], $prev['revenue'], true),
                'profit' => $this->kpi($cur['revenue'] - $cur['cost'], $prev['revenue'] - $prev['cost'], true) + [
                    'margin' => $cur['revenue'] > 0 ? round(($cur['revenue'] - $cur['cost']) * 100 / $cur['revenue'], 1) : null,
                    'unknown_cost' => $cur['unknown_cost'],
                ],
                'funding' => $this->kpi($cur['funding'], $prev['funding'], true),
                'checks' => $this->kpi($cur['checks'], $prev['checks']) + [
                    'success_rate' => $cur['checks'] ? round(100 * ($cur['checks'] - $cur['failed']) / $cur['checks'], 1) : null,
                    'failed' => $cur['failed'],
                ],
                'signups' => $this->kpi($cur['signups'], $prev['signups']) + ['approved' => $cur['approved']],
                'active_customers' => $this->kpi($cur['active'], $prev['active']),
                'balances' => ['value' => (int) Wallet::sum('posted_balance_paise'), 'money' => Money::format((int) Wallet::sum('posted_balance_paise')),
                    'customers' => Wallet::where('posted_balance_paise', '>', 0)->count()],
            ],
            'series' => $this->series($range, $from, $now),
            'attention' => $this->attention($admin),
            'top_checks' => $this->topChecks($from),
            'top_customers' => $money ? $this->topCustomers($from) : [],
            'providers' => $this->providers($from),
            'activity' => $this->recentActivity(),
        ]);
    }

    private function totals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $runs = VerificationRequest::whereBetween('created_at', [$from, $to]);
        $r = (clone $runs)->selectRaw('COUNT(*) as n, SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) as failed, COALESCE(SUM(charged_paise),0) as revenue,
            COALESCE(SUM(CASE WHEN charged_paise > 0 THEN provider_cost_paise ELSE 0 END),0) as cost,
            SUM(CASE WHEN charged_paise > 0 AND provider_cost_paise IS NULL THEN 1 ELSE 0 END) as unknown_cost, COUNT(DISTINCT user_id) as active', ['failed'])->first();

        return [
            'checks' => (int) $r->n, 'failed' => (int) $r->failed, 'revenue' => (int) $r->revenue, 'cost' => (int) $r->cost,
            'unknown_cost' => (int) $r->unknown_cost, 'active' => (int) $r->active,
            'funding' => (int) WalletLedgerEntry::whereIn('category', ['recharge', 'manual_credit'])->whereBetween('created_at', [$from, $to])->sum('amount_paise'),
            'signups' => User::withTrashed()->whereBetween('created_at', [$from, $to])->count(),
            'approved' => ApplicationDecision::where('action', 'approve')->whereBetween('created_at', [$from, $to])->count(),
        ];
    }

    private function kpi(int $value, int $previous, bool $money = false): array
    {
        return [
            'value' => $value,
            'money' => $money ? Money::format($value) : null,
            'previous' => $previous,
            // Change against the previous period of the same length; null when there is nothing to compare with.
            'change' => $previous > 0 ? round(($value - $previous) * 100 / $previous, 1) : null,
        ];
    }

    /** One point per day (per hour for "today"): revenue, top-ups and checks by outcome. */
    private function series(string $range, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $hourly = $range === 'today';
        $bucket = $hourly ? $this->hourExpr('created_at') : 'DATE(created_at)';
        $runs = VerificationRequest::whereBetween('created_at', [$from, $to])
            ->selectRaw("$bucket as b, COALESCE(SUM(charged_paise),0) as revenue, SUM(CASE WHEN outcome = 'verified' THEN 1 ELSE 0 END) as found,
                SUM(CASE WHEN outcome = 'no_match' THEN 1 ELSE 0 END) as not_found, SUM(CASE WHEN outcome = 'failed' THEN 1 ELSE 0 END) as failed")
            ->groupBy('b')->get()->keyBy(fn ($r) => (string) $r->b);
        $funding = WalletLedgerEntry::whereIn('category', ['recharge', 'manual_credit'])->whereBetween('created_at', [$from, $to])
            ->selectRaw("$bucket as b, SUM(amount_paise) as v")->groupBy('b')->pluck('v', 'b');

        $points = [];
        for ($t = $from; $t <= $to; $t = $hourly ? $t->addHour() : $t->addDay()) {
            $key = $hourly ? $t->format('Y-m-d H') : $t->format('Y-m-d');
            $r = $runs->get($key);
            $points[] = [
                'label' => $hourly ? $t->format('ga') : $t->format('d M'),
                'revenue' => (int) ($r->revenue ?? 0), 'funding' => (int) ($funding[$key] ?? 0),
                'found' => (int) ($r->found ?? 0), 'not_found' => (int) ($r->not_found ?? 0), 'failed' => (int) ($r->failed ?? 0),
            ];
        }

        return $points;
    }

    private function hourExpr(string $col): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m-%d %H', $col)",
            'pgsql' => "to_char($col, 'YYYY-MM-DD HH24')",
            default => "DATE_FORMAT($col, '%Y-%m-%d %H')",
        };
    }

    /** Work waiting for staff, and setup problems that affect customers. Only items this admin can act on. */
    private function attention(Admin $admin): array
    {
        $items = [];
        $add = function (string $perm, int $count, string $tone, string $label, string $href, ?string $hint = null) use ($admin, &$items) {
            if ($count > 0 && $admin->hasPermission($perm)) {
                $items[] = compact('count', 'tone', 'label', 'href', 'hint');
            }
        };
        $add('applications.review', User::where('status', User::STATUS_PENDING)->count(), 'amber', 'Applications waiting for approval', '/admin/approvals',
            ($oldest = User::where('status', User::STATUS_PENDING)->min('status_changed_at')) ? 'Oldest since '.CarbonImmutable::parse($oldest)->diffForHumans() : null);
        $add('payments.manage', BillingReviewItem::where('status', 'open')->count(), 'rose', 'Billing items to review', '/admin/payments?tab=reviews', 'Refunds, closed-account balances, unclear charges');
        $add('payments.manage', PaymentEvent::where('status', 'failed')->count(), 'rose', 'Payment webhook events failed', '/admin/payments?tab=events');
        $add('payments.manage', RechargeOrder::where('status', 'created')->where('created_at', '<', now()->subMinutes(15))->where('created_at', '>', now()->subDay())->count(), 'amber', 'Recharges unpaid after 15 minutes', '/admin/payments', 'Run Reconcile if customers say they paid');
        $add('verification.view', VerificationRequest::where('outcome', 'failed')->where('created_at', '>', now()->subDay())->count(), 'rose', 'Checks failed in the last 24 hours', '/admin/activity?outcome=failed', 'Customers are not charged for these');
        $add('users.view', User::where('status', User::STATUS_MORE_INFO)->count(), 'neutral', 'Customers asked for more information', '/admin/users?status=more_info_required', 'Waiting on the customer');
        $add('payments.manage', VerificationCheck::active()->whereNull('provider_cost_paise')->count(), 'neutral', 'Checks with no provider cost set', '/admin/profit', 'Profit is overstated until you add them');

        // Setup: things that silently break the customer experience.
        $delivery = app(DeliverySettings::class)->all();
        $add('notifications.manage', (int) (($delivery['email_driver'] ?? 'log') === 'log') + (int) (($delivery['mobile_driver'] ?? 'log') === 'log'), 'amber', 'OTP messages are not being delivered', '/admin/delivery', 'Email or mobile is set to "Log only"');
        $roxmintActive = \App\Services\Payments\RechargeService::activeProvider() === 'roxmint';
        $add('settings.manage', (int) ($roxmintActive ? config('services.roxmint.mode') !== 'live' : config('services.razorpay.mode') !== 'live'), 'amber', 'Payments are in simulator mode', '/admin/settings/payments', 'No real money moves until '.($roxmintActive ? 'Roxmint' : 'Razorpay').' is set up');
        $add('admins.manage', app(\App\Services\Accounts\StaffTwoFactor::class)->mode() === 'authenticator' ? Admin::where('active', true)->whereNull('mfa_confirmed_at')->count() : 0, 'neutral', 'Staff without two-factor sign-in', '/admin/team');

        return $items;
    }

    private function topChecks(CarbonImmutable $from): array
    {
        $names = VerificationCheck::pluck('name', 'id');

        return VerificationRequest::where('created_at', '>=', $from)
            ->selectRaw("verification_check_id, COUNT(*) as runs, SUM(CASE WHEN outcome = 'failed' THEN 1 ELSE 0 END) as failed, COALESCE(SUM(charged_paise),0) as revenue")
            ->groupBy('verification_check_id')->orderByDesc('runs')->limit(6)->get()
            ->map(fn ($r) => ['id' => $r->verification_check_id, 'name' => $names[$r->verification_check_id] ?? '—', 'runs' => (int) $r->runs,
                'failure_rate' => $r->runs ? round(100 * $r->failed / $r->runs, 1) : 0, 'revenue' => Money::format((int) $r->revenue)])->all();
    }

    private function topCustomers(CarbonImmutable $from): array
    {
        $rows = VerificationRequest::where('created_at', '>=', $from)->where('charged_paise', '>', 0)
            ->selectRaw('user_id, COUNT(*) as runs, SUM(charged_paise) as spent')->groupBy('user_id')->orderByDesc('spent')->limit(6)->get();
        $users = User::withTrashed()->with('wallet')->whereIn('id', $rows->pluck('user_id'))->get()->keyBy('id');

        return $rows->map(fn ($r) => ['id' => $r->user_id, 'name' => $users[$r->user_id]?->name ?? '—', 'runs' => (int) $r->runs,
            'spent' => Money::format((int) $r->spent), 'balance' => Money::format((int) ($users[$r->user_id]?->wallet?->availablePaise() ?? 0))])->all();
    }

    /** Provider health from the actual HTTP calls: error rate and speed per host. */
    private function providers(CarbonImmutable $from): array
    {
        return VerificationAttempt::where('created_at', '>=', $from)
            ->selectRaw('host, COUNT(*) as calls, SUM(CASE WHEN http_status IS NULL OR http_status >= 500 THEN 1 ELSE 0 END) as errors, AVG(duration_ms) as avg_ms, MAX(created_at) as last_at')
            ->groupBy('host')->orderByDesc('calls')->limit(6)->get()
            ->map(fn ($r) => ['host' => $r->host, 'calls' => (int) $r->calls, 'error_rate' => $r->calls ? round(100 * $r->errors / $r->calls, 1) : 0,
                'avg_ms' => $r->avg_ms !== null ? (int) round($r->avg_ms) : null, 'last_at' => $r->last_at ? CarbonImmutable::parse($r->last_at)->toIso8601String() : null])->all();
    }

    private function recentActivity(): array
    {
        $events = AuditEvent::latest('id')->limit(8)->get();
        $admins = Admin::whereIn('id', $events->where('actor_type', 'admin')->pluck('actor_id'))->pluck('name', 'id');
        $users = User::withTrashed()->whereIn('id', $events->pluck('user_id')->filter())->pluck('name', 'id');

        return $events->map(fn ($e) => [
            'id' => $e->id, 'action' => $e->action, 'at' => $e->created_at?->toIso8601String(),
            'actor' => match ($e->actor_type) { 'admin' => $admins[$e->actor_id] ?? 'Staff', 'user' => $users[$e->user_id] ?? 'Customer', default => 'System' },
            'user' => $e->user_id ? ['id' => $e->user_id, 'name' => $users[$e->user_id] ?? null] : null,
        ])->all();
    }
}
