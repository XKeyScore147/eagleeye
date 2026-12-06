<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingReviewItem;
use App\Models\PaymentEvent;
use App\Models\RechargeOrder;
use App\Models\User;
use App\Models\VerificationRequest;
use App\Models\WalletLedgerEntry;
use App\Support\Money;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function __invoke()
    {
        $since = now()->subDays(7);
        $runs = VerificationRequest::where('created_at', '>=', $since);
        $total = (clone $runs)->count();
        $byOutcome = (clone $runs)->selectRaw('outcome, count(*) c')->groupBy('outcome')->pluck('c', 'outcome');
        $daily = collect(range(6, 0))->map(function ($d) {
            $day = now()->subDays($d)->startOfDay();
            $q = VerificationRequest::whereBetween('created_at', [$day, (clone $day)->endOfDay()]);

            return ['date' => $day->format('d M'), 'verified' => (clone $q)->where('outcome', 'verified')->count(), 'no_match' => (clone $q)->where('outcome', 'no_match')->count(), 'failed' => (clone $q)->where('outcome', 'failed')->count()];
        });

        return Inertia::render('Admin/Dashboard', [
            'stats' => [
                'pending_approvals' => User::where('status', User::STATUS_PENDING)->count(),
                'more_info' => User::where('status', User::STATUS_MORE_INFO)->count(),
                'new_applications_7d' => User::where('created_at', '>=', $since)->count(),
                'approved_7d' => \App\Models\ApplicationDecision::where('action', 'approve')->where('created_at', '>=', $since)->count(),
                'checks_7d' => $total,
                'success_rate' => $total ? round(100 * (($byOutcome['verified'] ?? 0) + ($byOutcome['no_match'] ?? 0)) / $total, 1) : null,
                'failed_7d' => (int) ($byOutcome['failed'] ?? 0),
                'funding_7d' => Money::format((int) WalletLedgerEntry::whereIn('category', ['recharge', 'manual_credit'])->where('created_at', '>=', $since)->sum('amount_paise')),
                'revenue_7d' => Money::format((int) WalletLedgerEntry::where('category', 'verification_charge')->where('created_at', '>=', $since)->sum('amount_paise')),
                'open_billing_reviews' => BillingReviewItem::where('status', 'open')->count(),
                'pending_recharges' => RechargeOrder::where('status', 'created')->where('created_at', '<', now()->subMinutes(15))->count(),
                'failed_payment_events' => PaymentEvent::where('status', 'failed')->count(),
            ],
            'daily' => $daily,
            'pending' => User::where('status', User::STATUS_PENDING)->with('application')->oldest('status_changed_at')->limit(6)->get()
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->maskedEmail(), 'submitted_at' => $u->application?->submitted_at?->toIso8601String(), 'resubmission' => ($u->application?->submission_count ?? 0) > 1]),
            'failed_checks' => VerificationRequest::with(['check', 'user', 'attempts'])->where('outcome', 'failed')->latest('id')->limit(6)->get()
                ->map(fn ($r) => ['reference' => $r->reference, 'check' => $r->check->name, 'user' => $r->user?->name, 'code' => $r->failure_code, 'http_status' => $r->attempts->last()?->http_status, 'at' => $r->created_at->toIso8601String()]),
            'payment_exceptions' => BillingReviewItem::with('user')->where('status', 'open')->latest('id')->limit(6)->get()
                ->map(fn ($b) => ['id' => $b->id, 'kind' => $b->kind, 'user' => $b->user?->name, 'amount' => Money::format((int) $b->amount_paise), 'description' => $b->description, 'at' => $b->created_at->toIso8601String()]),
        ]);
    }
}
