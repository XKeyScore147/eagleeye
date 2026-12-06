<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\RechargeOrder;
use App\Services\Payments\FakeRazorpayGateway;
use App\Services\Payments\RazorpayGateway;
use App\Services\Payments\RechargeService;
use App\Support\ApiError;
use App\Support\Money;
use Illuminate\Http\Request;

class RechargeController extends Controller
{
    public function __construct(private readonly RechargeService $recharges) {}

    public function index(Request $request)
    {
        $page = RechargeOrder::where('user_id', $request->user()->id)->latest('id')->paginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn ($o) => $this->present($o)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['amount_paise' => ['required', 'integer']]);

        return response()->json(['data' => $this->recharges->create($request->user(), (int) $data['amount_paise'])], 201);
    }

    public function show(Request $request, int $id)
    {
        return response()->json(['data' => $this->present($this->own($request, $id))]);
    }

    public function confirm(Request $request, int $id)
    {
        $data = $request->validate([
            'razorpay_order_id' => ['required', 'string', 'max:64'],
            'razorpay_payment_id' => ['required', 'string', 'max:64'],
            'razorpay_signature' => ['required', 'string', 'max:128'],
        ]);
        $order = $this->recharges->confirmCheckout($request->user(), $this->own($request, $id), $data['razorpay_order_id'], $data['razorpay_payment_id'], $data['razorpay_signature']);

        return response()->json(['data' => $this->present($order)]);
    }

    /** Local simulator only: stands in for Razorpay Checkout. */
    public function simulate(Request $request, int $id, RazorpayGateway $gateway)
    {
        if (! $gateway instanceof FakeRazorpayGateway || app()->isProduction()) {
            throw new ApiError('not_found', 'Not found.', 404);
        }
        $order = $this->own($request, $id);
        $p = $gateway->capture($order->razorpay_order_id, $request->input('outcome') === 'failed' ? 'failed' : 'captured');

        return response()->json(['razorpay_order_id' => $p['order_id'], 'razorpay_payment_id' => $p['id'], 'razorpay_signature' => $p['signature'], 'status' => $p['status']]);
    }

    public function receipt(Request $request, int $id)
    {
        $order = $this->own($request, $id);
        if ($order->status !== 'paid') {
            throw new ApiError('receipt_unavailable', 'A receipt is available once the payment is credited.', 409);
        }

        return response()->json(['data' => [
            'receipt_number' => strtoupper($order->receipt),
            'issued_to' => ['name' => $request->user()->name, 'email' => $request->user()->email],
            'amount' => Money::toArray((int) $order->amount_paise),
            'payment_reference' => $order->razorpay_payment_id,
            'order_reference' => $order->razorpay_order_id,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'description' => 'EagleEye prepaid wallet credit',
            'refunds' => $order->refunds->map(fn ($r) => ['kind' => $r->kind, 'amount' => Money::toArray((int) $r->amount_paise), 'status' => $r->status, 'reference' => $r->external_id]),
        ]]);
    }

    private function own(Request $request, int $id): RechargeOrder
    {
        return RechargeOrder::where('user_id', $request->user()->id)->find($id) ?? throw new ApiError('not_found', 'Recharge not found.', 404);
    }

    private function present(RechargeOrder $o): array
    {
        return [
            'id' => $o->id,
            'receipt' => strtoupper($o->receipt),
            'amount' => Money::toArray((int) $o->amount_paise),
            'status' => $o->status,
            'status_label' => ['created' => 'Awaiting payment', 'paid' => 'Credited', 'failed' => 'Failed', 'expired' => 'Expired'][$o->status] ?? $o->status,
            'razorpay_order_id' => $o->razorpay_order_id,
            'payment_reference' => $o->razorpay_payment_id,
            'created_at' => $o->created_at?->toIso8601String(),
            'paid_at' => $o->paid_at?->toIso8601String(),
        ];
    }
}
