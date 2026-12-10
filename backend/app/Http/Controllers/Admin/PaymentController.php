<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingReviewItem;
use App\Models\PaymentEvent;
use App\Models\PaymentRefund;
use App\Models\RechargeOrder;
use App\Models\WalletLedgerEntry;
use App\Services\Payments\RechargeService;
use App\Services\Wallet\LedgerPresenter;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PaymentController extends Controller
{
    public function __construct(private readonly RechargeService $recharges) {}

    public function index(Request $request)
    {
        $tab = $request->query('tab', 'orders');
        $props = ['tab' => $tab, 'filters' => $request->only(['status', 'q'])];

        $props['counts'] = [
            'orders_pending' => RechargeOrder::where('status', 'created')->count(),
            'reviews_open' => BillingReviewItem::where('status', 'open')->count(),
            'events_failed' => PaymentEvent::where('status', 'failed')->count(),
        ];

        if ($tab === 'orders') {
            $props['orders'] = RechargeOrder::with(['user:id,name,email', 'refunds'])
                ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
                ->when($request->query('q'), fn ($q, $s) => $q->where(fn ($w) => $w->where('razorpay_order_id', $s)->orWhere('razorpay_payment_id', $s)->orWhere('merchant_reference', $s)->orWhere('provider_attempt_id', $s)->orWhere('provider_payment_id', $s)->orWhere('receipt', strtolower($s))->orWhereHas('user', fn ($u) => $u->where('email', 'like', "%$s%"))))
                ->latest('id')->paginate(25)->withQueryString()->through(fn ($o) => [
                    'id' => $o->id, 'receipt' => strtoupper($o->receipt), 'user' => ['id' => $o->user_id, 'name' => $o->user?->name, 'email' => $o->user?->email],
                    'amount' => Money::format((int) $o->amount_paise), 'amount_paise' => (int) $o->amount_paise, 'status' => $o->status, 'order_id' => $o->orderReference(),
                    'payment_id' => $o->paymentReference(), 'utr' => $o->provider_utr, 'provider' => $o->provider, 'refundable' => $o->provider === 'razorpay', 'failure_reason' => $o->failure_reason ? $o->failure_reason.($o->last_error ? ' — '.$o->last_error : '') : $o->last_error, 'created_at' => $o->created_at->toIso8601String(), 'paid_at' => $o->paid_at?->toIso8601String(),
                    'refunded_paise' => (int) $o->refunds->where('kind', 'refund')->sum('amount_paise'),
                    'refunds' => $o->refunds->map(fn ($r) => ['kind' => $r->kind, 'external_id' => $r->external_id, 'amount' => Money::format((int) $r->amount_paise), 'status' => $r->status, 'shortfall' => $r->shortfall_paise ? Money::format((int) $r->shortfall_paise) : null]),
                ]);
        } elseif ($tab === 'events') {
            $props['events'] = PaymentEvent::latest('id')->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))->paginate(30)->withQueryString()->through(fn ($e) => [
                'id' => $e->id, 'source' => $e->source, 'event_id' => $e->event_id, 'type' => $e->event_type, 'provider' => $e->provider, 'order_id' => $e->razorpay_order_id ?? $e->merchant_reference,
                'payment_id' => $e->razorpay_payment_id, 'status' => $e->status, 'result' => $e->result, 'summary' => $e->payload_summary, 'at' => $e->created_at->toIso8601String(),
            ]);
        } elseif ($tab === 'reviews') {
            $props['reviews'] = BillingReviewItem::with('user:id,name,email')->when($request->query('status', 'open') !== 'all', fn ($q) => $q->where('status', $request->query('status', 'open')))
                ->latest('id')->paginate(30)->withQueryString()->through(fn ($b) => [
                    'id' => $b->id, 'kind' => $b->kind, 'user' => ['id' => $b->user_id, 'name' => $b->user?->name], 'amount' => Money::format((int) $b->amount_paise),
                    'description' => $b->description, 'status' => $b->status, 'resolution_note' => $b->resolution_note, 'at' => $b->created_at->toIso8601String(),
                ]);
        } else {
            $props['ledger'] = WalletLedgerEntry::with(['user:id,name', 'admin:id,name'])->latest('id')
                ->when($request->query('q'), fn ($q, $s) => $q->where(fn ($w) => $w->where('posting_reference', 'like', "%$s%")->orWhere('external_reference', $s)->orWhere('user_id', $s)))
                ->paginate(50)->withQueryString()->through(fn ($e) => LedgerPresenter::forAdmin($e) + ['user' => ['id' => $e->user_id, 'name' => $e->user?->name]]);
        }

        return Inertia::render('Admin/Payments/Index', $props);
    }

    public function refund(Request $request, RechargeOrder $order)
    {
        $data = $request->validate(['amount_rupees' => ['required', 'numeric', 'min:0.01'], 'reason' => ['required', 'string', 'min:5', 'max:300'], 'confirmed' => ['accepted']]);
        $refund = $this->recharges->adminRefund($order, $request->user('admin'), (int) round($data['amount_rupees'] * 100), $data['reason']);

        return back()->with($refund->shortfall_paise ? 'error' : 'success', $refund->shortfall_paise
            ? 'Refund issued. '.Money::format((int) $refund->shortfall_paise).' had already been spent and is flagged for billing review.'
            : 'Refund issued and recorded in the wallet ledger.');
    }

    public function resolveReview(Request $request, BillingReviewItem $item)
    {
        $data = $request->validate(['resolution_note' => ['required', 'string', 'min:5', 'max:1000']]);
        $item->update(['status' => 'resolved', 'resolution_note' => $data['resolution_note'], 'resolved_by' => $request->user('admin')->id, 'resolved_at' => now()]);
        Audit::record('billing.review_resolved', $item, ['note' => $data['resolution_note']], null, $item->user_id);

        return back()->with('success', 'Review item resolved.');
    }

    public function reconcile()
    {
        $stats = $this->recharges->reconcile();
        Audit::record('billing.reconcile_run', null, $stats);

        return back()->with('success', "Reconciled {$stats['checked']} pending orders: {$stats['credited']} credited, {$stats['expired']} expired.");
    }

    public function export(Request $request)
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $rows = WalletLedgerEntry::with('user:id,name,email')->oldest('id')
            ->when($request->query('from'), fn ($q, $d) => $q->where('created_at', '>=', \Carbon\Carbon::parse($d)->startOfDay()))
            ->when($request->query('to'), fn ($q, $d) => $q->where('created_at', '<=', \Carbon\Carbon::parse($d)->endOfDay()))->cursor();
        Audit::record('billing.ledger_exported', null, $request->only(['from', 'to']));

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['entry_id', 'created_at', 'user_id', 'user_email', 'direction', 'category', 'amount_inr', 'balance_after_inr', 'posting_reference', 'method', 'external_reference', 'reverses_entry_id', 'admin_id', 'reason']);
            foreach ($rows as $e) {
                fputcsv($out, [$e->id, $e->created_at->toIso8601String(), $e->user_id, $e->user?->email, $e->direction, $e->category, number_format($e->amount_paise / 100, 2, '.', ''), number_format($e->balance_after_paise / 100, 2, '.', ''), $e->posting_reference, $e->method, $e->external_reference, $e->reverses_entry_id, $e->admin_id, $e->reason]);
            }
            fclose($out);
        }, 'eagleeye-ledger-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }
}
